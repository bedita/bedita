<?php
declare(strict_types=1);

/**
 * BEdita, API-first content management framework
 * Copyright 2024 Atlas Srl, Chialab Srl
 *
 * This file is part of BEdita: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See LICENSE.LGPL or <http://gnu.org/licenses/lgpl-3.0.html> for more details.
 */
namespace BEdita\Core\Test\TestCase\Command;

use BadMethodCallException;
use BEdita\Core\Command\JobsCommand;
use BEdita\Core\Job\JobService;
use BEdita\Core\Job\ServiceRegistry;
use Cake\Command\Command;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Database\Driver\Sqlite;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * {@see BEdita\Core\Command\JobsCommand} Test Case
 */
#[CoversClass(JobsCommand::class)]
class JobsCommandTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    /**
     * Fixtures
     *
     * @var array
     */
    protected array $fixtures = [
        'plugin.BEdita/Core.AsyncJobs',
    ];

    /**
     * @inheritDoc
     */
    public function tearDown(): void
    {
        parent::tearDown();
        ServiceRegistry::reset();
    }

    /**
     * Get stub service.
     *
     * @param bool|\Exception $return Return value for `run()` method.
     * @return \BEdita\Core\Job\JobService|\PHPUnit\Framework\MockObject\MockObject
     */
    protected function getStubService($return = true)
    {
        $service = $this->getStubBuilder(JobService::class)
            ->getStub();

        $method = $service->method('run');
        if ($return instanceof Exception) {
            $method->willThrowException($return);
        } else {
            $method->willReturn($return);
        }

        return $service;
    }

    /**
     * Test buildOptionParser method
     *
     * @return void
     */
    public function testBuildOptionParser()
    {
        $this->exec('jobs --help');
        $this->assertOutputContains('Action to perform: process, pending, run');
        $this->assertOutputContains('UUID of job to be processed');
        $this->assertOutputContains('Enable "fail hard" mode');
        $this->assertOutputContains('Limit number of jobs being run');
        $this->assertOutputContains('Run only pending jobs with a priority higher than');
        $this->assertOutputContains('Run only pending jobs for the supplied service');
    }

    /**
     * Test `process` method via `jobs run <uuid>`.
     *
     * @return void
     */
    public function testRetrocompatibility(): void
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $uuid = 'd6bb8c84-6b29-432e-bb84-c3c4b2c1b99c';
        ServiceRegistry::set('example', $this->getStubService());
        $this->exec(sprintf('jobs run %s', $uuid));
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertOutputContains('completed successfully');
        $this->assertErrorEmpty();
    }

    /**
     * Test `process` method.
     *
     * @return void
     */
    public function testProcess()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $uuid = 'd6bb8c84-6b29-432e-bb84-c3c4b2c1b99c';
        ServiceRegistry::set('example', $this->getStubService());
        $this->exec(sprintf('jobs process %s', $uuid));
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertOutputContains('completed successfully');
        $this->assertErrorEmpty();
    }

    /**
     * Test `process` method with invalid job.
     *
     * @return void
     */
    public function testProcessInvalid()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $uuid = Text::uuid(); // This UUID hopefully does not exist. :)
        ServiceRegistry::set('example', $this->getStubService());
        $this->exec(sprintf('jobs process %s', $uuid));
        $this->assertExitCode(Command::CODE_ERROR);
        $this->assertOutputContains('Could not obtain lock');
        $this->assertErrorEmpty();
    }

    /**
     * Test `process` method with smooth failure.
     *
     * @return void
     */
    public function testProcessFailException()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $exception = new BadMethodCallException('example');
        $uuid = 'd6bb8c84-6b29-432e-bb84-c3c4b2c1b99c';
        ServiceRegistry::set('example', $this->getStubService($exception));
        $this->exec(sprintf('jobs process %s', $uuid));
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertErrorContains('BadMethodCallException with message "example"');
        $this->assertErrorContains('failed');
    }

    /**
     * Test `process` method with smooth failure.
     *
     * @return void
     */
    public function testProcessFailSmooth()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $uuid = 'd6bb8c84-6b29-432e-bb84-c3c4b2c1b99c';
        ServiceRegistry::set('example', $this->getStubService(false));
        $this->exec(sprintf('jobs process %s', $uuid));
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertErrorContains('failed');
    }

    /**
     * Test `process` method with fail hard mode.
     *
     * @return void
     */
    public function testProcessFailHard()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        $uuid = 'd6bb8c84-6b29-432e-bb84-c3c4b2c1b99c';
        ServiceRegistry::set('example', $this->getStubService(false));
        $this->exec(sprintf('jobs process -F %s', $uuid));
        $this->assertExitCode(Command::CODE_ERROR);
        $this->assertErrorContains('failed');
    }

    /**
     * Test run pending jobs.
     *
     * @return void
     */
    public function testPending()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        ServiceRegistry::set('example', $this->getStubService());
        ServiceRegistry::set('example2', $this->getStubService());
        ServiceRegistry::set('signup', $this->getStubService());
        $this->exec('jobs pending');
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertOutputContains('completed successfully');
        $this->assertOutputContains('Operation complete');
        $this->assertErrorEmpty();
    }

    /**
     * Test run pending jobs filtered by multiple services.
     *
     * @return void
     */
    public function testPendingMultipleServices()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        ServiceRegistry::set('example2', $this->getStubService());
        ServiceRegistry::set('signup', $this->getStubService());
        $this->exec('jobs pending --service example2 -s signup');
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertOutputContains('[example2] completed successfully');
        $this->assertOutputContains('[signup] completed successfully');
        $this->assertOutputNotContains('[example]');
        $this->assertErrorEmpty();
    }

    /**
     * Test run pending jobs with no pending jobs to run.
     *
     * @return void
     */
    public function testPendingEmpty()
    {
        ServiceRegistry::set('example', $this->getStubService());
        $this->exec('jobs pending --limit 0');
        $this->assertExitCode(Command::CODE_SUCCESS);
        $this->assertOutputContains('Nothing to do');
        $this->assertErrorEmpty();
    }

    /**
     * Test run pending jobs with fail hard mode.
     *
     * @return void
     */
    public function testPendingFailHard()
    {
        if (ConnectionManager::get('default')->getDriver() instanceof Sqlite) {
            $this->markTestSkipped('Locking read is not supported on SQLite');
        }

        ServiceRegistry::set('example', $this->getStubService(false));
        $this->exec('jobs pending -F');
        $this->assertExitCode(Command::CODE_ERROR);
        $this->assertErrorContains('failed');
    }
}
