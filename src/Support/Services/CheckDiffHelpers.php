<?php

namespace InovXapp\DBState\Support\Services;

use InovXapp\DBState\Internal\ActionsManager as AM;
use InovXapp\DBState\Support\Internal\DefaultHelper as H;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Utility methods used by CheckDiffService and related workflows.
 */
class CheckDiffHelpers
{
    private const ACTION_ICONS = [
        'RenameColumn' => '🟨',
        'DeleteColumn' => '🟥',
        'RenameTable' => '🟨',
        'AddColumn'    => '🟩',
        'ModifyColumn' => '🟧',
        'DeleteTable'  => '🟥',
        'CreateTable'  => '🟩',
    ];

    /**
     * Format a pending action for display.
     * @param array<int,mixed> $action
     */
    public static function describePendingAction(array $action): string
    {
        $type = $action[0] ?? 'Action';
        $description = match ($type) {
            'RenameColumn' => sprintf('%s: rename column %s -> %s', $action[1] ?? '?', $action[2] ?? '?', $action[3] ?? '?'),
            'DeleteColumn' => sprintf('%s: delete column %s', $action[1] ?? '?', $action[2] ?? '?'),
            'RenameTable'  => sprintf('Rename table %s -> %s', $action[1] ?? '?', $action[2] ?? '?'),
            'AddColumn'    => sprintf('%s: add column %s', $action[1] ?? '?', $action[2] ?? '?'),
            'ModifyColumn' => sprintf('%s: modify column %s', $action[1] ?? '?', $action[2] ?? '?'),
            'DeleteTable'  => sprintf('Delete table %s', $action[1] ?? '?'),
            'CreateTable'  => sprintf('Create table %s', $action[1] ?? '?'),
            default        => $type . ' ' . implode(', ', array_map('strval', array_slice($action, 1))),
        };
        $icon = self::ACTION_ICONS[$type] ?? '▫️';
        return ConsoleUx::badge($icon, $description);
    }

    /**
     * Return a relative label for an absolute path to display the destination.
     */
    public static function relativePathLabel(string $path): string
    {
        $base = base_path();
        if (str_starts_with($path, $base)) {
            $relative = ltrim(substr($path, strlen($base)), DIRECTORY_SEPARATOR);
            return $relative === '' ? '.' : $relative;
        }
        return $path;
    }

    /**
     * Normalize, compress, and write pending actions into versioned files.
     * @param array<int,array> $pendingActions
     * @return string[] Paths to generated files (empty when nothing to write)
     */
    public static function writePendingActions(array $pendingActions): array
    {
        if (empty($pendingActions)) {
            return [];
        }
        $normalized = array_map(static fn($act) => H::normalizeAction((array) $act), $pendingActions);
        $compressed = H::compressRenames($normalized);
        $actions = array_map(static fn($item) => $item['action'], $compressed);
        if (empty($actions)) {
            return [];
        }
        $written = [];
        foreach ($actions as $action) {
            $id = AM::makeId();
            AM::write($id, [$action]);
            $written[] = AM::pathFor($id, [$action]);
        }
        return $written;
    }

