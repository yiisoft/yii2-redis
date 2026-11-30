<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use Predis\Connection\ConnectionException as PredisConnectionException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Retry\Retry;
use Predis\Retry\Strategy\EqualBackoff;
use Predis\Retry\Strategy\ExponentialBackoff;
use Predis\Retry\Strategy\NoBackoff;
use yii\base\InvalidConfigException;
use yii\redis\LuaScriptBuilder;
use yii\redis\Connection;

final class ConnectionRetryTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->getConnection(false);
        parent::tearDown();
    }

    public function testExecuteCommandWithoutRetry(): void
    {
        $db = $this->getConnection(true);
        $db->set('retry_test_key', 'value1');
        $this->assertEquals('value1', $db->get('retry_test_key'));
    }

    public function testExecuteCommandWithRetryEqualBackoff(): void
    {
        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = new Retry(
            new EqualBackoff(100),
            1
        );

        $db = new Connection($params);
        $db->open();
        $db->flushdb();

        $db->set('retry_test_key2', 'value2');
        $this->assertEquals('value2', $db->get('retry_test_key2'));
        $db->close();
    }

    public function testExecuteCommandWithRetryExponentialBackoff(): void
    {
        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = new Retry(
            new ExponentialBackoff(100, 1000),
            1
        );

        $db = new Connection($params);
        $db->open();
        $db->flushdb();

        $db->set('retry_exp_key', 'exp_value');
        $this->assertEquals('exp_value', $db->get('retry_exp_key'));
        $db->close();
    }

    public function testExecuteCommandWithRetryNoBackoff(): void
    {
        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = new Retry(
            new NoBackoff(),
            1
        );

        $db = new Connection($params);
        $db->open();
        $db->flushdb();

        $db->set('retry_nobackoff_key', 'nobackoff_value');
        $this->assertEquals('nobackoff_value', $db->get('retry_nobackoff_key'));
        $db->close();
    }

    public function testRetryOptionIsWiredIntoStandaloneClient(): void
    {
        $retry = new Retry(new EqualBackoff(100), 1);

        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = $retry;

        $db = new Connection($params);
        $db->open();
        $db->ping();

        $client = $db->getClient();
        $connectionParameters = $client->getConnection()->getParameters();

        $this->assertFalse($connectionParameters->isDisabledRetry());
        $this->assertSame($retry, $connectionParameters->retry);
        $db->close();
    }

    public function testRetryThrowsAfterAllAttemptsExhausted(): void
    {
        $db = new Connection([
            'parameters' => 'tcp://redis:1?timeout=0.001',
            'options' => [
                'parameters' => [
                    'retry' => new Retry(new EqualBackoff(100), 1),
                ],
            ],
        ]);

        $thrown = null;
        try {
            $db->executeCommand('GET', ['nonexistent_key']);
        } catch (PredisConnectionException | StreamInitException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown);
    }

    public function testRetryDelayWithEqualBackoff(): void
    {
        $db = new Connection([
            'parameters' => 'tcp://redis:1?timeout=0.001',
            'options' => [
                'parameters' => [
                    'retry' => new Retry(new EqualBackoff(5000), 1),
                ],
            ],
        ]);

        $start = microtime(true);
        try {
            $db->executeCommand('GET', ['test']);
        } catch (PredisConnectionException | StreamInitException $e) {
        }
        $elapsed = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(4, $elapsed);
    }

    public function testRetryDelayWithExponentialBackoff(): void
    {
        $db = new Connection([
            'parameters' => 'tcp://redis:1?timeout=0.001',
            'options' => [
                'parameters' => [
                    'retry' => new Retry(new ExponentialBackoff(5000, 10000), 1),
                ],
            ],
        ]);

        $start = microtime(true);
        try {
            $db->executeCommand('GET', ['test']);
        } catch (PredisConnectionException | StreamInitException $e) {
        }
        $elapsed = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(1, $elapsed);
    }

    public function testRetryOnClosedConnectionWithRetryConfigured(): void
    {
        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = new Retry(
            new EqualBackoff(100),
            1
        );

        $db = new Connection($params);
        $db->open();
        $db->flushdb();

        $db->set('retry_persistent_key', 'persistent_value');
        $db->close();
        $this->assertFalse($db->getIsActive());

        $result = $db->get('retry_persistent_key');
        $this->assertEquals('persistent_value', $result);
        $this->assertTrue($db->getIsActive());
        $db->close();
    }

    public function testRetryWithWorkingReconnect(): void
    {
        $databases = self::getParam('databases');
        $params = $databases['redis'] ?? [];
        $params['parameters'] = 'tcp://' . $params['hostname'] . ':' . $params['port'];
        $params['options']['parameters']['retry'] = new Retry(
            new EqualBackoff(100),
            1
        );

        $db = new Connection($params);
        $db->open();
        $db->flushdb();

        $db->set('retry_reconnect_key', 'before');
        $db->close();
        $this->assertFalse($db->getIsActive());

        $result = $db->get('retry_reconnect_key');
        $this->assertEquals('before', $result);
        $this->assertTrue($db->getIsActive());
        $db->close();
    }

    public function testCloseDeactivatesConnection(): void
    {
        $db = $this->getConnection(true);
        $this->assertTrue($db->getIsActive());

        $db->close();
        $this->assertFalse($db->getIsActive());
    }

    public function testReconnectAfterClose(): void
    {
        $db = $this->getConnection(true);
        $db->set('reconnect_test_key', 'before_close');

        $db->close();
        $this->assertFalse($db->getIsActive());

        $db->open();
        $this->assertEquals('before_close', $db->get('reconnect_test_key'));
        $db->close();
    }

    public function testCloseIsIdempotent(): void
    {
        $db = $this->getConnection(true);
        $db->close();
        $db->close();
        $this->assertFalse($db->getIsActive());
    }

    public function testGetIsActiveWhenNotConnected(): void
    {
        $db = $this->getConnection(false);
        $this->assertFalse($db->getIsActive());
    }

    public function testGetIsActiveWhenConnected(): void
    {
        $db = $this->getConnection(true);
        $this->assertTrue($db->getIsActive());
        $db->close();
    }

    public function testGetClientOpensConnection(): void
    {
        $db = $this->getConnection(false);
        $this->assertFalse($db->getIsActive());
        self::assertSame($db->getClient(), $db->getClient());
        $db->close();
    }

    public function testGetLuaScriptBuilder(): void
    {
        $db = $this->getConnection(false);
        $builder = $db->getLuaScriptBuilder();
        $this->assertSame(LuaScriptBuilder::class, get_class($builder));
    }

    public function testOpenTriggersAfterOpenEvent(): void
    {
        $db = $this->getConnection(false);
        $triggered = false;
        $db->on(Connection::EVENT_AFTER_OPEN, function () use (&$triggered) {
            $triggered = true;
        });
        $db->open();
        $this->assertTrue($triggered);
        $db->close();
    }

    public function testFailedAfterOpenHandlerAllowsAnotherOpen(): void
    {
        $db = $this->getConnection(false);
        $event = static function (): void {
            throw new \RuntimeException('Initialization failed.');
        };
        $db->on(Connection::EVENT_AFTER_OPEN, $event);

        try {
            $db->open();
            self::fail('The event handler exception should propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Initialization failed.', $exception->getMessage());
        }

        self::assertFalse($db->getIsActive());
        $db->off(Connection::EVENT_AFTER_OPEN, $event);
        self::assertTrue($db->ping());
        $db->close();
    }

    public function testUndefinedMethodUsesYiiComponentDispatch(): void
    {
        $db = $this->getConnection(false);

        $this->expectException(\yii\base\UnknownMethodException::class);
        $db->__call('notARedisCommand', []);
    }

    public function testOpenWithEmptyParametersThrowsException(): void
    {
        $db = new Connection();
        $db->parameters = [];

        $this->expectException(InvalidConfigException::class);
        $db->open();
    }

    public function testMagicCallForRedisCommand(): void
    {
        $db = $this->getConnection(true);
        $db->set('magic_test_key', 'magic_value');
        $this->assertEquals('magic_value', $db->get('magic_test_key'));
    }

    public function testExecuteCommandReturnsBoolForOkStatus(): void
    {
        $db = $this->getConnection(true);
        $result = $db->set('bool_test_key', 'val');
        $this->assertTrue($result);
    }

    public function testExecuteCommandReturnsBoolForPong(): void
    {
        $db = $this->getConnection(true);
        $result = $db->ping();
        $this->assertTrue($result);
    }
}
