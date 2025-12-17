<?php

namespace InovXapp\DBState\Internal;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use InovXapp\DBState\Support\Internal\DefaultHelper;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;

/**
 * Manager for versioned dbstate action files.
 *
 * - Build paths and write action files.
 * - List existing actions and bootstrap the spec/table when needed.
 */
class ActionsManager
{
    /**
     * Directory used to store versioned actions.
     * @return string Absolute path
     */
    public static function dir(): string
    {
        return (string) ConfigHelper::get('actions_dir');
    }

    /**
     * Create the action directory when it does not exist.
     * @return void
     */
    public static function ensureDir(): void
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            File::makeDirectory($dir, 0775, true, true);
        }
    }

    /**
     * Generate a sortable timestamp identifier.
     * @return string ID formatted as YYMMDD-HHMMSS-XX
     */
    public static function makeId(): string
    {
        return DefaultHelper::generateTimestampId();
    }

    /**
     * Default path for an action file for a given ID.
     * @param string $id Identifier
     * @return string Full path
     */
    public static function path(string $id): string
    {
        return rtrim(self::dir(), '/').'/'.$id.'.php';
    }

    /**
     * Path built from an ID and a list of actions (typed/table suffix).
     * @param string $id
     * @param array<int,array> $actions
     * @return string Full path
     */
    public static function pathFor(string $id, array $actions): string
    {
        $type = self::actionTypeSlug($actions);
        $table = self::tableSlug($actions);
        $suffix = $type ?: 'actions';
        if ($table !== '') { $suffix .= '_' . $table; }
        return rtrim(self::dir(), '/').'/'.$id.'_'.$suffix.'.php';
    }

    /**
     * Write a versioned action file that returns an array.
     * @param string $id
     * @param array<int,array> $actions
     * @return void
     */
    public static function write(string $id, array $actions): void
    {
        self::ensureDir();
        $path = self::pathFor($id, $actions);
        $name = basename($path);
        $lines = array_map(
            fn($action) => self::exportValue($action, 2) . ',',
            $actions
        );
        $body = implode("\n", $lines);
        $idExport = var_export($id, true);
        $nameExport = var_export($name, true);
        $php = <<<PHP
<?php

return [
    'id' => $idExport,
    'name' => $nameExport,
    'actions' => [
$body
    ],
];

PHP;
        File::put($path, $php);
    }

    /**
     * List the available action files.
     * @return array<int,array{id:string,name:string,path:string,actions:array<int,array>}>
     */
    public static function list(): array
    {
        $dir = self::dir();
        if (!is_dir($dir)) { return []; }
        $files = glob($dir.'/*.php') ?: [];
        sort($files);
        $out = [];
        foreach ($files as $f) {
            $data = include $f;
            if (is_array($data) && isset($data['id']) && isset($data['actions']) && is_array($data['actions'])) {
                $name = $data['name'] ?? basename($f);
                $out[] = [
                    'id' => (string)$data['id'],
                    'name' => (string)$name,
                    'path' => $f,
                    'actions' => array_values($data['actions']),
                ];
            }
        }
        return $out;
    }

    /**
     * Deduce an action type slug (snake_case) or 'mixed'.
     * @param array<int,array> $actions
     * @return string
     */
    private static function actionTypeSlug(array $actions): string
    {
        $types = [];
        foreach ($actions as $a) {
            $t = is_array($a) ? ($a[0] ?? null) : null;
            if (!is_string($t) || $t === '') { continue; }
            // CamelCase -> snake_case then lowercase
            $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $t));
            $types[$snake] = true;
        }
        if (empty($types)) { return 'actions'; }
        $keys = array_keys($types);
        return count($keys) === 1 ? $keys[0] : 'mixed';
    }

    /**
     * Deduce the affected table name when unique, otherwise return ''.
     * @param array<int,array> $actions
     * @return string table slug or ''
     */
    private static function tableSlug(array $actions): string
    {
        $tables = [];
        foreach ($actions as $a) {
            if (!is_array($a) || empty($a)) { continue; }
            $type = $a[0] ?? '';
            $tbl = null;
            switch ($type) {
                case 'DeleteTable':
                    $tbl = $a[1] ?? null; break;
                case 'RenameTable':
                    $tbl = $a[2] ?? ($a[1] ?? null); break;
                case 'DeleteColumn':
                case 'RenameColumn':
                case 'AddColumn':
                case 'ModifyColumn':
                case 'CreateTable':
                case 'RestoreTable':
                case 'SyncTable':
                    $tbl = $a[1] ?? null; break;
                default:
                    if (isset($a[1]) && is_string($a[1])) { $tbl = $a[1]; }
            }
            if (is_string($tbl) && $tbl !== '') { $tables[strtolower($tbl)] = true; }
        }
        if (count($tables) !== 1) { return ''; }
        $name = array_key_first($tables);
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', (string)$name));
        return trim($slug, '_');
    }

    /**
     * Recursively export a readable PHP value (arrays included).
     */
    private static function exportValue($value, int $indentLevel = 0): string
    {
        if (is_array($value)) {
            return self::exportArray($value, $indentLevel);
        }
        return self::exportScalar($value);
    }

    /**
     * Export a scalar using var_export.
     */
    private static function exportScalar($value): string
    {
        return var_export($value, true);
    }

    /**
     * Pretty-export an array (assoc or indexed) with indentation.
     */
    private static function exportArray(array $value, int $indentLevel): string
    {
        if ($value === []) { return '[]'; }

        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        $indent = str_repeat('    ', $indentLevel);
        $innerIndent = str_repeat('    ', $indentLevel + 1);
        $lines = ['['];

        foreach ($value as $key => $item) {
            $line = $innerIndent;
            if ($isAssoc) {
                $line .= self::exportScalar($key) . ' => ';
            }
            $line .= self::exportValue($item, $indentLevel + 1) . ',';
            $lines[] = $line;
        }

        $lines[] = $indent . ']';
        return implode("\n", $lines);
    }

    // --- Spec bootstrap for dbstate_actions table via .dbstate file ---
    /**
     * Generate the .dbstate file for the 'dbstate_actions' table when missing.
     * @return string|null Path to the generated file or null
     */
    public static function ensureActionsSpec(): ?string
    {
        $tableName = (string) ConfigHelper::get('actions_table', 'dbstate_actions');
        if (Schema::hasTable($tableName)) { return null; }
        $dir = rtrim((string) ConfigHelper::get('table_spec_dir', DbStatePathHelper::packagePath('database/dbstate/tables')), '/');
        if (!is_dir($dir)) { File::makeDirectory($dir, 0775, true, true); }
        $fileName = (string) ConfigHelper::get('table_spec_file', 'dbstate_actions.dbstate.php');
        $path = $dir . '/' . $fileName;
        if (!file_exists($path)) {
            $tableLiteral = var_export($tableName, true);
            $php = <<<'PHP'
<?php

// 1 - TABLE NAME
$TableName = %s;

// 2 - DESIRED STATE
$DesiredTableState = [
    'id' => 'id',
    'action_uid' => ['string' => 191, 'unique'],
    'name' => ['string' => 191, 'nullable'],
    'applied_at' => ['timestamp', 'nullable'],
];

PHP;
            File::put($path, sprintf($php, $tableLiteral));
        }
        return $path;
    }

    /**
     * Create the 'dbstate_actions' table when absent.
     * @return bool true if created, false if already present
     */
    public static function ensureActionsTable(): bool
    {
        $tableName = (string) ConfigHelper::get('actions_table', 'dbstate_actions');
        if (Schema::hasTable($tableName)) { return false; }
        Schema::create($tableName, function ($table) {
            $table->id();
            $table->string('action_uid', 191)->unique();
            $table->string('name', 191)->nullable();
            $table->timestamp('applied_at')->nullable();
        });
        return true;
    }
}
