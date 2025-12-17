<?php

namespace Tests\Feature\DbState;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InovXapp\DBState\Internal\BackupManager;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeBackupProcess;

class BackupManagerTest extends DbStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeBackupProcess::reset();
    }

    public function tearDown(): void
    {
        FakeBackupProcess::reset();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_backup_creates_file_when_dump_succeeds(): void
    {
        Carbon::setTestNow(Carbon::create(2024, 1, 2, 12, 0, 0));
        $this->overrideDbStateConfig([
            'backup' => [
                'prompt' => false,
                'dir' => $this->dbStateRoot . '/backups',
            ],
        ]);
        $this->mockConnection('mysql', 'heroes');

        $dir = $this->dbStateRoot . '/backups';
        FakeBackupProcess::$callback = function () use ($dir) {
            \Illuminate\Support\Facades\File::ensureDirectoryExists($dir);
            \Illuminate\Support\Facades\File::put($dir . '/backup_heroes_20240102_120000.sql', 'dump');
        };

        $command = $this->makeConsoleCommand();
        $path = BackupManager::backup($command);

        $this->assertNotNull($path);
        $this->assertFileExists($path);
        $this->assertTrue(
            $this->messageCollectionContains($command->infoMessages, 'Backup created'),
            'Expected success message'
        );
    }

    public function test_backup_warns_when_dump_command_missing(): void
    {
        $this->overrideDbStateConfig([
            'backup' => [
                'prompt' => false,
                'dir' => $this->dbStateRoot . '/backups',
            ],
        ]);
        $this->mockConnection('mysql', 'heroes');
        FakeBackupProcess::$nextExitCode = 1;

        $command = $this->makeConsoleCommand([false, true]);
        BackupManager::backup($command);

        $this->assertTrue(
            $this->messageCollectionContains($command->warnMessages, 'mysqldump unavailable'),
            'Expected warning for missing mysqldump'
        );
    }

    public function test_prompt_allows_user_to_cancel_backup(): void
    {
        $this->overrideDbStateConfig([
            'backup' => [
                'prompt' => true,
                'dir' => $this->dbStateRoot . '/backups',
            ],
        ]);

        $command = $this->makeConsoleCommand([false]);
        $result = BackupManager::promptAndBackup($command);

        $this->assertNull($result);
    }

    public function test_backup_allows_proceeding_without_backup_after_failure(): void
    {
        $this->overrideDbStateConfig([
            'backup' => [
                'prompt' => false,
                'dir' => $this->dbStateRoot . '/backups',
            ],
        ]);
        $this->mockConnection('mysql', 'heroes');
        FakeBackupProcess::$nextExitCode = 1;

        $command = $this->makeConsoleCommand([false, true]);
        $result = BackupManager::backup($command);

        $this->assertNull($result);
        $this->assertTrue(
            $this->messageCollectionContains($command->warnMessages, 'Warning: continuing without a backup'),
            'Expected warning about skipping backup'
        );
    }

    private function mockConnection(string $driver, string $database): void
    {
        $config = [
            'host' => '127.0.0.1',
            'port' => '3306',
            'username' => 'root',
            'password' => 'secret',
        ];
        DB::shouldReceive('connection')->andReturn(new class($driver, $database, $config) {
            public function __construct(private string $driver, private string $database, private array $config) {}
            public function getDriverName() { return $this->driver; }
            public function getDatabaseName() { return $this->database; }
            public function getConfig($key) { return $this->config[$key] ?? null; }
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
