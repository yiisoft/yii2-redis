<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel\data\ar;

use yii\redis\ActiveQuery;
use yii\redis\Connection;

/**
 * ActiveRecord is ...
 *
 * @author Qiang Xue <qiang.xue@gmail.com>
 * @since 2.0
 */
class ActiveRecord extends \yii\redis\ActiveRecord
{
    /**
     * @return Connection
     */
    public static Connection $db;

    /**
     * @return Connection
     */
    public static function getDb(): Connection
    {
        return self::$db;
    }

    /**
     * @param class-string $class
     * @param array<string, string> $link
     */
    public function hasOne($class, $link): ActiveQuery
    {
        $query = parent::hasOne($class, $link);
        \PHPUnit\Framework\Assert::assertInstanceOf(ActiveQuery::class, $query);

        return $query;
    }

    /**
     * @param class-string $class
     * @param array<string, string> $link
     */
    public function hasMany($class, $link): ActiveQuery
    {
        $query = parent::hasMany($class, $link);
        \PHPUnit\Framework\Assert::assertInstanceOf(ActiveQuery::class, $query);

        return $query;
    }
}
