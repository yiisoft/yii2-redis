<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use PHPUnit\Framework\Attributes\Group;
use yii\redis\Cache;
use yii\redis\Connection;
use yii\redis\ConnectionInterface;
use yiiunit\extensions\redis\base\AbstractCacheTestCase;

/**
 * Class for testing redis cache backend
 */
#[Group('redis')]
#[Group('caching')]
final class RedisCacheTest extends AbstractCacheTestCase
{
    private ?Cache $_cacheInstance = null;

    /**
     * @return Cache
     */
    protected function getCacheInstance(): Cache
    {
        $databases = TestCase::getParam('databases');
        $params = isset($databases['redis']) ? $databases['redis'] : null;
        if ($params === null) {
            $this->markTestSkipped('No redis server connection configured.');
        }
        $connection = new Connection($params);

        $this->mockApplication(['components' => ['redis' => $connection]]);

        if ($this->_cacheInstance === null) {
            $this->_cacheInstance = new Cache();
        }

        return $this->_cacheInstance;
    }

    protected function resetCacheInstance(): void
    {
        $this->getCacheInstance()->getRedis()->flushdb();
        $this->_cacheInstance = null;
    }

    public function testExpireMilliseconds(): void
    {
        $cache = $this->getCacheInstance();

        $this->assertTrue($cache->set('expire_test_ms', 'expire_test_ms', 0.2));
        usleep(100000);
        $this->assertEquals('expire_test_ms', $cache->get('expire_test_ms'));
        usleep(300000);
        $this->assertFalse($cache->get('expire_test_ms'));
    }

    public function testExpireAddMilliseconds(): void
    {
        $cache = $this->getCacheInstance();

        $this->assertTrue($cache->add('expire_testa_ms', 'expire_testa_ms', 0.2));
        usleep(100000);
        $this->assertEquals('expire_testa_ms', $cache->get('expire_testa_ms'));
        usleep(300000);
        $this->assertFalse($cache->get('expire_testa_ms'));
    }

    /**
     * Store a value that is 2 times buffer size big
     * https://github.com/yiisoft/yii2/issues/743
     */
    public function testLargeData(): void
    {
        $cache = $this->getCacheInstance();

        $data = str_repeat('XX', 8192); // https://www.php.net/manual/en/function.fread.php
        $key = 'bigdata1';

        $this->assertFalse($cache->get($key));
        $cache->set($key, $data);
        $this->assertSame($cache->get($key), $data);

        // try with multibyte string
        $data = str_repeat('ЖЫ', 8192); // https://www.php.net/manual/en/function.fread.php
        $key = 'bigdata2';

        $this->assertFalse($cache->get($key));
        $cache->set($key, $data);
        $this->assertSame($cache->get($key), $data);
    }

    /**
     * Store a megabyte and see how it goes
     * https://github.com/yiisoft/yii2/issues/6547
     */
    public function testReallyLargeData(): void
    {
        $cache = $this->getCacheInstance();

        $keys = [];
        for ($i = 1; $i < 16; $i++) {
            $key = 'realbigdata' . $i;
            $data = str_repeat('X', 100 * 1024); // 100 KB
            $keys[$key] = $data;

            //            $this->assertTrue($cache->get($key) === false); // do not display 100KB in terminal if this fails :)
            $cache->set($key, $data);
        }
        $values = $cache->multiGet(array_keys($keys));
        foreach ($keys as $key => $value) {
            $this->assertArrayHasKey($key, $values);
            $this->assertSame($values[$key], $value);
        }
    }

    public function testMultiByteGetAndSet(): void
    {
        $cache = $this->getCacheInstance();

        $data = ['abc' => 'ежик', 2 => 'def'];
        $key = 'data1';

        $this->assertFalse($cache->get($key));
        $cache->set($key, $data);
        $this->assertSame($cache->get($key), $data);
    }

    public function testReplica(): void
    {
        $this->resetCacheInstance();

        $cache = $this->getCacheInstance();
        $cache->enableReplicas = true;

        $key = 'replica-1';
        $value = 'replica';

        //No Replica listed
        $this->assertFalse($cache->get($key));
        $cache->set($key, $value);
        $this->assertSame($cache->get($key), $value);

        $databases = TestCase::getParam('databases');
        $redis = isset($databases['redis']) ? $databases['redis'] : null;

        //One Replica listed
        $this->resetCacheInstance();
        $cache = $this->getCacheInstance();
        $cache->enableReplicas = true;
        $cache->replicas = [
            $redis ?? [],
        ];
        $this->assertFalse($cache->get($key));
        $cache->set($key, $value);
        $this->assertSame($cache->get($key), $value);

        //Multiple Replicas listed
        $this->resetCacheInstance();
        $cache = $this->getCacheInstance();
        $cache->enableReplicas = true;

        $cache->replicas = [
            $redis ?? [],
            $redis ?? [],
        ];
        $this->assertFalse($cache->get($key));
        $cache->set($key, $value);
        $this->assertSame($cache->get($key), $value);

        //invalid config
        $this->resetCacheInstance();
        $cache = $this->getCacheInstance();
        $cache->enableReplicas = true;

        $cache->replicas = ['redis'];
        $this->assertFalse($cache->get($key));
        $cache->set($key, $value);
        $this->assertSame($cache->get($key), $value);

        $this->resetCacheInstance();
    }

    public function testSharedDatabaseFlushUsesThePhysicalPredisPrefix(): void
    {
        $db = $this->getConnection(false);
        $db->options = ['prefix' => 'app:'];
        $this->assertSharedFlush($db);
    }

