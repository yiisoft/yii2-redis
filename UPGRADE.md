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

Upgrade to 3.0.0
----------------

### Connection

* **Predis users:** replace `yii\redis\Predis\PredisConnection` with `yii\redis\Connection`.
  Keep `parameters` and `options`.
* **Native client users:** keep `yii\redis\Connection` and move server settings into `parameters`.
  Rename `hostname` to `host`, `connectionTimeout` to `timeout` and `dataTimeout` to `read_write_timeout`.
  Migrate [TLS, Unix sockets and retries](docs/guide/installation.md#configuration) to Predis settings.

### Cache

* Remove `enableReplicas`, `replicas` and `forceClusterMode`. Configure [replication](docs/guide/installation.md#redis-replication)
  or [Cluster](docs/guide/installation.md#redis-cluster) on the connection.
* If `shareDatabase` is enabled, set a unique, non-empty `keyPrefix`.

### Application code

* Match overridden method signatures and property types to their parent classes, including
  `attributes(): array` and `find(): ActiveQuery` in ActiveRecord models.
* Replace `connectionString` and `driverName` lookups with `getClient()->getConnection()`.
  Call custom commands via `executeCommand()` instead of adding them to `redisCommands`.
* Update strict comparisons for integer replies and read `HGETALL` results as field-to-value maps.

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
