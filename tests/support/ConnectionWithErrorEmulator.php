<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

namespace yiiunit\extensions\redis\support;

use yii\db\Exception;
use yii\redis\Connection;
use yii\redis\SocketException;

class ConnectionWithErrorEmulator extends Connection
{
    public $isTemporaryBroken = false;
    /**
     * @var bool
     */
    public $isServerDown = false;

    public function open(): void
    {
        // Emulate unreachable server when (re)connecting
        if ($this->isServerDown && !$this->getIsActive()) {
            throw new Exception('Failed to open DB connection.');
        }
        parent::open();
    }

    protected function sendRawCommand($command, $params)
    {
        // Emulate read from socket error
        if ($this->isTemporaryBroken) {
            // Unset flag for emulate socket error
            $this->isTemporaryBroken = false;
            throw new SocketException("Failed to read from socket.\nRedis command was: " . $command);
        }
        return parent::sendRawCommand($command, $params);
    }
}
