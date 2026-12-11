<?php

return [
    /*
    |--------------------------------------------------------------------------
    | M14.3 PDF branding
    |--------------------------------------------------------------------------
    |
    | These values are intentionally configuration-driven so deployments can
    | rebrand PDF outputs without touching Blade templates or report services.
    | The logo path is resolved relative to the project root/public/storage.
    |
    */
    // Empty means "use the existing site name" so M12.6/M14.2 PDFs remain
    // visually backward compatible until a deployment sets a brand name.
    'organization_name' => env('FLINKISO_BRAND_ORGANIZATION_NAME', ''),
    'organization_address' => env('FLINKISO_BRAND_ORGANIZATION_ADDRESS', ''),
    'organization_contact' => env('FLINKISO_BRAND_ORGANIZATION_CONTACT', ''),
    'logo_path' => env('FLINKISO_BRAND_LOGO_PATH', ''),
    'primary_color' => env('FLINKISO_BRAND_PRIMARY_COLOR', '#0B5FFF'),
    'secondary_color' => env('FLINKISO_BRAND_SECONDARY_COLOR', '#6C757D'),
    'confidentiality_label' => env('FLINKISO_BRAND_CONFIDENTIALITY_LABEL', 'Confidential'),
];
