<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Internal paths (derived from database_root)
    |--------------------------------------------------------------------------
    | When these values stay null, ConfigHelper automatically builds the
    | sub-directories from database_root.
    */
    'base_dir' => null,
    'actions_dir' => null,
    'import_dir' => null,
    'table_spec_dir' => null,
    'package_tables_dir' => null,

    /*
    |--------------------------------------------------------------------------
    | Artifacts definitions
    |--------------------------------------------------------------------------
    */
    'table_spec_file' => 'dbstate_actions.dbstate.php',
    'actions_table' => 'dbstate_actions',
    'table_spec_extensions' => ['.dbstate.php', '.dbsync.php'],

    /*
    |--------------------------------------------------------------------------
    | Production behaviors
    |--------------------------------------------------------------------------
    */
    'auto_apply_prod' => true,
    'allow_delete_prod' => true,

    /*
    |--------------------------------------------------------------------------
    | Startup hooks
    |--------------------------------------------------------------------------
    */
    'enable_startup_prune' => true,
    'enable_startup_overlap_notice' => true,
    'enable_local_compress' => true,

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    */
    'backup' => [
        'prompt' => true,
        'dir' => null,
        'keep' => 3,
        'method' => 'auto',
    ],
];
