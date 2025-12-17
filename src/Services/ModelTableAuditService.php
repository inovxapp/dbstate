<?php

namespace InovXapp\DBState\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use InovXapp\DBState\Support\Services\ModelCastResolver;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;
use InovXapp\DBState\Concerns\HandlesModelCasts;

/**
 * Service: identify DB tables without Laravel models and offer to register them.
 */
class ModelTableAuditService
{
    use HandlesModelCasts;

    private Command $io;

    public function __construct(Command $io)
    {
        $this->io = $io;
    }

    public function run(): int
    {
        ConsoleUx::heading($this->io, '1/2 - Audit tables ↔ models', 'info', '🧮');
        $tables = $this->fetchDatabaseTables();
        if (empty($tables)) {
            ConsoleUx::status($this->io, '🟥', 'Unable to fetch the table list.', 'error');
            $this->auditModelCasts();
            return Command::SUCCESS;
        }

        $modelTables = $this->collectModelTableNames();
        $excluded = $this->buildExcludedTables();

        $missing = [];
        foreach ($tables as $table) {
            $lower = strtolower($table);
            if (in_array($lower, $modelTables, true)) {
                continue;
            }
            if (in_array($lower, $excluded, true)) {
                continue;
            }
            $missing[] = $table;
        }

        if (empty($missing)) {
            ConsoleUx::status($this->io, '🟩', 'Every visible table already has a model or is excluded.', 'info');
            $this->auditModelCasts();
            return Command::SUCCESS;
        }

        ConsoleUx::status($this->io, '🟨', 'Tables without models detected:', 'warn');
        foreach ($missing as $table) {
            ConsoleUx::bullet($this->io, $table);
        }

        $question = "➡️  Do these tables come from a package (and need to be declared)?";
        if (!ConsoleUx::confirm($this->io, $question, true)) {
            ConsoleUx::status($this->io, '🟨', 'Audit interrupted. No table updated.', 'warn');
            $this->auditModelCasts();
            return Command::SUCCESS;
        }

        $packageTables = [];
        foreach ($missing as $table) {
            $question = "➡️  Does the '{$table}' table come from a package (declare it)?";
            if (ConsoleUx::confirm($this->io, $question, false)) {
                $packageTables[] = $table;
                $this->moveSpecToPackageShelf($table);
            }
        }

        if (!empty($packageTables)) {
            ConfigHelper::addExcludedTables($packageTables);
            ConsoleUx::status($this->io, '🟢', 'Tables added to package tables: ' . implode(', ', $packageTables), 'info');
        } else {
            ConsoleUx::status($this->io, '🟩', 'No additional tables added to the package list.', 'info');
        }

        $this->auditModelCasts();
        return Command::SUCCESS;
    }

    /**
     * @return array<int,string>
     */
    private function fetchDatabaseTables(): array
    {
        try {
            $rows = DB::select('SHOW TABLES');
        } catch (\Throwable $e) {
            ConsoleUx::status($this->io, '🟥', 'Error while retrieving tables: ' . $e->getMessage(), 'error');
            return [];
        }

        $tables = [];
        foreach ($rows as $row) {
            $values = array_values((array) $row);
            if (!empty($values)) {
                $tables[] = (string) $values[0];
            }
        }

        return $tables;
    }

    /**
     * @return array<int,string> Lowercase list of tables that have a model
     */
    private function collectModelTableNames(): array
    {
        return array_map('strtolower', ModelCastResolver::allModelTables());
    }

    /**
     * Return the lowercase list of excluded tables (config + DBState internals).
     * @return array<int,string>
     */
    private function buildExcludedTables(): array
    {
        $configExcluded = ConfigHelper::get('packages_tables', []);
        $actionsTable = ConfigHelper::get('actions_table', 'dbstate_actions');
        $all = array_map('strtolower', (array) $configExcluded);
        $all[] = strtolower((string) $actionsTable);
        return array_values(array_unique($all));
    }

