<?php

namespace InovXapp\DBState\Support\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/**
 * Utility to introspect Eloquent models and expose their cast definitions by table/column.
 */
class ModelCastResolver
{
    /**
     * @var array<string,array<string,string>>|null
     */
    private static ?array $castsByTable = null;

    /**
     * Return the cast map (lowercase column => lowercase cast) for the given table.
     */
    public static function getCastsForTable(string $table): array
    {
        self::bootstrap();
        $key = strtolower($table);
        return self::$castsByTable[$key] ?? [];
    }

    /**
     * Return the normalized cast type for a given table column.
     */
    public static function columnCastType(string $table, string $column): ?string
    {
        $casts = self::getCastsForTable($table);
        $col = strtolower($column);
        $cast = $casts[$col] ?? null;
        return is_string($cast) ? strtolower($cast) : null;
    }

    /**
     * True when the column is cast to an array/json-like structure in its model.
     */
    public static function columnIsJsonCast(string $table, string $column): bool
    {
        $cast = self::columnCastType($table, $column);
        return $cast !== null && in_array($cast, ['array', 'json', 'collection', 'object'], true);
    }

    /**
     * True when the column is cast to boolean/bool.
     */
    public static function columnIsBooleanCast(string $table, string $column): bool
    {
        $cast = self::columnCastType($table, $column);
        return $cast !== null && in_array($cast, ['bool', 'boolean'], true);
    }

    private static function bootstrap(): void
    {
        if (self::$castsByTable !== null) {
            return;
        }

        self::$castsByTable = [];
        $modelsDir = app_path('Models');
        if (!is_dir($modelsDir)) {
            return;
        }

        foreach (File::files($modelsDir) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'App\\Models\\' . $file->getBasename('.php');
            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }

            try {
                /** @var Model $instance */
                $instance = new $class();
            } catch (\Throwable $e) {
                continue;
            }

            $table = strtolower($instance->getTable());
            $casts = [];
            try {
                $casts = method_exists($instance, 'getCasts') ? $instance->getCasts() : [];
            } catch (\Throwable $e) {
                $casts = [];
            }

            if (!is_array($casts)) {
                $casts = [];
            }

            $normalized = [];
            foreach ($casts as $column => $castType) {
                if (!is_string($column)) {
                    continue;
                }
                $normalized[strtolower($column)] = is_string($castType) ? strtolower($castType) : $castType;
            }

            if (!isset(self::$castsByTable[$table])) {
                self::$castsByTable[$table] = [];
            }
            self::$castsByTable[$table] = array_merge(self::$castsByTable[$table], $normalized);
        }
    }

    /**
     * Return the list of tables declared by existing Eloquent models.
     * @return array<int,string>
     */
    public static function allModelTables(): array
    {
        self::bootstrap();
        if (self::$castsByTable === null) {
            return [];
        }
        return array_keys(self::$castsByTable);
    }
}
