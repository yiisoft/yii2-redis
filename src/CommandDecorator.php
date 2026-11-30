<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\redis;

use Predis\Command\CommandInterface;
use Predis\Command\Redis\COMMAND;

/** @internal */
class CommandDecorator extends COMMAND
{
    public function __construct(private readonly CommandInterface $originalCommand)
    {
    }

    /**
     * Yii components expect response without changes.
     * @param mixed $data
     */
    public function parseResponse(mixed $data): mixed
    {
        return $data;
    }

    /** @param list<mixed> $args */
    public function __call(string $method, array $args): mixed
    {
        return $this->originalCommand->$method(...$args);
    }

    public function getId(): string
    {
        return $this->originalCommand->getId();
    }

    /** @param array<mixed> $arguments */
    public function setArguments(array $arguments): void
    {
        $this->originalCommand->setArguments($arguments);
    }

    /** @return array<mixed> */
    public function getArguments(): array
    {
        return $this->originalCommand->getArguments();
    }

    public function setSlot($slot): void
    {
        $this->originalCommand->setSlot($slot);
    }

    public function getSlot(): ?int
    {
        return $this->originalCommand->getSlot();
    }

    /** @param array<mixed> $arguments */
    public function setRawArguments(array $arguments): void
    {
        $this->originalCommand->setRawArguments($arguments);
    }

    public function getArgument($index): mixed
    {
        return $this->originalCommand->getArgument($index);
    }

    public function parseResp3Response(mixed $data): mixed
    {
        return $this->originalCommand->parseResp3Response($data);
    }

    public function serializeCommand(): string
    {
        return $this->originalCommand->serializeCommand();
    }
}
