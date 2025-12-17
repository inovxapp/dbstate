<?php

namespace InovXapp\DBState\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use InovXapp\DBState\Support\Internal\DefaultHelper as H;
use InovXapp\DBState\Internal\ActionsManager as AM;
use InovXapp\DBState\Internal\ActionSyncOrchestrator;
use InovXapp\DBState\Support\Services\ModelCastResolver;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;
use InovXapp\DBState\Concerns\HandlesModelCasts;

/*
 |--------------------------------------------------------------------------
 | FUTURE NOTE: Handling the 'primary' flag in DesiredTableState
 |--------------------------------------------------------------------------
 | TODO (support "primary")
 | - Extend applyDesiredSpec() so it recognizes the 'primary' flag on non-id
 |   columns and applies $tableBlueprint->primary('col').
 | - For composite PKs, consider metadata (ex: DesiredTableStateMeta['primary' => ['c1','c2']])
 |   applied after the columns are created (Schema::table/create).
 | - Adapt Delete/Create/Modify phases to avoid breaking the PK and recreate
 |   it cleanly when needed.
 */
/**
 * Service: compares the DB state with .dbstate.php files and orchestrates synchronization.
 */
class CheckDiffService
{
    use HandlesModelCasts;
    private Command $io;
    private array $jsonCastWarnings = [];
    private bool $compactMode;
    private bool $includePackageTables;
    /** @var array<int,string> */
    private array $skippedPackageTables = [];

    /**
     * @param Command $io I/O console
     */
    public function __construct(Command $io, bool $compactMode = false, bool $includePackageTables = false)
    {
        $this->io = $io;
        $this->compactMode = $compactMode;
        $this->includePackageTables = $includePackageTables;
    }

    /**
     * The name and signature of the console command.
     *
     * @var string
     */


    // Formerly artisan command `db-sync2:checkdiff`

    /**
     * The console command description.
     *
     * @var string
     */
    // Description: Check diff for all .dbstate.php, then optionally synchronise selected tables (global)

    /**
     * Execute the console command (global diff then sync).
     */
    /**
     * Main execution: run the global diff then offer synchronization.
     * @return int CLI return code
     */
    public function run(): int
    {
        // Mode global: d'abord check diff, puis confirmation pour synchroniser
        return $this->runGlobalSyncFlow();
    }


