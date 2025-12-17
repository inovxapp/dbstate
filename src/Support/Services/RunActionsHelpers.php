<?php

namespace InovXapp\DBState\Support\Services;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use InovXapp\DBState\Support\Internal\DesiredSpecApplier;
use InovXapp\DBState\Internal\ConsoleUx;

/**
 * Helpers used to apply dbstate actions to schemas.
 */
class RunActionsHelpers
{
    /**
     * Sequentially apply a list of actions to the schema.
     * @param Command $io
     * @param array<int,array> $actions
     */
    public static function applyActions(Command $io, array $actions): void
    {
        foreach ($actions as $action) {
            $type = $action[0] ?? null;
            if (!$type) {
                continue;
            }

            switch ($type) {
                case 'CreateTable':
                    self::createTable($io, $action);
                    break;
                case 'DeleteTable':
                    self::deleteTable($io, $action);
                    break;
                case 'RenameTable':
                    self::renameTable($io, $action);
                    break;
                case 'AddColumn':
                    self::addColumn($io, $action);
                    break;
                case 'DeleteColumn':
                    self::deleteColumn($io, $action);
                    break;
                case 'RenameColumn':
                    self::renameColumn($io, $action);
                    break;
                case 'ModifyColumn':
                    self::modifyColumn($io, $action);
                    break;
                default:
                    ConsoleUx::bullet($io, ConsoleUx::badge('🟨', 'Action skipped (unsupported type): ' . $type), 'warn');
            }
        }
    }

    private static function createTable(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        $spec = $action[2] ?? null;
        if (!$table || !is_array($spec)) {
            ConsoleUx::bullet($io, ConsoleUx::badge('🟨', 'CreateTable skipped (invalid specification)'), 'warn');
            return;
        }
        if (Schema::hasTable($table)) {
            ConsoleUx::bullet($io, ConsoleUx::badge('🟨', "CreateTable {$table} (already exists, skipped)"), 'warn');
            return;
        }
        Schema::create($table, function ($tableBlueprint) use ($spec, $io) {
            foreach ($spec as $column => $colSpec) {
                DesiredSpecApplier::applyDesiredSpec($io, $tableBlueprint, (string) $column, $colSpec);
            }
        });
        ConsoleUx::bullet($io, ConsoleUx::badge('🟩', "CreateTable {$table}"));
    }

    private static function deleteTable(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        if ($table && Schema::hasTable($table)) {
            Schema::dropIfExists($table);
        }
        ConsoleUx::bullet($io, ConsoleUx::badge('🟥', "DeleteTable {$table}"));
    }

    private static function renameTable(Command $io, array $action): void
    {
        $old = $action[1] ?? null;
        $new = $action[2] ?? null;
        if ($old && $new && Schema::hasTable($old)) {
            Schema::rename($old, $new);
        }
        ConsoleUx::bullet($io, ConsoleUx::badge('🟨', "RenameTable {$old} -> {$new}"));
    }

    private static function addColumn(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        $col = $action[2] ?? null;
        $spec = $action[3] ?? null;
        if (!$table || !$col || !is_array($spec)) {
            ConsoleUx::bullet($io, ConsoleUx::badge('🟨', 'AddColumn skipped (invalid specification)'), 'warn');
            return;
        }

        if (!Schema::hasColumn($table, $col)) {
            Schema::table($table, function ($tableBlueprint) use ($col, $spec, $io) {
                DesiredSpecApplier::applyDesiredSpec($io, $tableBlueprint, (string) $col, $spec);
            });
        }
        ConsoleUx::bullet($io, ConsoleUx::badge('🟩', "AddColumn {$table}.{$col}"));
    }

    private static function deleteColumn(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        $col = $action[2] ?? null;
        if ($table && $col && Schema::hasColumn($table, $col)) {
            Schema::table($table, function ($tableBlueprint) use ($col) {
                $tableBlueprint->dropColumn($col);
            });
        }
        ConsoleUx::bullet($io, ConsoleUx::badge('🟥', "DeleteColumn {$table}.{$col}"));
    }

    private static function renameColumn(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        $old = $action[2] ?? null;
        $new = $action[3] ?? null;
        if ($table && $old && $new && Schema::hasColumn($table, $old)) {
            Schema::table($table, function ($tableBlueprint) use ($old, $new) {
                $tableBlueprint->renameColumn($old, $new);
            });
        }
        ConsoleUx::bullet($io, ConsoleUx::badge('🟨', "RenameColumn {$table}.{$old} -> {$new}"));
    }

    private static function modifyColumn(Command $io, array $action): void
    {
        $table = $action[1] ?? null;
        $col = $action[2] ?? null;
        $spec = $action[3] ?? null;
        $diff = $action[4] ?? [];

        if (!$table || !$col) {
            ConsoleUx::bullet($io, ConsoleUx::badge('🟨', 'ModifyColumn skipped (missing parameters)'), 'warn');
            return;
        }

        if (!Schema::hasColumn($table, $col)) {
            ConsoleUx::bullet($io, ConsoleUx::badge('🟨', "ModifyColumn {$table}.{$col} skipped (column missing)"), 'warn');
            return;
        }

        $usedFallback = false;
        try {
            Schema::table($table, function ($tableBlueprint) use ($spec, $col, $io) {
                DesiredSpecApplier::applyDesiredSpec($io, $tableBlueprint, (string) $col, $spec, true);
            });
        } catch (\Throwable $e) {
            ConsoleUx::status($io, '🟨', "ModifyColumn {$table}.{$col} via the Schema builder failed ({$e->getMessage()}) — falling back to raw SQL", 'warn');
            self::applyModifyColumnFallback($table, (string) $col, $spec);
            $usedFallback = true;
        }

        $suffix = $usedFallback ? ' (fallback)' : '';
        ConsoleUx::bullet($io, ConsoleUx::badge('🟧', "ModifyColumn {$table}.{$col}{$suffix}"));
        if (is_array($diff) && !empty($diff)) {
            foreach ($diff as $attr => $values) {
                if (!is_array($values)) {
                    continue;
                }
                $expected = $values['expected'] ?? null;
                $actual = $values['actual'] ?? null;
                ConsoleUx::bullet($io, "{$attr}: {$actual} -> {$expected}", 'line', '     • ');
            }
        }
    }

