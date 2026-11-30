<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use Predis\Response\ServerException;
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
 * If you're using redis in cluster mode and want to use `MGET` and `MSET` effectively, you will need to supply a
 * [hash tag](https://redis.io/topics/cluster-spec#keys-hash-tags) to allocate cache keys to the same hash slot.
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
     * @var bool|null force cluster mode, don't check on every request. If this is null, cluster mode will be checked
     * once per request whenever the cache is accessed. To disable the check, set to true if cluster mode
     * should be enabled, or false if it should be disabled.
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
     * @var bool if hash tags were supplied for a MGET/MSET operation
     */
    private bool $_hashTagAvailable = false;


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
        if ($this->isCluster && !$this->_hashTagAvailable) {
            return parent::getValues($keys);
        }

        $response = $this->getReplica()->executeCommand('MGET', $keys);
        $result = [];
        $i = 0;
        foreach ($keys as $key) {
            $result[$key] = $response[$i++];
        }

        $this->_hashTagAvailable = false;

        return $result;
    }

    public function buildKey($key): string
    {
        if (
            is_string($key)
            && $this->isCluster
            && preg_match('/^(.*)({.+})(.*)$/', $key, $matches) === 1
        ) {
            $this->_hashTagAvailable = true;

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
        if ($this->isCluster && !$this->_hashTagAvailable) {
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

        $this->_hashTagAvailable = false;

        return $failedKeys;
    }

    /**
     * Returns `true` if the redis extension is forced to run in cluster mode through config or the redis command
     * `CLUSTER INFO` executes successfully, `false` otherwise.
     *
     * Setting [[forceClusterMode]] to either `true` or `false` is preferred.
     * @return bool whether redis is running in cluster mode or not
     * @since 2.0.11
     */
    public function getIsCluster(): bool
    {
        if ($this->forceClusterMode !== null) {
            return $this->forceClusterMode;
        }

        if ($this->_isCluster === null) {
            $this->_isCluster = false;
            try {
                $this->getRedis()->executeCommand('CLUSTER INFO');
                $this->_isCluster = true;
            } catch (Exception | ServerException) {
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

    /**
     * @inheritdoc
     */
    protected function flushValues(): bool
    {
        if ($this->shareDatabase) {
            $cursor = 0;
            do {
                list($cursor, $keys) = $this->getRedis()->scan($cursor, 'MATCH', $this->keyPrefix . '*');
                $cursor = (int) $cursor;
                if (!empty($keys)) {
                    $this->getRedis()->executeCommand('DEL', $keys);
                }
            } while ($cursor !== 0);

            return true;
        }

        return (bool) $this->getRedis()->executeCommand('FLUSHDB');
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
