<?php

namespace App\Models\FlinkISO;

use App\User;
use Illuminate\Database\Eloquent\Model;

/** Published versions are immutable snapshots; edits always create a new draft. */
class RecordVersion extends Model
{
    protected $table = 'iso_record_versions'; protected $guarded = ['id'];
    protected $casts = ['record_data_snapshot' => 'array', 'metadata_snapshot' => 'array', 'published_at' => 'datetime'];
    protected static function booted(): void
    {
        static::saving(function (self $version): void {
            if ($version->exists) throw new \DomainException('Record snapshots are immutable; create a new version.');
        });
        static::deleting(function (self $version): void {
            throw new \DomainException('Record snapshots cannot be deleted.');
        });
    }
    public function record() { return $this->belongsTo(Record::class, 'record_id'); }
    public function publisher() { return $this->belongsTo(User::class, 'published_by'); }
}
