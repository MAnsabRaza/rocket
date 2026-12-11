<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoRecord;
use App\Models\IsoRecordSignature;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * M14.3 signature/signatory component.
 *
 * Signatures are additive child rows of an ISO record. Existing reports work
 * unchanged when a record has no signatures.
 */
class SignatureService
{
    /** @return Collection<int, IsoRecordSignature> */
    public function getSignatures(IsoRecord $record): Collection
    {
        return $record->signatures()->orderBy('signature_date')->orderBy('id')->get();
    }

    /** @param array<string, mixed> $data */
    public function addSignature(IsoRecord $record, array $data): IsoRecordSignature
    {
        $name = trim((string) ($data['signatory_name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('signatory_name is required.');
        }

        $date = $data['signature_date'] ?? null;
        if ($date === null || trim((string) $date) === '') {
            $date = now()->toDateString();
        }

        $imagePath = $data['signature_image_path'] ?? null;
        $imagePath = is_scalar($imagePath) && trim((string) $imagePath) !== ''
            ? (string) $imagePath
            : null;

        return $record->signatures()->create([
            'signatory_name' => $name,
            'signatory_title' => isset($data['signatory_title']) && is_scalar($data['signatory_title'])
                ? trim((string) $data['signatory_title'])
                : null,
            'signature_date' => $date,
            'signature_image_path' => $imagePath,
        ]);
    }
}