    /**
     * Fallback raw SQL modifier when Blueprint change() cannot be used (missing DBAL, etc.).
     * @param string $table
     * @param string $column
     * @param array|string|null $spec
     */
    private static function applyModifyColumnFallback(string $table, string $column, $spec): void
    {
        if (!is_array($spec)) {
            throw new \RuntimeException("Missing .dbstate definition for {$table}.{$column}");
        }

        $expectedMap = CheckDiffHelpers::mapDesiredToExpectedForSync([$column => $spec]);
        $expected = $expectedMap[$column] ?? null;
        if (!$expected) {
            throw new \RuntimeException("Unable to derive the expected definition for {$table}.{$column}");
        }

        $hasDefault = array_key_exists('default', $spec);
        $sql = self::buildModifyColumnSql($table, $column, $expected, $hasDefault);
        $needsZeroDateRelax = self::tableHasZeroDateDefaults($table);
        self::executeAlterWithOptionalSqlModeRelax($sql, $needsZeroDateRelax);
    }

    /**
     * Build an ALTER TABLE ... MODIFY ... statement from the expected spec.
     * @param array{Type:string,Null:string,Default:mixed,Extra:string} $expected
     */
    private static function buildModifyColumnSql(string $table, string $column, array $expected, bool $hasDefault): string
    {
        $type = $expected['Type'] ?? null;
        if (!$type) {
            throw new \RuntimeException("Missing type for {$table}.{$column}");
        }

        $nullSql = (isset($expected['Null']) && strtoupper((string)$expected['Null']) === 'YES') ? 'NULL' : 'NOT NULL';

        $defaultSql = '';
        if ($hasDefault) {
            $defaultSql = ' DEFAULT ' . self::formatDefaultForSql($expected['Default'] ?? null);
        }

        $extra = trim((string)($expected['Extra'] ?? ''));
        $extraSql = $extra !== '' ? ' ' . strtoupper($extra) : '';

        $tableEsc = str_replace('`', '``', $table);
        $columnEsc = str_replace('`', '``', $column);

        return sprintf(
            'ALTER TABLE `%s` MODIFY `%s` %s %s%s%s',
            $tableEsc,
            $columnEsc,
            $type,
            $nullSql,
            $defaultSql,
            $extraSql
        );
    }

    /**
     * Convert a PHP value into an SQL literal for DEFAULT.
     * @param mixed $value
     */
    private static function formatDefaultForSql($value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($value instanceof \Illuminate\Database\Query\Expression) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $str = (string) $value;
        $lower = strtolower($str);
        $knownExpressions = ['current_timestamp', 'current_timestamp()', 'now()', 'now'];
        if (in_array($lower, $knownExpressions, true)) {
            return strtoupper(str_contains($lower, '()') ? 'CURRENT_TIMESTAMP()' : 'CURRENT_TIMESTAMP');
        }
        return "'" . str_replace("'", "''", $str) . "'";
    }

    /**
     * Detect whether the table has default '0000-00-00 …' values requiring NO_ZERO_DATE relaxation.
     */
    private static function tableHasZeroDateDefaults(string $table): bool
    {
        $tableEsc = str_replace('`', '``', $table);
        $columns = DB::select("SHOW COLUMNS FROM `{$tableEsc}`");
        foreach ($columns as $col) {
            $default = $col->Default ?? null;
            if (is_string($default) && str_contains($default, '0000-00-00')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Execute ALTER TABLE while temporarily relaxing NO_ZERO_DATE/NO_ZERO_IN_DATE when necessary.
     */
    private static function executeAlterWithOptionalSqlModeRelax(string $sql, bool $relaxZeroDateModes): void
    {
        if (!$relaxZeroDateModes) {
            DB::statement($sql);
            return;
        }

        $modeRow = DB::selectOne('SELECT @@SESSION.sql_mode AS mode');
        $current = is_object($modeRow) ? ($modeRow->mode ?? '') : ((is_array($modeRow) && isset($modeRow['mode'])) ? (string)$modeRow['mode'] : '');
        $modes = array_values(array_filter(array_map('trim', explode(',', $current))));
        $filtered = array_filter($modes, function ($mode) {
            $lower = strtolower($mode);
            return $lower !== 'no_zero_date' && $lower !== 'no_zero_in_date';
        });
        $newMode = implode(',', $filtered);

        DB::statement("SET SESSION sql_mode = ?", [$newMode]);
        try {
            DB::statement($sql);
        } finally {
            DB::statement("SET SESSION sql_mode = ?", [$current]);
        }
    }
}
