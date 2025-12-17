<?php

namespace Tests\Feature\DbState;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Services\CheckDiffService;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeDatabase;

class CheckDiffServiceTest extends DbStateTestCase
{
    private string $databaseName = 'dbstate_testing';
    private FakeDatabase $fakeDb;
    private $originalDb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalDb = DB::getFacadeRoot();
        $this->fakeDb = new FakeDatabase();
        $this->fakeDb->setDatabaseName($this->databaseName);
        DB::swap($this->fakeDb);
    }

    protected function tearDown(): void
    {
        DB::swap($this->originalDb);
        parent::tearDown();
    }

    public function test_detects_missing_table(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'name' => ['string' => 191],
        ]);

        $this->fakeDb->setTables(['fighters']);
        Schema::shouldReceive('hasTable')->with('fighters')->andReturn(false);

        $command = $this->makeConsoleCommand([false]);
        (new CheckDiffService($command))->run();

        $this->assertTrue(
            $this->messageCollectionContains($command->warnMessages, 'table missing'),
            'Expected missing table warning'
        );
    }

    public function test_detects_extra_table_in_database(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'name' => ['string' => 191],
        ]);

        $this->fakeDb->setTables(['fighters', 'ghosts']);
        Schema::shouldReceive('hasTable')->with('fighters')->andReturn(true);
        $this->fakeDb->setColumns('fighters', [
            $this->column('id', 'int(11)', 'NO', null, 'auto_increment', 'PRI'),
            $this->column('name', 'varchar(191)', 'NO'),
        ]);

        $command = $this->makeConsoleCommand([false]);
        (new CheckDiffService($command))->run();

        $extraSection = array_filter($command->warnMessages, fn($msg) => str_contains($msg, 'DB tables without a .dbstate file'));
        $this->assertNotEmpty($extraSection, 'Expected warning section for extra tables');
        $this->assertTrue(
            $this->lineCollectionContains($command->lines, 'ghosts'),
            'Expected extra table to be listed'
        );
    }

    public function test_detects_missing_column_and_type_difference(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'name' => ['string' => 191],
            'power' => ['integer'],
        ]);

        $this->fakeDb->setTables(['fighters']);
        Schema::shouldReceive('hasTable')->with('fighters')->andReturn(true);
        $this->fakeDb->setColumns('fighters', [
            $this->column('id', 'int(11)', 'NO', null, 'auto_increment', 'PRI'),
            $this->column('name', 'varchar(191)', 'NO'),
            $this->column('power', 'varchar(191)', 'NO'),
        ]);

        $command = $this->makeConsoleCommand([false]);
        (new CheckDiffService($command))->run();

        $this->assertTrue(
            $this->lineCollectionContains($command->lines, 'Column to adjust: power'),
            'Expected difference for column type'
        );
    }

    public function test_warns_when_json_column_has_no_model_cast(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'metadata' => ['json'],
        ]);

        $this->fakeDb->setTables(['fighters']);
        Schema::shouldReceive('hasTable')->with('fighters')->andReturn(true);
        $this->fakeDb->setColumns('fighters', [
            $this->column('id', 'int(11)', 'NO', null, 'auto_increment', 'PRI'),
            $this->column('metadata', 'json', 'YES'),
        ]);

        $command = $this->makeConsoleCommand([false]);
        (new CheckDiffService($command))->run();

        $jsonWarning = array_filter($command->warnMessages, fn($msg) => str_contains($msg, "is declared as 'json'"));
        $this->assertNotEmpty($jsonWarning);
    }

    public function test_outputs_success_message_when_everything_is_in_sync(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'name' => ['string' => 191],
        ]);

        $this->fakeDb->setTables(['fighters']);
        Schema::shouldReceive('hasTable')->with('fighters')->andReturn(true);
        $this->fakeDb->setColumns('fighters', [
            $this->column('id', 'bigint(20) unsigned', 'NO', null, 'auto_increment', 'PRI'),
            $this->column('name', 'varchar(191)', 'NO'),
        ]);

        $command = $this->makeConsoleCommand();
        (new CheckDiffService($command))->run();

        $this->assertTrue(
            $this->messageCollectionContains($command->infoMessages, 'Everything is already synchronized.'),
            'Expected success message'
        );
    }

    private function column(string $field, string $type, string $nullable, $default = null, string $extra = '', string $key = ''): object
    {
        return (object) [
            'Field' => $field,
            'Type' => $type,
            'Null' => $nullable,
            'Key' => $key,
            'Default' => $default,
            'Extra' => $extra,
        ];
    }

    private function lineCollectionContains(array $lines, string $needle): bool
    {
        foreach ($lines as $line) {
            if (str_contains($line, $needle)) {
                return true;
            }
        }
        return false;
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