    private function moveSpecToPackageShelf(string $table): void
    {
        $spec = CheckDiffHelpers::resolveSpecFilePath($table);
        if (!$spec || !is_file($spec)) {
            ConsoleUx::status($this->io, '🟨', "No .dbstate file found for {$table}.", 'warn');
            return;
        }

        $destDir = rtrim((string) ConfigHelper::get('package_tables_dir', DbStatePathHelper::packagePath('database/dbstate/tables/from_packages')), '/');
        File::ensureDirectoryExists($destDir);
        $destPath = $destDir . '/' . basename($spec);

        if (realpath($spec) === realpath($destPath)) {
            ConsoleUx::bullet($this->io, "File already present in {$destDir}");
            return;
        }

        if (File::exists($destPath)) {
            File::delete($destPath);
        }

        File::move($spec, $destPath);
        ConsoleUx::bullet($this->io, "File moved to {$destPath}");
    }

    private function auditModelCasts(): void
    {
        ConsoleUx::spacer($this->io);
        ConsoleUx::heading($this->io, '2/2 - Audit of $casts', 'info', '🧮');

        $recommendations = $this->collectCastRecommendationsFromSpecs();
        if (empty($recommendations)) {
            ConsoleUx::status($this->io, '🟢', 'No missing Eloquent casts detected.', 'info');
            return;
        }

        $plan = $this->buildCastRecommendationPlan($recommendations);
        if (empty($plan)) {
            ConsoleUx::status($this->io, '🟢', 'No missing Eloquent casts detected.', 'info');
            return;
        }

        $this->displayCastRecommendationSummary($plan);
        $question = "➡️  Continue and apply these updates (You will be asked one by one)";
        if (!ConsoleUx::confirm($this->io, $question, true)) {
            ConsoleUx::status($this->io, '🟡', 'Audit complete. No model updated.', 'info');
            return;
        }
        $this->processCastRecommendationPlan($plan);
    }

    /**
     * @return array<string,array{create_model:bool,json:array,boolean:array,timestamp:array}>
     */
    private function collectCastRecommendationsFromSpecs(): array
    {
        $recommendations = [];
        $modelTables = array_unique($this->collectModelTableNames());
        if (empty($modelTables)) {
            return [];
        }

        foreach ($modelTables as $table) {
            $specData = $this->loadTableSpecDefinition($table);
            if ($specData === null) {
                continue;
            }
            [$resolvedName, $spec] = $specData;
            $modelClass = Str::studly(Str::singular($resolvedName));
            $modelPath = app_path('Models/' . $modelClass . '.php');
            if (!file_exists($modelPath)) {
                continue;
            }

            $info = $this->initCastRecommendation();
            $this->accumulateCastNeeds($info, $spec);
            if (empty($info['json']) && empty($info['boolean']) && empty($info['timestamp'])) {
                continue;
            }
            $recommendations[$resolvedName] = $info;
        }

        return $recommendations;
    }

    /**
     * @return array{0:string,1:array<string,mixed>}|null
     */
    private function loadTableSpecDefinition(string $table): ?array
    {
        $path = CheckDiffHelpers::resolveSpecFilePath($table);
        if (!$path) {
            return null;
        }

        unset($TableName, $DesiredTableState);
        try {
            require $path;
        } catch (\Throwable $e) {
            return null;
        }

        if (!isset($DesiredTableState) || !is_array($DesiredTableState)) {
            return null;
        }

        $resolved = isset($TableName) && is_string($TableName) ? $TableName : $table;
        return [$resolved, $DesiredTableState];
    }

    /**
     * @param array<string,array{model_class:string,model_path:string,needs_model:bool,casts_to_add:array<string,string>,suggested_by_create:bool}> $plan
     */
    private function displayCastRecommendationSummary(array $plan): void
    {
        ConsoleUx::status($this->io, '📝', 'Summary of proposed $casts changes:', 'info');
        foreach ($plan as $table => $info) {
            $castsDesc = $this->describeCasts($info['casts_to_add']);
            if ($info['needs_model']) {
                $reason = $info['suggested_by_create'] ? 'new table detected' : 'model missing';
                $label = "create App\\Models\\{$info['model_class']} ({$reason}; {$castsDesc})";
            } else {
                $label = 'update ' . CheckDiffHelpers::relativePathLabel($info['model_path']) . " ({$castsDesc})";
            }
            ConsoleUx::bullet($this->io, "{$table}: {$label}");
        }
    }
}