    public function testCacheOperationsOnRedisCluster(): void
    {
        $seeds = getenv('YII_REDIS_CLUSTER');
        if ($seeds === false || $seeds === '') {
            self::markTestSkipped('Set YII_REDIS_CLUSTER to the comma-separated URIs of a disposable Redis Cluster.');
        }

        $db = new Connection([
            'parameters' => explode(',', $seeds),
            'options' => ['cluster' => 'redis', 'prefix' => 'app:'],
        ]);
        $cache = new Cache(['redis' => $db, 'shareDatabase' => true, 'keyPrefix' => 'yii:cluster:']);

        try {
            self::assertTrue($cache->getIsCluster());
            $values = ['first{a}' => 'a', 'second{b}' => 'b'];
            self::assertSame([], $cache->multiSet($values, 30));
            self::assertSame($values, $cache->multiGet(array_keys($values)));
            self::assertGreaterThan(0, $db->pttl($cache->buildKey('first{a}')));
            $this->assertSharedFlush($db);
            self::assertTrue($cache->flush());
            self::assertSame(['first{a}' => false, 'second{b}' => false], $cache->multiGet(array_keys($values)));

            self::assertSame([], $cache->multiSet($values));
            $cache->shareDatabase = false;
            self::assertTrue($cache->flush());
            self::assertSame(['first{a}' => false, 'second{b}' => false], $cache->multiGet(array_keys($values)));
        } finally {
            $db->close();
        }
    }

    private function assertSharedFlush(Connection $db): void
    {
        $cache = new Cache(['redis' => $db, 'shareDatabase' => true, 'keyPrefix' => 'yii:[cache]:']);
        $other = new Cache(['redis' => $db, 'shareDatabase' => true, 'keyPrefix' => 'yii:c:']);

        try {
            self::assertTrue($cache->set('first', 'a'));
            self::assertTrue($cache->set('second', 'b'));
            self::assertTrue($other->set('first', 'other'));
            self::assertTrue($cache->flush());
            self::assertFalse($cache->get('first'));
            self::assertFalse($cache->get('second'));
            self::assertSame('other', $other->get('first'));
        } finally {
            $cache->flush();
            $other->flush();
        }
    }

    public function testClusterModeFallsBackToIndividualKeysWithoutHashTags(): void
    {
        $cache = $this->getCacheInstance();
        $cache->forceClusterMode = true;
        self::assertSame([], $cache->multiSet(['first' => 'a', 'second' => 'b']));
        self::assertSame(['first' => 'a', 'second' => 'b'], $cache->multiGet(['first', 'second']));
    }

    public function testClusterModeUsesSharedHashTag(): void
    {
        $cache = $this->getCacheInstance();
        $cache->forceClusterMode = true;
        $values = ['first{shared}' => 'a', 'second{shared}' => 'b'];
        self::assertSame([], $cache->multiSet($values, 30));
        self::assertSame($values, $cache->multiGet(array_keys($values)));
        self::assertStringEndsWith('{shared}', $cache->buildKey('first{shared}'));
    }

    public function testClusterDetectionOnStandaloneServer(): void
    {
        $cache = $this->getCacheInstance();
        $cache->forceClusterMode = null;
        self::assertFalse($cache->getIsCluster());
        self::assertFalse($cache->getIsCluster());
    }

    public function testClusterDetectionRecognizesAClusterServerResponse(): void
    {
        $redis = $this->createMock(ConnectionInterface::class);
        $redis->expects(self::once())->method('executeCommand')->with('CLUSTER INFO')->willReturn("cluster_state:ok\r\n");
        $cache = new Cache(['redis' => $redis, 'forceClusterMode' => null]);

        self::assertTrue($cache->getIsCluster());
        self::assertTrue($cache->getIsCluster());
    }

    public function testClusterFallbackReportsAKeyWhenSetFails(): void
    {
        $redis = $this->createMock(ConnectionInterface::class);
        $redis->expects(self::exactly(2))->method('executeCommand')->with('SET')->willReturn(false, true);

        $cache = new Cache(['redis' => $redis, 'forceClusterMode' => true, 'keyPrefix' => '']);
        self::assertSame(['first'], $cache->multiSet(['first' => 'a', 'second' => 'b']));
    }

    public function testMultiSetReportsTheKeyWhenExpiryFails(): void
    {
        $redis = $this->createMock(ConnectionInterface::class);
        $redis->expects(self::exactly(5))->method('executeCommand')->willReturnCallback(
            static fn (string $command): array|string => $command === 'EXEC' ? [true, 0, 1] : 'QUEUED',
        );

        $cache = new Cache(['redis' => $redis, 'keyPrefix' => '']);
        self::assertSame(['first'], $cache->multiSet(['first' => 'a', 'second' => 'b'], 30));
    }

    public function testFlushWithSharedDatabase(): void
    {
        $instance = $this->getCacheInstance();
        $this->resetCacheInstance();
        $instance->shareDatabase = true;
        $instance->keyPrefix = 'myprefix_';
        $instance->getRedis()->set('testkey', 'testvalue');

        for ($i = 0; $i < 1000; $i++) {
            $instance->set(sha1((string) $i), uniqid('', true));
        }
        $keys = $instance->getRedis()->keys('*');
        $this->assertCount(1001, $keys);

        $instance->flush();

        $keys = $instance->getRedis()->keys('*');
        $this->assertCount(1, $keys);
        $this->assertSame(['testkey'], $keys);
    }
}
