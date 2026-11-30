<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\data\ar;

use yiiunit\extensions\redis\ActiveRecordTest;

/**
 * Customer
 *
 * @property int|string|null $id
 * @property string|null $name
 * @property string $email
 * @property string $address
 * @property int|string|bool $status
 *
 * @method CustomerQuery findBySql($sql, $params = []) static
 *
 * @property-read Order[] $orders
 * @property-read Order[] $expensiveOrders
 * @property-read OrderWithNullFK[] $expensiveOrdersWithNullFK
 * @property-read OrderWithNullFK[] $ordersWithNullFK
 * @property-read Order[] $ordersWithItems
 * @property-read Item[] $orderItems
 */
class Customer extends ActiveRecord
{
    public const STATUS_ACTIVE = 1;
    public const STATUS_INACTIVE = 2;

    public mixed $status2 = null;

    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return ['id', 'email', 'name', 'address', 'status', 'profile_id'];
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrders()
    {
        return $this->hasMany(Order::class, ['customer_id' => 'id']);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getExpensiveOrders()
    {
        return $this->hasMany(Order::class, ['customer_id' => 'id'])
            ->andWhere("tonumber(redis.call('HGET','order' .. ':a:' .. pk, 'total')) > 50");
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getExpensiveOrdersWithNullFK()
    {
        return $this->hasMany(OrderWithNullFK::class, ['customer_id' => 'id'])
            ->andWhere("tonumber(redis.call('HGET','order' .. ':a:' .. pk, 'total')) > 50");
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrdersWithNullFK()
    {
        return $this->hasMany(OrderWithNullFK::class, ['customer_id' => 'id']);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrdersWithItems()
    {
        return $this->hasMany(Order::class, ['customer_id' => 'id'])->with('orderItems');
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrderItems()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])->via('orders');
    }

    /**
     * @param bool $insert
     * @param array<string, mixed> $changedAttributes
     */
    public function afterSave($insert, $changedAttributes): void
    {
        ActiveRecordTest::$afterSaveInsert = $insert;
        ActiveRecordTest::$afterSaveNewRecord = $this->isNewRecord;
        parent::afterSave($insert, $changedAttributes);
    }

    /**
     * @inheritdoc
     * @return CustomerQuery
     */
    public static function find(): CustomerQuery
    {
        return new CustomerQuery(get_called_class());
    }
}
