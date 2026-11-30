<?php

namespace App\Models\FlinkISO;

use Illuminate\Database\Eloquent\Model;

/** Read-only reference model for the legacy FlinkISO database. */
class Department extends Model
{
    protected $connection = 'flinkiso'; protected $table = 'departments'; public $timestamps = false; protected $guarded = [];
}
