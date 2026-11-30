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
use yii\db\Exception;
use yii\redis\Connection;
use yii\redis\SocketException;

#[Group('redis')]
final class RedisConnectionTest extends TestCase
{
    /**
     * test connection to redis and selection of db
     */
    public function testConnect(): void
    {
        $db = $this->getConnection(false);
        $database = $db->database;
        $db->open();
        $this->assertTrue($db->ping());
        $db->set('YIITESTKEY', 'YIITESTVALUE');
        $db->close();

        $db = $this->getConnection(false);
        $db->database = $database;
        $db->open();
        $this->assertEquals('YIITESTVALUE', $db->get('YIITESTKEY'));
        $db->close();

        $db = $this->getConnection(false);
        $db->database = 1;
        $db->open();
        $this->assertNull($db->get('YIITESTKEY'));
        $db->close();
    }

    /**
     * tests whether close cleans up correctly so that a new connect works
     */
    public function testReConnect(): void
    {
        $db = $this->getConnection(false);
        $db->open();
        $this->assertTrue($db->ping());
        $db->close();

        $db->open();
        $this->assertTrue($db->ping());
        $db->close();
    }

    /**
     * @return list<array{int|string}>
     */
    public static function keyValueData(): array
    {
        return [
            [123],
            [-123],
            [0],
            ['test'],
            ["test\r\ntest"],
            [''],
        ];
    }

    /**
     * @param int|string $data
     */
    #[DataProvider('keyValueData')]
    public function testStoreGet(int|string $data): void
    {
        $db = $this->getConnection(true);

        $db->set('hi', $data);
        $this->assertEquals($data, $db->get('hi'));
    }

    public function testSerialize(): void
    {
        $db = $this->getConnection(false);
        $db->open();
        $this->assertTrue($db->ping());
        $s = serialize($db);
        $this->assertTrue($db->ping());
        $db2 = unserialize($s);
        $this->assertTrue($db->ping());
        $this->assertTrue($db2->ping());
    }

    public function testLegacyConnectionConfiguration(): void
    {
        $db = new Connection(['hostname' => '::1']);
        $this->assertSame('tcp://[::1]:6379', $db->getConnectionString());
        $this->assertSame('redis', $db->getDriverName());
        $db->unixSocket = '/run/redis/redis.sock';
        $this->assertSame('unix:///run/redis/redis.sock', $db->getConnectionString());
    }

    public function testServerErrorsPreserveTheirCause(): void
    {
        $db = $this->getConnection(false);

        try {
            $db->executeCommand('GET');
            self::fail('Redis should reject GET without a key.');
        } catch (Exception $exception) {
            self::assertInstanceOf(\Predis\Response\ServerException::class, $exception->getPrevious());
        } finally {
            $db->close();
        }
    }

    public function testExplicitPredisConfigurationPreservesServerExceptions(): void
    {
        $configured = $this->getConnection(false);
        $db = new Connection(['parameters' => $configured->getConnectionString()]);

        $this->expectException(\Predis\Response\ServerException::class);
        $db->executeCommand('GET');
    }

    public function testExplicitPredisConfiguration(): void
    {
        $configured = $this->getConnection(false);
        $db = new Connection([
            'parameters' => $configured->getConnectionString(),
            'options' => ['prefix' => 'predis:'],
        ]);
        $this->assertTrue($db->set('key', 'value'));
        $this->assertSame('value', $configured->get('predis:key'));
        $db->del('key');
        $db->close();
        $configured->close();
    }

    public function testSocketExceptionRedactsAuthenticationArguments(): void
    {
        $exception = new SocketException("Read failed.\nRedis command was: AUTH user secret");
        self::assertSame("Read failed.\nRedis command was: AUTH ***", $exception->getMessage());
        self::assertSame('Redis Socket Exception', $exception->getName());
    }

    public function testDisconnectedSocketIsRetried(): void
    {
        $db = $this->getConnection(false);
        $db->retries = 1;

        $id = $db->executeCommand('CLIENT ID');
        $other = $this->getConnection(false);
        $this->assertSame('1', $other->executeCommand('CLIENT KILL', ['ID', $id]));
        $other->close();
        $this->assertTrue($db->ping());
        $db->close();
    }

    public function testDisconnectedSocketThrowsWithoutRetry(): void
    {
        $db = $this->getConnection(false);
        $id = $db->executeCommand('CLIENT ID');
        $other = $this->getConnection(false);
        $this->assertSame('1', $other->executeCommand('CLIENT KILL', ['ID', $id]));
        $other->close();

        $this->expectException(SocketException::class);
        $db->ping();
    }

