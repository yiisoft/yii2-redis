<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use PHPUnit\Framework\TestCase;
use Predis\Command\Redis\HGETALL;
use yii\redis\CommandDecorator;

final class CommandDecoratorTest extends TestCase
{
    public function testDecoratorRetainsCommandRoutingAndWireArguments(): void
    {
        $command = new HGETALL();
        $decorator = new CommandDecorator($command);
        $decorator->setArguments(['key']);
        self::assertSame(['key'], $decorator->getArguments());

        $decorator->setRawArguments(["new\r\nkey"]);
        self::assertSame("new\r\nkey", $decorator->getArgument(0));

        $decorator->__call('prefixKeys', ['prefix:']);
        self::assertSame("prefix:new\r\nkey", $command->getArgument(0));

        $decorator->setSlot(123);
        self::assertSame(123, $decorator->getSlot());
        self::assertSame($command->serializeCommand(), $decorator->serializeCommand());
        self::assertSame(['field', 'value'], $decorator->parseResponse(['field', 'value']));
        self::assertSame($command->parseResp3Response(['field' => 'value']), $decorator->parseResp3Response(['field' => 'value']));
    }
}
