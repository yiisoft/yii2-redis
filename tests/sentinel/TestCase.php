<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel;

use Yii;
use yii\base\InvalidConfigException;
use yii\di\Container;
use yii\helpers\ArrayHelper;
use yii\redis\Connection;

/**
 * This is the base class for all yii framework unit tests.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var array<string, mixed>|null */
    public static ?array $params = null;

    /**
     * Returns a test configuration param from /data/config.php
     *
     * @param string $name params name
     * @param mixed $default default value to use when param is not set.
     * @return mixed  the value of the configuration param
     */
    public static function getParam($name, $default = null)
    {
        if (static::$params === null) {
            static::$params = require(__DIR__ . '/config/config.php');
        }


        return isset(static::$params[$name]) ? static::$params[$name] : $default;
    }

    /**
     * Clean up after test.
     * By default the application created with [[mockApplication]] will be destroyed.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        $this->destroyApplication();
    }

    /**
     * Populates Yii::$app with a new application
     * The application will be destroyed on tearDown() automatically.
     *
     * @param array<string, mixed> $config The application configuration, if needed
     * @param string $appClass name of the application class to create
     */
    protected function mockApplication(array $config = [], $appClass = '\yii\console\Application'): void
    {
        new $appClass(ArrayHelper::merge([
            'id' => 'testapp',
            'basePath' => __DIR__,
            'vendorPath' => dirname(__DIR__) . '/vendor',
        ], $config));
    }

    /**
     * Mocks web application
     *
     * @param array<string, mixed> $config
     * @param string $appClass
     */
    protected function mockWebApplication(array $config = [], $appClass = '\yii\web\Application'): void
    {
        new $appClass(ArrayHelper::merge([
            'id' => 'testapp',
            'basePath' => __DIR__,
            'vendorPath' => dirname(__DIR__) . '/vendor',
            'components' => [
                'request' => [
                    'cookieValidationKey' => 'wefJDF8sfdsfSDefwqdxj9oq',
                    'scriptFile' => __DIR__ . '/index.php',
                    'scriptUrl' => '/index.php',
                ],
            ],
        ], $config));
    }

    /**
     * Destroys application in Yii::$app by setting it to null.
     */
    protected function destroyApplication(): void
    {
        \yii\BaseYii::$app = null;
        Yii::$container = new Container();
    }

    protected function setUp(): void
    {
        $databases = self::getParam('databases');
        $params = isset($databases['redis']) ? $databases['redis'] : null;
        $this->assertNotNull($params, 'No redis server connection configured.');

        $this->mockApplication(['components' => ['redis' => new Connection($params)]]);

        parent::setUp();
    }

    /**
     * @param bool $reset whether to clean up the test database
     * @return Connection
     * @throws InvalidConfigException
     */
    public function getConnection(bool $reset = true): Connection
    {
        $databases = self::getParam('databases');
        $params = isset($databases['redis']) ? $databases['redis'] : [];
        $db = new Connection($params);
        if ($reset) {
            $db->open();
            $db->flushdb();
        }

        return $db;
    }

    /** @param list<mixed> $args */
    protected function invokeMethod(object $object, string $method, array $args = []): mixed
    {
        return (new \ReflectionMethod($object, $method))->invokeArgs($object, $args);
    }
}
