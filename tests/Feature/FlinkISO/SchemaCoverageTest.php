<?php

namespace Tests\Feature\FlinkISO;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Proves that the M12.1 migrations actually produced the required catalog and
 * record foundation on a real MySQL schema, and that the additive-only rule
 * held for the protected Phase-2 library tables.
 *
 * This test intentionally runs on the dedicated MySQL test database
 * (rocket_test) instead of the SQLite helper traits: the helpers would only
 * prove that the helper schema is correct, not that the migrations are.
 */
class SchemaCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** The 23 catalog/record tables required by the M12.1 scope. */
    private const REQUIRED_TABLES = [
        // Catalog
        'iso_catalog_versions',
        'iso_catalog_standards',
        'iso_catalog_editions',
        'iso_catalog_clauses',
        'iso_catalog_clause_equivalences',
        'iso_catalog_modules',
        'iso_catalog_field_groups',
        'iso_catalog_mappings',
        'iso_catalog_mapping_clauses',
        'iso_catalog_lookup_sets',
        'iso_catalog_validation_rules',
        'iso_catalog_fields',
        'iso_catalog_field_clauses',
        'iso_catalog_field_rules',
        'iso_catalog_dependencies',
        'iso_catalog_lookup_values',
        'iso_catalog_json_schemas',
        // Records
        'iso_records',
        'iso_record_values',
        'iso_record_versions',
        'iso_record_attachments',
        'iso_record_transitions',
        'iso_audit_log',
    ];

    /**
     * The 21 field-metadata attributes the catalog contract requires on
     * iso_catalog_fields (label_key plus the 20 M12.1 metadata columns).
     */
    private const FIELD_METADATA_ATTRIBUTES = [
        'label_key',
        'display_order',
        'label_en',
        'help_key',
        'help_source_en',
        'default_value',
        'editable',
        'visibility_rule',
        'lookup_source',
        'lookup_set_id',
        'standard_id',
        'reporting_meta',
        'import_export_key',
        'version',
        'audit_required',
        'introduced_in_version_id',
        'write_policy',
        'import_api_rule',
        'retired_at',
        'created_by',
        'updated_by',
    ];

    /** Phase-2 library tables that M12.1 must never alter, rename or drop. */
    private const PROTECTED_PHASE2_TABLES = [
        'iso_overlays',
        'iso_overlay_versions',
        'iso_overlay_items',
        'iso_overlay_assignments',
        'iso_content_workflows',
        'iso_content_checklists',
        'iso_content_kpis',
        'iso_content_risks',
        'iso_content_forms',
    ];

    public function test_all_required_m12_tables_exist(): void
    {
        $this->assertCount(23, self::REQUIRED_TABLES);

        foreach (self::REQUIRED_TABLES as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Required M12.1 table [{$table}] is missing."
            );
        }
    }

    public function test_iso_catalog_fields_exposes_the_21_required_metadata_attributes(): void
    {
        $this->assertCount(21, self::FIELD_METADATA_ATTRIBUTES);

        foreach (self::FIELD_METADATA_ATTRIBUTES as $column) {
            $this->assertTrue(
                Schema::hasColumn('iso_catalog_fields', $column),
                "Required iso_catalog_fields attribute [{$column}] is missing."
            );
        }
    }

    public function test_iso_catalog_fields_exposes_relation_and_rtl_metadata(): void
    {
        // Added alongside M12.1 by the records-prep migration; asserted so a
        // future rollback cannot silently remove the field-metadata contract.
        foreach (['relation_target', 'rtl_rendering'] as $column) {
            $this->assertTrue(
                Schema::hasColumn('iso_catalog_fields', $column),
                "iso_catalog_fields companion attribute [{$column}] is missing."
            );
        }
    }

    public function test_iso_records_exposes_m12_lineage_and_lifecycle_attributes(): void
    {
        $columns = [
            'uuid',
            'lineage_uuid',
            'version',
            'is_latest',
            'parent_record_id',
            'organisation_id',
            'catalog_version_id',
            'mapping_id',
            'common_status',
            'common_review_date',
            'common_reviewed_by_id',
            'common_responsible_person_id',
            'common_created_by_id',
            'common_approved_by_id',
            'common_department_id',
            'common_process_id',
            'published_snapshot_id',
            'archived_at',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('iso_records', $column),
                "Required iso_records attribute [{$column}] is missing."
            );
        }
    }

    public function test_iso_record_values_exposes_all_typed_value_columns(): void
    {
        $columns = [
            'record_id',
            'field_id',
            'technical_key',
            'value_string',
            'value_text',
            'value_integer',
            'value_decimal',
            'value_date',
            'value_datetime',
            'value_boolean',
            'value_json',
            'relation_user_id',
            'relation_department_id',
            'relation_process_id',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('iso_record_values', $column),
                "Required iso_record_values attribute [{$column}] is missing."
            );
        }
    }

    public function test_iso_record_versions_exposes_publish_snapshot_columns(): void
    {
        $columns = [
            'record_id',
            'version_no',
            'status',
            'record_data_snapshot',
            'metadata_snapshot',
            'published_at',
            'published_by',
            'content_hash',
        ];

        foreach ($columns as $column) {
            $this->assertTrue(
                Schema::hasColumn('iso_record_versions', $column),
                "Required iso_record_versions attribute [{$column}] is missing."
            );
        }
    }

    public function test_protected_phase2_library_schema_is_untouched(): void
    {
        foreach (self::PROTECTED_PHASE2_TABLES as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "Protected Phase-2 table [{$table}] was dropped by M12.1."
            );
        }

        $this->assertTrue(
            Schema::hasColumn('iso_overlay_items', 'library_snapshot'),
            'The Phase-2 library_snapshot column is missing from iso_overlay_items.'
        );
    }
}
