# DBState - Advanced Guide

This document complements the README quick start. It assumes you already ran the onboarding flow and now need the details required to operate DBState on real projects.

## 1. Anatomy of a `.dbstate.php` file

Each file describes one table: the real table name (`$TableName`) and the desired schema (`$DesiredTableState`). The array uses the same grammar as Laravel's schema builder.

```php
<?php

$TableName = 'users';

$DesiredTableState = [
    'id'    => 'id',                                // $table->id()
    'name'  => ['string' => 255],                  // $table->string('name', 255)
    'email' => ['string' => 255, 'unique'],        // ->unique()
    'age'   => ['integer', 'unsigned', 'nullable'],
];
```

Key principles:

- Keep one table per file and match the file name with the table (`users.dbstate.php`).
- Always edit the desired state; DBState computes the diff and only applies changes.
- Laravel helpers that add multiple columns (`timestamps()`, `softDeletes()`, `morphs()`, `rememberToken()`...) must be written column by column.

## 2. Types, conversions, and options

### Supported base types

`id`, `string`, `char`, `text`, `integer` (including tiny/small/medium variants), `bigInteger`, `boolean`, `decimal`, `double`, `float`, `json`, `timestamp`, `dateTime`, `date`, `time`.

### MySQL to DBState conversion

- `varchar(n)`, `char(n)` -> `['string' => n]`
- `tinyint(1)` -> `['boolean']`
- `tinyint(n>1)`, `smallint`, `mediumint`, `int` -> `['integer']`
- `bigint` -> `['bigint']`
- `text/mediumtext/longtext` -> `['text']`
- `timestamp/datetime/date/time` -> `['timestamp'/'datetime'/'date'/'time']`
- `json` -> `['json']`

### Column options and indexes

- Flags: `nullable`, `unsigned`, `unique`, `index`, `primary`
- Default value: `'default' => value`
- Comments when supported: `'comment' => '...'`

Single column indexes are handled directly through `unique` or `index`. Composite indexes and foreign keys are planned but currently handled outside of `.dbstate.php`.

### Normalizing numeric types

| Type           | Storage | Signed range                 | Unsigned range              |
| -------------- | ------- | ---------------------------- | --------------------------- |
| `tinyInteger`  | 1 byte  | -128 to 127                  | 0 to 255                    |
| `smallInteger` | 2 bytes | -32,768 to 32,767            | 0 to 65,535                 |
| `mediumInteger`| 3 bytes | -8,388,608 to 8,388,607      | 0 to 16,777,215             |
| `integer`      | 4 bytes | -2,147,483,648 to 2,147,483,647 | 0 to 4,294,967,295      |
| `bigInteger`   | 8 bytes | -9,223,372,036,854,775,808 to 9,223,372,036,854,775,807 | 0 to 18,446,744,073,709,551,615 |

Display width (`int(11)`, `tinyint(4)`) has no effect on storage and Laravel ignores it, so DBState keeps everything as `integer`. Use `bigInteger` when you need a real 64-bit counter and keep the `unsigned` flag whenever you need positive ranges only.

## 3. Advanced column definitions

DBState supports the full Laravel type catalog, including specialized columns.

```php
$DesiredTableState = [
    // Numeric
    'price'      => ['decimal' => [10, 2], 'unsigned', 'default' => 0],
    'ratio'      => ['float' => [8, 3]],
    'score'      => ['double' => [12, 6], 'nullable'],
    'tiny_rank'  => ['tinyInteger', 'unsigned'],
    'big_uid'    => ['bigInteger', 'unsigned'],

    // Strings and binary
    'code'       => ['char' => 8],
    'payload'    => ['binary' => 16],

    // Enumerations
    'status'     => ['enum' => ['draft', 'published', 'archived']],
    'tags'       => ['set' => ['a', 'b', 'c']],

    // Identifiers and network
    'uuid_col'   => ['uuid', 'index'],
    'ulid_col'   => ['ulid', 'unique'],
    'ip'         => ['ipAddress'],
    'mac'        => ['macAddress'],

    // Time and spatial
    'event_at'   => ['dateTimeTz'],
    'wake_time'  => ['timeTz', 'nullable'],
    'position'   => ['point'],
];
```

