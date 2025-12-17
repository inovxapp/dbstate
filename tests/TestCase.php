<?php

namespace Tests;

use InovXapp\DBState\DBStateServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [DBStateServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:3p6NwenF/MOEcQ5mDPZ0aGztG5DPDp6zHWkYNcT0R0g=');

        $defaultConnection = env('DB_CONNECTION', 'sqlite');
        $app['config']->set('database.default', $defaultConnection);
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }

    protected function resolveApplicationPath($path)
    {
        if ($path === 'app') {
            return __DIR__ . '/Fixtures/app';
        }

        return parent::resolveApplicationPath($path);
    }
}
