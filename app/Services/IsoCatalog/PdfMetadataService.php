<?php

namespace App\Services\IsoCatalog;

use App\Models\FlinkISO\Record;
use App\Models\IsoRecord;
use App\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M14.3 metadata injection for enhanced PDFs.
 *
 * The `injectMetadata()` signature is the record-level contract used by tests
 * and record-specific exports. `injectReportMetadata()` is the tolerant
 * report-level variant used when a report contains many records and has no
 * single document version/approval row.
 */
class PdfMetadataService
{
    public function __construct(
        private readonly BrandingService $branding,
        private readonly SignatureService $signatures,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function injectMetadata(array $data, IsoRecord $record): array
    {
        return $this->merge($data, $record);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function injectReportMetadata(array $data, ?Record $record = null): array
    {
        return $this->merge($data, $record);
    }

    public function catalogVersion(): string
    {
        try {
            if (!Schema::hasTable('iso_catalog_versions')) {
                return '1.0.0';
            }

            $versionNo = (int) DB::table('iso_catalog_versions')->where('status', 'published')->max('version_no');
            if ($versionNo > 0) {
                $release = DB::table('iso_catalog_versions')
                    ->where('version_no', $versionNo)
                    ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.release_version')) AS release_version")
                    ->value('release_version');
                if (is_scalar($release) && trim((string) $release) !== '') {
                    return (string) $release;
                }
                return (string) $versionNo;
            }
        } catch (\Throwable) {
            // Older installs may not have the catalog version table yet.
        }

        return '1.0.0';
    }

    /** @return array{approver_name: string, approval_date: string, signature: string} */
    public function approvalMetadata(?Record $record): array
    {
        if ($record === null) {
            return ['approver_name' => '', 'approval_date' => '', 'signature' => ''];
        }

        $approver = $record->approver;
        $name = '';
        if ($approver instanceof User) {
            $name = (string) ($approver->full_name ?? $approver->name ?? '');
        }

        $date = $record->common_approval_date;
        $approvalDate = $date instanceof CarbonInterface
            ? $date->format('Y-m-d')
            : (is_scalar($date) && trim((string) $date) !== '' ? (string) $date : '');

        $signature = '';
        $signatureAttribute = $record->getAttribute('signature_image_path');
        if (is_scalar($signatureAttribute) && trim((string) $signatureAttribute) !== '') {
            $signature = (string) $signatureAttribute;
        } elseif ($record instanceof IsoRecord) {
            $signature = $this->latestSignaturePath($record);
        } else {
            $signature = '';
        }

        return [
            'approver_name' => $name,
            'approval_date' => $approvalDate,
            'signature' => $signature,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function merge(array $data, ?Record $record): array
    {
        $catalogVersion = $this->catalogVersion();
        $documentVersion = $record?->common_version;
        if (!is_scalar($documentVersion) || trim((string) $documentVersion) === '') {
            $documentVersion = $data['document_version'] ?? $catalogVersion;
        }

        $generatedBy = $this->userName(auth()->user());
        if ($generatedBy === '') {
            $generatedBy = (string) ($data['generated_by'] ?? 'System');
        }

        $confidentiality = $this->branding->getBranding()['confidentiality_label'];

        return array_merge($data, [
            'document_version' => (string) $documentVersion,
            'catalog_version' => $catalogVersion,
            'approval_metadata' => $this->approvalMetadata($record),
            'generated_date' => now(),
            'generated_by' => $generatedBy,
            'confidentiality_label' => $confidentiality,
            // Backward-compatible alias used by the original M12.6 footer.
            'confidentiality' => $confidentiality,
            'labels' => array_merge((array) ($data['labels'] ?? []), $this->labels()),
        ]);
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        return [
            'document_version' => $this->translate('flinkiso.pdf.meta.document_version', 'Document version'),
            'catalog_version' => $this->translate('flinkiso.pdf.meta.catalog_version', 'Catalog version'),
            'generated_at' => $this->translate('flinkiso.reports.generated_at', 'Generated at'),
            'generated_by' => $this->translate('flinkiso.reports.generated_by', 'Generated by'),
            'confidentiality' => $this->translate('flinkiso.reports.confidential', 'Confidentiality'),
            'approval' => $this->translate('flinkiso.pdf.meta.approval', 'Approval'),
            'approved_by' => $this->translate('flinkiso.pdf.meta.approved_by', 'Approved by'),
            'approval_date' => $this->translate('flinkiso.pdf.meta.approval_date', 'Approval date'),
            'signatures' => $this->translate('flinkiso.pdf.meta.signatures', 'Signatures'),
            'signatory_name' => $this->translate('flinkiso.pdf.meta.signatory_name', 'Name'),
            'signatory_title' => $this->translate('flinkiso.pdf.meta.signatory_title', 'Title'),
            'signature_date' => $this->translate('flinkiso.pdf.meta.signature_date', 'Date'),
            'signature_image' => $this->translate('flinkiso.pdf.meta.signature_image', 'Signature'),
            'page' => $this->translate('flinkiso.pdf.meta.page', 'Page'),
            'of' => $this->translate('flinkiso.pdf.meta.of', 'of'),
            'not_available' => $this->translate('flinkiso.pdf.meta.not_available', '—'),
        ];
    }

    /** @var array<string, array<string, string>> */
    private static array $supplementalCache = [];

    private function translate(string $key, string $fallback): string
    {
        // Greek metadata keys live in the additive M14 file because the frozen
        // 422-key Greek manifest must keep lang/el/flinkiso.php unchanged.
        $supplemental = $this->supplementalTranslations();
        if (isset($supplemental[$key]) && trim((string) $supplemental[$key]) !== '') {
            return (string) $supplemental[$key];
        }

        $value = __($key);
        if ($value === $key || trim((string) $value) === '') {
            $value = __($key, [], 'en');
        }
        if ($value === $key || trim((string) $value) === '') {
            return $fallback;
        }

        return (string) $value;
    }

    /** @return array<string, string> */
    private function supplementalTranslations(): array
    {
        $locale = (string) app()->getLocale();
        if (isset(self::$supplementalCache[$locale])) {
            return self::$supplementalCache[$locale];
        }

        $path = base_path('resources/translations/m14/' . $locale . '.php');
        $flat = [];
        if (is_file($path)) {
            $tree = require $path;
            if (is_array($tree)) {
                $this->flatten($tree, 'flinkiso', $flat);
            }
        }

        return self::$supplementalCache[$locale] = $flat;
    }

    /** @param array<string, mixed> $node @param array<string, string> $out */
    private function flatten(array $node, string $prefix, array &$out): void
    {
        foreach ($node as $key => $value) {
            $path = $prefix . '.' . $key;
            if (is_array($value)) {
                $this->flatten($value, $path, $out);
            } elseif (is_string($value)) {
                $out[$path] = $value;
            }
        }
    }

    private function latestSignaturePath(IsoRecord $record): string
    {
        try {
            if (!Schema::hasTable('iso_record_signatures')) {
                return '';
            }

            return (string) ($record->signatures()
                ->whereNotNull('signature_image_path')
                ->orderByDesc('signature_date')
                ->orderByDesc('id')
                ->value('signature_image_path') ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    private function userName(?User $user): string
    {
        if (!$user instanceof User) {
            return '';
        }

        return trim((string) ($user->full_name ?? $user->name ?? ''));
    }
}
