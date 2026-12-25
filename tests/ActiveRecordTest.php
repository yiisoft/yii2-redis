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
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\db\Expression;
use yii\redis\ActiveQuery;
use yii\redis\Connection;
use yii\redis\LuaScriptBuilder;
use yiiunit\extensions\redis\base\ActiveRecordTestTrait;
use yiiunit\extensions\redis\data\ar\ActiveRecord;
use yiiunit\extensions\redis\data\ar\Customer;
use yiiunit\extensions\redis\data\ar\OrderItem;
use yiiunit\extensions\redis\data\ar\Order;
use yiiunit\extensions\redis\data\ar\Item;
use yiiunit\extensions\redis\data\ar\OrderItemWithNullFK;
use yiiunit\extensions\redis\data\ar\OrderWithNullFK;

#[Group('redis')]
final class ActiveRecordTest extends TestCase
{
    use ActiveRecordTestTrait;

    /** @return iterable<string, array{int}> */
    public static function redisProtocols(): iterable
    {
        yield 'RESP2' => [2];
        yield 'RESP3' => [3];
    }

    #[DataProvider('redisProtocols')]
    public function testPrefixedKeysAreUsedForBothQueryPaths(int $protocol): void
    {
        $db = $this->getConnection(false);
        $db->options = [
            'prefix' => 'yii:test:record:',
            'parameters' => ['protocol' => $protocol],
        ];
        $previous = ActiveRecord::$db;
        ActiveRecord::$db = $db;

        $id = 'prefixed-test';
        try {
            $customer = new Customer(['id' => $id, 'name' => 'Prefixed']);
            self::assertTrue($customer->insert(false));
            self::assertSame('Prefixed', Customer::findOne($id)?->name);
            $match = Customer::find()->where(['name' => 'Prefixed'])->one();
            self::assertInstanceOf(Customer::class, $match);
            self::assertSame('Prefixed', $match->name);
            self::assertSame(1, (int) Customer::find()->where(['name' => 'Prefixed'])->count());
        } finally {
            $db->del(Customer::keyPrefix(), Customer::keyPrefix() . ':a:' . Customer::buildKey($id));
            $db->close();
            ActiveRecord::$db = $previous;
        }
    }

    /** @return class-string<Customer> */
    public function getCustomerClass(): string
    {
        return Customer::class;
    }

    /** @return class-string<Item> */
    public function getItemClass(): string
    {
        return Item::class;
    }

    /** @return class-string<Order> */
    public function getOrderClass(): string
    {
        return Order::class;
    }

    /** @return class-string<OrderItem> */
    public function getOrderItemClass(): string
    {
        return OrderItem::class;
    }

    /** @return class-string<OrderWithNullFK> */
    public function getOrderWithNullFKClass(): string
    {
        return OrderWithNullFK::class;
    }

    /** @return class-string<OrderItemWithNullFK> */
    public function getOrderItemWithNullFKmClass(): string
    {
        return OrderItemWithNullFK::class;
    }

    /**
     * @return array<string, array{0: array<int, array<string, int|string>>, 1: array<string, int>, 2: string, 3: array<int, string>, 4: bool}>
     */
    public static function orderByOnReplicaProvider(): array
    {
        $numeric = [
            ['name' => 'user1', 'status' => 2],
            ['name' => 'user10', 'status' => 10],
            ['name' => 'user3', 'status' => 3],
        ];
        $nan = [
            ['name' => 'user1', 'status' => 2],
            ['name' => 'user10', 'status' => 10],
            ['name' => 'user3', 'status' => 'nan'],
        ];
        $keyedTies = [
            ['id' => 2, 'name' => 'two', 'status' => 1],
            ['id' => 10, 'name' => 'ten', 'status' => 1],
            ['id' => 3, 'name' => 'three', 'status' => 0],
        ];

        return [
            'name descending' => [$numeric, ['name' => SORT_DESC], 'name', ['user3', 'user10', 'user1'], false],
            'name ascending' => [$numeric, ['name' => SORT_ASC], 'name', ['user1', 'user10', 'user3'], false],
            'numeric status descending' => [$numeric, ['status' => SORT_DESC], 'status', ['10', '3', '2'], false],
            'numeric status ascending' => [$numeric, ['status' => SORT_ASC], 'status', ['2', '3', '10'], false],
            'numeric status descending when SORT_RO is denied' => [$numeric, ['status' => SORT_DESC], 'status', ['10', '3', '2'], true],
            'numeric status ascending when SORT_RO is denied' => [$numeric, ['status' => SORT_ASC], 'status', ['2', '3', '10'], true],
            'empty status sorts as zero when SORT_RO is denied' => [
                [
                    ['name' => 'user1', 'status' => ''],
                    ['name' => 'user2', 'status' => 2],
                    ['name' => 'user3', 'status' => 10],
                ],
                ['status' => SORT_ASC],
                'name',
                ['user1', 'user2', 'user3'],
                true,
            ],
            'equal scores keep SORT key order when SORT_RO is denied' => [
                [
                    ['name' => 'user1', 'status' => 1],
                    ['name' => 'user2', 'status' => 1],
                    ['name' => 'user3', 'status' => 1],
                    ['name' => 'user4', 'status' => 0],
                ],
                ['status' => SORT_ASC],
                'name',
                ['user4', 'user1', 'user2', 'user3'],
                true,
            ],
            'equal scores compare keys as strings when SORT_RO is denied' => [$keyedTies, ['status' => SORT_ASC], 'name', ['three', 'ten', 'two'], true],
            'equal scores compare keys as strings descending when SORT_RO is denied' => [$keyedTies, ['status' => SORT_DESC], 'name', ['two', 'ten', 'three'], true],
            'NaN status descending when SORT_RO is denied' => [$nan, ['status' => SORT_DESC], 'name', ['user3', 'user1', 'user10'], true],
            'NaN status ascending when SORT_RO is denied' => [$nan, ['status' => SORT_ASC], 'name', ['user10', 'user1', 'user3'], true],
        ];
    }

