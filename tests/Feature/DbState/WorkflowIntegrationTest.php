<?php

namespace Tests\Feature\DbState;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Internal\ActionsManager;
use InovXapp\DBState\Services\CheckDiffService;
use InovXapp\DBState\Services\RunActionsService;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeDatabase;

class WorkflowIntegrationTest extends DbStateTestCase
{
    private $originalDb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideDbStateConfig([
            'database_root' => $this->dbStateRoot,
            'packages_tables' => ['dbstate_actions'],
        ]);

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge();
        DB::reconnect();

        Schema::dropIfExists('fighters');
        Schema::create('fighters', function ($table) {
            $table->id();
        });
        ActionsManager::ensureActionsTable();

        $this->originalDb = DB::getFacadeRoot();
    }

    protected function tearDown(): void
    {
        if ($this->originalDb) {
            DB::swap($this->originalDb);
        }
        Schema::dropIfExists('fighters');
        parent::tearDown();
    }

    public function test_end_to_end_workflow_from_diff_to_apply(): void
    {
        $this->createSpecFile('fighters', [
            'id' => 'id',
            'name' => ['string' => 191],
        ]);

        $fakeDb = new FakeDatabase($this->originalDb);
        $fakeDb->setDatabaseName('workflow');
        $fakeDb->setTables(['fighters', 'dbstate_actions']);
        $fakeDb->setColumns('fighters', [
            $this->column('id', 'bigint(20) unsigned', 'NO', null, 'auto_increment', 'PRI'),
        ]);
        $fakeDb->setColumns('dbstate_actions', $this->dbstateActionsColumns());
        DB::swap($fakeDb);

        $diffCommand = $this->makeConsoleCommand([true]);
        (new CheckDiffService($diffCommand))->run();

        DB::swap($this->originalDb);

        $pending = ActionsManager::list();
        $fightersAction = null;
        foreach ($pending as $entry) {
            if (!empty($entry['actions']) && ($entry['actions'][0][1] ?? null) === 'fighters') {
                $fightersAction = $entry;
                break;
            }
        }
        $this->assertNotNull($fightersAction);
        $this->assertSame('AddColumn', $fightersAction['actions'][0][0]);

        $runCommand = $this->makeConsoleCommand();
        (new RunActionsService($runCommand, forceYes: true))->run();
        $this->assertTrue(Schema::hasColumn('fighters', 'name'));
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

    private function dbstateActionsColumns(): array
    {
        return [
            $this->column('id', 'bigint(20) unsigned', 'NO', null, 'auto_increment', 'PRI'),
            $this->column('action_uid', 'varchar(191)', 'NO', null, '', ''),
            $this->column('name', 'varchar(191)', 'YES', null),
            $this->column('applied_at', 'timestamp', 'YES', null),
        ];
    }
}
