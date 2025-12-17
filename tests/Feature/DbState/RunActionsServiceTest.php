<?php

namespace Tests\Feature\DbState;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Internal\ActionsManager;
use InovXapp\DBState\Services\RunActionsService;
use Tests\Support\DbStateTestCase;
use Tests\Support\Fakes\FakeConsoleCommand;

class RunActionsServiceTest extends DbStateTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        DB::purge();
        DB::reconnect();
        $this->overrideDbStateConfig([
            'database_root' => $this->dbStateRoot,
            'backup' => ['prompt' => false],
        ]);
    }

    public function test_no_actions_outputs_message(): void
    {
        $command = $this->makeConsoleCommand();
        (new RunActionsService($command, forceYes: true))->run();

        $this->assertTrue(
            $this->messageCollectionContains($command->infoMessages, 'No action file found.'),
            'Expected no-actions message'
        );
    }

    public function test_apply_create_table_action(): void
    {
        $this->writeActions([[
            'CreateTable',
            'fighters',
            [
                'id' => 'id',
                'name' => ['string' => 191],
            ],
        ]]);

        $command = $this->makeConsoleCommand();
        (new RunActionsService($command, forceYes: true))->run();

        $this->assertTrue(Schema::hasTable('fighters'));
        $columns = Schema::getColumnListing('fighters');
        $this->assertContains('name', $columns);
    }

    public function test_add_column_action(): void
    {
        Schema::create('fighters', function ($table) {
            $table->id();
        });

        $this->writeActions([[
            'AddColumn',
            'fighters',
            'power',
            ['integer'],
        ]]);

        $command = $this->makeConsoleCommand();
        (new RunActionsService($command, forceYes: true))->run();

        $this->assertTrue(Schema::hasColumn('fighters', 'power'));
    }

    public function test_rename_column_action(): void
    {
        Schema::create('fighters', function ($table) {
            $table->id();
            $table->string('nickname')->nullable();
        });

        $this->writeActions([[
            'RenameColumn',
            'fighters',
            'nickname',
            'alias',
        ]]);

        $command = $this->makeConsoleCommand();
        (new RunActionsService($command, forceYes: true))->run();

        $this->assertFalse(Schema::hasColumn('fighters', 'nickname'));
        $this->assertTrue(Schema::hasColumn('fighters', 'alias'));
    }

    public function test_delete_column_action(): void
    {
        Schema::create('fighters', function ($table) {
            $table->id();
            $table->integer('legacy');
        });

        $this->writeActions([[
            'DeleteColumn',
            'fighters',
            'legacy',
        ]]);

        $command = $this->makeConsoleCommand();
        (new RunActionsService($command, forceYes: true))->run();

        $this->assertFalse(Schema::hasColumn('fighters', 'legacy'));
    }

    public function test_user_can_cancel_pending_actions(): void
    {
        Schema::create('dbstate_actions', function ($table) {
            $table->increments('id');
            $table->string('action_uid', 191)->unique();
            $table->string('name', 191)->nullable();
            $table->timestamp('applied_at')->nullable();
        });

        $this->writeActions([[
            'CreateTable',
            'fighters',
            [
                'id' => 'id',
            ],
        ]]);

        $command = $this->makeConsoleCommand([false]);
        (new RunActionsService($command, forceYes: false))->run();

        $this->assertFalse(Schema::hasTable('fighters'));
        $this->assertTrue(
            $this->messageCollectionContains($command->warnMessages, 'Application cancelled.'),
            'Expected cancellation warning'
        );
    }

    private function writeActions(array $actions): void
    {
        ActionsManager::write(ActionsManager::makeId(), $actions);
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
