<?php

namespace Tests\Support\Concerns;

use Illuminate\Support\Facades\File;
use InovXapp\DBState\Support\Internal\ConfigHelper;
use ReflectionClass;

trait InteractsWithDbStateConfig
{
    protected function overrideDbStateConfig(array $overrides): void
    {
        $ref = new ReflectionClass(ConfigHelper::class);

        $defaults = $ref->getMethod('defaults');
        $defaults->setAccessible(true);
        $config = $defaults->invoke(null);

        $config = array_replace_recursive($config, $overrides);

        $applyStorage = $ref->getMethod('applyStorageRoot');
        $applyStorage->setAccessible(true);
        $config = $applyStorage->invoke(null, $config);

        $normalize = $ref->getMethod('normalizeSpecExtensions');
        $normalize->setAccessible(true);
        $config = $normalize->invoke(null, $config);

        $cacheProperty = $ref->getProperty('cache');
        $cacheProperty->setAccessible(true);
        $cacheProperty->setValue($config);
    }

    protected function useTemporaryDbStateRoot(string $root): void
    {
        File::ensureDirectoryExists($root);

        $this->overrideDbStateConfig([
            'database_root' => $root,
            'table_spec_dir' => $root . '/tables',
            'package_tables_dir' => $root . '/tables/from_packages',
            'import_dir' => $root . '/import',
            'base_dir' => $root . '/actions',
            'actions_dir' => $root . '/actions',
        ]);
    }

    protected function resetDbStateConfig(): void
    {
        ConfigHelper::refresh();
    }
}
