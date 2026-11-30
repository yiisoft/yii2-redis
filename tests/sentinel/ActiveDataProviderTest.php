<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel;

use PHPUnit\Framework\Attributes\Group;
use yii\data\ActiveDataProvider;
use yiiunit\extensions\redis\sentinel\data\ar\ActiveRecord;
use yiiunit\extensions\redis\sentinel\data\ar\Item;

#[Group('redis')]
final class ActiveDataProviderTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        ActiveRecord::$db = $this->getConnection();

        $item = new Item();
        $item->setAttributes(['name' => 'abc', 'category_id' => 1], false);
        $item->save(false);
        $item = new Item();
        $item->setAttributes(['name' => 'def', 'category_id' => 2], false);
        $item->save(false);
    }

    public function testQuery(): void
    {
        $query = Item::find();
        $provider = new ActiveDataProvider(['query' => $query]);
        $this->assertCount(2, $provider->getModels());

        $query = Item::find()->where(['category_id' => 1]);
        $provider = new ActiveDataProvider(['query' => $query]);
        $this->assertCount(1, $provider->getModels());
    }
}
