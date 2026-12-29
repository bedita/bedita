<?php
declare(strict_types=1);

/**
 * BEdita, API-first content management framework
 * Copyright 2016 ChannelWeb Srl, Chialab Srl
 *
 * This file is part of BEdita: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See LICENSE.LGPL or <http://gnu.org/licenses/lgpl-3.0.html> for more details.
 */
namespace BEdita\Core\Test\TestCase\Model\Action;

use Authentication\PasswordHasher\DefaultPasswordHasher;
use BEdita\Core\Exception\InvalidDataException;
use BEdita\Core\Model\Action\ChangeCredentialsAction;
use BEdita\Core\Model\Action\SaveEntityAction;
use BEdita\Core\Model\Entity\AsyncJob;
use BEdita\Core\Model\Entity\User;
use Cake\Core\Configure;
use Cake\Datasource\Exception\RecordNotFoundException;
use Cake\Event\Event;
use Cake\Event\EventManager;
use Cake\Http\Exception\BadRequestException;
use Cake\I18n\DateTime;
use Cake\Mailer\TransportFactory;
use Cake\ORM\TableRegistry;
use Cake\TestSuite\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * {@see \BEdita\Core\Model\Action\ChangeCredentialsAction} Test Case
 */
#[CoversClass(ChangeCredentialsAction::class)]
class ChangeCredentialsActionTest extends TestCase
{
    /**
     * Fixtures
     *
     * @var array
     */
    protected array $fixtures = [
        'plugin.BEdita/Core.ObjectTypes',
        'plugin.BEdita/Core.Objects',
        'plugin.BEdita/Core.Profiles',
        'plugin.BEdita/Core.Roles',
        'plugin.BEdita/Core.Users',
        'plugin.BEdita/Core.RolesUsers',
        'plugin.BEdita/Core.AsyncJobs',
        'plugin.BEdita/Core.Relations',
        'plugin.BEdita/Core.RelationTypes',
        'plugin.BEdita/Core.PropertyTypes',
        'plugin.BEdita/Core.Properties',
    ];

    /**
     * @inheritDoc
     */
    public function setUp(): void
    {
        parent::setUp();

        TransportFactory::drop('default');
        TransportFactory::setConfig('default', [
            'className' => 'Debug',
        ]);
    }

    /**
     * @inheritDoc
     */
    public function tearDown(): void
    {
        Configure::delete('Auth.passwordPolicy');

        parent::tearDown();
    }

    /**
     * Create job for test
     *
     * @return \BEdita\Core\Model\Entity\AsyncJob
     */
    protected function createTestJob()
    {
        $action = new SaveEntityAction(['table' => TableRegistry::getTableLocator()->get('AsyncJobs')]);

        return $action([
            'entity' => TableRegistry::getTableLocator()->get('AsyncJobs')->newEmptyEntity(),
            'data' => [
                'service' => 'credentials_change',
                'payload' => [
                    'user_id' => 1,
                ],
                'scheduled_from' => new DateTime('1 day'),
                'priority' => 1,
            ],
        ]);
    }

    /**
     * Test invocation of command.
     *
     * @return void
     */
    public function testExecute()
    {
        $job = $this->createTestJob();
        $data = [
            'uuid' => $job->uuid,
            'password' => 'gustavoforpresident',
        ];

        $eventDispatched = 0;
        EventManager::instance()->on('Auth.credentialsChange', function (...$arguments) use (&$eventDispatched) {
            $eventDispatched++;

            static::assertCount(3, $arguments);
            static::assertInstanceOf(Event::class, $arguments[0]);
            static::assertInstanceOf(User::class, $arguments[1]);
            static::assertInstanceOf(AsyncJob::class, $arguments[2]);
        });

        $action = new ChangeCredentialsAction();
        $res = $action($data);

        $user = TableRegistry::getTableLocator()->get('Users')->get(1, contain: ['Roles']);
        static::assertEquals($res->id, $user->id);
        static::assertEquals($res->username, $user->username);
        static::assertSame(1, $eventDispatched, 'Event not dispatched');
    }

    /**
     * Test that `Auth.passwordPolicy` is applied to the new password.
     *
     * @return void
     */
    public function testPasswordPolicy(): void
    {
        Configure::write('Auth.passwordPolicy', [
            'rule' => '/^.{8,}$/',
            'message' => 'Password must be at least 8 characters long',
        ]);
        $Users = TableRegistry::getTableLocator()->get('Users');
        $AsyncJobs = TableRegistry::getTableLocator()->get('AsyncJobs');
        $passwordHash = $Users->get(1)->password_hash;
        $uuid = $this->createTestJob()->uuid;
        $action = new ChangeCredentialsAction();

        try {
            $action(['uuid' => $uuid, 'password' => 'short']);
            static::fail('Exception not thrown');
        } catch (BadRequestException $e) {
            static::assertSame('Password must be at least 8 characters long', $e->getMessage());
        }
        static::assertSame($passwordHash, $Users->get(1)->password_hash);
        static::assertNull($AsyncJobs->get($uuid)->completed, 'Job must be still available');

        $action(['uuid' => $uuid, 'password' => 'long enough']);
        static::assertTrue((new DefaultPasswordHasher())->check('long enough', $Users->get(1)->password_hash));
        static::assertNotNull($AsyncJobs->get($uuid)->completed);
    }

    /**
     * Test validate failure.
     *
     * @return void
     */
    public function testValidationFail()
    {
        $this->expectException(InvalidDataException::class);
        $data = [
            'uuid' => 'whatatoken!',
        ];

        EventManager::instance()->on('Auth.credentialsChange', function () {
            static::fail('Wrong event triggered');
        });

        $action = new ChangeCredentialsAction();
        $action($data);
    }

    /**
     * Test find job failure.
     *
     * @return void
     */
    public function testExecuteFail()
    {
        $this->expectException(RecordNotFoundException::class);
        $data = [
            'uuid' => '66594f3c-8888-49d2-9999-382baf1a12b3',
            'password' => 'unbreakablepassword',
        ];

        EventManager::instance()->on('Auth.credentialsChange', function () {
            static::fail('Wrong event triggered');
        });

        $action = new ChangeCredentialsAction();
        $action($data);
    }

    /**
     * Test payload failure.
     *
     * @return void
     */
    public function testPayloadFail()
    {
        $this->expectException(LogicException::class);
        $data = [
            'uuid' => '66594f3c-995f-49d2-9192-382baf1a12b3',
            'password' => 'unbreakablepassword',
        ];

        EventManager::instance()->on('Auth.credentialsChange', function () {
            static::fail('Wrong event triggered');
        });

        $action = new ChangeCredentialsAction();
        $action($data);
    }
}
