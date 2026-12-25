<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\cluster;

use PHPUnit\Framework\Attributes\Group;
use yii\redis\Connection;
use yii\redis\Mutex;
use yii\redis\Session;
use yiiunit\extensions\redis\TestCase;

#[Group('cluster')]
final class RedisConnectionTest extends TestCase
{
    public function testMutexReleaseRoutesLuaToTheLockOwner(): void
    {
        $this->mockApplication();
        $redis = new Connection(require __DIR__ . '/config/config.php');
        $first = new Mutex(['redis' => $redis]);
        $second = new Mutex(['redis' => $redis]);
        $name = uniqid('cluster-lock-', true);
        try {
            self::assertTrue($first->acquire($name));
            self::assertFalse($second->acquire($name));
            self::assertTrue($first->release($name));
            self::assertTrue($second->acquire($name));
            self::assertTrue($second->release($name));
        } finally {
            $redis->close();
        }
    }

    public function testSessionRoundTrip(): void
    {
        $this->mockApplication();
        $redis = new Connection(require __DIR__ . '/config/config.php');
        $session = new Session(['redis' => $redis]);
        $id = uniqid('cluster-session-');
        try {
            self::assertTrue($session->writeSession($id, 'data'));
            self::assertTrue($session->sessionIdExists($id));
            self::assertSame('data', $session->readSession($id));
            self::assertTrue($session->destroySession($id));
            self::assertFalse($session->sessionIdExists($id));
        } finally {
            $redis->close();
        }
    }
}
