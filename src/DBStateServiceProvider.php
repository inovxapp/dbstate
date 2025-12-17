<?php

namespace InovXapp\DBState;

use Illuminate\Support\ServiceProvider;
use InovXapp\DBState\Commands\CommandMenu;
use InovXapp\DBState\Support\Internal\DbStatePathHelper;

class DBStateServiceProvider extends ServiceProvider
{
    public function register()
    {
        // Register classes, singletons, config, etc.
        $this->mergeConfigFrom(
            DbStatePathHelper::packagePath('config/dbstate.php'),
            'dbstate'
        );
    }

    public function boot()
    {
        if (!$this->app->runningInConsole()) {
            return;
        }

        $configPath = DbStatePathHelper::packagePath('config/dbstate.php');
        $databaseSkeleton = DbStatePathHelper::packagePath('database/dbstate');

        $this->publishes([
            $configPath => DbStatePathHelper::configFilePath(),
        ], 'dbstate-config');

        $this->publishes([
            $databaseSkeleton => DbStatePathHelper::databaseRoot(),
        ], 'dbstate-database');

        $this->publishes([
            $configPath => DbStatePathHelper::configFilePath(),
            $databaseSkeleton => DbStatePathHelper::databaseRoot(),
        ], 'dbstate');

        $this->commands([
            CommandMenu::class,
        ]);
    }
}
