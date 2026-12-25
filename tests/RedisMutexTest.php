<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Yii;
use yii\redis\Connection;
use yii\redis\Mutex;

/**
 * Class for testing redis mutex
 */
#[Group('redis')]
#[Group('mutex')]
final class RedisMutexTest extends TestCase
{
    protected static string $mutexName = 'testmutex';

    protected static string $mutexPrefix = 'prefix';

    /** @var array<string, string> */
    private static array $_keys = [];

    public function testAcquireAndRelease(): void
    {
        $mutex = $this->createMutex();

        $this->assertFalse($mutex->release(static::$mutexName));
        $this->assertMutexKeyNotInRedis();

        $this->assertTrue($mutex->acquire(static::$mutexName));
        $this->assertMutexKeyInRedis();
        $this->assertTrue($mutex->release(static::$mutexName));
        $this->assertMutexKeyNotInRedis();

        // Double release
        $this->assertFalse($mutex->release(static::$mutexName));
        $this->assertMutexKeyNotInRedis();
    }

    public function testDefaultKeyPrefixIsDerivedFromApplicationId(): void
    {
        $mutex = new Mutex();
        self::assertSame(substr(md5(Yii::$app->id), 0, 5), $mutex->keyPrefix);
    }

    public function testExpiration(): void
    {
        $mutex = $this->createMutex();

        $this->assertTrue($mutex->acquire(static::$mutexName));
        $this->assertMutexKeyInRedis();
        $this->assertLessThanOrEqual(1500, $mutex->getRedis()->executeCommand('PTTL', [$this->getKey(static::$mutexName)]));

        sleep(2);

        $this->assertMutexKeyNotInRedis();
        $this->assertFalse($mutex->release(static::$mutexName));
        $this->assertMutexKeyNotInRedis();
    }

    /** @return array<string, array{int, bool, bool}> */
    public static function acquireTimeoutProvider(): array
    {
        return [
            'no timeout (lock is held)' => [0, false, false],
            '2s (lock is held)' => [1, false, false],
            '3s (lock will be auto released in acquire())' => [2, true, false],
            '3s (lock is auto released)' => [2, true, true],
        ];
    }

    /**
     * @covers \yii\redis\Mutex::acquireLock
     * @covers \yii\redis\Mutex::releaseLock
     */
    #[DataProvider('acquireTimeoutProvider')]
    public function testConcurentMutexAcquireAndRelease(int $timeout, bool $canAcquireAfterTimeout, bool $lockIsReleased): void
    {
        $mutexOne = $this->createMutex();
        $mutexTwo = $this->createMutex();

        $this->assertTrue($mutexOne->acquire(static::$mutexName));
        $this->assertFalse($mutexTwo->acquire(static::$mutexName));
        $this->assertTrue($mutexOne->release(static::$mutexName));
        $this->assertTrue($mutexTwo->acquire(static::$mutexName));

        if ($canAcquireAfterTimeout) {
            // Mutex 2 auto released the lock or it will be auto released automatically
            if ($lockIsReleased) {
                sleep($timeout);
            }
            $this->assertSame($lockIsReleased, !$mutexTwo->release(static::$mutexName));

            $this->assertTrue($mutexOne->acquire(static::$mutexName, $timeout));
            $this->assertTrue($mutexOne->release(static::$mutexName));
        } else {
            // Mutex 2 still holds the lock
            $this->assertMutexKeyInRedis();

            $this->assertFalse($mutexOne->acquire(static::$mutexName, $timeout));

            $this->assertTrue($mutexTwo->release(static::$mutexName));
            $this->assertTrue($mutexOne->acquire(static::$mutexName));
            $this->assertTrue($mutexOne->release(static::$mutexName));
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $databases = TestCase::getParam('databases');
        $params = isset($databases['redis']) ? $databases['redis'] : null;
        if ($params === null) {
            $this->markTestSkipped('No redis server connection configured.');
        }

        $connection = new Connection($params);
        $this->mockApplication(['components' => ['redis' => $connection]]);
    }

    /**
     * @return Mutex
     * @throws \yii\base\InvalidConfigException
     */
    protected function createMutex(): Mutex
    {
        return Yii::createObject([
            'class' => Mutex::class,
            'expire' => 1.5,
            'keyPrefix' => static::$mutexPrefix
        ]);
    }

    protected function getKey(string $name): string
    {
        if (!isset(self::$_keys[$name])) {
            $mutex = $this->createMutex();

            $method = new \ReflectionMethod($mutex, 'calculateKey');

            self::$_keys[$name] = $method->invoke($mutex, $name);
        }

        return self::$_keys[$name];
    }

    protected function assertMutexKeyInRedis(): void
    {
        $this->assertNotNull(Yii::$app->redis->executeCommand('GET', [$this->getKey(static::$mutexName)]));
    }

    protected function assertMutexKeyNotInRedis(): void
    {
        $this->assertNull(Yii::$app->redis->executeCommand('GET', [$this->getKey(static::$mutexName)]));
    }
}
