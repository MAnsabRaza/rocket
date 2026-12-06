<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** M12.8 review comments for catalog versions. */
class IsoCatalogVersionComment extends Model
{
    protected $table = 'iso_catalog_version_comments';
    protected $guarded = ['id'];

    public function version()
    {
        return $this->belongsTo(IsoCatalogVersion::class, 'version_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\User::class, 'user_id');
    }
}
