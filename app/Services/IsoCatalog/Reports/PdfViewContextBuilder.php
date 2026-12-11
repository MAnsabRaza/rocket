<?php

namespace App\Services\IsoCatalog\Reports;

use App\Models\IsoRecord;
use App\Services\IsoCatalog\BrandingService;
use App\Services\IsoCatalog\PdfMetadataService;
use App\Services\IsoCatalog\SignatureService;
use App\User;
use Illuminate\Support\Collection;

/**
 * M14.3 shared view-data builder for both PDF renderers.
 *
 * Keeping this in one place guarantees the frozen M12.6 renderer and the
 * M14.2 additive renderer receive identical branding, metadata and signature
 * context.
 */
class PdfViewContextBuilder
{
    public function __construct(
        private readonly BrandingService $branding,
        private readonly PdfMetadataService $metadata,
        private readonly SignatureService $signatures,
    ) {}

    /** @return array<string, mixed> */
    public function build(array $payload, User $user, bool $landscape): array
    {
        $record = $payload['record'] ?? null;
        $record = $record instanceof IsoRecord ? $record : null;

        $data = $this->metadata->injectReportMetadata($payload, $record);
        $branding = $this->branding->getBranding();
        $colors = $this->branding->getColors();

        $signatures = $record instanceof IsoRecord
            ? $this->signatures->getSignatures($record)
            : ($payload['signatures'] ?? collect());
        if (is_array($signatures)) {
            $signatures = collect($signatures);
        }
        if (!$signatures instanceof Collection) {
            $signatures = collect();
        }

        $data['locale'] = app()->getLocale();
        $data['rtl'] = app()->getLocale() === 'ar';
        $data['landscape'] = $landscape;
        $data['user_name'] = (string) ($user->full_name ?? $user->name ?? '');
        $data['organization'] = $branding['organization_name'];
        $data['organization_address'] = $branding['organization_address'];
        $data['organization_contact'] = $branding['organization_contact'];
        $data['logo_data_uri'] = $this->branding->getLogoDataUri();
        $data['primary_color'] = $colors['primary'];
        $data['secondary_color'] = $colors['secondary'];
        $data['signatures'] = $signatures;

        return $data;
    }
}
