<?php

namespace Tests\Feature\DbState;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InovXapp\DBState\Services\ImportDbService;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeInformationSchemaQuery;

class ImportDbServiceTest extends DbStateTestCase
{
    private string $databaseName = 'dbstate_test_suite';

    protected function setUp(): void
    {
        parent::setUp();
        DB::shouldReceive('getDatabaseName')->andReturn($this->databaseName);
    }

    public function test_import_generates_dbstate_files_for_each_table(): void
    {
        Carbon::setTestNow(Carbon::create(2024, 1, 2, 15));

        $this->mockTables(['fighters', 'scores', 'inventories']);
        $this->mockInformationSchema([
            $this->columnRow('fighters', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
            $this->columnRow('fighters', 'name', 'varchar(255)', 'NO'),
            $this->columnRow('scores', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
            $this->columnRow('scores', 'value', 'int(11)', 'NO', '', '', 0),
            $this->columnRow('inventories', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
        ]);

        $command = $this->makeConsoleCommand([true, false]);
        (new ImportDbService($command))->run();

        $importPath = $this->dbStateRoot . '/import/2024_01_02';
        $this->assertDirectoryExists($importPath);
        $files = File::files($importPath);
        $this->assertCount(3, $files);
        $filenames = array_map(fn($f) => $f->getFilename(), $files);
        $this->assertContains('fighters.dbstate.php', $filenames);
        $this->assertContains('scores.dbstate.php', $filenames);
        $this->assertContains('inventories.dbstate.php', $filenames);
    }

    public function test_import_is_aborted_when_user_declines_confirmation(): void
    {
        $this->mockTables(['fighters']);

        $command = $this->makeConsoleCommand([false]);
        (new ImportDbService($command))->run();

        $importBase = $this->dbStateRoot . '/import';
        $this->assertDirectoryDoesNotExist($importBase);
    }

    public function test_import_moves_excluded_tables_into_package_directory(): void
    {
        Carbon::setTestNow(Carbon::create(2024, 4, 5, 12));

        $this->overrideDbStateConfig([
            'database_root' => $this->dbStateRoot,
            'table_spec_dir' => $this->dbStateRoot . '/tables',
            'package_tables_dir' => $this->dbStateRoot . '/tables/from_packages',
            'import_dir' => $this->dbStateRoot . '/import',
            'base_dir' => $this->dbStateRoot . '/actions',
            'actions_dir' => $this->dbStateRoot . '/actions',
            'packages_tables' => ['package_logs'],
        ]);

        $this->mockTables(['fighters', 'package_logs']);
        $this->mockInformationSchema([
            $this->columnRow('fighters', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
            $this->columnRow('fighters', 'name', 'varchar(255)', 'NO'),
            $this->columnRow('package_logs', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
            $this->columnRow('package_logs', 'payload', 'json', 'YES'),
        ]);

        $command = $this->makeConsoleCommand([true, true]);
        (new ImportDbService($command))->run();

        $tableDir = $this->dbStateRoot . '/tables';
        $packageDir = $this->dbStateRoot . '/tables/from_packages';

        $this->assertFileExists($tableDir . '/fighters.dbstate.php');
        $this->assertFileDoesNotExist($tableDir . '/package_logs.dbstate.php');
        $this->assertFileExists($packageDir . '/package_logs.dbstate.php');
    }

    public function test_import_detects_foreign_id_columns(): void
    {
        Carbon::setTestNow(Carbon::create(2024, 5, 6, 9));

        $this->mockTables(['orders']);
        $this->mockInformationSchema([
            $this->columnRow('orders', 'id', 'int(11)', 'NO', 'PRI', 'auto_increment'),
            $this->columnRow('orders', 'user_id', 'bigint(20) unsigned', 'NO', 'MUL'),
        ]);

        $command = $this->makeConsoleCommand([true]);
        (new ImportDbService($command))->run();

        $importPath = $this->dbStateRoot . '/import/2024_05_06/orders.dbstate.php';
        $this->assertFileExists($importPath);
        $contents = File::get($importPath);
        $this->assertStringContainsString("'user_id' => ['foreignId'", $contents);
    }

    private function mockTables(array $tables): void
    {
        $rows = array_map(function ($table) {
            return (object) ["Tables_in_{$this->databaseName}" => $table];
        }, $tables);

        DB::shouldReceive('select')
            ->once()
            ->with('SHOW TABLES')
            ->andReturn($rows);
    }

    private function mockInformationSchema(array $rows): void
    {
        DB::shouldReceive('table')
            ->once()
            ->with('information_schema.columns')
            ->andReturn(new FakeInformationSchemaQuery($rows));
    }

    private function columnRow(
        string $table,
        string $column,
        string $type,
        string $nullable,
        string $key = '',
        string $extra = '',
        mixed $default = null
    ): array {
        return [
            'TABLE_NAME' => $table,
            'COLUMN_NAME' => $column,
            'COLUMN_TYPE' => $type,
            'IS_NULLABLE' => $nullable,
            'COLUMN_KEY' => $key,
            'EXTRA' => $extra,
            'COLUMN_DEFAULT' => $default,
        ];
    }
}