    /**
     * Compare every known table and build the actions to apply.
     * @return int CLI code
     */
    private function runGlobalSyncFlow()
    {
        ConsoleUx::heading(
            $this->io,
            $this->compactMode ? 'Compact diff analysis' : 'Diff analysis',
            'info',
            '🔍'
        );
        ConsoleUx::spacer($this->io);

        $specFiles = $this->collectSpecFiles();
        if (empty($specFiles)) {
            ConsoleUx::status($this->io, '🟥', 'No .dbstate.php file found.', 'error');
            return Command::SUCCESS;
        }

        if ($this->shouldAbortForMissingImports($specFiles)) {
            return Command::SUCCESS;
        }

        $impacted = [];
        $packageImpacted = [];
        $pendingActions = [];
        $desiredTableCols = [];
        $desiredTableSpec = [];
        $okCount = 0;
        foreach ($specFiles as $spec) {
            $file = $spec['file'];
            $fromPackageShelf = (bool) ($spec['is_package'] ?? false);
            unset($TableName, $DesiredTableState);
            require $file->getPathname();
            $fileTable = ConfigHelper::stripSpecExtension($file->getFilename());
            $tableName = $TableName ?? $fileTable;
            if (!isset($DesiredTableState) || !is_array($DesiredTableState)) { continue; }
            $desiredTableCols[$tableName] = array_keys($DesiredTableState);
            $desiredTableSpec[$tableName] = $DesiredTableState;
            $this->warnMissingJsonCasts($tableName, $DesiredTableState, $file->getFilename());
            $isPackageTable = $fromPackageShelf || H::isExcludedTable($tableName);
            $tableLabel = $this->formatTableLabel($tableName, $isPackageTable);

            if ($isPackageTable && !$this->includePackageTables) {
                $this->skippedPackageTables[] = $tableName;
                continue;
            }

            // Fetch DB columns and note if the table already exists
            $tableExists = Schema::hasTable($tableName);
            $dbColumns = $tableExists ? CheckDiffHelpers::buildDbColumns($tableName) : [];
            $expected  = CheckDiffHelpers::mapDesiredToExpectedForSync($DesiredTableState);

            $missing = array_diff_key($expected, $dbColumns); // expected but missing
            $extra   = array_diff_key($dbColumns, $expected); // present but not expected

            $renamePairs = [];
            foreach ($missing as $missName => $missAttr) {
                $best = null; $bestScore = -1;
                foreach ($extra as $extraName => $extraAttr) {
                    $score = H::columnSimilarityForSync($missAttr, $extraAttr);
                    if ($score > $bestScore) { $best = $extraName; $bestScore = $score; }
                }
                if ($best !== null && $bestScore >= 1) {
                    $renamePairs[$best] = $missName;
                    unset($extra[$best]);
                    unset($missing[$missName]);
                }
            }

            if (!$tableExists) {
                ConsoleUx::status($this->io, '🟥', "{$tableLabel}: table missing (creation required)", 'warn');
                if ($isPackageTable) {
                    $packageImpacted[] = $tableName;
                } else {
                    $impacted[] = $tableName;
                }
                continue;
            }

            $modified = [];
            foreach ($expected as $colName => $expectedAttr) {
                if (!array_key_exists($colName, $dbColumns)) {
                    continue;
                }
                $diff = CheckDiffHelpers::diffColumnAttributes($expectedAttr, $dbColumns[$colName]);
                if (!empty($diff)) {
                    $modified[$colName] = $diff;
                }
            }

            if (empty($missing) && empty($extra) && empty($modified)) {
                $okCount++;
            } else {
                ConsoleUx::status($this->io, '🟧', "{$tableLabel}: differences detected", 'warn');
                if ($this->compactMode) {
                    if (!empty($renamePairs)) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟨', count($renamePairs) . ' suggested rename(s)'));
                    }
                    if (!empty($missing)) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟥', count($missing) . ' missing column(s)'));
                    }
                    if (!empty($extra)) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟦', count($extra) . ' extra column(s)'));
                    }
                    if (!empty($modified)) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟧', count($modified) . ' column(s) to modify'));
                    }
                } else {
                    foreach ($renamePairs as $old => $new) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟨', "Rename column {$old} -> {$new}"));
                    }
                    foreach ($missing as $name => $_) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟥', "Missing column: {$name}"));
                    }
                    foreach ($extra as $name => $_) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟦', "Extra column: {$name}"));
                    }
                    foreach ($modified as $name => $diffAttr) {
                        ConsoleUx::bullet($this->io, ConsoleUx::badge('🟧', "Column to adjust: {$name}"));
                        foreach ($diffAttr as $attr => $values) {
                            $expectedVal = $values['expected'];
                            $actualVal = $values['actual'];
                            ConsoleUx::bullet($this->io, "{$attr}: expected={$expectedVal}, actual={$actualVal}", 'line', '     • ');
                        }
                    }
                }
                if ($isPackageTable) {
                    $packageImpacted[] = $tableName;
                    ConsoleUx::bullet($this->io, ConsoleUx::badge('📦', 'Package table — no action generated.'));
                } else {
                    $impacted[] = $tableName;
                    foreach ($renamePairs as $old => $new) {
                        $pendingActions[] = ['RenameColumn', $tableName, $old, $new];
                    }
                    foreach (array_keys($missing) as $col) {
                        if (array_key_exists($col, $DesiredTableState)) {
                            $pendingActions[] = ['AddColumn', $tableName, $col, $DesiredTableState[$col]];
                        }
                    }
                    foreach (array_keys($extra) as $col) {
                        $pendingActions[] = ['DeleteColumn', $tableName, $col];
                    }
                    foreach ($modified as $col => $diffAttr) {
                        if (!array_key_exists($col, $DesiredTableState)) {
                            continue;
                        }
                        $pendingActions[] = ['ModifyColumn', $tableName, $col, $DesiredTableState[$col], $diffAttr];
                    }
                }
            }
        }



        // 2 - Tables DB en trop / manquantes vs fichiers
        $database = DB::getDatabaseName();
        $key = 'Tables_in_' . $database;
        $tables = collect(DB::select('SHOW TABLES'))->pluck($key)->values()->all();
        $dbsyncTables = array_keys($desiredTableCols);
        $extraTables = array_values(array_diff($tables, $dbsyncTables));
        $missingTables = array_values(array_diff($dbsyncTables, $tables));
        ConsoleUx::spacer($this->io);
        if (!empty($extraTables)) {
            ConsoleUx::status($this->io, '🟥', "DB tables without a .dbstate file (delete them in DB or add the spec file): \nIf the tables come from packages, declare them via AuditModels in the main menu to avoid false positives—they will be written into the from_packages folder.", 'warn');
            foreach ($extraTables as $t) {
                // $emoji = H::isExcludedTable($t) ? '📦' : '•'; // emojie incomprehensibleet donc inutile donc  soit on separe dans section diff soit on separe pas
                $emoji = '';
                ConsoleUx::bullet($this->io, ConsoleUx::badge($emoji, $t));
            }
        } else { ConsoleUx::status($this->io, '🟩', 'No extra DB tables detected.', 'info'); }
        ConsoleUx::spacer($this->io);
        if (!empty($missingTables)) {
            ConsoleUx::status($this->io, '🟥', 'Tables expected by DBState but missing in the database:', 'warn');
            foreach ($missingTables as $t) {
                $emoji = H::isExcludedTable($t) ? '📦' : '•';
                ConsoleUx::bullet($this->io, ConsoleUx::badge($emoji, $t));
            }
        } else { ConsoleUx::status($this->io, '🟩', 'All DBState tables exist in the database.', 'info'); }

        // Suggestions renommage tables
        $managedExtraTables = array_values(array_filter($extraTables, fn($t) => !H::isExcludedTable($t)));
        $managedMissingTables = array_values(array_filter($missingTables, fn($t) => !H::isExcludedTable($t)));
        if (!empty($managedExtraTables) && !empty($managedMissingTables)) {
            ConsoleUx::status($this->io, '🔎', 'Suggested table renames:', 'info');
            $suggested = H::suggestTableRenamesGlobal($managedExtraTables, $managedMissingTables, $desiredTableCols);
            if (empty($suggested)) { ConsoleUx::bullet($this->io, 'No obvious rename.'); }
            else {
                foreach ($suggested as [$old,$new,$score]) {
                    $pct = number_format($score*100,0);
                    ConsoleUx::bullet($this->io, "{$old} -> {$new} ({$pct}%)");
                    $pendingActions[] = ['RenameTable', $old, $new];
                }
            }
        }

        // Extra tables that were not paired -> DeleteTable
        if (!empty($managedExtraTables)) {
            if (isset($suggested) && !empty($suggested)) {
                $renamedOlds = array_map(fn($x) => $x[0], $suggested);
                $remaining = array_values(array_diff($managedExtraTables, $renamedOlds));
            } else {
                $remaining = $managedExtraTables;
            }
            foreach ($remaining as $t) {
                $pendingActions[] = ['DeleteTable', $t];
            }
        }

        if (!empty($managedMissingTables)) {
            foreach ($managedMissingTables as $t) {
                $spec = $desiredTableSpec[$t] ?? [];
                $pendingActions[] = ['CreateTable', $t, $spec];
            }
        }

        ConsoleUx::spacer($this->io);
        if ($okCount > 0) {
            ConsoleUx::status($this->io, '🟩', "Total tables aligned: {$okCount}", 'info');
        }

        ConsoleUx::spacer($this->io);
        $packageBadgeCount = $this->includePackageTables
            ? (count($packageImpacted) . ' tracked package table(s)')
            : (count($this->skippedPackageTables) . ' package table(s) skipped');

        ConsoleUx::summary($this->io, [
            ConsoleUx::badge('🟩', "{$okCount} aligned table(s)"),
            ConsoleUx::badge('🟧', count($impacted) . ' table(s) to adjust in DB'),
            ConsoleUx::badge('🟧', count($missingTables) . ' table(s) missing in DB'),
            ConsoleUx::badge('🟥', count($extraTables) . ' extra table(s) in DB'),
            ConsoleUx::badge('📦', $packageBadgeCount),
        ]);

        if (empty($impacted) && empty($extraTables) && empty($missingTables)) {
            ConsoleUx::status($this->io, '🟩', 'Everything is already synchronized.', 'info');
            return Command::SUCCESS;
        }

        ConsoleUx::spacer($this->io);
        ConsoleUx::spacer($this->io);
        ConsoleUx::heading(
            $this->io,
            'Proposed actions',
            'info',
        );


        // Centralized orchestration: write locally + auto-apply when enabled
        (new ActionSyncOrchestrator())->handlePending($this->io, $pendingActions);

        // REDUNDANT WITH THE BLOCK BELOW
        // ConsoleUx::spacer($this->io);
        // if (!empty($impacted)) {
        //     ConsoleUx::status($this->io, '🟧', 'Impacted tables detected:', 'warn');
        //     foreach ($impacted as $t) { ConsoleUx::bullet($this->io, $t); }
        // }

        $castRecommendations = $this->collectCastRecommendations($pendingActions);

        if (empty($pendingActions)) {
            ConsoleUx::status($this->io, '🟨', 'No automatic action can be planned. Adjust manually if needed.', 'warn');
            $this->handleModelCastRecommendations($castRecommendations);
            return Command::SUCCESS;
        }


        // ConsoleUx::spacer($this->io);
        // ConsoleUx::status($this->io, '🗂️', 'Proposed actions:', 'info');
        foreach ($pendingActions as $action) {
            ConsoleUx::bullet($this->io, CheckDiffHelpers::describePendingAction($action));
        }

        $actionsDir = AM::dir();
        $dirLabel = CheckDiffHelpers::relativePathLabel($actionsDir);
        if (!ConsoleUx::confirm($this->io, "➡️  Create action files (migrations) inside {$dirLabel}?", true)) {
            ConsoleUx::status($this->io, '🟨', 'No action file written.', 'warn');
            // No longer needed, we tell users to rely on AuditModels instead
            // $this->handleModelCastRecommendations($castRecommendations);
            return Command::SUCCESS;
        }

        $writtenFiles = CheckDiffHelpers::writePendingActions($pendingActions);
        if (empty($writtenFiles)) {
            ConsoleUx::status($this->io, '🟨', 'No action written (list was empty after normalization).', 'warn');
            $this->handleModelCastRecommendations($castRecommendations);
            return Command::SUCCESS;
        }

        ConsoleUx::status($this->io, '🟢', 'Action files created:', 'info');
        foreach ($writtenFiles as $file) {
            ConsoleUx::bullet($this->io, $file);
        }

        // No longer needed, we tell users to rely on AuditModels instead
        // $this->handleModelCastRecommendations($castRecommendations);

        return Command::SUCCESS;
    }

    /**
     * @param array<int,array{file:\SplFileInfo,is_package:bool}> $specFiles
     */
    private function shouldAbortForMissingImports(array $specFiles): bool
    {
        if (count($specFiles) !== 1) {
            return false;
        }
        $fileInfo = $specFiles[0]['file'] ?? null;
        if (!$fileInfo instanceof \SplFileInfo) {
            return false;
        }
        $actionsSpec = strtolower((string) ConfigHelper::get('table_spec_file', 'dbstate_actions.dbstate.php'));
        if (strtolower($fileInfo->getFilename()) !== $actionsSpec) {
            return false;
        }
        $tables = DB::select('SHOW TABLES');
        if (count($tables) <= 1) {
            return false;
        }
        ConsoleUx::status(
            $this->io,
            '🟨',
            "Only {$fileInfo->getFilename()} exists in your DBState files while the database already contains several tables. Run 'ImportMyDB' first (option 4/7) to import your existing tables, then run CheckDiff again.",
            'warn'
        );
        ConsoleUx::bullet(
            $this->io,
            "In `php artisan dbstate`, choose 4/7 - ImportMyDB - Create all DBState table from your DB."
        );
        return true;
    }

    /**
     * Warn when a column is declared as JSON but the Eloquent model lacks a matching cast.
     * This prevents longtext vs json false positives during diffing.
     *
     * @param string $table
     * @param array<string,mixed> $DesiredTableState
     * @param string $filename
     */
    private function warnMissingJsonCasts(string $table, array $DesiredTableState, string $filename): void
    {
        foreach ($DesiredTableState as $column => $spec) {
            if (!$this->specDeclaresJson($spec)) {
                continue;
            }
            if (ModelCastResolver::columnIsJsonCast($table, (string)$column)) {
                continue;
            }
            $key = strtolower($table . '.' . $column);
            if (isset($this->jsonCastWarnings[$key])) {
                continue;
            }
            $this->jsonCastWarnings[$key] = true;
            ConsoleUx::status(
                $this->io,
                '🟨',
                "{$table}:\ncolumn {$column} is declared as 'json' in {$filename} but no JSON cast was found on the model (protected \$casts = ['{$column}' => 'array'];).\nAdd the matching entry to \$casts to avoid longtext vs json false positives. (Add it manually or via AuditModels from the main menu.)",
                'warn'
            );
        }
    }

    /**
     * Detecte si la spec DesiredTableState mentionne un type json.
     * @param mixed $spec
     */
    private function specDeclaresJson($spec): bool
    {
        if (is_string($spec)) {
            return strtolower($spec) === 'json';
        }
        if (!is_array($spec)) {
            return false;
        }
        foreach ($spec as $k => $v) {
            if (is_string($k) && strtolower($k) === 'json') {
                return true;
            }
            if (is_int($k) && is_string($v) && strtolower($v) === 'json') {
                return true;
            }
        }
        return false;
    }

    /**
     * Collect recommendations for creating/updating models based on planned actions.
     * @param array<int,array> $pendingActions
     * @return array<string,array>
     */
    private function collectCastRecommendations(array $pendingActions): array
    {
        $recs = [];
        foreach ($pendingActions as $action) {
            $type = $action[0] ?? null;
            if (!is_string($type)) {
                continue;
            }
            switch ($type) {
                case 'CreateTable':
                    $table = $action[1] ?? null;
                    $spec = $action[2] ?? null;
                    if (!is_string($table) || !is_array($spec)) {
                        continue 2;
                    }
                    if (!isset($recs[$table])) {
                        $recs[$table] = $this->initCastRecommendation();
                    }
                    $recs[$table]['create_model'] = true;
                    $this->accumulateCastNeeds($recs[$table], $spec);
                    break;
                case 'AddColumn':
                case 'ModifyColumn':
                    $table = $action[1] ?? null;
                    $column = $action[2] ?? null;
                    $spec = $action[3] ?? null;
                    if (!is_string($table) || !is_string($column) || $spec === null) {
                        continue 2;
                    }
                    if (!isset($recs[$table])) {
                        $recs[$table] = $this->initCastRecommendation();
                    }
                    $this->accumulateCastNeeds($recs[$table], [$column => $spec]);
                    break;
            }
        }

        return array_filter($recs, function ($info) {
            return ($info['create_model'] ?? false)
                || !empty($info['json'])
                || !empty($info['boolean'])
                || !empty($info['timestamp']);
        });
    }

    /**
     * @return array{create_model:bool,json:array,boolean:array,timestamp:array}
     */
    private function initCastRecommendation(): array
    {
        return [
            'create_model' => false,
            'json' => [],
            'boolean' => [],
            'timestamp' => [],
        ];
    }

    /**
     * @param array{json:array,boolean:array,timestamp:array} $bucket
     * @param array<string,mixed> $tableSpec
     */
    private function accumulateCastNeeds(array &$bucket, array $tableSpec): void
    {
        foreach ($tableSpec as $column => $spec) {
            if (!is_string($column)) {
                continue;
            }
            $columnLower = strtolower($column);
            if ($this->specDeclaresJson($spec)) {
                $this->pushUnique($bucket['json'], $columnLower);
            }
            if ($this->specDeclaresBoolean($spec)) {
                $this->pushUnique($bucket['boolean'], $columnLower);
            }
            if ($this->specDeclaresTimestamp($spec) && !in_array($columnLower, ['created_at', 'updated_at'], true)) {
                $this->pushUnique($bucket['timestamp'], $columnLower);
            }
        }
    }

    private function pushUnique(array &$list, string $value): void
    {
        if (!in_array($value, $list, true)) {
            $list[] = $value;
        }
    }

    /**
     * @return array<int,array{file:\SplFileInfo,is_package:bool}>
     */
    private function collectSpecFiles(): array
    {
        $tableDir = (string) ConfigHelper::get(
            'table_spec_dir',
            DbStatePathHelper::packagePath('database/dbstate/tables')
        );
        $packageDir = (string) ConfigHelper::get(
            'package_tables_dir',
            $tableDir . '/from_packages'
        );
        $sources = [
            ['dir' => $tableDir, 'is_package' => false],
            ['dir' => $packageDir, 'is_package' => true],
        ];

        $files = [];
        foreach ($sources as $source) {
            $dir = rtrim((string) ($source['dir'] ?? ''), '/');
            if ($dir === '' || !File::isDirectory($dir)) {
                continue;
            }
            foreach (File::files($dir) as $file) {
                if (!ConfigHelper::fileHasSpecExtension($file->getFilename())) {
                    continue;
                }
                $files[] = ['file' => $file, 'is_package' => (bool) $source['is_package']];
            }
        }

        if (!empty($files)) {
            return $files;
        }

        $fallback = [];
        if (File::isDirectory(__DIR__)) {
            foreach (File::files(__DIR__) as $file) {
                if (ConfigHelper::fileHasSpecExtension($file->getFilename())) {
                    $fallback[] = ['file' => $file, 'is_package' => false];
                }
            }
        }
        return $fallback;
    }

    private function formatTableLabel(string $tableName, bool $isPackage): string
    {
        return $isPackage ? "{$tableName} (package)" : $tableName;
    }

}
