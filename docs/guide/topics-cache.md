Using the Cache component
=========================

To use Redis for your application’s cache, you must configure the `cache` component to be an instance of [[yii\redis\Cache]], in addition to configuring the connection (as described in the [installation](installation.md) section):

```php
return [
    'components' => [
        'redis' => [
            'class' => yii\redis\Connection::class,
            'parameters' => 'tcp://localhost:6379',
        ],
        'cache' => [
            'class' => yii\redis\Cache::class,
        ],
    ]
];
```

By default, `yii\redis\Cache` uses the globally-configured `redis` connection component.

To give the cache a dedicated connection, configure it directly on the `cache` component.

```php
return [
    //....
    'components' => [
        // ...
        'cache' => [
            'class' => yii\redis\Cache::class,
            'redis' => [
                'class' => yii\redis\Connection::class,
                'parameters' => [
                    'host' => 'localhost',
                    'port' => 6379,
                    'database' => 0,
                ],
            ],
        ],
    ]
];
```

Note that the connection explicitly designates database `0` for the cache. To avoid inadvertent flushing of [sessions](topics-session.md) or [mutex locks](topics-mutex.md), each component on a standalone server should be configured with a different `database`. On Redis Cluster, use a distinct `keyPrefix` and set `shareDatabase` to `true` if other data shares the cluster.

As a last resort, the [[yii\redis\Cache::$shareDatabase]] can be set to `true` to replace indiscriminate flushing (via the `FLUSHDB` command) with a combination of `SCAN` and sequential `DEL` commands. For applications with many cache keys, this can cause “flushes” to consume huge amounts of resources; the required time also scales linearly—if a single deletion typically takes 1ms, 100,000 keys would take at least 10 seconds (`SCAN` returns batches of 10, by default, and those are grouped into a single `DEL` command).

With Redis Cluster, batch reads and writes run per key. A regular flush clears the cache database on every
primary. A shared-database flush scans every primary and removes only keys in the cache namespace.
The namespace includes the Predis key prefix when configured. If the combined prefix is empty,
`flush()` throws `InvalidConfigException` in shared mode. Use a distinct cache prefix even if other
components share a Predis prefix. Cluster keys such as `a{user}b` and `ab{user}` retain their
original tag positions and occupy the same slot as separate entries.

The cache provides all methods of the [[yii\caching\CacheInterface]]. If you want to access redis-specific methods that are _not_
included in the interface, you can use them via [[yii\redis\Cache::$redis]], which is an instance of [[yii\redis\ConnectionInterface]]:

```php
Yii::$app->cache->redis->hset('mykey', 'somefield', 'somevalue');
Yii::$app->cache->redis->hget('mykey', 'somefield');
...
```

See [[yii\redis\Connection]] for a full list of available methods.
