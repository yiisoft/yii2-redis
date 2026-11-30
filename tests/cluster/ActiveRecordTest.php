<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\cluster;

use PHPUnit\Framework\Attributes\Group;
use yii\base\NotSupportedException;
use yii\redis\Connection;
use yiiunit\extensions\redis\TestCase;
use yiiunit\extensions\redis\data\ar\Customer;

#[Group('cluster')]
final class ActiveRecordTest extends TestCase
{
    public function testActiveRecordRejectsClusterConnection(): void
    {
        $redis = new Connection(require __DIR__ . '/config/config.php');
        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('Redis ActiveRecord requires a single Redis primary.');

        try {
            Customer::find()->all($redis);
        } finally {
            $redis->close();
        }
    }
}
