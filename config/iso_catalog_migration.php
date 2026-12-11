<?php

/*
|--------------------------------------------------------------------------
| M14.1 Legacy Data Migration Utilities
|--------------------------------------------------------------------------
| Configuration only. This file does not migrate anything. Every mapping and
| classification rule is data, so a reviewer can audit it without reading PHP.
|
| source_connection
|   Database connection used by the read-only classifier. NULL means the
|   application's default connection (the database that holds the legacy
|   iso_overlay_* and iso_content_* tables). Production must be queried with a
|   read-only database user; the classifier never writes.
|
| known_classifications
|   Explicit decisions that already exist in the frozen M11 document. They win
|   over the generic M11 §8.2 rules, because M11 §8.4 already classified the
|   three production overlays. The conflict between §8.2 and §8.4 for
|   m8-staging-test is documented in docs/M14.1_Classification_Criteria.md.
|
| mappings
|   M11 §10.2 default field mappings. A numeric entry means "copy this legacy
|   value to this new field". A string key => source key means "copy the source
|   field into this new field" (used for the one-to-many approval mapping).
*/

return [

    'source_connection' => env('ISO_CATALOG_MIGRATION_SOURCE'),

    'backup_path' => 'app/backups',

    'report_path' => 'app/reports/migration',

    'estimated_seconds_per_record' => 0.05,

    /*
    | A key that contains one of these tokens is evidence of a test scenario.
    | String matching is case-insensitive and token-based, not a substring
    | match on arbitrary words (so "attestation" is not test data).
    */
    'test_key_patterns' => [
        'test', 'testing', 'staging', 'demo', 'sample', 'dummy', 'fixture',
        'qa', 'e2e', 'm8-', 'm9-test', 'sandbox',
    ],

    'demo_key_patterns' => ['training', 'demo', 'walkthrough'],

    /*
    | Frozen M11 §8.4 decisions for the three records present in the verified
    | 29 November 2026 production inventory. Kept here so the report cites the
    | source instead of reinterpreting the record silently.
    */
    'known_classifications' => [
        'm8-staging-test' => [
            'category' => 'A',
            'basis' => 'M11 §8.4 explicit classification: pre-M9 test overlay',
        ],
        'default_iso_pack' => [
            'category' => 'C',
            'basis' => 'M11 §8.4 explicit classification: intended default content pack',
        ],
        'iso9001_2015_company' => [
            'category' => 'D',
            'basis' => 'M11 §8.4 explicit classification: empty draft, insufficient evidence',
        ],
    ],

    /*
    | M11 §10.2: 15 duplicate keys merged into common fields.
    */
    'mappings' => [
        'qms_doc_version' => ['common_version'],
        'qms_doc_created_date' => ['common_created_date'],
        'qms_doc_effective_date' => ['common_effective_date'],
        'qms_doc_expiry_date' => ['common_expiry_date'],
        'qms_doc_review_date' => ['common_review_date'],
        'qms_doc_owner' => ['common_responsible_person'],
        'qms_doc_status' => ['common_status'],
        'qms_doc_approval_state' => [
            'common_status',
            'common_approved_by' => 'qms_doc_approved_by',
            'common_approval_date' => 'qms_doc_approval_date',
        ],
        'lead_policy_approval_date' => ['common_approval_date'],
        'res_resource_owner' => ['common_responsible_person'],
        'res_resource_review_date' => ['common_review_date'],
        'ops_process_owner' => ['common_responsible_person'],
        'ca_responsible_person' => ['common_responsible_person'],
        'ca_due_date' => ['common_due_date'],
        'env_aspect_review_date' => ['common_review_date'],
    ],

    /*
    | Target-side schema used by validateMapping(). These are the 15 common
    | fields from M11 Section 10 plus the status vocabulary accepted by the
    | M12.1 record lifecycle. Unknown common_* targets are rejected so a typo
    | cannot silently create a field that the catalog does not define.
    */
    'target_fields' => [
        'common_version' => ['type' => 'string', 'max' => 64],
        'common_created_date' => ['type' => 'date'],
        'common_effective_date' => ['type' => 'date'],
        'common_expiry_date' => ['type' => 'date'],
        'common_review_date' => ['type' => 'date'],
        'common_responsible_person' => ['type' => 'string', 'max' => 255],
        'common_status' => [
            'type' => 'enum',
            'values' => [
                'draft', 'pending', 'submitted', 'returned', 'approved',
                'published', 'active', 'inactive', 'open', 'closed',
                'completed', 'cancelled', 'archived',
            ],
        ],
        'common_approved_by' => ['type' => 'string', 'max' => 255],
        'common_approval_date' => ['type' => 'date'],
        'common_due_date' => ['type' => 'date'],
    ],

    /*
    | M11 §10.2 states obsolete maps to archived. No other rewrite is assumed;
    | anything else is reported for human review instead of guessed.
    */
    'value_maps' => [
        'common_status' => [
            'obsolete' => 'archived',
            'expired' => 'archived',
        ],
    ],
];
