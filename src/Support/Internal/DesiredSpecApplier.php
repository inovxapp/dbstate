<?php

namespace InovXapp\DBState\Support\Internal;

use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use InovXapp\DBState\Internal\ConsoleUx;

/**
 * Apply a column spec (DesiredTableState format) onto a Blueprint instance.
 * Extracted from CheckDiffHelpers to share with RunActionsHelpers.
 */
class DesiredSpecApplier
{
    /**
     * @param mixed $spec
     * @param bool $asChange True when applying ->change() (modification)
     */
    public static function applyDesiredSpec(Command $io, Blueprint $tableBlueprint, string $columnName, $spec, bool $asChange = false): void
    {
        if (is_string($spec)) {
            $normalized = strtolower($spec);
            if ($normalized === 'id') {
                if ($asChange) {
                    ConsoleUx::status($io, '🟨', "Unable to automatically modify the 'id' column via ModifyColumn", 'warn');
                }
                $tableBlueprint->id();
                return;
            }
            if ($normalized === 'bigid') {
                if ($asChange) {
                    ConsoleUx::status($io, '🟨', "Unable to automatically modify the 'bigid' column via ModifyColumn", 'warn');
                    return;
                }
                $tableBlueprint->bigInteger($columnName)->autoIncrement()->primary();
                return;
            }
        }

        if (!is_array($spec) || empty($spec)) {
            ConsoleUx::status($io, '🟨', "Invalid specification for column '{$columnName}'", 'warn');
            return;
        }

        $knownTypes = [
            'string','char','text','tinytext','mediumtext','longtext','binary',
            'integer','int','tinyinteger','smallinteger','mediuminteger','biginteger','bigint','foreignid','boolean','bool',
            'decimal','double','float','year',
            'json','jsonb','uuid','ulid',
            'timestamp','timestamptz','datetime','datetimetz','date','time','timetz',
            'ipaddress','macaddress',
            'enum','set',
            'geometry','point','linestring','polygon','multipoint','multilinestring','multipolygon','geometrycollection',
        ];
        $type = null;
        $length = null;
        $flags = [];
        $options = [];
        $typeArgs = null;

        foreach ($spec as $key => $val) {
            if (is_string($key)) {
                $lk = strtolower($key);
                if (in_array($lk, $knownTypes, true)) {
                    $type = $lk;
                    if (is_numeric($val)) {
                        $length = (int) $val;
                    } elseif (is_array($val)) {
                        $typeArgs = $val;
                    } elseif (is_string($val)) {
                        if (in_array($lk, ['decimal', 'double', 'float'], true) && preg_match('/^\s*(\d+)\s*,\s*(\d+)\s*$/', $val, $m)) {
                            $typeArgs = [(int) $m[1], (int) $m[2]];
                        }
                    }
                    continue;
                }
                $options[$key] = $val;
            } else {
                $flags[] = $val;
            }
        }

        if ($type === null) {
            $first = array_key_first($spec);
            if ($first !== null && is_string($spec[$first])) {
                $type = strtolower($spec[$first]);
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

        if ($type === null) {
            ConsoleUx::status($io, '🟨', "Unable to detect the type for '{$columnName}'", 'warn');
            return;
        }

        $column = null;
        try {
            switch ($type) {
                case 'string':
                    $column = $tableBlueprint->string($columnName, $length ?: 255);
                    break;
                case 'char':
                    $column = $tableBlueprint->char($columnName, $length ?: 255);
                    break;
                case 'text':
                    $column = $tableBlueprint->text($columnName);
                    break;
                case 'tinytext':
                    $column = $tableBlueprint->tinyText($columnName);
                    break;
                case 'mediumtext':
                    $column = $tableBlueprint->mediumText($columnName);
                    break;
                case 'longtext':
                    $column = $tableBlueprint->longText($columnName);
                    break;
                case 'integer':
                case 'int':
                    $column = $tableBlueprint->integer($columnName);
                    break;
                case 'tinyinteger':
                    $column = $tableBlueprint->tinyInteger($columnName);
                    break;
                case 'smallinteger':
                    $column = $tableBlueprint->smallInteger($columnName);
                    break;
                case 'mediuminteger':
                    $column = $tableBlueprint->mediumInteger($columnName);
                    break;
                case 'biginteger':
                case 'bigint':
                    $column = $tableBlueprint->bigInteger($columnName);
                    break;
                case 'foreignid':
                    if (method_exists($tableBlueprint, 'foreignId')) {
                        $column = $tableBlueprint->foreignId($columnName);
                    } else {
                        $column = $tableBlueprint->unsignedBigInteger($columnName);
                    }
                    break;
                case 'boolean':
                case 'bool':
                    $column = $tableBlueprint->boolean($columnName);
                    break;
                case 'decimal':
                    $args = is_array($typeArgs) ? $typeArgs : null;
                    $total = (int) ($args[0] ?? 8);
                    $places = (int) ($args[1] ?? 2);
                    $column = $tableBlueprint->decimal($columnName, $total, $places);
                    break;
                case 'double':
                    $args = is_array($typeArgs) ? $typeArgs : null;
                    $total = (int) ($args[0] ?? 8);
                    $places = (int) ($args[1] ?? 2);
                    $column = $tableBlueprint->double($columnName, $total, $places);
                    break;
                case 'float':
                    $args = is_array($typeArgs) ? $typeArgs : null;
                    $total = (int) ($args[0] ?? 8);
                    $places = (int) ($args[1] ?? 2);
                    $column = $tableBlueprint->float($columnName, $total, $places);
                    break;
                case 'json':
                    $column = $tableBlueprint->json($columnName);
                    break;
                case 'jsonb':
                    if (method_exists($tableBlueprint, 'jsonb')) {
                        $column = $tableBlueprint->jsonb($columnName);
                    } else {
                        $column = $tableBlueprint->json($columnName);
                    }
                    break;
                case 'uuid':
                    $column = $tableBlueprint->uuid($columnName);
                    break;
                case 'ulid':
                    $column = $tableBlueprint->ulid($columnName);
                    break;
                case 'binary':
                    $column = $length !== null ? $tableBlueprint->binary($columnName, $length) : $tableBlueprint->binary($columnName);
                    break;
                case 'timestamp':
                    $column = $tableBlueprint->timestamp($columnName);
                    break;
                case 'timestamptz':
                case 'timestamptztz':
                    $column = method_exists($tableBlueprint, 'timestampTz') ? $tableBlueprint->timestampTz($columnName) : $tableBlueprint->timestamp($columnName);
                    break;
                case 'datetime':
                    $column = $tableBlueprint->dateTime($columnName);
                    break;
                case 'datetimetz':
                    $column = method_exists($tableBlueprint, 'dateTimeTz') ? $tableBlueprint->dateTimeTz($columnName) : $tableBlueprint->dateTime($columnName);
                    break;
                case 'date':
                    $column = $tableBlueprint->date($columnName);
                    break;
                case 'time':
                    $column = $tableBlueprint->time($columnName);
                    break;
                case 'timetz':
                    $column = method_exists($tableBlueprint, 'timeTz') ? $tableBlueprint->timeTz($columnName) : $tableBlueprint->time($columnName);
                    break;
                case 'ipaddress':
                    $column = $tableBlueprint->ipAddress($columnName);
                    break;
                case 'macaddress':
                    $column = $tableBlueprint->macAddress($columnName);
                    break;
                case 'enum':
                    $values = is_array($typeArgs) ? $typeArgs : [];
                    $column = $tableBlueprint->enum($columnName, $values);
                    break;
                case 'set':
                    if (method_exists($tableBlueprint, 'set')) {
                        $values = is_array($typeArgs) ? $typeArgs : [];
                        $column = $tableBlueprint->set($columnName, $values);
                    } else {
                        $column = $tableBlueprint->string($columnName, $length ?: 255);
                    }
                    break;
                case 'geometry':
                case 'point':
                case 'linestring':
                case 'polygon':
                case 'multipoint':
                case 'multilinestring':
                case 'multipolygon':
                case 'geometrycollection':
                    if (method_exists($tableBlueprint, $type)) {
                        $column = $tableBlueprint->{$type}($columnName);
                    } elseif (method_exists($tableBlueprint, Str::camel($type))) {
                        $method = Str::camel($type);
                        $column = $tableBlueprint->{$method}($columnName);
                    } else {
                        ConsoleUx::status($io, '🟨', "Unsupported spatial type: {$type} for '{$columnName}'", 'warn');
                        return;
                    }
                    break;
                case 'year':
                    if (method_exists($tableBlueprint, 'year')) {
                        $column = $tableBlueprint->year($columnName);
                    } else {
                        $column = $tableBlueprint->integer($columnName);
                    }
                    break;
                default:
                    if (method_exists($tableBlueprint, $type)) {
                        $column = $tableBlueprint->{$type}($columnName);
                    } elseif (method_exists($tableBlueprint, Str::camel($type))) {
                        $method = Str::camel($type);
                        $column = $tableBlueprint->{$method}($columnName);
                    } else {
                        ConsoleUx::status($io, '🟨', "Unsupported column type: {$type} for '{$columnName}'", 'warn');
                        return;
                    }
            }
        } catch (\Throwable $e) {
            ConsoleUx::status($io, '🟨', "Error while adding '{$columnName}': {$e->getMessage()}", 'warn');
            return;
        }

        if ($column === null) {
            return;
        }

        $flags = [];
        $options = [];
        foreach ($spec as $key => $val) {
            if (is_int($key)) {
                $flags[] = strtolower((string) $val);
            } elseif (is_string($key)) {
                $options[$key] = $val;
            }
        }

        foreach ($flags as $flag) {
            switch ($flag) {
                case 'nullable':
                    $column->nullable();
                    break;
                case 'unsigned':
                    $column->unsigned();
                    break;
                case 'unique':
                    $column->unique();
                    break;
                case 'index':
                    $column->index();
                    break;
                case 'primary':
                    $column->primary();
                    break;
                case 'autoincrement':
                    if (method_exists($column, 'autoIncrement')) {
                        $column->autoIncrement();
                    } else {
                        $column->autoIncrement = true;
                    }
                    break;
            }
        }

        if (array_key_exists('default', $spec)) {
            $column->default($spec['default']);
        } elseif (array_key_exists('default', $options)) {
            $column->default($options['default']);
        }

        if ($asChange && method_exists($column, 'change')) {
            $column->change();
        }
    }
}
