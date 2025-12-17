<?php

namespace InovXapp\DBState\Support\Internal;

use Illuminate\Support\Facades\File;

/**
 * DBState configuration accessor (single file + defaults).
 */
class ConfigHelper
{
    private static ?array $cache = null;

    /**
     * Default configuration values.
     * @return array<string,mixed>
     */
    private static function defaults(): array
    {
        return [
            'database_root' => DbStatePathHelper::databaseRoot(),
            'table_spec_file' => 'dbstate_actions.dbstate.php',
            'actions_table' => 'dbstate_actions',
            'table_spec_extensions' => ['.dbstate.php', '.dbsync.php'],

            // Production behaviors
            'auto_apply_prod' => true,
            'allow_delete_prod' => true,

            // Startup hooks
            'enable_startup_prune' => true,
            'enable_startup_overlap_notice' => true,
            'enable_local_compress' => true,

            // Backup
            'backup' => [
                'prompt' => true,
                'keep' => 3,
                'method' => 'auto',
            ],

            // Tables declared as provided by packages
            'packages_tables' => [],
        ];
    }

    /**
     * Load cached configuration (defaults + config.php + config.local.php).
     * @return array<string,mixed>
     */
    private static function load(): array
    {
        if (self::$cache !== null) { return self::$cache; }

        $config = self::defaults();
        foreach (self::configPaths() as $path) {
            if (!file_exists($path)) {
                continue;
            }
            $data = include $path;
            if (is_array($data)) {
                $config = array_replace_recursive($config, $data);
            }
        }

        $config = self::syncPackageTablesKey($config);
        $config = self::applyStorageRoot($config);

        return self::$cache = $config;
    }

    private static function applyStorageRoot(array $config): array
    {
        $root = $config['database_root'] ?? null;
        if ($custom = DbStatePathHelper::customDatabaseRoot()) {
            $root = $custom;
        }
        if ($root === null) {
            $root = DbStatePathHelper::databaseRoot();
        }
        $root = rtrim($root, '/');
        $config['database_root'] = $root;
        $config['base_dir'] ??= $root . '/actions';
        $config['actions_dir'] ??= $config['base_dir'];
        $config['import_dir'] ??= $root . '/import';
        $config['table_spec_dir'] ??= $root . '/tables';
        $config['package_tables_dir'] ??= $root . '/tables/from_packages';

        if (!isset($config['backup']) || !is_array($config['backup'])) {
            $config['backup'] = [];
        }
        $config['backup']['dir'] ??= $root . '/backups';

        $config = self::normalizeSpecExtensions($config);

        return $config;
    }

    private static function normalizeSpecExtensions(array $config): array
    {
        $configured = $config['table_spec_extensions'] ?? [];
        if (!is_array($configured)) {
            $configured = [$configured];
        }
        $defaults = ['.dbstate.php', '.dbsync.php'];
        $normalized = [];
        foreach (array_merge($configured, $defaults) as $ext) {
            $val = strtolower(trim((string) $ext));
            if ($val === '') {
                continue;
            }
            if (!str_starts_with($val, '.')) {
                $val = '.' . $val;
            }
            $normalized[$val] = true;
        }
        $config['table_spec_extensions'] = array_keys($normalized);
        return $config;
    }

    /**
     * Retrieve a configuration value using dot notation.
     * @param string $key     Example: 'backup.dir'
     * @param mixed  $default Fallback value
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        $cfg = self::load();
        $segments = explode('.', $key);
        $val = $cfg;
        foreach ($segments as $seg) {
            if (!is_array($val) || !array_key_exists($seg, $val)) { return $default; }
            $val = $val[$seg];
        }
        return $val;
    }

    /**
     * Return the normalized list of spec file extensions.
     * @return array<int,string>
     */
    public static function specExtensions(): array
    {
        $exts = self::get('table_spec_extensions', []);
        if (!is_array($exts) || empty($exts)) {
            return ['.dbstate.php', '.dbsync.php'];
        }
        return array_values($exts);
    }

    public static function primarySpecExtension(): string
    {
        $exts = self::specExtensions();
        return $exts[0] ?? '.dbstate.php';
    }

    public static function fileHasSpecExtension(string $filename): bool
    {
        $lower = strtolower($filename);
        foreach (self::specExtensions() as $ext) {
            if (str_ends_with($lower, strtolower($ext))) {
                return true;
            }
        }
        return false;
    }

    public static function stripSpecExtension(string $filename): string
    {
        $lower = strtolower($filename);
        foreach (self::specExtensions() as $ext) {
            $extLower = strtolower($ext);
            if (str_ends_with($lower, $extLower)) {
                return substr($filename, 0, -strlen($ext));
            }
        }
        return $filename;
    }

