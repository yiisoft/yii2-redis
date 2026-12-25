Installation
============

## Requirements

This extension requires PHP 8.3 or later and Redis 3.0 or later. Composer installs Yii ~2.0.56 and Predis ^3.8.
TLS connections also require the PHP OpenSSL extension.

## Composer

The preferred way to install this extension is with [Composer](https://getcomposer.org/download/):

```
php composer.phar require --prefer-dist yiisoft/yii2-redis
```

Alternatively, you may directly add this package to the `require` section of your `composer.json`…

```json
"yiisoft/yii2-redis": "^3.0"
```

…and then run `php composer.phar update`.

## Configuration

`parameters` accepts a URI, an array of node settings or endpoints, a Predis connection or parameters object,
or a closure returning a Predis connection. Wrap invokable factories with `Closure::fromCallable()`.

Define a [[yii\redis\Connection|Connection]] application component. It uses Predis for all connections.
Configure the servers in `parameters` and the client in `options`.

### Standalone

For a single Redis or Valkey server, pass a connection URI:

```php
return [
    // ...
    'components' => [
        'redis' => [
            'class' => yii\redis\Connection::class,
            'parameters' => 'tcp://localhost:6379',
        ],
    ]
];
```

For TLS, set `scheme` to `tls` in `parameters` and pass TLS stream options in
`parameters['ssl']`. For Unix sockets, set `scheme` to `unix` and provide the socket `path`.

### Connection options

Set defaults such as authentication, timeouts, and retry policy in `options['parameters']`.

```php
return [
    //....
    'components' => [
        'redis' => [
            'class' => 'yii\redis\Connection',
            'parameters' => 'tcp://localhost:6379',
            'options' => [
                'parameters' => [
                    'password' => 'secret', // Or NULL
                    'database' => 0,
                    'persistent' => true,
                    'async_connect' => true,
                    'read_write_timeout' => 0.1,
                    'retry' => new \Predis\Retry\Retry(new \Predis\Retry\Strategy\ExponentialBackoff(1000, 10000), 3), // Base and cap configuration in microseconds and number of retries
                ],
            ],
        ],
    ]
];
```

### Redis replication

Set `options['replication']` to `predis` when you know the primary and replica addresses.
Set the primary endpoint's `role` to `master`. Predis can route read commands to a replica
and switches to the primary when it encounters a write. To use this configuration only
for caching, define a separate connection and reference it from `Cache::$redis`.

```php
'redisCache' => [
    'class' => yii\redis\Connection::class,
    'parameters' => [
        'tcp://redis-primary:6379?role=master',
        'tcp://redis-replica:6379?role=slave',
    ],
    'options' => ['replication' => 'predis'],
],
'cache' => [
    'class' => yii\redis\Cache::class,
    'redis' => 'redisCache',
],
```

### Redis Sentinel

List the Sentinel endpoints in `parameters` and set `options['service']` to the monitored primary name.

```php
return [
    //....
    'components' => [
        'redis' => [
            'class' => 'yii\redis\Connection',
            'parameters' => [
                'tcp://redis-node-1:26379',
                'tcp://redis-node-2:26379',
                'tcp://redis-node-3:26379',
            ],
            'options' => [
                'replication' => 'sentinel',
                'service' => 'mymaster',
                'parameters' => [
                    'password' => 'secret', // Or NULL
                    'database' => 0,
                    'persistent' => true,
                    'async_connect' => true,
                    'read_write_timeout' => 0.1,
                    'retry' => new \Predis\Retry\Retry(new \Predis\Retry\Strategy\ExponentialBackoff(1000, 10000), 3), // Base and cap configuration in microseconds and number of retries
                ],
            ],
        ],
    ]
];
```

### Redis Cluster

Pass the seed nodes in `parameters` and set `options['cluster']` to `redis`. Predis handles slot routing and redirects.
Commands and Lua scripts that operate on multiple keys must follow the cluster hash slot rules.
Cache batches work across slots by issuing per-key commands. Session and Mutex support Cluster.
Redis ActiveRecord requires a single Redis primary, which can be discovered through Sentinel.
Its Lua queries and multi-key writes rely on the model's keys being available on the same server.

```php
return [
    'components' => [
        'redis' => [
            'class' => 'yii\redis\Connection',
            'parameters' => [
                'tcp://redis-node-1:6379',
                'tcp://redis-node-2:6379',
                'tcp://redis-node-3:6379',
            ],
            'options' => [
                'cluster' => 'redis',
            ],
        ],
    ],
];
```

See the [Predis documentation](https://github.com/predis/predis) for more connection options.

## Using the connection

You can then [interact with the redis store](usage-commands.md) via that `redis` application component:

```php
Yii::$app->redis->set('mykey', 'some value');
echo Yii::$app->redis->get('mykey');
```

See [[yii\redis\Connection]] for a full list of available methods.

The included [cache](topics-cache.md), [mutex](topics-mutex.md), and [session](topics-session.md) drivers require
additional configuration, and rely on the existence of this `redis` connection component, by default.

Use `getClient()` to access the Predis client directly.

### Persistent TLS connections

Configure TLS and persistence on the Predis connection. The host must match the server certificate.

```php
'redis' => [
    'class' => yii\redis\Connection::class,
    'parameters' => [
        'scheme' => 'tls',
        'host' => 'redis.example.com',
        'port' => 6380,
        'persistent' => true,
        'ssl' => [
            'cafile' => '/etc/ssl/redis-ca.pem',
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ],
],
```
