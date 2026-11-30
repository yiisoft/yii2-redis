# Upgrading Instructions for Yii 2.0 Redis Extension

This file contains the upgrade notes for Yii 2.0 Redis Extension. These notes highlight changes that
could break your application when you upgrade extension from one version to another.

Upgrading in general is as simple as updating your dependency in your composer.json and
running `composer update`. In a big application however there may be more things to consider,
which are explained in the following.

> Note: The following upgrading instructions are cumulative. That is,
if you want to upgrade from version A to version C and there is
version B between A and C, you need to follow the instructions
for both A and B.

Upgrade from 3.0.0
-----------------------------------------

* The extension requires PHP 8.3 or later. Check method signatures and property types in
  subclasses when upgrading, including model overrides such as `attributes(): array`
  and `find(): ActiveQuery`.
* All Redis connections use Predis. Replace `yii\redis\Predis\PredisConnection` with
  `yii\redis\Connection` in configuration and imports. Keep the existing `parameters` and `options`.
  Use `getClient()` for direct access to Predis and see the [connection configuration guide](docs/guide/installation.md#configuration)
  for Redis Cluster and Redis Sentinel.
* Move standalone connection settings into `parameters`. Use `host` for `hostname`, and
  move `port`, `username`, `password` and `database` directly. For `unixSocket`, use
  `scheme => 'unix'` and `path`. For `useSSL`, use `scheme => 'tls'` and move TLS options
  from `contextOptions['ssl']` to `parameters['ssl']`. Custom stream settings require a
  Predis connection factory. Replace `socketClientFlags` with `async_connect` and `persistent`,
  `connectionTimeout` with `timeout`, and `dataTimeout` with `read_write_timeout`.
  Replace `retries` and `retryInterval` with a Predis `Retry` in `parameters['retry']` or
  `options['parameters']['retry']`.
* Remove uses of `connectionString`, `driverName`, and `redisCommands`. Read node metadata
  via `getClient()->getConnection()` and register custom commands through Predis or invoke them
  explicitly through `executeCommand()`.
* Redis integer replies are PHP integers. `executeCommand()` throws Yii's `SocketException` for
  connection failures and `yii\db\Exception` for Redis error replies, including when
  the underlying Predis client is configured with `exceptions => false`.
* `open()` establishes a connection before emitting `EVENT_AFTER_OPEN`.
* Remove `enableReplicas`, `replicas`, and `forceClusterMode` from Cache configuration. Move
  the primary and replica endpoints to a Predis connection, and point `Cache::$redis` to it.
  Configure `options['replication']` as `predis` for static endpoints or use Sentinel.
  Cache detects clusters from the Predis connection topology.
* For registered commands, responses follow the Predis command parsers. For example,
  `HGETALL` returns a field-to-value map and RESP2 `ZRANGEBYSCORE ... WITHSCORES` returns
  a member-to-score map. `CLIENT LIST` returns a list of client records.
  Yii normalizes status replies and throws its own exceptions.

Upgrade from 2.1.0
------------------
* Retry handling in `PredisConnection` now relies on `predis` built-in retry policies. The
  `PredisConnection::$retries` and `PredisConnection::$retryInterval` properties were removed, so
  applications that set these properties in component configuration must update their configuration.
  Use `options.parameters.retry` instead. [See documentation for details](https://github.com/predis/predis/tree/main#retry-exceptions).

Upgrade from 2.0.17
------------------

* The `Cache::getValue()` method now adheres to the specifications and returns `false` in case of a missing 
  (or expired) key. This might have impact in the following scenarios:  
  * You specified a custom `Cache::$serializer`, depending on the serializer used `Cache::get()` might now 
    return `false` instead of `null` in case of a missing (or expired) key.
  * You extended the `Cache` class, are using the protected method `Cache::getValue()` directly and expect 
    a return value of `null` in case of a missing (or expired) key.

Upgrade from 2.0.13
------------------

* `yii\redis\Session` now respects the 'session.use_strict_mode' ini directive.
  In case you use a custom `Session` class and have overwritten the `Session::openSession()` and/or 
  `Session::writeSession()` functions changes might be required:
  * When in strict mode the `openSession()` function should check if the requested session id exists
    (and mark it for forced regeneration if not).
    For example, the `yii\redis\Session` does this at the beginning of the function as follows:
    ```php
    if ($this->getUseStrictMode()) {
        $id = $this->getId();
        if (!$this->redis->exists($this->calculateKey($id))) {
            //This session id does not exist, mark it for forced regeneration
            $this->_forceRegenerateId = $id;
        }
    }
    // ... normal function continues ...
    ``` 
  * When in strict mode the `writeSession()` function should ignore writing the session under the old id.
    For example, the `yii\redis\Session` does this at the beginning of the function as follows:
    ```php
    if ($this->getUseStrictMode() && $id === $this->_forceRegenerateId) {
        //Ignore write when forceRegenerate is active for this id
        return true;
    }
    // ... normal function continues ...
    ```
  > Note: In case your custom functions call their `parent` functions, there are probably no changes needed to your 
    code if those parents implement the `useStrictMode` checks.

  > Warning: in case `openSession()` and/or `writeSession()` functions do not implement the `useStrictMode` code
    the session could be stored under the forced id without warning even if `useStrictMode` is enabled.


Upgrade from 2.0.10
------------------

* yii2-redis now provides a better support for Redis in cluster mode.
  
  If you're using redis in cluster mode and want to use `MGET` and `MSET` effectively, you will need to supply a
  [hash tag](https://redis.io/topics/cluster-spec#keys-hash-tags) to allocate cache keys to the same hash slot.
  ```
  \Yii::$app->cache->multiSet([
      'posts{user1}' => 123,
      'settings{user1}' => [
          'showNickname' => false,
          'sortBy' => 'created_at',
      ],
      'unreadMessages{user1}' => 5,
  ]);
  ```
  
  You might also want to force cluster mode for every request by setting `'forceClusterMode' => true` in your Redis component config. Otherwise an implicit check that executes Redis command `'CLUSTER INFO'` will be made on each request.
  
  If you do not intend on using Redis in cluster mode, it is advisable to set `'forceClusterMode' => false` to avoid additional overhead and possible troubles when extending `yii\redis\Connection::executeCommand`, because executing `'CLUSTER INFO'` will return an error on a single-node Redis.


Upgrade from 2.0.11
-------------------

* `zrangebyscore` was changed to:
  
  ```php
  zrangebyscore($key, $min, $max, ...$options)
  ```
  
  Usage:
  
  - `zrangebyscore($key, $min, $max)`
  - `zrangebyscore($key, $min, $max, 'WITHSCORES')`
  - `zrangebyscore($key, $min, $max, 'LIMIT', $offset, $count)`
  - `zrangebyscore($key, $min, $max, 'WITHSCORES', 'LIMIT', $offset, $count)`
