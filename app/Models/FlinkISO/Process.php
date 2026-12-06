<?php

namespace App\Models\FlinkISO;

use Illuminate\Database\Eloquent\Model;

/** Read-only reference model for the legacy FlinkISO database. */
class Process extends Model
{
    protected $connection = 'flinkiso'; protected $table = 'processes'; public $timestamps = false; protected $guarded = [];
}
