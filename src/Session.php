<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use Yii;
use yii\base\InvalidConfigException;
use yii\di\Instance;

/**
 * Redis Session implements a session component using [redis](https://redis.io/) as the storage medium.
 *
 * Redis Session requires redis version 2.6.12 or higher to work properly.
 *
 * It needs to be configured with a redis [[Connection]] that is also configured as an application component.
 * By default it will use the `redis` application component.
 *
 * To use redis Session as the session application component, configure the application as follows,
 *
 * ~~~
 * [
 *     'components' => [
 *         'session' => [
 *             'class' => 'yii\redis\Session',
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
 *         'session' => [
 *             'class' => 'yii\redis\Session',
 *             // 'redis' => 'redis' // id of the connection application component
 *         ],
 *     ],
 * ]
 * ~~~
 *
 * @property-read bool $useCustomStorage Whether to use custom storage.
 *
 * @author Carsten Brandt <mail@cebe.cc>
 * @since 2.0
 */
class Session extends \yii\web\Session
{
    /**
     * @var ConnectionInterface|Instance|string|array<string, mixed> the Redis [[Connection]] object or the application component ID of the Redis [[Connection]].
     * This can also be an array that is used to create a redis [[Connection]] instance in case you do not want do configure
     * redis connection as an application component.
     * After the Session object is created, if you want to change this property, you should only assign it
     * with a Redis [[Connection]] object.
     */
    public ConnectionInterface|Instance|array|string $redis = 'redis';
    /**
     * @var string|null a string prefixed to every cache key so that it is unique. If not set,
     * it will use a prefix generated from [[Application::id]]. You may set this property to be an empty string
     * if you don't want to use key prefix. It is recommended that you explicitly set this property to some
     * static value if the cached data needs to be shared among multiple applications.
     */
    public ?string $keyPrefix = null;


    /**
     * Initializes the redis Session component.
     * This method will initialize the [[redis]] property to make sure it refers to a valid redis connection.
     * @throws InvalidConfigException if [[redis]] is invalid.
     */
    public function init(): void
    {
        $this->getRedis();
        if ($this->keyPrefix === null) {
            $this->keyPrefix = substr(md5(Yii::$app->id), 0, 5);
        }
        parent::init();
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
     * Returns a value indicating whether to use custom session storage.
     * This method overrides the parent implementation and always returns true.
     * @return bool whether to use custom storage.
     */
    public function getUseCustomStorage(): bool
    {
        return true;
    }

    /**
     * Session open handler.
     * @internal Do not call this method directly.
     * @param string $savePath session save path
     * @param string $sessionName session name
     * @return bool whether session is opened successfully
     */
    public function openSession($savePath, $sessionName): bool
    {
        if ($this->useLegacyStrictMode()) {
            $id = $this->getId();
            if (!$this->sessionIdExists($id)) {
                //This session id does not exist, mark it for forced regeneration
                $this->_forceRegenerateId = $id;
            }
        }

        return parent::openSession($savePath, $sessionName);
    }

    /**
     * Session ID existence check handler.
     * With Yii 2.0.56 or later, PHP calls this method through [[\yii\web\SessionHandler::validateId()]] when
     * [[useStrictMode]] is enabled, so that `session_start()` replaces a session ID that is not present in redis.
     * @internal Do not call this method directly.
     * @param string $id session ID
     * @return bool whether a session with the given ID exists in redis
     * @since 2.1.3
     */
    public function sessionIdExists(string $id): bool
    {
        return (bool) $this->getRedis()->exists($this->calculateKey($id));
    }

    /**
     * Session read handler.
     * Do not call this method directly.
     * @param string $id session ID
     * @return string the session data
     */
    public function readSession($id): string
    {
        $data = $this->getRedis()->executeCommand('GET', [$this->calculateKey($id)]);

        return $data === false || $data === null ? '' : $data;
    }

    /**
     * Session write handler.
     * Do not call this method directly.
     * @param string $id session ID
     * @param string $data session data
     * @return bool whether session write is successful
     */
    public function writeSession($id, $data): bool
    {
        if ($this->useLegacyStrictMode() && $id === $this->_forceRegenerateId) {
            //Ignore write when forceRegenerate is active for this id
            return true;
        }

        return (bool) $this->getRedis()->executeCommand('SET', [$this->calculateKey($id), $data, 'EX', $this->getTimeout()]);
    }

    /**
     * Session destroy handler.
     * Do not call this method directly.
     * @param string $id session ID
     * @return bool whether session is destroyed successfully
     */
    public function destroySession($id): bool
    {
        $this->getRedis()->executeCommand('DEL', [$this->calculateKey($id)]);
        // @see https://github.com/yiisoft/yii2-redis/issues/82
        return true;
    }

    /**
     * Returns whether strict mode has to be enforced by [[openSession()]] and [[writeSession()]].
     * PHP validates session IDs through the `validateId()` method of the active session [[handler]]. The handler
     * of Yii 2.0.56 and later implements it with [[sessionIdExists()]], so the check is only needed with earlier
     * versions and with a configured [[handler]] that does not implement `validateId()`.
     * @return bool whether strict mode is enabled and the active session handler does not validate session IDs
     */
    private function useLegacyStrictMode(): bool
    {
        return $this->getUseStrictMode()
            && !(is_object($this->handler) && method_exists($this->handler, 'validateId'));
    }

    /**
     * Generates a unique key used for storing session data in cache.
     * @param string $id session variable name
     * @return string a safe cache key associated with the session variable name
     */
    protected function calculateKey(string $id): string
    {
        return $this->keyPrefix . md5(json_encode([__CLASS__, $id], JSON_THROW_ON_ERROR));
    }
}