    /**
     * @param array<int, array<string, int|string>> $rows
     * @param array<string, int> $orderBy
     * @param array<int, string> $expected
     */
    #[DataProvider('orderByOnReplicaProvider')]
    public function testOrderByOnReadOnlyReplica(array $rows, array $orderBy, string $column, array $expected, bool $denySortRo): void
    {
        [$master, $replica] = $this->openOrderReplica();
        $restricted = new Connection([
            'parameters' => [
                'host' => 'redis-order-replica',
                'username' => 'order-sort',
                'password' => 'order-sort',
            ],
        ]);
        $previous = ActiveRecord::$db;
        ActiveRecord::$db = $master;

        try {
            if ($denySortRo) {
                $replica->executeCommand('ACL', [
                    'SETUSER',
                    'order-sort',
                    'on',
                    '>order-sort',
                    '~*',
                    '+@read',
                    '-sort_ro',
                    '+sort',
                    '+eval',
                ]);
                $restricted->open();
            }

            $master->flushdb();
            foreach ($rows as $row) {
                $customer = new Customer();
                $attributes = [
                    'email' => $row['name'] . '@example.com',
                    'name' => $row['name'],
                    'address' => 'address',
                    'status' => $row['status'],
                ];
                if (isset($row['id'])) {
                    $attributes['id'] = $row['id'];
                }
                $customer->setAttributes($attributes, false);
                $customer->save(false);
            }

            $this->assertGreaterThan(0, (int) $master->executeCommand('WAIT', [1, 5000]));

            ActiveRecord::$db = $denySortRo ? $restricted : $replica;
            $this->assertSame($expected, Customer::find()->orderBy($orderBy)->column($column));
        } finally {
            ActiveRecord::$db = $previous;
            if ($denySortRo) {
                try {
                    $replica->executeCommand('ACL', ['DELUSER', 'order-sort']);
                } catch (\Throwable $e) {
                    // Cleanup must not replace the assertion result.
                }
                $restricted->close();
            }
            $master->close();
            $replica->close();
        }
    }

    /**
     * @return array{0: Connection, 1: Connection}
     */
    private function openOrderReplica(): array
    {
        $master = new Connection([
            'parameters' => 'tcp://redis-order-master:6379',
        ]);
        $replica = new Connection([
            'parameters' => 'tcp://redis-order-replica:6379',
        ]);

        try {
            $master->open();
            $replica->open();
        } catch (\Throwable $e) {
            $master->close();
            $replica->close();
            $this->markTestSkipped('Redis replica is not available: ' . $e->getMessage());
        }

        $role = $replica->executeCommand('ROLE');
        if (!in_array($role[0] ?? '', ['slave', 'replica'], true)) {
            $master->close();
            $replica->close();
            $this->markTestSkipped('redis-order-replica is not a read-only replica.');
        }

        return [$master, $replica];
    }

