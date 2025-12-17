<?php

namespace InovXapp\DBState\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InovXapp\DBState\Support\Internal\DefaultHelper as H;
use InovXapp\DBState\Support\Services\ImportDbHelpers;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;

/*
 |--------------------------------------------------------------------------
 | FUTURE NOTE: Possible mapping extensions (.dbstate.php)
 |--------------------------------------------------------------------------
 | - Add additional types: decimal/float/double, enum, set, binary, uuid, etc.
 | - Include collation/charset/comment if needed.
 | - Support default expressions (CURRENT_TIMESTAMP, JSON_EXTRACT, etc.).
 | - Handle multi-column indexes and composite uniques (out of current scope).
 |
 | TODO (support "primary"):
 | - When COLUMN_KEY = 'PRI' and the column is not an auto-increment id,
 |   add the 'primary' flag in the spec: ['integer', 'primary'].
 | - For composite primary keys, query information_schema.KEY_COLUMN_USAGE
 |   or STATISTICS to get the ordered column list and serialize it
 |   (for example via a meta file or DesiredTableStateMeta['primary' => ['c1','c2']]).
 | - Decide the final composite format.
 */

/**
 * Service: generates .dbstate.php files from the current database schema.
 */
class ImportDbService
{
    private Command $io;

    /**
     * @param Command $io Console I/O helper for user interactions
     */
    public function __construct(Command $io)
    {
        $this->io = $io;
    }
    /**
     * The name and signature of the console command.
     *
     * @var string
     */

    // Formerly artisan command `db-sync2:importdb`

    /**
     * The console command description.
     *
     * @var string
     */
    // Description: Import DB schema to the .dbstate.php format (generates the files)

