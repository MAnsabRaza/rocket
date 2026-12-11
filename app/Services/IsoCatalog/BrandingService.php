<?php

namespace App\Services\IsoCatalog;

/**
 * M14.3 branding configuration resolver.
 *
 * All methods are read-only and safe to call from report renderers. Missing
 * optional values degrade to empty strings / default colors rather than
 * throwing, so existing PDFs keep rendering after the M14.3 upgrade.
 */
class BrandingService
{
    /** @return array<string, string> */
    public function getBranding(): array
    {
        $config = (array) config('flinkiso_branding', []);

        return [
            'organization_name' => $this->string($config['organization_name'] ?? null, $this->fallbackOrganizationName()),
            'organization_address' => $this->string($config['organization_address'] ?? null),
            'organization_contact' => $this->string($config['organization_contact'] ?? null),
            'logo_path' => $this->string($config['logo_path'] ?? null),
            'primary_color' => $this->color($config['primary_color'] ?? null, '#0B5FFF'),
            'secondary_color' => $this->color($config['secondary_color'] ?? null, '#6C757D'),
            'confidentiality_label' => $this->string($config['confidentiality_label'] ?? null, 'Confidential'),
        ];
    }

    /** Absolute path to an existing logo, or an empty string when none exists. */
    public function getLogoPath(): string
    {
        $configured = $this->getBranding()['logo_path'];
        if ($configured === '') {
            return '';
        }

        // Never fetch remote URLs from the PDF process.
        if (preg_match('#^https?://#i', $configured) === 1) {
            return '';
        }

        $candidates = [];
        if ($this->isAbsolutePath($configured)) {
            $candidates[] = $configured;
        } else {
            $candidates[] = public_path($configured);
            $candidates[] = storage_path('app/public/' . $configured);
            $candidates[] = storage_path('app/' . $configured);
            $candidates[] = base_path($configured);
        }

        foreach (array_unique($candidates) as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /** @return array{primary: string, secondary: string} */
    public function getColors(): array
    {
        $branding = $this->getBranding();

        return [
            'primary' => $branding['primary_color'],
            'secondary' => $branding['secondary_color'],
        ];
    }

    /** Inline data URI for mPDF, or '' when no readable logo is configured. */
    public function getLogoDataUri(): string
    {
        $path = $this->getLogoPath();
        if ($path === '') {
            return '';
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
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

        $contents = @file_get_contents($path);
        if ($contents === false) {
            return '';
        }

        return 'data:' . $mime . ';base64,' . base64_encode($contents);
    }

    private function fallbackOrganizationName(): string
    {
        $settings = [];
        if (function_exists('getGeneralSettings')) {
            try {
                $settings = (array) getGeneralSettings();
            } catch (\Throwable) {
                $settings = [];
            }
        }
        $siteName = $this->string($settings['site_name'] ?? null);

        return $siteName !== '' ? $siteName : (string) config('app.name', 'FlinkISO');
    }

    private function string(mixed $value, string $fallback = ''): string
    {
        if (!is_scalar($value)) {
            return $fallback;
        }
        $value = trim((string) $value);

        return $value !== '' ? $value : $fallback;
    }

    private function color(mixed $value, string $fallback): string
    {
        $value = $this->string($value);
        if (preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $value) === 1) {
            return strtoupper($value);
        }

        return $fallback;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
