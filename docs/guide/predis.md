Predis for Redis Cache, Session, and ActiveRecord 
===============================================
## Configuring application

[[yii\redis\Connection]] uses Predis and supports Cache, Session, ActiveRecord, and Mutex. Set `parameters` and `options` to configure the Predis client directly.

For Redis Cluster, pass the seed nodes in `parameters` and set `options['cluster']` to `redis`. Predis handles slot routing and redirects. Commands and Lua scripts that operate on multiple keys must obey the cluster's hash slot rules.

### standalone
```php
return [
    //....
    'components' => [
        'redis' => [
            'class' => 'yii\redis\Connection',
            'parameters' => 'tcp://redis:6379',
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
### sentinel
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

> More detailed information about the configuration and connection parameters can be found in the <a href="https://github.com/predis/predis">predis</a> documentation.

This provides the basic access to redis storage via the `redis` application component:

```php
Yii::$app->redis->set('mykey', 'some value');
echo Yii::$app->redis->get('mykey');
```

Additional topics
-----------------

* [Using the Cache Component with Predis](topics-predis-cache.md)
* [Using the Session Component with Predis](topics-predis-session.md)
