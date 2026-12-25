<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yiiunit\extensions\redis;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Depends;
use yii\redis\Session;
use yiiunit\extensions\redis\data\session\DelegatingSessionHandler;

/**
 * Class for testing redis session backend
 */
#[Group('redis')]
#[Group('session')]
final class RedisSessionTest extends TestCase
{
    public function testReadWrite(): void
    {
        $session = new Session();

        $session->writeSession('test', 'session data');
        $this->assertEquals('session data', $session->readSession('test'));
        $session->destroySession('test');
        $this->assertEquals('', $session->readSession('test'));
    }

    public function testSessionIdExists(): void
    {
        $session = new Session();

        $session->destroySession('test-exists');
        $this->assertFalse($session->sessionIdExists('test-exists'));
        $session->writeSession('test-exists', 'session data');
        $this->assertTrue($session->sessionIdExists('test-exists'));
        $session->destroySession('test-exists');
        $this->assertFalse($session->sessionIdExists('test-exists'));
    }

    /**
     * Test set name. Also check set name twice and after open
     * @runInSeparateProcess
     */
    public function testSetName(): void
    {
        $session = new Session();
        $session->setName('oldName');

        $this->assertEquals('oldName', $session->getName());

        $session->open();
        $session->setName('newName');

        $this->assertEquals('newName', $session->getName());

        $session->destroy();
    }

    /**
     * @runInSeparateProcess
     */
    #[Depends('testReadWrite')]
    public function testStrictMode(): void
    {
        //non-strict-mode test
        $nonStrictSession = new Session([
            'useStrictMode' => false,
        ]);
        $nonStrictSession->close();
        $nonStrictSession->destroySession('non-existing-non-strict');
        $nonStrictSession->setId('non-existing-non-strict');
        $nonStrictSession->open();
        $this->assertEquals('non-existing-non-strict', $nonStrictSession->getId());
        $nonStrictSession->close();

        //strict-mode test
        $strictSession = new Session([
            'useStrictMode' => true,
        ]);
        $strictSession->close();
        $strictSession->destroySession('non-existing-strict');
        $strictSession->setId('non-existing-strict');
        $strictSession->open();
        $id = $strictSession->getId();
        $this->assertNotEquals('non-existing-strict', $id);
        $strictSession->set('strict_mode_test', 'session data');
        $strictSession->close();
        //Ensure session was not stored under forced id
        $strictSession->setId('non-existing-strict');
        $strictSession->open();
        $this->assertNotEquals('session data', $strictSession->get('strict_mode_test'));
        $strictSession->close();
        //Ensure session can be accessed with the new (and thus existing) id.
        $strictSession->setId($id);
        $strictSession->open();
        $this->assertNotEmpty($id);
        $this->assertEquals($id, $strictSession->getId());
        $this->assertEquals('session data', $strictSession->get('strict_mode_test'));
        $strictSession->close();
    }

    /**
     * A configured handler without `validateId()` leaves strict mode to [[Session::openSession()]].
     * PHP 8.6 deprecates such handlers.
     * @requires PHP < 8.6.0-dev
     * @runInSeparateProcess
     */
    public function testStrictModeWithHandlerWithoutValidateId(): void
    {
        $session = new Session([
            'useStrictMode' => true,
        ]);
        $session->handler = new DelegatingSessionHandler($session);
        $session->close();
        $session->destroySession('non-existing-strict-handler');
        $session->setId('non-existing-strict-handler');
        $session->open();
        $id = $session->getId();
        $this->assertNotEquals('non-existing-strict-handler', $id);
        $session->set('strict_mode_test', 'session data');
        $session->close();
        $this->assertSame('', $session->readSession('non-existing-strict-handler'));
        $session->destroySession($id);
    }
}