    /**
     * Add package tables to the main configuration.
     * @param array<int,string> $tables
     */
    public static function addExcludedTables(array $tables): void
    {
        $normalized = array_values(array_filter(array_map(static function ($t) {
            $t = strtolower(trim((string) $t));
            return $t !== '' ? $t : null;
        }, $tables)));

        if (empty($normalized)) {
            return;
        }

        $config = self::readWritableConfig();

        $current = $config['packages_tables'] ?? ($config['exclude_tables'] ?? []);
        if (!is_array($current)) { $current = []; }
        $currentLower = array_map('strtolower', $current);

        foreach ($normalized as $table) {
            if (!in_array($table, $currentLower, true)) {
                $current[] = $table;
                $currentLower[] = $table;
            }
        }

        $config['packages_tables'] = $current;
        unset($config['exclude_tables']);
        self::writeConfig($config);
        self::refresh();
    }

    /**
     * Reset the cache (used after updating the local config file).
     */
    public static function refresh(): void
    {
        self::$cache = null;
        DefaultHelper::resetExclusionCache();
    }

    private static function writeConfig(array $data): void
    {
        $path = self::resolveWritableConfigPath();
        if ($path === null) {
            $path = self::defaultConfigPath();
        }
        File::ensureDirectoryExists(dirname($path));
        self::ensureConfigFileExists($path);

        if (isset($data['packages_tables']) && self::updatePackagesTablesBlock($path, (array) $data['packages_tables'])) {
            return;
        }

        $export = var_export(self::prepareConfigForWrite($data), true);
        File::put($path, "<?php\n\nreturn {$export};\n");
    }

    private static function configPaths(): array
    {
        $paths = [
            self::defaultConfigPath(),
            DbStatePathHelper::configFilePath(),
        ];

        return array_values(array_unique($paths));
    }

    private static function defaultConfigPath(): string
    {
        return DbStatePathHelper::packagePath('config/dbstate.php');
    }

    private static function resolveWritableConfigPath(): ?string
    {
        $defaultAppConfig = function_exists('config_path') ? config_path('dbstate.php') : base_path('config/dbstate.php');
        $candidates = array_values(array_unique([
            DbStatePathHelper::configFilePath(),
            $defaultAppConfig,
        ]));
        foreach ($candidates as $path) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                try {
                    File::makeDirectory($dir, 0775, true, true);
                } catch (\Throwable $e) {
                    continue;
                }
            }
            return $path;
        }
        return null;
    }

    private static function readWritableConfig(): array
    {
        foreach (self::configPaths() as $path) {
            if (!file_exists($path)) {
                continue;
            }
            $data = include $path;
            if (is_array($data)) {
                return self::syncPackageTablesKey($data);
            }
        }
        return [];
    }

    /**
     * Ensure the packages_tables key exists (and keep exclude_tables for backward compatibility).
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private static function syncPackageTablesKey(array $config): array
    {
        $tables = [];
        if (isset($config['packages_tables']) && is_array($config['packages_tables'])) {
            $tables = $config['packages_tables'];
        } elseif (isset($config['exclude_tables']) && is_array($config['exclude_tables'])) {
            $tables = $config['exclude_tables'];
        }
        $config['packages_tables'] = $tables;
        $config['exclude_tables'] = $tables;
        return $config;
    }

    /**
     * Remove obsolete keys before writing the config file.
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    private static function prepareConfigForWrite(array $config): array
    {
        unset($config['exclude_tables']);
        return $config;
    }

    private static function ensureConfigFileExists(string $path): void
    {
        if (is_file($path)) {
            return;
        }
        $default = self::defaultConfigPath();
        $targetReal = realpath($path);
        if (is_file($default) && ($targetReal === false || realpath($default) !== $targetReal)) {
            File::copy($default, $path);
        } else {
            File::put($path, "<?php\n\nreturn [\n    'packages_tables' => [],\n];\n");
        }
    }

    /**
     * Append new package tables to the published config while keeping the original formatting/comments.
     */
    private static function updatePackagesTablesBlock(string $path, array $tables): bool
    {
        if (!is_file($path)) {
            return false;
        }

        $contents = File::get($path);
        if ($contents === false) {
            return false;
        }

        if (!preg_match('/^([ \t]*)\'packages_tables\'\s*=>\s*\[(.*?)(\n\1\],)/ms', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $indent = $matches[1][0];
        $arrayBody = $matches[2][0];
        $insertPos = $matches[3][1];

        $existing = [];
        if (preg_match_all("/'([^']+)'/", $arrayBody, $listMatch)) {
            $existing = array_map('strtolower', $listMatch[1]);
        }

        $toAppend = [];
        foreach ($tables as $table) {
            $table = trim((string) $table);
            if ($table === '') { continue; }
            if (in_array(strtolower($table), $existing, true)) { continue; }
            $toAppend[] = $table;
            $existing[] = strtolower($table);
        }

        if (empty($toAppend)) {
            return true;
        }

        $lineIndent = $indent . '    ';
        $addition = '';
        $trimmedBody = rtrim($arrayBody);
        if ($trimmedBody === '' || substr($trimmedBody, -1) !== "\n") {
            $addition .= "\n";
        }
        foreach ($toAppend as $table) {
            $addition .= "{$lineIndent}'{$table}',\n";
        }

        $newContents = substr($contents, 0, $insertPos) . $addition . substr($contents, $insertPos);
        File::put($path, $newContents);
        return true;
    }
}