    /**
     * Resolve the .dbstate spec file path for a table.
     */
    public static function resolveSpecFilePath(string $table): ?string
    {
        $candidates = [];
        $variants = array_values(array_unique([$table, strtolower($table), ucfirst($table)]));
        $serviceDir = dirname(__DIR__);
        $tableSpecDir = rtrim((string) ConfigHelper::get('table_spec_dir', DbStatePathHelper::packagePath('database/dbstate/tables')), '/');
        $packageDir = rtrim((string) ConfigHelper::get('package_tables_dir', $tableSpecDir . '/from_packages'), '/');
        $extensions = ConfigHelper::specExtensions();

        // 1) Service/Commands fallback (historical)
        foreach ($variants as $name) {
            foreach ($extensions as $ext) {
                $candidates[] = $serviceDir . '/' . $name . $ext;
                $candidates[] = dirname($serviceDir) . '/' . $name . $ext;
            }
        }

        // 2) Table directory from config
        foreach ($variants as $name) {
            foreach ($extensions as $ext) {
                $candidates[] = $tableSpecDir . '/' . $name . $ext;
            }
        }

        foreach ($variants as $name) {
            foreach ($extensions as $ext) {
                $candidates[] = $packageDir . '/' . $name . $ext;
            }
        }

        // 3) Latest import folder
        $importDir = rtrim((string) ConfigHelper::get('import_dir', DbStatePathHelper::packagePath('database/dbstate/import')), '/');
        if (is_dir($importDir)) {
            $dates = array_values(array_filter(scandir($importDir) ?: [], fn($d) => $d !== '.' && $d !== '..'));
            rsort($dates);
            foreach ($dates as $d) {
                foreach ($variants as $name) {
                    foreach ($extensions as $ext) {
                        $path = $importDir . '/' . $d . '/' . $name . $ext;
                        if (file_exists($path)) {
                            $candidates[] = $path;
                            break 3;
                        }
                    }
                }
            }
        }

        foreach ($candidates as $p) {
            if ($p && file_exists($p)) {
                return $p;
            }
        }
        return null;
    }

    /**
     * Map DesiredTableState to a format comparable with MySQL metadata.
     * @param array<string,mixed> $desired
     * @return array<string,array>
     */
    public static function mapDesiredToExpectedForSync(array $desired): array
    {
        $expected = [];
        foreach ($desired as $name => $spec) {
            if (is_string($spec)) {
                $normalized = strtolower($spec);
                if ($normalized === 'id') {
                    $expected[$name] = [
                        'Type' => 'bigint(20) unsigned',
                        'Null' => 'NO',
                        'Key' => 'PRI',
                        'Default' => null,
                        'Extra' => 'auto_increment',
                    ];
                    continue;
                }
                if ($normalized === 'bigid') {
                    $expected[$name] = [
                        'Type' => 'bigint(20)',
                        'Null' => 'NO',
                        'Key' => 'PRI',
                        'Default' => null,
                        'Extra' => 'auto_increment',
                    ];
                    continue;
                }
                if ($normalized === 'foreignid') {
                    $expected[$name] = [
                        'Type' => 'bigint(20) unsigned',
                        'Null' => 'NO',
                        'Key' => '',
                        'Default' => null,
                        'Extra' => '',
                    ];
                    continue;
                }
            }
            if (!is_array($spec) || empty($spec)) {
                continue;
            }
            $known = ['string', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'integer', 'int', 'tinyinteger', 'bigint', 'biginteger', 'foreignid', 'boolean', 'bool', 'json', 'timestamp', 'datetime', 'date', 'time', 'enum', 'set'];
            $type = null;
            $length = null;
            $flags = [];
            $options = [];
            $typeArgs = null;
            foreach ($spec as $k => $v) {
                if (is_string($k)) {
                    $lk = strtolower($k);
                    if (in_array($lk, $known, true)) {
                        $type = $lk;
                        if (is_numeric($v)) {
                            $length = (int) $v;
                        }
                        continue;
                    }
                    $options[$k] = $v;
                } else {
                    $flags[] = $v;
                }
            }
            if ($type === null) {
                $first = array_key_first($spec);
                if ($first !== null && is_string($spec[$first])) {
                    $type = strtolower((string) $spec[$first]);
                    foreach ($spec as $k => $v) {
                        if ($k === $first) {
                            continue;
                        }
                        if (is_int($k)) {
                            $flags[] = $v;
                        } else {
                            $options[$k] = $v;
                        }
                    }
                }
            }
            $flags = array_map(fn($v) => is_string($v) ? strtolower($v) : $v, $flags);
            $mysqlType = match ($type) {
                'string' => 'varchar(' . ($length ?: 255) . ')',
                'char' => 'char(' . ($length ?: 255) . ')',
                'text' => 'text',
                'tinytext' => 'tinytext',
                'mediumtext' => 'mediumtext',
                'longtext' => 'longtext',
                'integer', 'int' => 'int(11)',
                'tinyinteger' => 'tinyint(4)',
                'bigint', 'biginteger' => 'bigint(20)',
                'foreignid' => 'bigint(20) unsigned',
                'boolean', 'bool' => 'tinyint(1)',
                'json' => 'json',
                'timestamp' => 'timestamp',
                'datetime' => 'datetime',
                'date' => 'date',
                'time' => 'time',
                'enum' => self::formatEnumSetDefinition('enum', $typeArgs),
                'set' => self::formatEnumSetDefinition('set', $typeArgs),
                default => (string) $type,
            };
            if (in_array('unsigned', $flags, true) && !str_contains($mysqlType, 'unsigned')) {
                $mysqlType .= ' unsigned';
            }
            $extra = '';
            if (in_array('autoincrement', $flags, true)) {
                $extra = 'auto_increment';
            }
            $expected[$name] = [
                'Type' => $mysqlType,
                'Null' => in_array('nullable', $flags, true) ? 'YES' : 'NO',
                'Key' => in_array('primary', $flags, true) ? 'PRI' : (in_array('unique', $flags, true) ? 'UNI' : (in_array('index', $flags, true) ? 'MUL' : '')),
                'Default' => $options['default'] ?? null,
                'Extra' => $extra,
            ];
        }
        return $expected;
    }

