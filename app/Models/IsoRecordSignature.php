<?php

namespace App\Models;

use App\Models\IsoRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * M14.3 record signature/signatory line.
 */
class IsoRecordSignature extends Model
{
    protected $table = 'iso_record_signatures';
    protected $guarded = ['id'];
    protected $casts = ['signature_date' => 'date'];

    public function record()
    {
        return $this->belongsTo(IsoRecord::class, 'record_id');
    }

    /** Inline data URI used by the PDF signature component. */
    public function getSignatureImageDataUriAttribute(): string
    {
        $path = (string) ($this->signature_image_path ?? '');
        if ($path === '') {
            return '';
        }

        $candidates = [];
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            $candidates[] = $path;
        } else {
            $candidates[] = public_path($path);
            $candidates[] = storage_path('app/public/' . $path);
            $candidates[] = storage_path('app/' . $path);
            $candidates[] = base_path($path);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (!is_file($candidate) || !is_readable($candidate)) {
                continue;
            }

            $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
            $mime = match ($extension) {
                'png' => 'image/png',
                'jpg', 'jpeg' => 'image/jpeg',
                'gif' => 'image/gif',
                'webp' => 'image/webp',
                'svg' => 'image/svg+xml',
                default => '',
            };
            if ($mime === '') {
                return '';
            }

            $contents = @file_get_contents($candidate);
            if ($contents === false) {
                return '';
            }

            return 'data:' . $mime . ';base64,' . base64_encode($contents);
        }

        return '';
    }
}
