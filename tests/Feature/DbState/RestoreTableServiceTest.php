<?php

namespace Tests\Feature\DbState;

use Illuminate\Support\Facades\DB;
use InovXapp\DBState\Services\RestoreTableService;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeRestoreProcess;

class RestoreTableServiceTest extends DbStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeRestoreProcess::reset();
    }

    protected function tearDown(): void
    {
        FakeRestoreProcess::reset();
        parent::tearDown();
    }

    public function test_missing_file_shows_error(): void
    {
        $command = $this->makeConsoleCommand();
        (new RestoreTableService($command))->run('fighters', '/tmp/unknown.sql');

        $this->assertTrue(
            $this->messageCollectionContains($command->errorMessages, 'not found'),
            'Expected missing-file error'
        );
    }

    public function test_unsupported_driver(): void
    {
        $this->mockConnection('sqlite');
        $tmp = tempnam(sys_get_temp_dir(), 'restore');
        file_put_contents($tmp, 'SQL');

        $command = $this->makeConsoleCommand();
        (new RestoreTableService($command))->run('fighters', $tmp);

        $this->assertTrue(
            $this->messageCollectionContains($command->errorMessages, 'not supported for restoration'),
            'Expected unsupported driver error'
        );
    }

    public function test_restore_success(): void
    {
        $this->mockConnection('mysql');
        $tmp = tempnam(sys_get_temp_dir(), 'restore');
        file_put_contents($tmp, 'SQL');
        FakeRestoreProcess::$nextExitCode = 0;

        $command = $this->makeConsoleCommand();
        (new RestoreTableService($command))->run('fighters', $tmp);

        $this->assertTrue(
            $this->messageCollectionContains($command->infoMessages, 'restored from'),
            'Expected success message'
        );
    }

    public function test_restore_failure_outputs_error(): void
    {
        $this->mockConnection('mysql');
        $tmp = tempnam(sys_get_temp_dir(), 'restore');
        file_put_contents($tmp, 'SQL');
        FakeRestoreProcess::$nextExitCode = 1;

        $command = $this->makeConsoleCommand();
        (new RestoreTableService($command))->run('fighters', $tmp);

        $this->assertTrue(
            $this->messageCollectionContains($command->errorMessages, 'Failed to restore'),
            'Expected failure message'
        );
    }

    private function mockConnection(string $driver): void
    {
        DB::shouldReceive('connection')->andReturn(new class($driver) {
            public function __construct(private string $driver) {}
            public function getDriverName() { return $this->driver; }
            public function getDatabaseName() { return 'heroes'; }
            public function getConfig($key) { return null; }
        });
    }

    private function messageCollectionContains(array $messages, string $needle): bool
    {
        foreach ($messages as $message) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }
        return false;
    }
}
