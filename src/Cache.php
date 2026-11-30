<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use Predis\Connection\Cluster\PredisCluster;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\Replication\ReplicationInterface;
use yii\db\Exception;
use yii\di\Instance;

/**
 * Redis Cache implements a cache application component based on [redis](https://redis.io/) key-value store.
 *
 * Redis Cache requires redis version 2.6.12 or higher to work properly.
 *
 * It needs to be configured with a redis [[Connection]]. By default it will use the `redis` application component.
 *
 * > Note: It is recommended to use separate database for cache and do not share it with
 * > other components. If you need to share database, you should set [[$shareDatabase]] to `true` and make sure that
 * > [[$keyPrefix]] has unique value which will allow to distinguish between cache keys and other data in database.
 *
 * See [[yii\caching\Cache]] manual for common cache operations that redis Cache supports.
 *
 * Unlike the [[yii\caching\Cache]], redis Cache allows the expire parameter of [[set]], [[add]], [[mset]] and [[madd]] to
 * be a floating point number, so you may specify the time in milliseconds (e.g. 0.1 will be 100 milliseconds).
 *
 * To use redis Cache as the cache application component, configure the application as follows,
 *
 * ~~~
 * [
 *     'components' => [
 *         'cache' => [
 *             'class' => 'yii\redis\Cache',
 *             'redis' => [
 *                 'parameters' => [
 *                     'host' => 'localhost',
 *                     'port' => 6379,
 *                     'database' => 0,
 *                 ],
 *             ]
 *         ],
 *     ],
 * ]
 * ~~~
 *
 * Or if you have configured the redis [[Connection]] as an application component, the following is sufficient:
 *
 * ~~~
 * [
 *     'components' => [
 *         'cache' => [
 *             'class' => 'yii\redis\Cache',
 *             // 'redis' => 'redis' // id of the connection application component
 *         ],
 *     ],
 * ]
 * ~~~
 *
 * If you have multiple redis replicas (e.g. AWS ElasticCache Redis) you can configure the cache to
 * send read operations to the replicas. If no replicas are configured, all operations will be performed on the
 * master connection configured via the [[redis]] property.
 *
 * ~~~
 * [
 *     'components' => [
 *         'cache' => [
 *             'class' => 'yii\redis\Cache',
 *             'enableReplicas' => true,
 *             'replicas' => [
 *                 // config for replica redis connections, (default class will be yii\redis\Connection if not provided)
 *                 // include the primary connection if it should also serve reads
 *                 'redis',//id of Redis [[Connection]] Component
 *                 ['parameters' => 'tcp://redis-slave-002.xyz.0001.apse1.cache.amazonaws.com:6379'],
 *                 ['parameters' => 'tcp://redis-slave-003.xyz.0001.apse1.cache.amazonaws.com:6379'],
 *             ],
 *         ],
 *     ],
 * ]
 * ~~~
 *
 * In cluster mode, cache keys support [hash tags](https://redis.io/topics/cluster-spec#keys-hash-tags).
 * Batch reads and writes run per key so they can span slots.
 *
 * ~~~
 * \Yii::$app->cache->multiSet([
 *     'posts{user1}' => 123,
 *     'settings{user1}' => [
 *         'showNickname' => false,
 *         'sortBy' => 'created_at',
 *     ],
 *     'unreadMessages{user1}' => 5,
 * ]);
 * ~~~
 *
 * @property-read bool $isCluster Whether redis is running in cluster mode or not.
 *
 * @author Carsten Brandt <mail@cebe.cc>
 * @since 2.0
 */
