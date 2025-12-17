<?php

namespace InovXapp\DBState\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InovXapp\DBState\Internal\ConsoleUx;
use InovXapp\DBState\Support\Services\CheckDiffHelpers;
use InovXapp\DBState\Support\Services\ModelCastResolver;

trait HandlesModelCasts
{
    protected function specDeclaresJson($spec): bool
    {
        return $this->specContainsType($spec, ['json']);
    }

    protected function specDeclaresBoolean($spec): bool
    {
        return $this->specContainsType($spec, ['boolean', 'bool']);
    }

    protected function specDeclaresTimestamp($spec): bool
    {
        return $this->specContainsType($spec, ['timestamp', 'timestamptz']);
    }

    protected function specContainsType($spec, array $types): bool
    {
        $target = array_map('strtolower', $types);
        if (is_string($spec)) {
            return in_array(strtolower($spec), $target, true);
        }
        if (!is_array($spec)) {
            return false;
        }
        foreach ($spec as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), $target, true)) {
                return true;
            }
            if (is_int($k) && is_string($v) && in_array(strtolower($v), $target, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{create_model:bool,json:array,boolean:array,timestamp:array}
     */
    protected function initCastRecommendation(): array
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
    protected function accumulateCastNeeds(array &$bucket, array $tableSpec): void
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

    protected function pushUnique(array &$list, string $value): void
    {
        if (!in_array($value, $list, true)) {
            $list[] = $value;
        }
    }

    /**
     * @param array<string,array> $recommendations
     */
    protected function handleModelCastRecommendations(array $recommendations): void
    {
        $plan = $this->buildCastRecommendationPlan($recommendations);
        $this->processCastRecommendationPlan($plan);
    }

    /**
     * @param array<string,array{create_model:bool,json:array,boolean:array,timestamp:array}> $recommendations
     * @return array<string,array{model_class:string,model_path:string,needs_model:bool,casts_to_add:array<string,string>,suggested_by_create:bool}>
     */
    protected function buildCastRecommendationPlan(array $recommendations): array
    {
        $plan = [];
        foreach ($recommendations as $table => $info) {
            if (!is_string($table)) {
                continue;
            }
            $modelClass = Str::studly(Str::singular($table));
            $modelPath = app_path('Models/' . $modelClass . '.php');
            $existingCasts = ModelCastResolver::getCastsForTable($table);
            $castsToAdd = $this->determineMissingCasts($info, $existingCasts);
            $needsModel = !file_exists($modelPath);

            if (!$needsModel && empty($castsToAdd)) {
                continue;
            }

            $plan[$table] = [
                'model_class' => $modelClass,
                'model_path' => $modelPath,
                'needs_model' => $needsModel,
                'casts_to_add' => $castsToAdd,
                'suggested_by_create' => (bool) ($info['create_model'] ?? false),
            ];
        }

        return $plan;
    }

    /**
     * @param array<string,array{model_class:string,model_path:string,needs_model:bool,casts_to_add:array<string,string>,suggested_by_create:bool}> $plan
     */
    protected function processCastRecommendationPlan(array $plan): void
    {
        if (empty($plan)) {
            return;
        }

        foreach ($plan as $table => $info) {
            if ($info['needs_model']) {
                $this->offerModelCreation(
                    $table,
                    $info['model_class'],
                    $info['model_path'],
                    $info['casts_to_add'],
                    $info['suggested_by_create']
                );
                continue;
            }

            if (!empty($info['casts_to_add'])) {
                $this->offerCastInsertion(
                    $table,
                    $info['model_class'],
                    $info['model_path'],
                    $info['casts_to_add']
                );
            }
        }
    }

    /**
     * @param array{json:array,boolean:array,timestamp:array} $info
     * @param array<string,string> $existingCasts
     * @return array<string,string>
     */
    protected function determineMissingCasts(array $info, array $existingCasts): array
    {
        $normalized = [];
        foreach ($existingCasts as $column => $cast) {
            if (!is_string($column) || !is_string($cast)) {
                continue;
            }
            $normalized[strtolower($column)] = strtolower($cast);
        }

        $missing = [];
        foreach ($info['json'] as $column) {
            if (!$this->columnHasCast($normalized, $column, ['array', 'json', 'collection', 'object'])) {
                $missing[$column] = 'array';
            }
        }
        foreach ($info['boolean'] as $column) {
            if (!$this->columnHasCast($normalized, $column, ['bool', 'boolean'])) {
                $missing[$column] = 'boolean';
            }
        }
        foreach ($info['timestamp'] as $column) {
            if (!$this->columnHasCast($normalized, $column, ['datetime', 'immutable_datetime', 'datetimetz', 'datetime_immutable'])) {
                $missing[$column] = 'datetime';
            }
        }

        return $missing;
    }

    /**
     * @param array<string,string> $normalizedExisting
     */
    protected function columnHasCast(array $normalizedExisting, string $column, array $accepted): bool
    {
        $col = strtolower($column);
        if (!isset($normalizedExisting[$col])) {
            return false;
        }
        $cast = $normalizedExisting[$col];
        foreach ($accepted as $type) {
            if (str_starts_with($cast, strtolower($type))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string,string> $castsToAdd
     */
    protected function offerModelCreation(string $table, string $modelClass, string $modelPath, array $castsToAdd, bool $suggestedByCreateTable): void
    {
        $label = "App\\Models\\{$modelClass}";
        $castsDesc = empty($castsToAdd) ? '' : 'casts ' . $this->describeCasts($castsToAdd);
        $reason = $suggestedByCreateTable ? 'new table detected' : 'no existing model found';
        $question = "➡️  Create the model {$label} ({$reason}" . ($castsDesc ? ", {$castsDesc}" : '') . ")?";
        if (!ConsoleUx::confirm($this->io, $question, false)) {
            return;
        }

        File::ensureDirectoryExists(dirname($modelPath));
        File::put($modelPath, $this->buildModelFileContents($modelClass, $table, $castsToAdd));
        ConsoleUx::status($this->io, '🟢', 'Model created: ' . CheckDiffHelpers::relativePathLabel($modelPath), 'info');
    }

    /**
     * @param array<string,string> $castsToAdd
     */
    protected function offerCastInsertion(string $table, string $modelClass, string $modelPath, array $castsToAdd): void
    {
        $castsDesc = $this->describeCasts($castsToAdd);
        $label = CheckDiffHelpers::relativePathLabel($modelPath);
        $question = "➡️  Add casts ({$castsDesc}) to {$label}?";
        if (!ConsoleUx::confirm($this->io, $question, false)) {
            return;
        }

        $content = File::get($modelPath);
        $updated = $this->insertCastsIntoModel($content, $castsToAdd);
        File::put($modelPath, $updated);
        ConsoleUx::status($this->io, '🟢', "Casts updated in {$label}", 'info');
    }

    /**
     * @param array<string,string> $casts
     */
    protected function describeCasts(array $casts): string
    {
        if (empty($casts)) {
            return 'no casts';
        }
        $parts = [];
        foreach ($casts as $column => $cast) {
            $parts[] = "{$column} => {$cast}";
        }
        return implode(', ', $parts);
    }

    /**
     * @param array<string,string> $casts
     */
    protected function buildModelFileContents(string $modelClass, string $table, array $casts): string
    {
        $castBlock = '';
        if (!empty($casts)) {
            $castBlock = "\n\n    protected \$casts = [\n";
            foreach ($casts as $column => $cast) {
                $castBlock .= "        '{$column}' => '{$cast}',\n";
            }
            $castBlock .= "    ];\n";
        }

        return <<<PHP
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class {$modelClass} extends Model
{
    use HasFactory;{$castBlock}
}

PHP;
    }

    /**
     * @param array<string,string> $castsToAdd
     */
    protected function insertCastsIntoModel(string $content, array $castsToAdd): string
    {
        if (empty($castsToAdd)) {
            return $content;
        }

        if (preg_match('/protected\s+\$casts\s*=\s*\[(.*?)\];/s', $content, $matches, PREG_OFFSET_CAPTURE)) {
            $inner = $matches[1];
            $insertPos = $inner[1] + strlen($inner[0]);
            $addition = '';
            foreach ($castsToAdd as $column => $cast) {
                $addition .= "\n        '{$column}' => '{$cast}',";
            }
            return substr($content, 0, $insertPos) . $addition . substr($content, $insertPos);
        }

        $block = $this->buildCastsPropertyBlock($castsToAdd);
        return $this->insertPropertyBeforeClassClosing($content, $block);
    }

    /**
     * @param array<string,string> $casts
     */
    protected function buildCastsPropertyBlock(array $casts): string
    {
        $lines = ["    protected \$casts = ["];
        foreach ($casts as $column => $cast) {
            $lines[] = "        '{$column}' => '{$cast}',";
        }
        $lines[] = "    ];";
        return implode("\n", $lines);
    }

    protected function insertPropertyBeforeClassClosing(string $content, string $propertyBlock): string
    {
        $pos = strrpos($content, '}');
        if ($pos === false) {
            return rtrim($content) . "\n\n" . $propertyBlock . "\n";
        }
        $before = rtrim(substr($content, 0, $pos));
        $after = substr($content, $pos);
        return $before . "\n\n" . $propertyBlock . "\n" . $after;
    }
}