    public function setUp(): void
    {
        parent::setUp();
        ActiveRecord::$db = $this->getConnection();

        $customer = new Customer();
        $customer->setAttributes(['email' => 'user1@example.com', 'name' => 'user1', 'address' => 'address1', 'status' => 1, 'profile_id' => 1], false);
        $customer->save(false);
        $customer = new Customer();
        $customer->setAttributes(['email' => 'user2@example.com', 'name' => 'user2', 'address' => 'address2', 'status' => 1, 'profile_id' => null], false);
        $customer->save(false);
        $customer = new Customer();
        $customer->setAttributes(['email' => 'user3@example.com', 'name' => 'user3', 'address' => 'address3', 'status' => 2, 'profile_id' => 2], false);
        $customer->save(false);

        $item = new Item();
        $item->setAttributes(['name' => 'Agile Web Application Development with Yii1.1 and PHP5', 'category_id' => 1], false);
        $item->save(false);
        $item = new Item();
        $item->setAttributes(['name' => 'Yii 1.1 Application Development Cookbook', 'category_id' => 1], false);
        $item->save(false);
        $item = new Item();
        $item->setAttributes(['name' => 'Ice Age', 'category_id' => 2], false);
        $item->save(false);
        $item = new Item();
        $item->setAttributes(['name' => 'Toy Story', 'category_id' => 2], false);
        $item->save(false);
        $item = new Item();
        $item->setAttributes(['name' => 'Cars', 'category_id' => 2], false);
        $item->save(false);

        $order = new Order();
        $order->setAttributes(['customer_id' => 1, 'created_at' => 1325282384, 'total' => 110.0], false);
        $order->save(false);
        $order = new Order();
        $order->setAttributes(['customer_id' => 2, 'created_at' => 1325334482, 'total' => 33.0], false);
        $order->save(false);
        $order = new Order();
        $order->setAttributes(['customer_id' => 2, 'created_at' => 1325502201, 'total' => 40.0], false);
        $order->save(false);

        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 1, 'item_id' => 1, 'quantity' => 1, 'subtotal' => 30.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 1, 'item_id' => 2, 'quantity' => 2, 'subtotal' => 40.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 4, 'quantity' => 1, 'subtotal' => 10.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 5, 'quantity' => 1, 'subtotal' => 15.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 3, 'quantity' => 1, 'subtotal' => 8.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 3, 'item_id' => 2, 'quantity' => 1, 'subtotal' => 40.0], false);
        $orderItem->save(false);
        // insert a record with non-integer PK
        $orderItem = new OrderItem();
        $orderItem->setAttributes(['order_id' => 3, 'item_id' => 'nostr', 'quantity' => 1, 'subtotal' => 40.0], false);
        $orderItem->save(false);

        $order = new OrderWithNullFK();
        $order->setAttributes(['customer_id' => 1, 'created_at' => 1325282384, 'total' => 110.0], false);
        $order->save(false);
        $order = new OrderWithNullFK();
        $order->setAttributes(['customer_id' => 2, 'created_at' => 1325334482, 'total' => 33.0], false);
        $order->save(false);
        $order = new OrderWithNullFK();
        $order->setAttributes(['customer_id' => 2, 'created_at' => 1325502201, 'total' => 40.0], false);
        $order->save(false);

        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 1, 'item_id' => 1, 'quantity' => 1, 'subtotal' => 30.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 1, 'item_id' => 2, 'quantity' => 2, 'subtotal' => 40.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 4, 'quantity' => 1, 'subtotal' => 10.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 5, 'quantity' => 1, 'subtotal' => 15.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 2, 'item_id' => 5, 'quantity' => 1, 'subtotal' => 8.0], false);
        $orderItem->save(false);
        $orderItem = new OrderItemWithNullFK();
        $orderItem->setAttributes(['order_id' => 3, 'item_id' => 2, 'quantity' => 1, 'subtotal' => 40.0], false);
        $orderItem->save(false);
    }

    public function testPrimaryKeyQueriesSupportOrderingAndAggregates(): void
    {
        $query = Customer::find()->where(['id' => [3, 1, 2]]);
        self::assertSame(['user3', 'user2', 'user1'], (clone $query)->orderBy(['name' => SORT_DESC])->column('name'));
        self::assertSame(['user1', 'user2', 'user3'], (clone $query)->orderBy(['name' => SORT_ASC])->column('name'));
        self::assertSame('user1', (clone $query)->asArray()->orderBy('name')->scalar('name'));
        self::assertSame(3, (clone $query)->count());
        self::assertSame(4, (clone $query)->sum('status'));
        self::assertSame(4 / 3, (clone $query)->average('status'));
        self::assertSame('1', (clone $query)->min('status'));
        self::assertSame('2', (clone $query)->max('status'));
        self::assertSame(['user1'], (clone $query)->offset(1)->limit(1)->column('name'));
    }

    public function testAverageOfMissingPrimaryKeysIsNull(): void
    {
        self::assertNull(Customer::find()->where(['id' => [1001, 1002]])->average('status'));
    }

    public function testActiveRecordUsesConfiguredRedisByDefault(): void
    {
        self::assertSame(\Yii::$app->get('redis'), \yii\redis\ActiveRecord::getDb());

        $this->expectException(InvalidConfigException::class);
        (new \yii\redis\ActiveRecord())->attributes();
    }

    public function testInsertCanBeRejectedByBeforeInsertEvent(): void
    {
        $customer = new Customer(['email' => 'rejected@example.com']);
        $customer->on(Customer::EVENT_BEFORE_INSERT, static function (\yii\base\ModelEvent $event): void {
            $event->isValid = false;
        });

        self::assertFalse($customer->insert(false));
        self::assertNull(Customer::findOne(['email' => 'rejected@example.com']));
    }

    public function testInsertStopsWhenValidationFails(): void
    {
        $customer = new Customer();
        $customer->on(Customer::EVENT_BEFORE_VALIDATE, static function (\yii\base\ModelEvent $event): void {
            $event->isValid = false;
        });

        self::assertFalse($customer->insert());
        self::assertTrue($customer->getIsNewRecord());
    }

    public function testLoadingThroughASingleRelation(): void
    {
        $order = Order::findOne(2);
        self::assertInstanceOf(Order::class, $order);
        $relatedOrders = $order->hasMany(Order::class, ['customer_id' => 'id'])->via('customer')->all();

        self::assertCount(2, $relatedOrders);
        self::assertTrue($order->isRelationPopulated('customer'));
    }

    public function testLoadingThroughAJunctionQuery(): void
    {
        $order = Order::findOne(2);
        self::assertInstanceOf(Order::class, $order);
        $items = $order->hasMany(Item::class, ['id' => 'item_id']);
        $items->via = $order->hasMany(OrderItem::class, ['order_id' => 'id']);

        self::assertSame(['Cars', 'Ice Age', 'Toy Story'], $items->orderBy('name')->column('name'));
    }

    public function testOrderByWithAnIndexedColumnList(): void
    {
        $query = Customer::find();
        $query->orderBy = ['name'];
        self::assertSame(['user1', 'user2', 'user3'], $query->column('name'));
        self::assertSame(
            ['user1', 'user3'],
            $query->where(['id' => [3, 1]])->column('name'),
        );
    }

    public function testCompositePrimaryKeyLookupRejectsArraysInHashConditions(): void
    {
        $this->expectException(NotSupportedException::class);
        OrderItem::find()->where(['order_id' => [1, 2], 'item_id' => 1])->all();
    }

    public function testCustomQueryReportsAnUnknownPrimaryKeyFetchMode(): void
    {
        $query = new class(Customer::class) extends ActiveQuery {
            public function executeUnknownMode(): mixed
            {
                return $this->executeScript(null, 'Unknown');
            }
        };

        $this->expectException(\yii\base\InvalidArgumentException::class);
        $query->where(['id' => 1])->executeUnknownMode();
    }

    public function testPrimaryKeyOrderingRejectsMultipleColumns(): void
    {
        $this->expectException(NotSupportedException::class);
        Customer::find()->where(['id' => [1, 2]])->orderBy(['status' => SORT_ASC, 'name' => SORT_ASC])->all();
    }

    public function testScanOrderingRejectsMultipleColumns(): void
    {
        $this->expectException(NotSupportedException::class);
        Customer::find()->orderBy(['status' => SORT_ASC, 'name' => SORT_ASC])->all();
    }

    public function testRedisDoesNotAcceptSqlLimitExpressions(): void
    {
        $this->expectException(NotSupportedException::class);
        Customer::find()->limit(new Expression('1'))->all();
    }

    public function testRedisDoesNotAcceptSqlOffsetExpressions(): void
    {
        $this->expectException(NotSupportedException::class);
        Customer::find()->where(['id' => [1, 2]])->offset(new Expression('1'))->all();
    }

    public function testUpdatingNoAttributesDoesNotWrite(): void
    {
        self::assertSame(0, Customer::updateAll([], ['id' => 1]));
        self::assertSame(0, Customer::updateAllCounters([], ['id' => 1]));
    }

    /**
     * overridden because null values are not part of the asArray result in redis
     */
    public function testFindAsArray(): void
    {
        $customerClass = $this->getCustomerClass();

        // asArray
        $customer = $customerClass::find()->where(['id' => 2])->asArray()->one();
        $this->assertEquals([
            'id' => 2,
            'email' => 'user2@example.com',
            'name' => 'user2',
            'address' => 'address2',
            'status' => 1,
        ], $customer);

        // find all asArray
        $customers = self::requireRows($customerClass::find()->asArray()->all());
        $this->assertCount(3, $customers);
        $this->assertArrayHasKey('id', $customers[0]);
        $this->assertArrayHasKey('name', $customers[0]);
        $this->assertArrayHasKey('email', $customers[0]);
        $this->assertArrayHasKey('address', $customers[0]);
        $this->assertArrayHasKey('status', $customers[0]);
        $this->assertArrayHasKey('id', $customers[1]);
        $this->assertArrayHasKey('name', $customers[1]);
        $this->assertArrayHasKey('email', $customers[1]);
        $this->assertArrayHasKey('address', $customers[1]);
        $this->assertArrayHasKey('status', $customers[1]);
        $this->assertArrayHasKey('id', $customers[2]);
        $this->assertArrayHasKey('name', $customers[2]);
        $this->assertArrayHasKey('email', $customers[2]);
        $this->assertArrayHasKey('address', $customers[2]);
        $this->assertArrayHasKey('status', $customers[2]);
    }

    public function testStatisticalFind(): void
    {
        // find count, sum, average, min, max, scalar
        $this->assertEquals(3, Customer::find()->count());
        $this->assertEquals(6, Customer::find()->sum('id'));
        $this->assertEquals(2, Customer::find()->average('id'));
        self::assertNull(Customer::find()->where(['status' => 999])->average('id'));
        self::assertEqualsWithDelta(4 / 3, (float) Customer::find()->average('status'), 1e-12);
        $this->assertEquals(1, Customer::find()->min('id'));
        $this->assertEquals(3, Customer::find()->max('id'));

        $this->assertEquals(7, OrderItem::find()->count());
        $this->assertEquals(8, OrderItem::find()->sum('quantity'));
    }

    // TODO test serial column incr

    public function testUpdatePk(): void
    {
        // updateCounters
        $pk = ['order_id' => 2, 'item_id' => 4];
        /** @var OrderItem $orderItem */
        $orderItem = OrderItem::findOne($pk);
        $this->assertEquals(2, $orderItem->order_id);
        $this->assertEquals(4, $orderItem->item_id);

        $orderItem->order_id = 2;
        $orderItem->item_id = 10;
        $orderItem->save();

        $this->assertNull(OrderItem::findOne($pk));
        $this->assertNotNull(OrderItem::findOne(['order_id' => 2, 'item_id' => 10]));
    }

    public function testFilterWhere(): void
    {
        // should work with hash format
        $query = new ActiveQuery(Customer::class);
        $query->filterWhere([
            'id' => 0,
            'title' => '   ',
            'author_ids' => [],
        ]);
        $this->assertEquals(['id' => 0], $query->where);

        $query->andFilterWhere(['status' => null]);
        $this->assertEquals(['id' => 0], $query->where);

        $query->orFilterWhere(['name' => '']);
        $this->assertEquals(['id' => 0], $query->where);

        // should work with operator format
        $query = new ActiveQuery(Customer::class);
        $condition = ['like', 'name', 'Alex'];
        $query->filterWhere($condition);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['between', 'id', null, null]);
        $this->assertEquals($condition, $query->where);

        $query->orFilterWhere(['not between', 'id', null, null]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['in', 'id', []]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['not in', 'id', []]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['not in', 'id', []]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['like', 'id', '']);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['or like', 'id', '']);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['not like', 'id', '   ']);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['or not like', 'id', null]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['>', 'id', null]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['>=', 'id', null]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['<', 'id', null]);
        $this->assertEquals($condition, $query->where);

        $query->andFilterWhere(['<=', 'id', null]);
        $this->assertEquals($condition, $query->where);
    }

    public function testFilterWhereRecursively(): void
    {
        $query = new ActiveQuery(Customer::class);
        $query->filterWhere(['and', ['like', 'name', ''], ['like', 'title', ''], ['id' => 1], ['not', ['like', 'name', '']]]);
        $this->assertEquals(['and', ['id' => 1]], $query->where);
    }

    public function testAutoIncrement(): void
    {
        Customer::getDb()->executeCommand('FLUSHDB');

        $customer = new Customer();
        $customer->setAttributes(['id' => 4, 'email' => 'user4@example.com', 'name' => 'user4', 'address' => 'address4', 'status' => 1, 'profile_id' => null], false);
        $customer->save(false);
        $this->assertEquals(4, $customer->id);
        $customer = new Customer();
        $customer->setAttributes(['email' => 'user5@example.com', 'name' => 'user5', 'address' => 'address5', 'status' => 1, 'profile_id' => null], false);
        $customer->save(false);
        $this->assertEquals(5, $customer->id);

        $customer = new Customer();
        $customer->setAttributes(['id' => 1, 'email' => 'user1@example.com', 'name' => 'user1', 'address' => 'address1', 'status' => 1, 'profile_id' => null], false);
        $customer->save(false);
        $this->assertEquals(1, $customer->id);
        $customer = new Customer();
        $customer->setAttributes(['email' => 'user6@example.com', 'name' => 'user6', 'address' => 'address6', 'status' => 1, 'profile_id' => null], false);
        $customer->save(false);
        $this->assertEquals(6, $customer->id);


        $customer = Customer::findOne(4);
        $this->assertNotNull($customer);
        $this->assertEquals('user4', $customer->name);

        $customer = Customer::findOne(5);
        $this->assertNotNull($customer);
        $this->assertEquals('user5', $customer->name);

        $customer = Customer::findOne(1);
        $this->assertNotNull($customer);
        $this->assertEquals('user1', $customer->name);

        $customer = Customer::findOne(6);
        $this->assertNotNull($customer);
        $this->assertEquals('user6', $customer->name);
    }

    public function testEscapeData(): void
    {
        $customer = new Customer();
        $customer->email = "the People's Republic of China";
        $customer->save(false);

        /** @var Customer $c */
        $c = Customer::findOne(['email' => "the People's Republic of China"]);
        $this->assertSame("the People's Republic of China", $c->email);
    }

    public function testFindEmptyWith(): void
    {
        Order::getDb()->flushdb();
        $orders = Order::find()
            ->where(['total' => 100000])
            ->orWhere(['total' => 1])
            ->with('customer')
            ->all();
        $this->assertEquals([], $orders);
    }

    public function testEmulateExecution(): void
    {
        $rows = Order::find()
            ->emulateExecution()
            ->all();
        $this->assertSame([], $rows);

        $row = Order::find()
            ->emulateExecution()
            ->one();
        $this->assertSame(null, $row);

        $exists = Order::find()
            ->emulateExecution()
            ->exists();
        $this->assertSame(false, $exists);

        $count = Order::find()
            ->emulateExecution()
            ->count();
        $this->assertSame(0, $count);

        $sum = Order::find()
            ->emulateExecution()
            ->sum('id');
        $this->assertSame(0, $sum);

        $sum = Order::find()
            ->emulateExecution()
            ->average('id');
        $this->assertSame(0, $sum);

        $max = Order::find()
            ->emulateExecution()
            ->max('id');
        $this->assertSame(null, $max);

        $min = Order::find()
            ->emulateExecution()
            ->min('id');
        $this->assertSame(null, $min);

        $scalar = Order::find()
            ->emulateExecution()
            ->scalar('id');
        $this->assertSame(null, $scalar);

        $column = Order::find()
            ->emulateExecution()
            ->column('id');
        $this->assertSame([], $column);
    }

    /**
     * @see https://github.com/yiisoft/yii2-redis/issues/93
     */
    public function testDeleteAllWithCondition(): void
    {
        $deletedCount = Order::deleteAll(['in', 'id', [1, 2, 3]]);
        $this->assertEquals(3, $deletedCount);
    }

    public function testBuildKey(): void
    {
        $pk = ['order_id' => 3, 'item_id' => 'nostr'];
        $key = OrderItem::buildKey($pk);

        $orderItem = OrderItem::findOne($pk);
        $this->assertNotNull($orderItem);

        $pk = ['order_id' => $orderItem->order_id, 'item_id' => $orderItem->item_id];
        $this->assertEquals($key, OrderItem::buildKey($pk));
    }

    public function testNotCondition(): void
    {
        $orderClass = $this->getOrderClass();

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['not', ['customer_id' => 2]])->all());
        $this->assertCount(1, $orders);
        $this->assertEquals(1, $orders[0]['customer_id']);
    }

    public function testBetweenCondition(): void
    {
        $orderClass = $this->getOrderClass();

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['between', 'total', 30, 50])->all());
        $this->assertCount(2, $orders);
        $this->assertEquals(2, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['not between', 'total', 30, 50])->all());
        $this->assertCount(1, $orders);
        $this->assertEquals(1, $orders[0]['customer_id']);
    }

    public function testInCondition(): void
    {
        $orderClass = $this->getOrderClass();

        $orders = $orderClass::find()->where(['in', 'customer_id', [1, 2]])->all();
        $this->assertCount(3, $orders);

        $orders = $orderClass::find()->where(['not in', 'customer_id', [1, 2]])->all();
        $this->assertCount(0, $orders);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['in', 'customer_id', [1]])->all());
        $this->assertCount(1, $orders);
        $this->assertEquals(1, $orders[0]['customer_id']);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['in', 'customer_id', [2]])->all());
        $this->assertCount(2, $orders);
        $this->assertEquals(2, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);
    }

    public function testCountQuery(): void
    {
        $itemClass = $this->getItemClass();

        $query = $itemClass::find();
        $this->assertEquals(5, $query->count());

        $query = $itemClass::find()->where(['category_id' => 1]);
        $this->assertEquals(2, $query->count());

        // negative values deactivate limit and offset (in case they were set before)
        $query = $itemClass::find()->where(['category_id' => 1])->limit(-1)->offset(-1);
        $this->assertEquals(2, $query->count());
    }

    /** @return list<array{array{id: array<mixed>}, list<string>, 2?: list<string>}> */
    public static function illegalValuesForWhere(): array
    {
        return [
            [['id' => ["' .. redis.call('FLUSHALL') .. '" => 1]], ["'\\' .. redis.call(\\'FLUSHALL\\') .. \\'", 'rediscallFLUSHALL']],
            [['id' => ['`id`=`id` and 1' => 1]], ["'`id`=`id` and 1'", 'ididand']],
            [['id' => [
                'legal' => 1,
                '`id`=`id` and 1' => 1,
            ]], ["'`id`=`id` and 1'", 'ididand']],
            [['id' => [
                'nested_illegal' => [
                    'false or 1=' => 1
                ]
            ]], [], ['false or 1=']],
        ];
    }

    /**
     * @param array{id: array<mixed>} $filterWithInjection
     * @param list<string> $expectedStrings
     * @param list<string> $unexpectedStrings
     */
    #[DataProvider('illegalValuesForWhere')]
    public function testValueEscapingInWhere(array $filterWithInjection, array $expectedStrings, array $unexpectedStrings = []): void
    {
        $itemClass = $this->getItemClass();

        $query = $itemClass::find()->where($filterWithInjection['id']);
        $lua = new LuaScriptBuilder();
        $script = $lua->buildOne($query);

        foreach ($expectedStrings as $string) {
            $this->assertStringContainsString($string, $script);
        }
        foreach ($unexpectedStrings as $string) {
            $this->assertStringNotContainsString($string, $script);
        }
    }

    /** @return list<array{array{id: array<mixed>}, list<string>, 2?: list<string>}> */
    public static function illegalValuesForFindByCondition(): array
    {
        return [
            // code injection
            [['id' => ["' .. redis.call('FLUSHALL') .. '" => 1]], ["'\\' .. redis.call(\\'FLUSHALL\\') .. \\'", 'rediscallFLUSHALL'], ["' .. redis.call('FLUSHALL') .. '"]],
            [['id' => ['`id`=`id` and 1' => 1]], ["'`id`=`id` and 1'", 'ididand']],
            [['id' => [
                'legal' => 1,
                '`id`=`id` and 1' => 1,
            ]], ["'`id`=`id` and 1'", 'ididand']],
            [['id' => [
                'nested_illegal' => [
                    'false or 1=' => 1
                ]
            ]], [], ['false or 1=']],

            // custom condition injection
            [['id' => [
                'or',
                '1=1',
                'id' => 'id',
            ]], ["cid0=='or' or cid0=='1=1' or cid0=='id'"], []],
            [['id' => [
                0 => 'or',
                'first' => '1=1',
                'second' => 1,
            ]], ["cid0=='or' or cid0=='1=1' or cid0=='1'"], []],
            [['id' => [
                'name' => 'test',
                'email' => 'test@example.com',
                "' .. redis.call('FLUSHALL') .. '" => "' .. redis.call('FLUSHALL') .. '"
            ]], ["'\\' .. redis.call(\\'FLUSHALL\\') .. \\'", 'rediscallFLUSHALL'], ["' .. redis.call('FLUSHALL') .. '"]],
        ];
    }

    /**
     * @param array{id: array<mixed>} $filterWithInjection
     * @param list<string> $expectedStrings
     * @param list<string> $unexpectedStrings
     */
    #[DataProvider('illegalValuesForFindByCondition')]
    public function testValueEscapingInFindByCondition(array $filterWithInjection, array $expectedStrings, array $unexpectedStrings = []): void
    {
        $itemClass = $this->getItemClass();

        $query = $this->invokeMethod(new $itemClass(), 'findByCondition', [$filterWithInjection['id']]);
        $lua = new LuaScriptBuilder();
        $script = $lua->buildOne($query);

        foreach ($expectedStrings as $string) {
            $this->assertStringContainsString($string, $script);
        }
        foreach ($unexpectedStrings as $string) {
            $this->assertStringNotContainsString($string, $script);
        }
        // ensure injected FLUSHALL call did not succeed
        $query->one();
        $this->assertGreaterThan(3, $itemClass::find()->count());
    }

    public function testCompareCondition(): void
    {
        $orderClass = $this->getOrderClass();

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['>', 'total', 30])->all());
        $this->assertCount(3, $orders);
        $this->assertEquals(1, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);
        $this->assertEquals(2, $orders[2]['customer_id']);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['>=', 'total', 40])->all());
        $this->assertCount(2, $orders);
        $this->assertEquals(1, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['<', 'total', 41])->all());
        $this->assertCount(2, $orders);
        $this->assertEquals(2, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);

        $orders = self::requireRecords($orderClass, $orderClass::find()->where(['<=', 'total', 40])->all());
        $this->assertCount(2, $orders);
        $this->assertEquals(2, $orders[0]['customer_id']);
        $this->assertEquals(2, $orders[1]['customer_id']);
    }

    public function testStringCompareCondition(): void
    {
        $itemClass = $this->getItemClass();

        $items = self::requireRecords($itemClass, $itemClass::find()->where(['>', 'name', 'A'])->all());
        $this->assertCount(5, $items);
        $this->assertSame('Agile Web Application Development with Yii1.1 and PHP5', $items[0]['name']);

        $items = self::requireRecords($itemClass, $itemClass::find()->where(['>=', 'name', 'Ice Age'])->all());
        $this->assertCount(3, $items);
        $this->assertSame('Yii 1.1 Application Development Cookbook', $items[0]['name']);
        $this->assertSame('Toy Story', $items[2]['name']);

        $items = self::requireRecords($itemClass, $itemClass::find()->where(['<', 'name', 'Cars'])->all());
        $this->assertCount(1, $items);
        $this->assertSame('Agile Web Application Development with Yii1.1 and PHP5', $items[0]['name']);

        $items = $itemClass::find()->where(['<=', 'name', 'Carts'])->all();
        $this->assertCount(2, $items);
    }

    public function testFind(): void
    {
        $customerClass = $this->getCustomerClass();

        // find one
        $result = $customerClass::find();
        $customer = $result->one();
        $this->assertInstanceOf($customerClass, $customer);

        // find all
        $customers = $customerClass::find()->all();
        $this->assertCount(3, $customers);
        $this->assertInstanceOf($customerClass, $customers[0]);
        $this->assertInstanceOf($customerClass, $customers[1]);
        $this->assertInstanceOf($customerClass, $customers[2]);

        // find by a single primary key
        $customer = $customerClass::findOne(2);
        $this->assertInstanceOf($customerClass, $customer);
        $this->assertEquals('user2', $customer->name);
        $customer = $customerClass::findOne(5);
        $this->assertNull($customer);
        $customer = $customerClass::findOne(['id' => [5, 6, 1]]);
        $this->assertInstanceOf($customerClass, $customer);
        $customer = $customerClass::find()->where(['id' => [5, 6, 1]])->one();
        $this->assertNotNull($customer);

        // find by column values
        $customer = $customerClass::findOne(['id' => 2, 'name' => 'user2']);
        $this->assertInstanceOf($customerClass, $customer);
        $this->assertEquals('user2', $customer->name);
        $customer = $customerClass::findOne(['id' => 2, 'name' => 'user1']);
        $this->assertNull($customer);
        $customer = $customerClass::findOne(['id' => 5]);
        $this->assertNull($customer);
        $customer = $customerClass::findOne(['name' => 'user5']);
        $this->assertNull($customer);

        // find by attributes
        $customer = $customerClass::find()->where(['name' => 'user2'])->one();
        $this->assertInstanceOf($customerClass, $customer);
        $this->assertEquals(2, $customer->id);

        // scope
        $this->assertCount(2, $customerClass::find()->active()->all());
        $this->assertEquals(2, $customerClass::find()->active()->count());
    }
}