class Cache extends \yii\caching\Cache
{
    /**
     * @var ConnectionInterface|Instance|string|array<string, mixed> the Redis [[Connection]] object or the application component ID of the Redis [[Connection]].
     * This can also be an array that is used to create a redis [[Connection]] instance in case you do not want do configure
     * redis connection as an application component.
     * After the Cache object is created, if you want to change this property, you should only assign it
     * with a Redis [[Connection]] object.
     */
    public ConnectionInterface|Instance|array|string $redis = 'redis';
    /**
     * @var bool whether to enable read / get from redis replicas.
     * @since 2.0.8
     * @see $replicas
     */
    public bool $enableReplicas = false;
    /**
     * @var list<ConnectionInterface|Instance|string|array<string, mixed>> the Redis [[Connection]] configurations for redis replicas.
     * Each entry is a class configuration, which will be used to instantiate a replica connection.
     * The default class is [[Connection|yii\redis\Connection]]. Set `parameters` for each replica connection.
     *
     * Configuration example:
     *
     * ```php
     * 'replicas' => [
     *     'redis',
     *     ['parameters' => 'tcp://redis-slave-002.xyz.0001.apse1.cache.amazonaws.com:6379'],
     *     ['parameters' => 'tcp://redis-slave-003.xyz.0001.apse1.cache.amazonaws.com:6379'],
     * ],
     * ```
     *
     * @since 2.0.8
     * @see $enableReplicas
     */
    public array $replicas = [];
    /**
     * @var bool|null cluster mode override for custom connections. With null, a custom connection is
     * probed once using CLUSTER INFO. Predis cluster connections are detected from their topology.
     * @since 2.0.11
     */
    public ?bool $forceClusterMode = false;
    /**
     * @var bool whether redis database is shared and can contain other data than cache.
     * Setting this to `true` will change [[flush()]] behavior - instead of using [`FLUSHDB`](https://redis.io/commands/flushdb)
     * command, component will iterate through all keys in database and remove only these with matching [[$keyPrefix]].
     * Note that this will no longer be an atomic operation and it is much less efficient than `FLUSHDB` command. It is
     * recommended to use separate database for cache and leave this value as `false`.
     * @since 2.0.12
     */
    public bool $shareDatabase = false;

    /**
     * @var ConnectionInterface currently active connection.
     */
    private ?ConnectionInterface $_replica = null;
    /**
     * @var bool remember if redis is in cluster mode for the whole request
     */
    private ?bool $_isCluster = null;

    /**
     * Initializes the redis Cache component.
     * This method will initialize the [[redis]] property to make sure it refers to a valid redis connection.
     * @throws \yii\base\InvalidConfigException if [[redis]] is invalid.
     */
    public function init(): void
    {
        parent::init();
        $this->getRedis();
    }

    public function getRedis(): ConnectionInterface
    {
        if (!$this->redis instanceof ConnectionInterface) {
            $config = is_array($this->redis) ? $this->redis + ['class' => Connection::class] : $this->redis;
            $this->redis = Instance::ensure($config, ConnectionInterface::class);
        }

        return $this->redis;
    }

    /**
     * Checks whether a specified key exists in the cache.
     * This can be faster than getting the value from the cache if the data is big.
     * Note that this method does not check whether the dependency associated
     * with the cached data, if there is any, has changed. So a call to [[get]]
     * may return false while exists returns true.
     * @param mixed $key a key identifying the cached value. This can be a simple string or
     * a complex data structure consisting of factors representing the key.
     * @return bool true if a value exists in cache, false if the value is not in the cache or expired.
     */
    public function exists($key): bool
    {
        return (bool) $this->getRedis()->executeCommand('EXISTS', [$this->buildKey($key)]);
    }

    /**
     * @inheritdoc
     */
    protected function getValue($key): string|false
    {
        $value = $this->getReplica()->executeCommand('GET', [$key]);
        if ($value === null) {
            return false; // Key is not in the cache or expired
        }

        return $value;
    }

    /**
     * @param list<string> $keys
     * @return array<string, string|null|false>
     */
    protected function getValues($keys): array
    {
        if ($this->isCluster) {
            return parent::getValues($keys);
        }

        $response = $this->getReplica()->executeCommand('MGET', $keys);
        $result = [];
        $i = 0;
        foreach ($keys as $key) {
            $result[$key] = $response[$i++];
        }

        return $result;
    }

