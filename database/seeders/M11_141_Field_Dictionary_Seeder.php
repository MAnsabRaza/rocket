<?php

namespace Database\Seeders;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogFieldGroup;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class M11_141_Field_Dictionary_Seeder extends Seeder
{
    public function run(): void
    {
        $path = base_path('docs/M11_Field_Dictionary_v1.3.1.csv');
        if (!is_file($path)) throw new RuntimeException('The frozen M11 field dictionary CSV is missing.');
        $handle = fopen($path, 'rb');
        if (!$handle) throw new RuntimeException('Unable to open the frozen M11 field dictionary CSV.');

        DB::transaction(function () use ($handle) {
            $headers = fgetcsv($handle);
            if (!$headers) throw new RuntimeException('The M11 field dictionary CSV has no header.');
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
            $count = 0;
            while (($values = fgetcsv($handle)) !== false) {
                if (count($values) !== count($headers)) throw new RuntimeException('Malformed M11 CSV row ' . ($count + 2));
                $row = array_combine($headers, $values);
                $key = trim($row['technical_key'] ?? '');
                if ($key === '') throw new RuntimeException('A dictionary row has an empty technical_key.');
                $this->seedRelations($row);
                $group = IsoCatalogFieldGroup::where('technical_key', $row['field_group'])->first();
                $rules = [];
                foreach (array_filter(explode(';', $row['validation_rules'] ?? '')) as $rule) {
                    if (preg_match('/^VR-[0-9]{3}$/', trim($rule))) $rules[] = trim($rule);
                }
                $field = IsoCatalogField::updateOrCreate(['technical_key' => $key], [
                    'label_key' => $row['greek_key'] ?: 'flinkiso.fields.' . $key,
                    'label_en' => $row['label_en'], 'data_type' => $row['data_type'],
                    'required_rule' => $row['required_rule'], 'required_condition' => $row['required_condition'] ?: null,
                    'validation_parameters' => $this->jsonOrNull($row['validation_parameters']),
                    'reusable_scope' => $this->scopeFromRow($row),
                    'locale_coverage' => ['en', 'ar'], 'status' => $row['status'] ?: 'proposed',
                    'field_group_id' => $group?->id, 'module_key' => $row['module'] ?: null,
                    'standard_code' => $this->standardCode($row['standard']), 'edition_applicability' => $row['edition_applicability'] ?: null,
                    'lookup_key' => $row['lookup_source'] ?: null, 'legacy_key' => $row['legacy_key'] ?: null,
                    'clause_verification' => $row['clause_verification'] ?: null, 'verification_level' => $row['verification_level'] ?: null,
                    'permission_family' => $row['permission_family'] ?: null, 'edit_permission' => $row['edit_permission'] ?: null,
                    'record_scope_rule' => $row['record_scope_rule'] ?: null, 'report_usage' => $row['report_usage'] ?: null,
                    'greek_key' => $row['greek_key'] ?: null, 'help_key' => $row['help_key'] ?: null,
                    'greek_coverage' => $row['greek_coverage'] ?: null, 'notes' => $row['notes'] ?: null, 'display_order' => (int)$row['field_no'],
                ]);
                $editionIds = $this->editionIds($row['standard'], $row['edition_applicability']);
                $field->editions()->sync($editionIds);
                $field->validationRules()->sync(collect($rules)->mapWithKeys(function ($rule) use ($row) {
                    $ruleModel = \App\Models\IsoCatalogValidationRule::where('rule_id', $rule)->first();
                    return $ruleModel ? [$ruleModel->id => ['parameters' => $this->jsonOrNull($row['validation_parameters'])[$rule] ?? null]] : [];
                })->all());
                $field->clauses()->sync($this->clausesForRow($row));
                $count++;
            }
            if ($count !== 141) throw new RuntimeException("Expected 141 frozen dictionary fields; parsed {$count}.");
        });
        fclose($handle);
    }

    private function seedRelations(array $row): void
    {
        $standardName = trim($row['standard'] ?? '');
        if (preg_match('/^ISO\s+([0-9]+):([0-9]{4})$/', $standardName, $m)) {
            $standard = IsoCatalogStandard::updateOrCreate(['code' => 'ISO' . $m[1]], ['title' => $standardName, 'is_active' => true]);
            preg_match_all('/\b(20[0-9]{2})\b/', ($row['edition_applicability'] ?? '') . ' ' . $standardName, $years);
            foreach (array_unique(array_map('intval', $years[1])) as $year) {
                IsoCatalogEdition::updateOrCreate(['standard_id' => $standard->id, 'version_year' => $year], ['status' => 'active']);
            }
        }
        $module = trim($row['module'] ?? '');
        if ($module !== '' && $module !== 'ALL') {
            $moduleModel = IsoCatalogModule::updateOrCreate(['technical_key' => $module], ['name' => ['en' => $module], 'is_active' => true]);
            $group = trim($row['field_group'] ?? '');
            if ($group !== '') IsoCatalogFieldGroup::updateOrCreate(['technical_key' => $group], ['module_id' => $moduleModel->id, 'name' => ['en' => $group]]);
        } elseif (trim($row['field_group'] ?? '') !== '') {
            IsoCatalogFieldGroup::updateOrCreate(['technical_key' => $row['field_group']], ['module_id' => null, 'name' => ['en' => $row['field_group']]]);
        }
    }

    private function editionIds(string $standardName, string $applicability): array
    {
        $code = $this->standardCode($standardName); $id = IsoCatalogStandard::where('code', $code)->value('id');
        if (!$id) return [];
        preg_match_all('/\b(20[0-9]{2})\b/', $applicability . ' ' . $standardName, $matches);
        return IsoCatalogEdition::where('standard_id', $id)->whereIn('version_year', array_unique(array_map('intval', $matches[1])))->pluck('id')->all();
    }

    private function clausesForRow(array $row): array
    {
        $standard = trim($row['standard'] ?? '');
        if (!preg_match('/^ISO\s+([0-9]+):([0-9]{4})$/', $standard, $m)) return [];
        $editionId = IsoCatalogEdition::whereHas('standard', fn($q) => $q->where('code', 'ISO' . $m[1]))->where('version_year', (int)$m[2])->value('id');
        if (!$editionId) return [];
        preg_match_all('/§\s*([0-9]+(?:\.[0-9]+)*)/', $row['clause_mapping'] ?? '', $matches);
        $ids = [];
        foreach (array_unique($matches[1]) as $clause) {
            $ids[] = \App\Models\IsoCatalogClause::updateOrCreate(['edition_id' => $editionId, 'clause_number' => $clause], ['structure_verified_status' => $row['clause_verification'] ?: 'unverified'])->id;
        }
        return $ids;
    }

    private function standardCode(string $standard): ?string
    {
        return preg_match('/^ISO\s+([0-9]+):/', trim($standard), $m) ? 'ISO' . $m[1] : null;
    }

    private function scopeFromRow(array $row): string
    {
        return ($row['module'] ?? '') === 'ALL' ? 'common' : 'module';
    }

    private function jsonOrNull(?string $value): ?array
    {
        if (!$value) return null;
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) throw new RuntimeException('Invalid JSON in M11 validation_parameters.');
        return $decoded;
    }
}
