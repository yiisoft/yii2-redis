<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\cluster;

use PHPUnit\Framework\Attributes\Group;
use yii\redis\Cache;
use yii\redis\Connection;
use yiiunit\extensions\redis\TestCase;

#[Group('cluster')]
final class RedisCacheTest extends TestCase
{
    private Connection $redis;
    private Cache $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redis = new Connection(require __DIR__ . '/config/config.php');
        $this->cache = new Cache(['redis' => $this->redis, 'keyPrefix' => 'cache:']);
        self::assertTrue($this->cache->flush());
    }

    protected function tearDown(): void
    {
        $this->redis->close();
        parent::tearDown();
    }

    public function testBatchOperationsAcrossSlotsWithExpiry(): void
    {
        self::assertTrue($this->cache->getIsCluster());

        $values = ['first{a}' => 'a', 'second{b}' => 'b'];
        self::assertSame([], $this->cache->multiSet($values, 30));
        self::assertSame($values, $this->cache->multiGet(array_keys($values)));
        foreach (array_keys($values) as $key) {
            self::assertGreaterThan(0, $this->redis->pttl($this->cache->buildKey($key)));
        }
    }

    public function testFlushVisitsAllPrimaries(): void
    {
        $values = ['first{a}' => 'a', 'second{b}' => 'b', 'third{c}' => 'c'];
        self::assertSame([], $this->cache->multiSet($values));
        self::assertTrue($this->cache->flush());
        self::assertSame(array_fill_keys(array_keys($values), false), $this->cache->multiGet(array_keys($values)));
    }

    public function testSharedFlushDeletesPhysicalKeysAcrossSlots(): void
    {
        $this->cache->shareDatabase = true;
        $this->cache->keyPrefix = 'cache:[shared]:';
        $keys = ['first{a}', 'second{b}', 'third{c}', 'fourth{d}'];
        self::assertSame([], $this->cache->multiSet(array_fill_keys($keys, 'cached')));
        self::assertTrue($this->redis->set('outside{a}', 'keep'));

        self::assertTrue($this->cache->flush());
        self::assertSame(array_fill_keys($keys, false), $this->cache->multiGet($keys));
        self::assertSame('keep', $this->redis->get('outside{a}'));
    }
}