    public function buildKey($key): string
    {
        if (
            is_string($key)
            && $this->isCluster
            && preg_match('/^(.*)({.+})(.*)$/', $key, $matches) === 1
        ) {
            return parent::buildKey($matches[1] . $matches[3]) . $matches[2];
        }

        return parent::buildKey($key);
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param int|float $expire
     */
    protected function setValue($key, $value, $expire): bool
    {
        if ($expire == 0) {
            return (bool) $this->getRedis()->executeCommand('SET', [$key, $value]);
        }

        $expire = (int) ($expire * 1000);

        return (bool) $this->getRedis()->executeCommand('SET', [$key, $value, 'PX', $expire]);
    }

    /**
     * @param array<string, mixed> $data
     * @param int|float $expire
     * @return list<string>
     */
    protected function setValues($data, $expire): array
    {
        if ($this->isCluster) {
            $failedKeys = [];
            foreach ($data as $key => $value) {
                if (!$this->setValue($key, $value, $expire)) {
                    $failedKeys[] = $key;
                }
            }

            return $failedKeys;
        }

        $args = [];
        foreach ($data as $key => $value) {
            $args[] = $key;
            $args[] = $value;
        }

        $failedKeys = [];
        if ($expire == 0) {
            $this->getRedis()->executeCommand('MSET', $args);
        } else {
            $expire = (int) ($expire * 1000);
            $this->getRedis()->executeCommand('MULTI');
            $this->getRedis()->executeCommand('MSET', $args);
            $index = [];
            foreach ($data as $key => $value) {
                $this->getRedis()->executeCommand('PEXPIRE', [$key, $expire]);
                $index[] = $key;
            }
            $result = $this->getRedis()->executeCommand('EXEC');
            array_shift($result);
            foreach ($result as $i => $r) {
                if ($r != 1) {
                    $failedKeys[] = $index[$i];
                }
            }
        }

        return $failedKeys;
    }

    /**
     * Returns whether a cache connection uses cluster routing.
     * Custom connections can use [[forceClusterMode]] or opt into a CLUSTER INFO probe.
     * @since 2.0.11
     */
    public function getIsCluster(): bool
    {
        if ($this->isPredisCluster($this->getRedis()) || ($this->enableReplicas && $this->isPredisCluster($this->getReplica()))) {
            return true;
        }

        if ($this->forceClusterMode !== null) {
            return $this->forceClusterMode;
        }

        if ($this->_isCluster === null) {
            $this->_isCluster = false;
            try {
                $this->getRedis()->executeCommand('CLUSTER INFO');
                $this->_isCluster = true;
            } catch (Exception) {
                // if redis is running without cluster support, this command results in:
                // `ERR This instance has cluster support disabled`
                // and [[Connection::executeCommand]] throws an exception
                // we want to ignore it
            }
        }

        return $this->_isCluster;
    }

    /**
     * @inheritdoc
     */
    protected function addValue($key, $value, $expire): bool
    {
        if ($expire == 0) {
            return (bool) $this->getRedis()->executeCommand('SET', [$key, $value, 'NX']);
        }

        $expire = (int) ($expire * 1000);

        return (bool) $this->getRedis()->executeCommand('SET', [$key, $value, 'PX', $expire, 'NX']);
    }

    /**
     * @inheritdoc
     */
    protected function deleteValue($key): bool
    {
        return (bool) $this->getRedis()->executeCommand('DEL', [$key]);
    }

    /** @inheritdoc */
    protected function flushValues(): bool
    {
        $redis = $this->getRedis();
        if (!$redis instanceof Connection) {
            return $this->flushConnection($redis, $this->keyPrefix);
        }

        $client = $redis->getClient();
        $connection = $client->getConnection();
        $prefix = (string) $client->createCommand('GET', [$this->keyPrefix])->getArgument(0);
        if ($connection instanceof RedisCluster || $connection instanceof PredisCluster) {
            foreach ($connection as $node) {
                if (!$this->flushConnection(new Connection(['parameters' => $node]), $prefix, true)) {
                    return false;
                }
            }

            return true;
        }

        if ($this->shareDatabase) {
            $node = $connection instanceof ReplicationInterface ? $connection->getMaster() : $connection;

            return $this->flushConnection(new Connection(['parameters' => $node]), $prefix);
        }

        return $this->flushConnection($redis, $prefix);
    }

    private function flushConnection(ConnectionInterface $redis, string $prefix, bool $cluster = false): bool
    {
        if (!$this->shareDatabase) {
            return (bool) $redis->executeCommand('FLUSHDB');
        }

        $pattern = addcslashes($prefix, '\\*?[]') . '*';
        $cursor = '0';
        do {
            [$cursor, $keys] = $redis->executeCommand('SCAN', [$cursor, 'MATCH', $pattern]);
            if ($cluster) {
                foreach ($keys as $key) {
                    $redis->executeCommand('DEL', [$key]);
                }
            } elseif ($keys !== []) {
                $redis->executeCommand('DEL', $keys);
            }
        } while ((string) $cursor !== '0');

        return true;
    }

    private function isPredisCluster(ConnectionInterface $redis): bool
    {
        return $redis instanceof Connection && $redis->getIsCluster();
    }

    /**
     * It will return the current Replica Redis [[Connection]], and fall back to default [[redis]] [[Connection]]
     * defined in this instance. Only used in getValue() and getValues().
     * @since 2.0.8
     * @return ConnectionInterface
     * @throws \yii\base\InvalidConfigException
     */
    protected function getReplica(): ConnectionInterface
    {
        if (!$this->enableReplicas) {
            return $this->getRedis();
        }

        if ($this->_replica !== null) {
            return $this->_replica;
        }

        if (empty($this->replicas)) {
            return $this->_replica = $this->getRedis();
        }

        $replicas = $this->replicas;
        shuffle($replicas);
        $config = $replicas[0];
        if (is_array($config)) {
            $config += ['class' => Connection::class];
        }

        return $this->_replica = Instance::ensure($config, ConnectionInterface::class);
    }
}