    /**
     * https://github.com/yiisoft/yii2/issues/4745
     */
    public function testReturnType(): void
    {
        $redis = $this->getConnection();
        $redis->executeCommand('SET', ['key1', 'val1']);
        $redis->executeCommand('HMSET', ['hash1', 'hk3', 'hv3', 'hk4', 'hv4']);
        $redis->executeCommand('RPUSH', ['newlist2', 'tgtgt', 'tgtt', '44', 11]);
        $redis->executeCommand('SADD', ['newset2', 'segtggttval', 'sv1', 'sv2', 'sv3']);
        $redis->executeCommand('ZADD', ['newz2', 2, 'ss', 3, 'pfpf']);
        $allKeys = $redis->executeCommand('KEYS', ['*']);
        self::assertIsArray($allKeys);
        sort($allKeys);
        $this->assertEquals(['hash1', 'key1', 'newlist2', 'newset2', 'newz2'], $allKeys);
        $expected = [
            'hash1' => 'hash',
            'key1' => 'string',
            'newlist2' => 'list',
            'newset2' => 'set',
            'newz2' => 'zset',
        ];
        foreach ($allKeys as $key) {
            $this->assertEquals($expected[$key], $redis->executeCommand('TYPE', [$key]));
        }
    }

    public function testTwoWordCommands(): void
    {
        $redis = $this->getConnection();
        $this->assertIsArray($redis->executeCommand('CONFIG GET', ['port']));
        $this->assertIsString($redis->clientList());
        $this->assertIsString($redis->executeCommand('CLIENT LIST'));
    }

    /**
     * @return list<array{members: list<array{string, int}>, cases: list<array{string, string, ?string, ?string, ?int, ?int, list<string|int>}>}>
     */
    public static function zRangeByScoreData(): array
    {
        return [
            [
                'members' => [
                    ['foo', 1],
                    ['bar', 2],
                ],
                'cases' => [
                    // without both scores and limit
                    ['0', '(1', null, null, null, null, []],
                    ['1', '(2', null, null, null, null, ['foo']],
                    ['2', '(3', null, null, null, null, ['bar']],
                    ['(0', '2', null, null, null, null, ['foo', 'bar']],

                    // with scores, but no limit
                    ['0', '(1', 'WITHSCORES', null, null, null, []],
                    ['1', '(2', 'WITHSCORES', null, null, null, ['foo', 1]],
                    ['2', '(3', 'WITHSCORES', null, null, null, ['bar', 2]],
                    ['(0', '2', 'WITHSCORES', null, null, null, ['foo', 1, 'bar', 2]],

                    // with limit, but no scores
                    ['0', '(1', null, 'LIMIT', 0, 1, []],
                    ['1', '(2', null, 'LIMIT', 0, 1, ['foo']],
                    ['2', '(3', null, 'LIMIT', 0, 1, ['bar']],
                    ['(0', '2', null, 'LIMIT', 0, 1, ['foo']],

                    // with both scores and limit
                    ['0', '(1', 'WITHSCORES', 'LIMIT', 0, 1, []],
                    ['1', '(2', 'WITHSCORES', 'LIMIT', 0, 1, ['foo', 1]],
                    ['2', '(3', 'WITHSCORES', 'LIMIT', 0, 1, ['bar', 2]],
                    ['(0', '2', 'WITHSCORES', 'LIMIT', 0, 1, ['foo', 1]],
                ],
            ],
        ];
    }

    /**
     * @param list<array{string, int}> $members
     * @param list<array{string, string, ?string, ?string, ?int, ?int, list<string|int>}> $cases
     */
    #[DataProvider('zRangeByScoreData')]
    public function testZRangeByScore(array $members, array $cases): void
    {
        $redis = $this->getConnection();
        $set = 'zrangebyscore';
        foreach ($members as $member) {
            [$name, $score] = $member;
            $this->assertEquals(1, $redis->zadd($set, $score, $name));
        }

        foreach ($cases as $case) {
            [$min, $max, $withScores, $limit, $offset, $count, $expectedRows] = $case;
            if ($withScores !== null && $limit !== null) {
                $rows = $redis->zrangebyscore($set, $min, $max, $withScores, $limit, $offset, $count);
            } elseif ($withScores !== null) {
                $rows = $redis->zrangebyscore($set, $min, $max, $withScores);
            } elseif ($limit !== null) {
                $rows = $redis->zrangebyscore($set, $min, $max, $limit, $offset, $count);
            } else {
                $rows = $redis->zrangebyscore($set, $min, $max);
            }
            $this->assertTrue(is_array($rows));
            $this->assertEquals(count($expectedRows), count($rows));
            for ($i = 0; $i < count($expectedRows); $i++) {
                $this->assertEquals($expectedRows[$i], $rows[$i]);
            }
        }
    }

    /**
     * @return list<array{list<string|null>, array<string, string>}>
     */
    public static function hmSetData(): array
    {
        return [
            [
                ['hmset1', 'one', '1', 'two', '2', 'three', '3'],
                [
                    'one' => '1',
                    'two' => '2',
                    'three' => '3'
                ],
            ],
            [
                ['hmset2', 'one', null, 'two', '2', 'three', '3'],
                [
                    'one' => '',
                    'two' => '2',
                    'three' => '3'
                ],
            ]
        ];
    }

    /**
     * @param list<string|null> $params
     * @param array<string, string> $pairs
     */
    #[DataProvider('hmSetData')]
    public function testHMSet(array $params, array $pairs): void
    {
        $redis = $this->getConnection();
        $set = $params[0];
        call_user_func_array([$redis,'hmset'], $params);
        foreach ($pairs as $field => $expected) {
            $actual = $redis->hget($set, $field);
            $this->assertEquals($expected, $actual);
        }
    }
}
