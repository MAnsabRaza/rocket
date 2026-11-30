<?php

namespace App\Models;

use App\User;
use Illuminate\Database\Eloquent\Model;

class IsoCatalogVersion extends Model
{
    protected $table = 'iso_catalog_versions'; protected $guarded = ['id']; protected $casts = ['snapshot' => 'array', 'published_at' => 'datetime'];
    public function standard() { return $this->belongsTo(IsoCatalogStandard::class, 'standard_id'); }
    public function publisher() { return $this->belongsTo(User::class, 'published_by'); }
}
