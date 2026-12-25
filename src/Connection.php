<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use Closure;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Command\FactoryInterface;
use Predis\Command\RawCommand;
use Predis\Configuration\Options;
use Predis\Configuration\OptionsInterface;
use Predis\Connection\Cluster\ClusterInterface;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\ConnectionException;
use Predis\Connection\ConnectionInterface as PredisConnectionInterface;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\ParametersInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Predis\Response\Status;
use Predis\TimeoutException;
use Throwable;
use Yii;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\db\Exception;
use yii\helpers\Inflector;

/**
 * Redis connection backed by Predis.
 *
 * @see https://github.com/predis/predis
 * ```php
 * // redis-sentinel
 * 'redis' => [
 *      'class' => Connection::class,
 *      'parameters' => [
 *          'tcp://127.0.0.1:26379?timeout=0.100',
 *          'tcp://127.0.0.1:26380?timeout=0.100',
 *          'tcp://127.0.0.1:26381?timeout=0.100',
 *      ],
 *      'options' => [
 *          'replication' => 'sentinel',
 *          'service' => 'mymaster',
 *          'parameters' => [
 *              'password' => 'password',
 *              'database' => 10,
 *              // @see \Predis\Connection\StreamConnection
 *              'persistent' => true,
 *              'async_connect' => true,
 *              'read_write_timeout' => 0.1, // timeout of read / write operations
 *           ],
 *      ],
 * ],
 * ```
 *
 * @property-read Client $client
 * @property-read bool $isActive Whether the DB connection is established.
 * @property-read LuaScriptBuilder $luaScriptBuilder
 * @property-read bool $isCluster
 *
 */
class Connection extends Component implements ConnectionInterface
{
    /**
     * @event Event an event that is triggered after a DB connection is established
     */
    public const string EVENT_AFTER_OPEN = 'afterOpen';

    /** @return list<string> */
    public function __sleep(): array
    {
        $this->close();

        return array_keys(get_object_vars($this));
    }

    /**
     * @return LuaScriptBuilder
     */
    public function getLuaScriptBuilder(): LuaScriptBuilder
    {
        return new LuaScriptBuilder();
    }

    /**
     * Initializes the DB connection.
     * This method is invoked right after the DB connection is established.
     * The default implementation triggers an [[EVENT_AFTER_OPEN]] event.
     */
    protected function initConnection(): void
    {
        $this->trigger(self::EVENT_AFTER_OPEN);
    }

    /**
     * @var array<mixed>|string|PredisConnectionInterface|ParametersInterface|Closure|null Connection parameters for one or more servers.
     */
    public array|string|PredisConnectionInterface|ParametersInterface|Closure|null $parameters = null;

    /**
     * @var array<string, mixed>|OptionsInterface Options to configure some behaviours of the client.
     */
    public array|OptionsInterface $options = [];

    /**
     * @var Client|null redis connection
     */
    protected ?Client $client = null;

    /**
     * Returns a value indicating whether the DB connection is established.
     *
     * @return bool whether the DB connection is established
     */
    public function getIsActive(): bool
    {
        if ($this->client === null) {
            return false;
        }
        return $this->client->isConnected();
    }

    /** @internal */
    public function getIsCluster(): bool
    {
        return $this->getClient()->getConnection() instanceof ClusterInterface;
    }

    /**
     * @param string $name
     * @param array<mixed> $params
     * @return mixed
     * @throws InvalidConfigException
     * @throws Throwable
     */
    public function executeCommand(string $name, array $params = []): mixed
    {
        $client = $this->getClient();
        Yii::debug("Executing Redis Command: $name", __METHOD__);

        try {
            $response = $client->executeCommand($this->createCommand($client, $name, $params));
            return $this->normalizeResponse($response);
        } catch (ConnectionException | StreamInitException | TimeoutException $exception) {
            throw new SocketException($exception->getMessage(), (int) $exception->getCode(), $exception);
        } catch (ServerException $exception) {
            throw new Exception($exception->getMessage(), [], (string) $exception->getCode(), $exception);
        }
    }

    /** @param array<mixed> $params */
    protected function createCommand(Client $client, string $name, array $params): CommandInterface
    {
        $parts = explode(' ', $name);
        $command = array_shift($parts);
        $arguments = array_merge($parts, $params);

        return $client->getCommandFactory()->supports($command)
            ? $client->createCommand($command, $arguments)
            : new RawCommand($command, $arguments);
    }

    protected function normalizeResponse(mixed $response): mixed
    {
        if ($response instanceof ErrorInterface) {
            throw new ServerException($response->getMessage());
        }

        if ($response instanceof Status) {
            $status = (string) $response;
            return in_array($status, ['OK', 'PONG'], true) ? true : $status;
        }

        if (is_array($response)) {
            return array_map($this->normalizeResponse(...), $response);
        }

        return $response;
    }

    /**
     * Establishes a DB connection.
     *
     * @return void
     * @throws InvalidConfigException
     */
    public function open(): void
    {
        if (null !== $this->client) {
            return;
        }

        Yii::debug('Opening redis DB connection', __METHOD__);
        $client = $this->createClient();
        try {
            $connection = $client->getConnection();
            if ($connection instanceof NodeConnectionInterface) {
                $connection->getParameters()->retry->callWithRetry(
                    $client->connect(...),
                    $client->disconnect(...),
                );
            } elseif ($connection instanceof RedisCluster) {
                $connection->askSlotMap();
            } else {
                $client->connect();
            }
        } catch (ConnectionException | StreamInitException | TimeoutException $exception) {
            $client->disconnect();
            throw new SocketException($exception->getMessage(), (int) $exception->getCode(), $exception);
        }

        $this->client = $client;
        try {
            $this->initConnection();
        } catch (Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    protected function createClient(): Client
    {
        if ($this->parameters === [] || $this->parameters === '') {
            throw new InvalidConfigException('Connection::parameters cannot be empty');
        }

        return new Client($this->parameters, $this->options);
    }

    /**
     * Closes the currently active DB connection.
     * It does nothing if the connection is already closed.
     */
    public function close(): void
    {
        if ($this->client === null) {
            return;
        }
        $this->client->disconnect();
        $this->client = null;
    }

    /**
     * Get predis Client
     *
     * @return Client
     * @throws InvalidConfigException
     */
    public function getClient(): Client
    {
        $this->open();

        return $this->client ?? throw new InvalidConfigException('The Redis connection was closed during initialization.');
    }

    /**
     * Allows issuing all supported commands via magic methods.
     * ```php
     * $redis->hmset('test_collection', 'key1', 'val1', 'key2', 'val2')
     * ```
     *
     * @param string $name name of the missing method to execute
     * @param array<mixed> $params method call arguments
     * @return mixed
     * @throws InvalidConfigException
     */
    public function __call($name, $params): mixed
    {
        $command = strtoupper($name);
        $options = is_array($this->options) ? new Options($this->options) : $this->options;
        $factory = $this->client?->getCommandFactory() ?? $options->commands;
        if ($factory instanceof FactoryInterface && $factory->supports($command)) {
            return $this->executeCommand($command, $params);
        }

        $command = strtoupper(Inflector::camel2words($name, false));
        $family = explode(' ', $command, 2)[0];
        if (in_array($family, ['CLIENT', 'CLUSTER', 'COMMAND', 'CONFIG', 'DEBUG', 'SCRIPT'], true)) {
            return $this->executeCommand($command, $params);
        }

        return parent::__call($name, $params);
    }
}
