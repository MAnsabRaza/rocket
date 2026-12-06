<?php

namespace Database\Seeders\M12;

use App\Models\FlinkISO\CatalogLookupSet;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogLookupSet;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Seeds the frozen 141-field dictionary (15 common + 126 module fields).
 * Existing rows are updated without touching technical keys or resurrecting a
 * retired/active status, so a re-run after publication stays immutable-safe.
 */
class FieldSeeder extends M12Seeder
{
    /** @return array<int, array<string, string>> */
    public static function rows(): array
    {
        $path = base_path('docs/M11_Field_Dictionary_v1.4.1.csv');
        if (!is_file($path)) throw new RuntimeException('The frozen M11 v1.4.1 field dictionary is missing.');
        $handle = fopen($path, 'rb');
        if (!$handle) throw new RuntimeException('Unable to open the frozen M11 field dictionary.');
        $headers = fgetcsv($handle);
        if (!$headers) throw new RuntimeException('The M11 field dictionary has no header.');
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) throw new RuntimeException('Malformed M11 CSV row ' . (count($rows) + 2));
            $rows[] = array_combine($headers, $values);
        }
        fclose($handle);
        if (count($rows) !== 141) throw new RuntimeException('Expected 141 frozen fields, parsed ' . count($rows) . '.');
        return $rows;
    }

    /** @return array<string, string> help_key => English source */
    public static function helpSources(): array
    {
        $path = base_path('docs/M11_Greek_Coverage_Manifest_v1.4.1.csv');
        if (!is_file($path)) return [];
        $handle = fopen($path, 'rb');
        $headers = fgetcsv($handle);
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        $map = [];
        while (($values = fgetcsv($handle)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            if (str_starts_with((string) ($row['key'] ?? ''), 'flinkiso.help.')) {
                $map[(string) $row['key']] = (string) ($row['source_en'] ?? '');
            }
        }
        fclose($handle);
        return $map;
    }

    public static function standardCode(string $standard): ?string
    {
        return preg_match('/^ISO\s+([0-9]+):/', trim($standard), $m) ? 'ISO' . $m[1] : null;
    }

    public function run(): void
    {
        $this->enter();

        DB::transaction(function (): void {
            $created = 0;
            $updated = 0;
            $helpSources = self::helpSources();

            foreach (self::rows() as $row) {
                $key = trim((string) $row['technical_key']);
                if ($key === '') throw new RuntimeException('A dictionary row has an empty technical_key.');

                $group = IsoCatalogFieldGroup::where('technical_key', $row['field_group'])->value('id');
                if (!$group) throw new RuntimeException("Field group {$row['field_group']} must be seeded before fields.");

                $standardCode = self::standardCode((string) $row['standard']);
                $standardId = $standardCode ? IsoCatalogStandard::where('code', $standardCode)->value('id') : null;
                if ($standardCode && !$standardId) throw new RuntimeException("Standard {$standardCode} must be seeded before fields.");

                $lookupSetId = null;
                if (preg_match('/^LKP_[A-Z0-9_]+$/', trim((string) $row['lookup_source']))) {
                    $lookupSetId = CatalogLookupSet::where('set_key', trim((string) $row['lookup_source']))->value('id');
                    if (!$lookupSetId) throw new RuntimeException("Lookup set {$row['lookup_source']} must be seeded before fields.");
                }

                $parameters = null;
                if (trim((string) $row['validation_parameters']) !== '') {
                    $parameters = json_decode((string) $row['validation_parameters'], true);
                    if (!is_array($parameters)) throw new RuntimeException("Invalid validation_parameters JSON for {$key}.");
                }

                $field = IsoCatalogField::firstOrNew(['technical_key' => $key]);
                $attributes = [
                    'label_key' => $row['greek_key'] ?: 'flinkiso.fields.' . $key,
                    'field_group_id' => $group,
                    'data_type' => $row['data_type'],
                    'required_rule' => $row['required_rule'] ?: 'optional',
                    'required_condition' => $row['required_condition'] ?: null,
                    'validation_parameters' => $parameters,
                    'reusable_scope' => ($row['module'] ?? '') === 'ALL' ? 'common' : 'module',
                    'locale_coverage' => ['en', 'el', 'ar'],
                    'rtl_rendering' => false,
                    'label_en' => $row['label_en'] ?: null,
                    'module_key' => $row['module'] ?: null,
                    'standard_code' => $standardCode,
                    'standard_id' => $standardId,
                    'edition_applicability' => $row['edition_applicability'] ?: null,
                    'lookup_key' => $row['lookup_source'] ?: null,
                    'lookup_source' => $row['lookup_source'] ?: null,
                    'lookup_set_id' => $lookupSetId,
                    'relation_target' => preg_match('/^relation:(users|departments|processes)$/', (string) $row['data_type'], $m) ? $m[1] : null,
                    'legacy_key' => $row['legacy_key'] ?: null,
                    'clause_verification' => $row['clause_verification'] ?: null,
                    'verification_level' => $row['verification_level'] ?: null,
                    'permission_family' => $row['permission_family'] ?: null,
                    'edit_permission' => $row['edit_permission'] ?: null,
                    'record_scope_rule' => $row['record_scope_rule'] ?: null,
                    'report_usage' => $row['report_usage'] ?: null,
                    'greek_key' => $row['greek_key'] ?: null,
                    'help_key' => $row['help_key'] ?: null,
                    'help_source_en' => $helpSources[$row['help_key']] ?? null,
                    'greek_coverage' => $row['greek_coverage'] ?: null,
                    'notes' => $row['notes'] ?: null,
                    'display_order' => (int) $row['field_no'],
                    'import_export_key' => $key,
                    'version' => 1,
                    'audit_required' => true,
                    'editable' => ($row['write_policy'] ?? 'ordinary') !== 'system_only',
                    'write_policy' => $row['write_policy'] ?: 'ordinary',
                    'import_api_rule' => $row['import_api_rule'] ?: 'validate_as_user_input',
                ];
                // Status is set once. A later publish transitions proposed -> active
                // through the controlled publication path, not by re-seeding.
                if (!$field->exists) $attributes['status'] = $row['status'] ?: 'proposed';
                $field->fill($attributes)->save();
                $field->wasRecentlyCreated ? $created++ : $updated++;
            }

            $this->expect('iso_catalog_fields', 141);
            $this->expect('iso_catalog_fields', 15, ['module_key' => 'ALL']);
            $this->report('fields', $created, $updated);
        });
    }
}
