<?php

namespace InovXapp\DBState\Support\Internal;

/**
 * Resolve the paths used by DBState based on the environment.
 */
class DbStatePathHelper
{
    private static ?string $packageRoot = null;

    /**
     * Return the DBState root folder enforced via env, or null.
     */
    private static function customRoot(): ?string
    {
        $value = self::readEnv('DBSTATE_FOLDER');
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = trim(str_replace('\\', '/', $value), '/');
        if ($normalized === '') {
            return base_path();
        }

        return base_path($normalized);
    }

    /**
     * Read an environment variable even outside Laravel.
     */
    private static function readEnv(string $key): ?string
    {
        if (function_exists('env')) {
            $value = env($key);
            if ($value !== null && $value !== false) {
                return is_string($value) ? $value : (string) $value;
            }
        }

        if (isset($_ENV[$key])) {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }

        $value = getenv($key);
        if ($value === false || $value === null) {
            return null;
        }

        return (string) $value;
    }

    /**
     * Return the default root path for database_root.
     */
    public static function defaultDatabaseRoot(): string
    {
        return base_path('database/dbstate');
    }

    /**
     * Renvoie la valeur de database_root en tenant compte de DBSTATE_FOLDER.
     */
    public static function databaseRoot(): string
    {
        return self::customDatabaseRoot() ?? self::defaultDatabaseRoot();
    }

    /**
     * Return the explicit database_root path coming from the environment.
     */
    public static function customDatabaseRoot(): ?string
    {
        $root = self::customRoot();
        if ($root === null) {
            return null;
        }

        return self::join($root, 'database');
    }

    /**
     * Chemin vers le fichier de config applicatif (vendor:publish).
     */
    public static function configFilePath(): string
    {
        if ($root = self::customRoot()) {
            return self::join($root, 'config/dbstate.php');
        }

        return function_exists('config_path')
            ? config_path('dbstate.php')
            : base_path('config/dbstate.php');
    }

    /**
     * Retourne le chemin absolu vers la racine du package DBState.
     */
    public static function packageRoot(): string
    {
        if (self::$packageRoot === null) {
            self::$packageRoot = dirname(__DIR__, 3);
        }

        return self::$packageRoot;
    }

    /**
     * Construit un chemin dans le package (compatible vendor ou repo local).
     */
    public static function packagePath(string $relative = ''): string
    {
        $root = rtrim(self::packageRoot(), '/');
        if ($relative === '') {
            return $root;
        }

        return $root . '/' . ltrim(str_replace('\\', '/', $relative), '/');
    }

    /**
     * Vrai si un dossier custom est actif via DBSTATE_FOLDER.
     */
    public static function usesCustomRoot(): bool
    {
        return self::customRoot() !== null;
    }

    /**
     * Cleanly join two path segments.
     */
    public static function join(string $base, string $suffix = ''): string
    {
        $base = rtrim(str_replace('\\', '/', $base), '/');
        if ($suffix === '') {
            return $base;
        }

        return $base . '/' . ltrim(str_replace('\\', '/', $suffix), '/');
    }
}
