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
use yii\base\InvalidConfigException;
use yii\di\Instance;

/**
 * Redis Cache implements a cache application component based on [redis](https://redis.io/) key-value store.
 *
 * Redis Cache requires Redis 3.0 or later.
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
 * Configure replication on the Redis connection to let Predis route reads to replicas.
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
 * @property-read bool $isCluster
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
     * @var bool whether redis database is shared and can contain other data than cache.
     * Setting this to `true` will change [[flush()]] behavior - instead of using [`FLUSHDB`](https://redis.io/commands/flushdb)
     * command, component will iterate through all keys in database and remove only these with matching [[$keyPrefix]].
     * Note that this will no longer be an atomic operation and it is much less efficient than `FLUSHDB` command. It is
     * recommended to use separate database for cache and leave this value as `false`.
     * @since 2.0.12
     */
    public bool $shareDatabase = false;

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
        $value = $this->getRedis()->executeCommand('GET', [$key]);
        return $value ?? false;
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

        $response = $this->getRedis()->executeCommand('MGET', $keys);
        $result = [];
        $i = 0;
        foreach ($keys as $key) {
            $result[$key] = $response[$i++];
        }

        return $result;
    }

    public function buildKey($key): string
    {
        // Preserve the entire key so Predis can interpret hash tags after prefixing.
        if (is_string($key) && str_contains($key, '{') && $this->isCluster) {
            return $this->keyPrefix . $key;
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
        if ($expire === 0) {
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
        if ($expire === 0) {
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
                if ($r !== 1) {
                    $failedKeys[] = $index[$i];
                }
            }
        }

        return $failedKeys;
    }

    /**
     * Returns whether a cache connection uses cluster routing.
     * @since 2.0.11
     */
    public function getIsCluster(): bool
    {
        $redis = $this->getRedis();

        return $redis instanceof Connection && $redis->getIsCluster();
    }

    /**
     * @inheritdoc
     */
    protected function addValue($key, $value, $expire): bool
    {
        if ($expire === 0) {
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
            return $this->flushConnection($redis, (string) $this->keyPrefix);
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

        if ($prefix === '') {
            throw new InvalidConfigException('Shared Redis cache requires a non-empty key prefix.');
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
}
