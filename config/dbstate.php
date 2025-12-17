<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Root directory for DBState data
    |--------------------------------------------------------------------------
    | All DBState generated files (actions, tables, backups, import, …)
    | are stored in this folder. database_path('dbstate') is used by default.
    | Define DBSTATE_FOLDER to automatically place every generated file under a
    | different base directory.
    */
    'database_root' => database_path('dbstate'),

    /*
    |--------------------------------------------------------------------------
    | Excluded tables
    |--------------------------------------------------------------------------
    | DBState automatically ignores these tables when comparing/importing your
    | schema. This list contains tables created by Laravel and common packages.
    |
    | Add more table names if you don’t want them to be managed by DBState.
    */
    'packages_tables' => [
        // Laravel core
        'migrations',
        'failed_jobs',
        'password_resets',
        'password_reset_tokens',
        'jobs',
        'job_batches',
        'cache',
        'cache_locks',
        'sessions',
        'personal_access_tokens',

        // Laravel notifications
        'notifications',

        // Laravel Telescope
        'telescope_entries',
        'telescope_entries_tags',
        'telescope_monitoring',

        // Laravel Pulse
        'pulse_entries',
        'pulse_aggregates',
        'pulse_values',
        'pulse_monitored_jobs',

        // Laravel cashier
        'subscription_items',
        'subscriptions',

        // Spatie Permission
        'permissions',
        'roles',
        'model_has_permissions',
        'model_has_roles',
        'role_has_permissions',

        // Spatie Webhook Client
        'webhook_calls',

        // Other packages
    ],
];
