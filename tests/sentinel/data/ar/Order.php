<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel\data\ar;

/**
 * Order
 *
 * @property int|string|null $id
 * @property int|string|null $customer_id
 * @property int $created_at
 * @property int|float|string $total
 * @property-read Customer|null $customer
 * @property-read Item[] $itemsIndexed
 * @property-read OrderItem[] $orderItems
 * @property-read Item[] $items
 * @property-read Item[] $itemsInOrder1
 * @property-read Item[] $itemsInOrder2
 * @property-read Item[] $booksWithNullFK
 * @property-read Item[] $itemsWithNullFK
 * @property-read OrderItemWithNullFK[] $orderItemsWithNullFK
 * @property-read Item[] $books
 * @property-read Item[] $expensiveItemsUsingViaWithCallable
 * @property-read Item[] $cheapItemsUsingViaWithCallable
 */
class Order extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return ['id', 'customer_id', 'created_at', 'total'];
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getCustomer()
    {
        return $this->hasOne(Customer::class, ['id' => 'customer_id']);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrderItems()
    {
        return $this->hasMany(OrderItem::class, ['order_id' => 'id']);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getItems()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems', function ($q) {
                // additional query configuration
            });
    }

    public function getExpensiveItemsUsingViaWithCallable(): \yii\redis\ActiveQuery
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems', function (\yii\redis\ActiveQuery $q) {
                $q->where(['>=', 'subtotal', 10]);
            });
    }

    public function getCheapItemsUsingViaWithCallable(): \yii\redis\ActiveQuery
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems', function (\yii\redis\ActiveQuery $q) {
                $q->where(['<', 'subtotal', 10]);
            });
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getItemsIndexed()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems')->indexBy('id');
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getItemsWithNullFK()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItemsWithNullFK');
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getOrderItemsWithNullFK()
    {
        return $this->hasMany(OrderItemWithNullFK::class, ['order_id' => 'id']);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getItemsInOrder1()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems', function ($q) {
                $q->orderBy(['subtotal' => SORT_ASC]);
            })->orderBy('name');
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getItemsInOrder2()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems', function ($q) {
                $q->orderBy(['subtotal' => SORT_DESC]);
            })->orderBy('name');
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getBooks()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItems')
            ->where(['category_id' => 1]);
    }

    /**
     * @return \yii\redis\ActiveQuery
     */
    public function getBooksWithNullFK()
    {
        return $this->hasMany(Item::class, ['id' => 'item_id'])
            ->via('orderItemsWithNullFK')
            ->where(['category_id' => 1]);
    }

    /**
     * @inheritdoc
     */
    public function beforeSave($insert)
    {
        if (parent::beforeSave($insert)) {
            $this->created_at = time();

            return true;
        }

        return false;
    }
}
