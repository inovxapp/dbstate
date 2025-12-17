<?php

namespace InovXapp\DBState\Tests\Feature;

use App\Models\DbStateTestModel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use InovXapp\DBState\Support\Services\ImportDbHelpers;
use Tests\TestCase;

class DbStateIntegrationTest extends TestCase
{
    private string $table = 'dbstate_test_entities';
    private bool $usingMysql = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('These tests require the MySQL connection configured via .env.testing');
        }

        try {
            Schema::connection('mysql')->dropIfExists($this->table);
            Schema::connection('mysql')->create($this->table, function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->longText('json_payload')->nullable();
                $table->tinyInteger('is_active')->default(0);
                $table->timestamp('flagged_at')->nullable();
                $table->string('label', 50)->default('');
            });
            $this->usingMysql = true;
        } catch (\Throwable $exception) {
            $this->markTestSkipped('MySQL connection unavailable: ' . $exception->getMessage());
        }
    }

    protected function tearDown(): void
    {
        if ($this->usingMysql) {
            Schema::connection('mysql')->dropIfExists($this->table);
        }

        parent::tearDown();
    }

    public function testImportHelperMapsActualMySqlColumns(): void
    {
        $schema = DB::getDatabaseName();
        $columns = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA, COLUMN_DEFAULT
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ?',
            [$schema, $this->table]
        );

        $byName = collect($columns)->keyBy('COLUMN_NAME');

        $jsonSpec = ImportDbHelpers::mapColumnToDesiredSpec($byName['json_payload']);
        $this->assertContains('json', $jsonSpec, 'json_payload should be treated as json');
        $this->assertContains('nullable', $jsonSpec);

        $booleanSpec = ImportDbHelpers::mapColumnToDesiredSpec($byName['is_active']);
        $this->assertContains('tinyinteger', $booleanSpec);
        $this->assertSame(0, $booleanSpec['default']);

        $timestampSpec = ImportDbHelpers::mapColumnToDesiredSpec($byName['flagged_at']);
        $this->assertContains('timestamp', $timestampSpec);
        $this->assertContains('nullable', $timestampSpec);
    }

    public function testBuildDbColumnsNormalizesTypesUsingModelCasts(): void
    {
        // Ensure ModelCastResolver bootstraps the model
        DbStateTestModel::query()->first();

        $dbColumns = CheckDiffHelpers::buildDbColumns($this->table);

        $this->assertSame('json', $dbColumns['json_payload']['Type'], 'json_payload should be normalized to json');
        $this->assertSame('tinyint(1)', $dbColumns['is_active']['Type']);
        $this->assertSame('timestamp', $dbColumns['flagged_at']['Type']);
    }

}
