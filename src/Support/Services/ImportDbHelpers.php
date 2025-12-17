<?php

namespace InovXapp\DBState\Support\Services;

use InovXapp\DBState\Support\Services\ModelCastResolver;
use function str_ends_with;

/**
 * Helper functions to import the DB schema into .dbstate.php files.
 */
class ImportDbHelpers
{
    /**
     * Convert an information_schema.columns row into a DesiredTableState entry.
     * @param object $col
     * @return array|string|null
     */
    public static function mapColumnToDesiredSpec(object $col)
    {
        $name = $col->COLUMN_NAME;
        $type = strtolower($col->COLUMN_TYPE ?? '');
        $table = strtolower($col->TABLE_NAME ?? '');
        $nullable = ($col->IS_NULLABLE ?? 'NO') === 'YES';
        $key = $col->COLUMN_KEY ?? '';
        $extra = strtolower($col->EXTRA ?? '');
        $default = $col->COLUMN_DEFAULT;
        $columnIsJsonCast = ModelCastResolver::columnIsJsonCast($table, $name);

        $hasAutoIncrement = str_contains($extra, 'auto_increment');

        if ($name === 'id' && $key === 'PRI' && $hasAutoIncrement) {
            $isUnsignedBigInt = preg_match('/^bigint\(20\)\s+unsigned\b/', $type) === 1;
            $isBigInt = preg_match('/^bigint\(20\)(?!\s+unsigned\b)/', $type) === 1;

            if ($isUnsignedBigInt) {
                return 'id';
            }

            if ($isBigInt) {
                return 'bigid';
            }
        }

        $spec = [];
        $isUnsignedBigInt = preg_match('/^bigint\(20\)\s+unsigned\b/', $type) === 1;
        $looksLikeForeignId = $isUnsignedBigInt && !$hasAutoIncrement && str_ends_with($name, '_id');

        if ($looksLikeForeignId) {
            $spec[] = 'foreignId';
        } elseif (preg_match('/^varchar\((\d+)\)/', $type, $m)) {
            $spec['string'] = (int) $m[1];
        } elseif (preg_match('/^char\((\d+)\)/', $type, $m)) {
            $spec['char'] = (int) $m[1];
        } elseif (preg_match('/^tinyint\((\d+)\)/', $type, $m)) {
            $len = (int) $m[1];
            $spec[] = $len === 1 ? 'boolean' : 'tinyinteger';
        } elseif (preg_match('/^smallint\(\d+\)/', $type)) {
            $spec[] = 'integer';
        } elseif (preg_match('/^mediumint\(\d+\)/', $type)) {
            $spec[] = 'integer';
        } elseif (preg_match('/^bigint(\(\d+\))?/', $type)) {
            $spec[] = 'bigint';
        } elseif (preg_match('/^int(\(\d+\))?/', $type)) {
            $spec[] = 'integer';
        } elseif (preg_match('/^enum\((.*)\)$/', $type, $m)) {
            $spec['enum'] = self::parseEnumSetValues($m[1]);
        } elseif (preg_match('/(^|\s)json($|\s)/', $type) || ($columnIsJsonCast && preg_match('/^(longtext|mediumtext|text)\b/', $type))) {
            $spec[] = 'json';
        } elseif (preg_match('/^longtext\b/', $type)) {
            $spec[] = 'longtext';
        } elseif (preg_match('/^mediumtext\b/', $type)) {
            $spec[] = 'mediumtext';
        } elseif (preg_match('/(^|\s)text($|\s)/', $type)) {
            $spec[] = 'text';
        } elseif (preg_match('/(^|\s)timestamp($|\s)/', $type)) {
            $spec[] = 'timestamp';
        } elseif (preg_match('/(^|\s)datetime($|\s)/', $type)) {
            $spec[] = 'datetime';
        } elseif (preg_match('/(^|\s)date($|\s)/', $type)) {
            $spec[] = 'date';
        } elseif (preg_match('/(^|\s)time($|\s)/', $type)) {
            $spec[] = 'time';
        } else {
            $spec[] = $type ?: 'string';
        }

        if (str_contains($type, 'unsigned')) {
            $spec[] = 'unsigned';
        }
        if ($nullable) {
            $spec[] = 'nullable';
        }
        if ($key === 'PRI') {
            $spec[] = 'primary';
        } elseif ($key === 'UNI') {
            $spec[] = 'unique';
        } elseif ($key === 'MUL') {
            $spec[] = 'index';
        }
        if ($hasAutoIncrement) {
            $spec[] = 'autoincrement';
        }

        if (!is_null($default)) {
            $defVal = is_string($default) ? trim($default) : $default;
            if (is_string($defVal) && strtoupper($defVal) === 'NULL') {
                $defVal = null;
            }
            if (!is_null($defVal)) {
                if (is_string($defVal) && self::isNumericColumnType($type) && is_numeric($defVal)) {
                    $defVal = str_contains($defVal, '.') ? (float) $defVal : (int) $defVal;
                }
                $spec['default'] = $defVal;
            }
        }

        return $spec;
    }

    /**
     * Format a value as a readable PHP literal (double quotes, minimal escaping).
     */
    public static function readableString(mixed $value): string
    {
        $s = (string) $value;
        $sTrim = trim($s);
        if (strlen($sTrim) >= 2) {
            $first = $sTrim[0];
            $last = $sTrim[strlen($sTrim) - 1];
            if (($first === "'" && $last === "'") || ($first === '"' && $last === '"')) {
                $sTrim = substr($sTrim, 1, -1);
            }
        }

        $escapedDollar = str_replace('$', '\$', $sTrim);
        $hasSingle = str_contains($escapedDollar, "'");
        $hasDouble = str_contains($escapedDollar, '"');

        if (!$hasSingle) {
            return "'" . $escapedDollar . "'";
        }

        if (!$hasDouble) {
            return '"' . $escapedDollar . '"';
        }

        $escaped = str_replace('"', '\"', $escapedDollar);
        return '"' . $escaped . '"';
    }

    private static function isNumericColumnType(string $type): bool
    {
        $type = strtolower($type);
        return (bool) preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|double|float)/', $type);
    }

    /**
     * Render a PHP value (scalar/array) as a compact literal for spec files.
     */
    public static function renderValue(mixed $value): string
    {
        if (is_array($value)) {
            $chunks = [];
            foreach ($value as $key => $val) {
                $renderedVal = self::renderValue($val);
                if (is_int($key)) {
                    $chunks[] = $renderedVal;
                } else {
                    $chunks[] = self::readableString($key) . ' => ' . $renderedVal;
                }
            }
            return '[' . implode(', ', $chunks) . ']';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return 'null';
        }

        return self::readableString((string)$value);
    }

    /**
     * @param string $body inner content of enum(...)
     * @return array<int,string>
     */
    private static function parseEnumSetValues(string $body): array
    {
        $values = [];
        if (preg_match_all("/'((?:\\\\'|[^'])*)'/", $body, $matches)) {
            foreach ($matches[1] as $raw) {
                $values[] = stripslashes($raw);
            }
        }
        return $values;
    }
}