Notes:

- `decimal`, `float`, and `double` expect `[precision, scale]`.
- `enum` and `set` only exist on engines that expose them (MySQL and MariaDB).
- Spatial columns require GIS support on your database server.

## 4. Database support matrix

- **MySQL / MariaDB**: strings, numerics, boolean, JSON, temporal types, `enum`, `set`, `year`, `binary`, and optional spatial columns. No `jsonb`.
- **PostgreSQL**: string/text, `integer`, `bigInteger`, `boolean`, numeric decimals, `json` and `jsonb`, timestamps with or without timezone, `uuid`, `binary`. Spatial columns arrive via PostGIS. No `set` or native `year`.
- **SQLite**: accepts almost everything thanks to weak typing (text/numeric/blob). `jsonb`, `enum`, `set`, and spatial types are emulated.
- **SQL Server**: string/char/text, `integer`, `bigInteger`, `decimal`, `float`, `datetime`, `date`, `time`, `uuid` (uniqueidentifier), `binary`. No `jsonb` or `set`; spatial columns require enabling geometry/geography types.

DBState checks the Schema Grammar before applying an action plan. Unsupported columns are reported and skipped until you adjust the definition.

## 5. Workflow and commands

- **Main interface**: `php artisan dbstate` walks through the pipeline (CheckDiff -> RunActions -> ImportMyDB -> AuditModels -> RestoreTable). Use `--compact` for smaller diffs or `--with-package-tables` to include the extra package tables.
- **Import**: `php artisan db-sync:importdb` exports the current schema into `.dbstate.php` files inside `app/Console/Commands/dbstate/import/<date>/`. Move the files you want to keep into the `tables/` directory.
- **Diff**: `php artisan db-sync:checkdiff` compares the database with your `.dbstate.php` files and writes action plans under `actions/`.
- **Targeted sync**: `php artisan db-sync:sync <table>` applies the definition for one table.
- **Audit**: run the AuditModels step (interactive or standalone) to detect tables without models or missing `$casts`, which limits false positives during diff.

Action files created by `dbstate:plan` follow the format `<id>_<type>[_<table>].php` (for example `250210-153045-00_delete_column_users.php`). Execute them with `RunActions`; they behave like migrations.

## 6. Organization, configuration, and naming

- **Codebase**: internal logic lives under `app/Console/Commands/dbstate/Commands`. Treat it as internal and only interact through Artisan commands.
- **Central config**: `app/Console/Commands/dbstate/config.php` supersedes the old `config/dbstate.php`. Important keys include `base_dir`, `actions_dir`, `auto_apply_prod`, `allow_delete_prod`, `enable_startup_prune`, `enable_startup_overlap_notice`, `enable_local_compress`, `backup.*`, and `packages_tables`.
- **Directory layout**:
  - `actions/`: versioned plans generated by CheckDiff or `dbstate:plan`.
  - `tables/`: authoritative `.dbstate.php` files.
  - `import/`: raw captures from the import command.
  - `backups/`: optional backups driven by `backup.*` settings.
- **Excluded tables**: Laravel system tables (`migrations`, `failed_jobs`, `jobs`, `sessions`, `personal_access_tokens`, etc.) are ignored by default. Update `packages_tables` if you need to include or exclude more entries.
- **Naming conventions**:
  - `.dbstate.php` files must mirror the real table name (`coins.dbstate.php`).
  - Action IDs are sortable timestamps (`250210-153046-00_delete_column_profiles.php`).

## 7. Limitations and good practices

- Composite indexes, foreign keys, and helper shortcuts are not yet modeled. Declare every column explicitly and manage complex constraints manually.
- Destructive actions respect `auto_apply_prod` and `allow_delete_prod`. Review these settings before touching production environments.
- The tools maintain backward compatibility with legacy file names, but standardize new files immediately to avoid confusion.
- Keep `.dbstate.php` files under source control. Use the generated import files as scaffolding, edit them manually, and treat them as the single source of truth.

Use this guide whenever you need answers that go beyond the quick start: how files are structured, which column types are available, how the CLI workflow is organized, and what configuration levers exist to tailor DBState to complex environments.