    /**
     * Return mismatching attributes between the expected and DB column.
     * @param array<string,mixed> $expected
     * @param array<string,mixed> $actual
     * @return array<string,array{expected:string,actual:string}>
     */
    public static function diffColumnAttributes(array $expected, array $actual): array
    {
        $keys = ['Type', 'Null', 'Default', 'Extra', 'Key'];
        $diff = [];
        foreach ($keys as $key) {
            $exp = $expected[$key] ?? null;
            $act = $actual[$key] ?? null;
            if (self::normalizeAttrForComparison($key, $exp) === self::normalizeAttrForComparison($key, $act)) {
                continue;
            }
            $diff[$key] = [
                'expected' => self::formatAttrValue($exp),
                'actual' => self::formatAttrValue($act),
            ];
        }
        return $diff;
    }

    /**
     * Normalize an attribute for comparison (case/format insensitive).
     * @param mixed $value
     * @return mixed
     */
    private static function normalizeAttrForComparison(string $key, $value)
    {
        switch ($key) {
            case 'Type':
                return is_string($value) ? H::normalizeTypeForSync($value) : $value;
            case 'Null':
                return strtoupper((string)($value ?? ''));
            case 'Key':
                return strtoupper((string)($value ?? ''));
            case 'Extra':
                return strtolower((string)($value ?? ''));
            case 'Default':
                if ($value === null) {
                    return null;
                }
                if (is_string($value)) {
                    $trim = trim($value);
                    if ($trim === '') {
                        return '';
                    }
                    if (strcasecmp($trim, 'null') === 0) {
                        return null;
                    }
                    $len = strlen($trim);
                    if ($len >= 2) {
                        $first = $trim[0];
                        $last = $trim[$len - 1];
                        if (($first === "'" && $last === "'") || ($first === '"' && $last === '"')) {
                            $trim = substr($trim, 1, -1);
                        }
                    }
                    return $trim;
                }
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }
                if (is_scalar($value)) {
                    return (string) $value;
                }
                return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            default:
                return $value;
        }
    }

    /**
     * Format an attribute for diff display.
     * @param mixed $value
     */
    private static function formatAttrValue($value): string
    {
        return var_export($value, true);
    }

    /**
     * Read MySQL column metadata for comparison.
     * @return array<string,array{Type:string,Null:string,Key:string,Default:mixed,Extra:string}>
     */
    public static function buildDbColumns(string $table): array
    {
        $columns = DB::select("SHOW COLUMNS FROM {$table}");
        $tableLower = strtolower($table);
        $db = [];
        foreach ($columns as $col) {
            $type = $col->Type ?? '';
            $typeLower = strtolower($type);
            if (preg_match('/^(longtext|mediumtext|text)\b/', $typeLower) && ModelCastResolver::columnIsJsonCast($tableLower, $col->Field)) {
                $type = 'json';
            } elseif (str_starts_with($typeLower, 'tinyint(') && ModelCastResolver::columnIsBooleanCast($tableLower, $col->Field)) {
                // Align tinyint display width with Laravel's boolean convention when a model cast marks it as bool.
                $type = 'tinyint(1)';
            }
            $db[$col->Field] = [
                'Type' => $type,
                'Null' => ($col->Null ?? '') === 'YES' ? 'YES' : 'NO',
                'Key' => $col->Key ?? '',
                'Default' => $col->Default ?? null,
                'Extra' => $col->Extra ?? '',
            ];
        }
        return $db;
    }

    /**
     * Preflight type support for the current database driver.
     * @param array<string,mixed> $DesiredTableState
     * @return array<int,array{column:string,type:string,reason:string}>
     */
    public static function preflightUnsupportedTypes(array $DesiredTableState): array
    {
        $grammar = Schema::getConnection()->getSchemaGrammar();
        $unsupported = [];

        foreach ($DesiredTableState as $column => $spec) {
            if ($spec === 'id' || (is_string($spec) && strtolower($spec) === 'id')) {
                continue;
            }
            if (!is_array($spec) || empty($spec)) {
                continue;
            }

            $type = null;
            $first = array_key_first($spec);
            foreach ($spec as $k => $v) {
                if (is_string($k)) {
                    $type = strtolower($k);
                    break;
                }
            }
            if ($type === null && $first !== null && is_string($spec[$first])) {
                $type = strtolower($spec[$first]);
            }
            if ($type === null) {
                continue;
            }

            $method = self::resolveBlueprintMethod($type);
            if ($method === null) {
                continue;
            }

            $studly = 'type' . Str::studly($method);
            $bpOk = method_exists(Blueprint::class, $method);
            $grOk = method_exists($grammar, $studly);
            if (!$bpOk) {
                $unsupported[] = ['column' => (string) $column, 'type' => $type, 'reason' => 'blueprint_missing'];
            } elseif (!$grOk) {
                $unsupported[] = ['column' => (string) $column, 'type' => $type, 'reason' => 'grammar_missing'];
            }
        }

        return $unsupported;
    }


    /**
     * Map a type alias to the Blueprint method name.
     */
    private static function resolveBlueprintMethod(string $type): ?string
    {
        $t = strtolower($type);
        return match ($t) {
            'string' => 'string', 'char' => 'char',
            'text' => 'text', 'tinytext' => 'tinyText', 'mediumtext' => 'mediumText', 'longtext' => 'longText',
            'binary' => 'binary',
            'int', 'integer' => 'integer',
            'tinyinteger' => 'tinyInteger', 'smallinteger' => 'smallInteger', 'mediuminteger' => 'mediumInteger',
            'bigint', 'biginteger' => 'bigInteger',
            'boolean', 'bool' => 'boolean',
            'decimal' => 'decimal', 'double' => 'double', 'float' => 'float', 'year' => 'year',
            'json' => 'json', 'jsonb' => 'jsonb', 'uuid' => 'uuid', 'ulid' => 'ulid',
            'timestamp' => 'timestamp', 'timestamptz' => 'timestampTz',
            'datetime' => 'dateTime', 'datetimetz' => 'dateTimeTz', 'date' => 'date', 'time' => 'time', 'timetz' => 'timeTz',
            'ipaddress' => 'ipAddress', 'macaddress' => 'macAddress',
            'enum' => 'enum', 'set' => 'set',
            'geometry' => 'geometry', 'point' => 'point', 'linestring' => 'lineString', 'polygon' => 'polygon',
            'multipoint' => 'multiPoint', 'multilinestring' => 'multiLineString', 'multipolygon' => 'multiPolygon',
            'geometrycollection' => 'geometryCollection',
            default => $t,
        };
    }

    /**
     * @param string $kind enum|set
     * @param array|null $values
     */
    private static function formatEnumSetDefinition(string $kind, $values): string
    {
        $list = is_array($values) ? $values : [];
        $escaped = array_map(static function ($val) {
            $str = (string) $val;
            $str = str_replace("\\", "\\\\", $str);
            $str = str_replace("'", "\\'", $str);
            return "'" . $str . "'";
        }, $list);
        return $kind . '(' . implode(',', $escaped) . ')';
    }
}
