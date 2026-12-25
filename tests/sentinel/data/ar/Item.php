<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis\sentinel\data\ar;

/**
 * Class Item
 *
 * @property int|string|null $id
 * @property string|null $name
 * @property int $category_id
 */
class Item extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public function attributes(): array
    {
        return ['id', 'name', 'category_id'];
    }
}
