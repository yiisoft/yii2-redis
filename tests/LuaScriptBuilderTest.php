<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidArgumentException;
use yii\base\NotSupportedException;
use yii\db\Exception;
use yii\db\Expression;
use yii\redis\LuaScriptBuilder;

final class LuaScriptBuilderTest extends TestCase
{
    /** @return iterable<string, array{mixed, class-string<\Throwable>}> */
    public static function invalidConditions(): iterable
    {
        yield 'string condition' => ['id = 1', NotSupportedException::class];
        yield 'unknown operator' => [['unknown', 'id', 1], Exception::class];
        yield 'not with two operands' => [['not', ['id' => 1], ['id' => 2]], InvalidArgumentException::class];
        yield 'between without upper bound' => [['between', 'id', 1], Exception::class];
        yield 'in without values' => [['in', 'id'], Exception::class];
        yield 'comparison without value' => [['>', 'id'], Exception::class];
        yield 'unsupported like' => [['like', 'name', 'a%'], NotSupportedException::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('invalidConditions')]
    public function testInvalidCondition(mixed $condition, string $exception): void
    {
        $columns = [];
        $this->expectException($exception);
        (new LuaScriptBuilder())->buildCondition($condition, $columns);
    }

    public function testCompositeConditionChecksEachColumnAndHandlesNull(): void
    {
        $columns = [];
        $condition = (new LuaScriptBuilder())->buildCondition(
            ['not in', ['order_id', 'item_id'], [['order_id' => 5, 'item_id' => 2], ['order_id' => 6]]],
            $columns,
        );

        self::assertSame(['order_id' => 'corderid0', 'item_id' => 'citemid1'], $columns);
        self::assertSame(
            "not ((corderid0=='5' and citemid1=='2') or (corderid0=='6' and redis.call('HEXISTS',key .. ':a:' .. pk, 'item_id')==0))",
            $condition,
        );
    }

    public function testExpressionAndMissingFieldInCondition(): void
    {
        $columns = [];
        $builder = new LuaScriptBuilder();
        self::assertSame('cscore0==2+3', $builder->buildCondition(['score' => new Expression('2+3')], $columns));
        self::assertSame(
            "(redis.call('HEXISTS',key .. ':a:' .. pk, 'score')==0 or cscore0==2+3)",
            $builder->buildCondition(['in', 'score', [['other' => 1], new Expression('2+3')]], $columns),
        );
        self::assertSame('', $builder->buildCondition(['or', ''], $columns));
        self::assertSame('tonumber(cscore0) > 1.5', $builder->buildCondition(['>', 'score', 1.5], $columns));
        self::assertSame('cscore0==1.5', $builder->buildCondition(['score' => 1.5], $columns));
    }
}
