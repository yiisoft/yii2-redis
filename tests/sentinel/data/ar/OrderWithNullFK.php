<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel\data\ar;

/**
 * Class Order
 *
 * @property integer $id
 * @property int|string|null $customer_id
 * @property integer $created_at
 * @property int|float|string $total
 */
class OrderWithNullFK extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function primaryKey(): array
    {
        return ['id'];
    }

    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return ['id', 'customer_id', 'created_at', 'total'];
    }
}