    /**
     * Execute the console command.
     */
    /**
     * Interactive execution: list tables, confirm, and generate .dbstate.php files.
     * @return void
     */
    public function run(): void
    {
        ConsoleUx::heading($this->io, 'Import DB → .dbstate', 'info', '📥');

        // TODO
        // TODO
        // TODO

        // $this->io->line("\nTASK - Describe DB"); //le choix du menu reste donc pas besoin

        $tables = DB::select('SHOW TABLES');

        if (empty($tables)) {
            ConsoleUx::status($this->io, '🟥', 'No table found in the database.', 'error');
            return;
        }

        // Column name changes depending on the database name
        $database = DB::getDatabaseName();
        $key = 'Tables_in_' . $database;

        $tableCollection = collect($tables)->pluck($key);
        $tableNames = $tableCollection->all();
        $packageTables = [];
        $managedTables = [];
        foreach ($tableNames as $tableName) {
            if (H::isExcludedTable($tableName)) {
                $packageTables[] = $tableName;
            } else {
                $managedTables[] = $tableName;
            }
        }

        ConsoleUx::status($this->io, '📋', "Tables in database '{$database}':", 'info');
        foreach ($tableNames as $tableName) {
            $isPackage = H::isExcludedTable($tableName);
            if ($isPackage) {
                ConsoleUx::bullet($this->io, ConsoleUx::badge('📦', $tableName), 'line', '  ');
            } else {
                ConsoleUx::bullet($this->io, $tableName);
            }
        }

        $totalTables = count($tableNames);
        $packageCount = count($packageTables);
        $managedCount = $totalTables - $packageCount;
        ConsoleUx::status($this->io, '🟧', "Total tables to import: {$totalTables} ({$managedCount} main, {$packageCount} package)", 'info');

        $confirmMsg = "➡️  This task will generate .dbstate.php files inside the import folder (and optionally move them into tables). Continue?";
        if (!ConsoleUx::confirm($this->io, $confirmMsg, false)) {
            ConsoleUx::status($this->io, '🟨', 'Import cancelled.', 'warn');
            return;
        }

        ConsoleUx::status($this->io, '⚙️', 'Generating files…', 'info');


        $database = DB::getDatabaseName();

        $columns = DB::table('information_schema.columns')
            ->select('TABLE_NAME', 'COLUMN_NAME', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_KEY', 'EXTRA', 'COLUMN_DEFAULT')
            ->where('table_schema', $database)
            ->orderBy('TABLE_NAME')
            ->orderBy('ORDINAL_POSITION')
            ->get()
            ->groupBy('TABLE_NAME');

        if ($columns->isEmpty()) {
            ConsoleUx::status($this->io, '🟥', "No column found in database '{$database}'.", 'error');
            return;
        }

        // $dateFolder = now()->format('d_m_Y');
        $dateFolder = now()->format('Y_m_d');
        // Output folder for the .dbstate.php format
        $importBase = rtrim((string) ConfigHelper::get('import_dir', DbStatePathHelper::packagePath('database/dbstate/import')), '/');
        $outputPath = $importBase . '/' . $dateFolder;

        File::ensureDirectoryExists($outputPath);
        $specExtension = ConfigHelper::primarySpecExtension();

        foreach ($columns as $table => $cols) {
            $php = "<?php\n\n";
            $php .= "// 1 - TABLE NAME\n";
            $php .= '$TableName = "' . $table . "\";\n\n";
            $php .= "// 2 - DESIRED STATE\n";
            $php .= "\$DesiredTableState = [\n";

            $handledId = false;
            foreach ($cols as $col) {
                $colName = $col->COLUMN_NAME;

                // Map the column to the new format
                $mapped = ImportDbHelpers::mapColumnToDesiredSpec($col);

                // Handle id/bigid shorthand columns
                if (is_string($mapped) && in_array($mapped, ['id', 'bigid'], true)) {
                    if (!$handledId) {
                        $php .= "    'id' => '{$mapped}',\n";
                        $handledId = true;
                    }
                    continue;
                }

                if (is_array($mapped) && !empty($mapped)) {
                    $parts = [];
                    foreach ($mapped as $k => $v) {
                        if (is_int($k)) {
                            $parts[] = ImportDbHelpers::renderValue($v);
                        } else {
                            $valueLiteral = ImportDbHelpers::renderValue($v);
                            $parts[] = "'{$k}' => " . $valueLiteral;
                        }
                    }

                    $php .= "    '" . addslashes($colName) . "' => [" . implode(', ', $parts) . "],\n";
                }
            }

            $php .= "];\n";

            $filename = $table . $specExtension;
            File::put("{$outputPath}/{$filename}", $php);

            $emoji = H::isExcludedTable($table) ? '📦' : '🟢';
            $label = H::isExcludedTable($table) ? "Package file generated for: {$table}" : "File generated for table: {$table}";
            ConsoleUx::status($this->io, $emoji, $label, 'info');
        }

        $outputLabel = CheckDiffHelpers::relativePathLabel($outputPath);
        $tableDir = rtrim((string) ConfigHelper::get('table_spec_dir', DbStatePathHelper::packagePath('database/dbstate/tables')), '/');
        $packageDir = rtrim((string) ConfigHelper::get('package_tables_dir', $tableDir . '/from_packages'), '/');
        $tableLabel = CheckDiffHelpers::relativePathLabel($tableDir);
        $packageLabel = CheckDiffHelpers::relativePathLabel($packageDir);

        ConsoleUx::status($this->io, '📁', "All files were generated in: {$outputLabel}", 'info');
        ConsoleUx::status($this->io, '➡️', "Move them into {$tableLabel} to use them with DBState.", 'info');

        // Optional: offer to move files into the tables folder (with overwrite warning)
        $targetDir = $tableDir;
        \Illuminate\Support\Facades\File::ensureDirectoryExists($targetDir);
        \Illuminate\Support\Facades\File::ensureDirectoryExists($packageDir);

        $importFiles = collect(\Illuminate\Support\Facades\File::allFiles($outputPath) ?? [])
            ->filter(fn($f) => ConfigHelper::fileHasSpecExtension($f->getFilename()))
            ->values()
            ->all();

        if (!empty($importFiles)) {
            $toOverwrite = [];
            foreach ($importFiles as $file) {
                $tableName = $this->extractTableNameFromSpec($file->getPathname());
                $isPackage = $tableName ? H::isExcludedTable($tableName) : false;
                $destDir = $isPackage ? $packageDir : $targetDir;
                $name = $file->getFilename();
                $dest = $destDir . DIRECTORY_SEPARATOR . $name;
                if (\Illuminate\Support\Facades\File::exists($dest)) {
                    $toOverwrite[] = CheckDiffHelpers::relativePathLabel($dest);
                }
            }

            if (!empty($toOverwrite)) {
                ConsoleUx::status($this->io, '🟨', 'The following files already exist and will be overwritten:', 'warn');
                foreach ($toOverwrite as $n) {
                    ConsoleUx::bullet($this->io, $n);
                }
            }

            $confirmMsg = '➡️  Move the files into the tables folder now' . (!empty($toOverwrite) ? ' (this will overwrite ' . count($toOverwrite) . ' file(s))' : '') . '?';
            if (ConsoleUx::confirm($this->io, $confirmMsg, false)) {
                $movedMain = 0;
                $movedPackages = 0;
                $overwritten = 0;
                foreach ($importFiles as $file) {
                    $tableName = $this->extractTableNameFromSpec($file->getPathname());
                    $isPackage = $tableName ? H::isExcludedTable($tableName) : false;
                    $name = $file->getFilename();
                    $destDir = $isPackage ? $packageDir : $targetDir;
                    $dest = $destDir . DIRECTORY_SEPARATOR . $name;
                    if (\Illuminate\Support\Facades\File::exists($dest)) {
                        // Explicit removal to prevent rename issues
                        \Illuminate\Support\Facades\File::delete($dest);
                        $overwritten++;
                    }
                    // Move (deletes the source in import/<date>)
                    \Illuminate\Support\Facades\File::move($file->getPathname(), $dest);
                    $isPackage ? $movedPackages++ : $movedMain++;
                }
                $summary = [];
                if ($movedMain > 0) {
                    $summary[] = "{$movedMain} file(s) moved to {$tableLabel}";
                }
                if ($movedPackages > 0) {
                    $summary[] = "{$movedPackages} file(s) moved to {$packageLabel}";
                }
                $summaryText = implode(' / ', $summary) ?: '0 file moved';
                ConsoleUx::status($this->io, '🟢', "Move complete: {$summaryText} ({$overwritten} overwritten).", 'info');
            }
        }





    }

    /**
     * Try to extract $TableName from a generated spec file.
     */
    private function extractTableNameFromSpec(string $path): ?string
    {
        try {
            $contents = File::get($path);
        } catch (\Throwable $e) {
            return null;
        }
        if (preg_match('/\$TableName\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $contents, $m)) {
            return $m[1];
        }
        $basename = ConfigHelper::stripSpecExtension(basename($path));
        $basename = trim($basename);
        return $basename !== '' ? strtolower($basename) : null;
    }
}
