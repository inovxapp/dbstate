<?php

// 1 - TABLE NAME
$TableName = "users";

// 2 - DESIRED STATE
$DesiredTableState = [
    // Auto-increment identifier (same as $table->id())
    'id' => 'id',

    // Simple text column with a length
    'name' => ['string' => 255],

    // Unique column (same as ->unique())
    'email' => ['string' => 255, 'unique'],

    // Example of a non-id primary key
    // (equivalent to ->string('code', 32) then ->primary('code'))
    'code' => ['string' => 32, 'primary'],

    // Other flag examples
    // - nullable: ->nullable()
    // - unsigned: ->unsigned()
    // - default:  ->default('value')
    'age' => ['integer', 'unsigned', 'nullable', 'default' => 0],
];
