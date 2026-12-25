Using commands directly
=======================

Redis has many useful commands, which can be used directly from a connection object. After configuring the component in your application (as shown in [installation](installation.md)), you can get a reference to it like this:

```php
$redis = Yii::$app->redis;
```

Run arbitrary commands using the `executeCommand` method:

```php
$result = $redis->executeCommand('hmset', ['test_collection', 'key1', 'val1', 'key2', 'val2']);
```

There are shortcuts available for many common commands. Instead of the above, you can explicitly call the `hmset()` method:

```php
$result = $redis->hmset('test_collection', 'key1', 'val1', 'key2', 'val2');
```

For a list of commands and their parameters available in your version of Redis, see <https://redis.io/commands>.
The minimum supported Redis version is 3.0. Check that the server supports each command you use.
`executeCommand()` uses the Predis command factory and falls back to a raw command for unknown names.
Register custom commands with Predis when they need key prefixing or cluster routing.

Predis returns integer replies as PHP integers. The `OK` and `PONG` status replies are returned as `true`.
