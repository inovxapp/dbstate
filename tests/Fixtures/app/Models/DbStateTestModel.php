<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DbStateTestModel extends Model
{
    use HasFactory;

    protected $table = 'dbstate_test_entities';

    public $timestamps = false;

    protected $casts = [
        'json_payload' => 'array',
        'flagged_at' => 'datetime',
        'is_active' => 'boolean',
    ];
}
