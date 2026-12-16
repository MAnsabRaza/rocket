<?php

namespace App\View\Components\Flinkiso;

use App\Models\FlinkISO\Record;
use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Services\FlinkISO\DynamicForm\CatalogSchemaService;
use App\Services\FlinkISO\DynamicForm\SafeExpressionEvaluator;
use App\Services\FlinkISO\DynamicForm\ValidationMapper;
use Illuminate\View\Component;

/**
 * Reusable M12.3 dynamic form. No hardcoded field list. Everything is rendered
 * from `iso_catalog_fields` for `module_id` + `edition_id`, pinned to the
 * published `iso_catalog_versions` schema.
 */
class DynamicRecordForm extends Component
{
    public int $module_id;
    public int $edition_id;
    public ?int $record_id;
    public ?int $catalog_version_id;
    public ?int $standard_id;
    public ?string $technical_key;
    public string $formAction;
    public string $formMethod;
    public ?string $cancelUrl;
    public ?string $submitLabel;
    public string $locale;
    public string $moduleKey;
    public string $dir;
    /** @var array<int, IsoCatalogField> */
    public array $fields;
    /** @var array<string, mixed> */
    public array $record_data;
    public ?Record $record;
    public ?IsoCatalogModule $module;
    public ?IsoCatalogEdition $edition;
    public ?int $catalogVersionId;
    public string $releaseVersion;

    /** Common fields accepted by RecordController::validatedPayload() as top-level request keys. */
    private const TOP_LEVEL_FIELDS = [
        'common_department', 'common_process', 'common_responsible_person',
        'common_due_date', 'common_effective_date', 'common_expiry_date',
        'common_risk_level', 'common_version',
    ];

    private CatalogSchemaService $schema;
    private ValidationMapper $mapper;
    private SafeExpressionEvaluator $evaluator;

    public function __construct(
        int $moduleId,
        int $editionId,
        ?int $recordId = null,
        ?int $catalogVersionId = null,
        ?string $locale = null,
        ?int $standardId = null,
        ?string $technicalKey = null,
        ?string $action = null,
        ?string $method = null,
        ?string $cancelUrl = null,
        ?string $submitLabel = null,
    ) {
        $this->module_id = $moduleId;
        $this->edition_id = $editionId;
        $this->record_id = $recordId;
        $this->catalog_version_id = $catalogVersionId;
        $this->locale = $locale ?: app()->getLocale();
        $this->schema = app(CatalogSchemaService::class);
        $this->mapper = app(ValidationMapper::class);
        $this->evaluator = app(SafeExpressionEvaluator::class);

        $this->module = IsoCatalogModule::find($moduleId);
        $this->edition = IsoCatalogEdition::find($editionId);
        $this->moduleKey = $this->module?->technical_key ?? '';
        $this->record = $recordId ? Record::find($recordId) : null;
        $this->standard_id = $standardId ?? $this->record?->standard_id;
        $this->technical_key = $technicalKey ?? $this->record?->technical_key;
        $this->formAction = (string) ($action ?? '');
        $this->formMethod = strtoupper($method ?: 'POST');
        $this->cancelUrl = $cancelUrl;
        $this->submitLabel = $submitLabel;
        $this->record_data = (array) ($this->record?->record_data ?? []);
        if ($this->record) {
            $this->record_data['common_status'] = $this->record->status;
            foreach (['common_department', 'common_process', 'common_responsible_person', 'common_due_date',
                         'common_effective_date', 'common_expiry_date', 'common_risk_level', 'common_version'] as $column) {
                if (!isset($this->record_data[$column]) || $this->record_data[$column] === null) {
                    $this->record_data[$column] = $this->record->getAttribute($column);
                }
            }
        } else {
            $this->record_data['common_status'] = 'draft';
        }
        if (!isset($this->record_data['common_version']) || $this->record_data['common_version'] === null || $this->record_data['common_version'] === '') {
            $this->record_data['common_version'] = '1';
        }

        $version = $this->schema->pinnedVersion($editionId, $catalogVersionId);
        $this->catalogVersionId = $version?->id;
        $this->releaseVersion = (string)($version?->snapshot['release_version'] ?? '1.0.0');
        $this->fields = $this->schema->fieldsForModule($moduleId, $editionId, $catalogVersionId);
        $this->dir = $this->locale === 'ar' ? 'rtl' : 'ltr';
    }

    /** Request input name for a catalog field; protected fields are never submitted by name. */
    public function inputName(IsoCatalogField $field): string
    {
        if ($field->isProtected()) return '';
        $key = (string) $field->technical_key;
        if (in_array($key, self::TOP_LEVEL_FIELDS, true)) return $key;
        return 'record_data[' . $key . ']';
    }

    /** Dotted old-input / error-bag key matching inputName(). */
    public function inputKey(IsoCatalogField $field): string
    {
        $key = (string) $field->technical_key;
        if (in_array($key, self::TOP_LEVEL_FIELDS, true)) return $key;
        return 'record_data.' . $key;
    }

    public function render()
    {
        return view('components.flinkiso.dynamic-record-form');
    }

    public function isProtected(IsoCatalogField $field): bool { return $field->isProtected(); }
    public function isReadonly(IsoCatalogField $field): bool { return $this->isProtected($field); }
    public function isRequired(IsoCatalogField $field): bool { return $this->mapper->isRequired($field, $this->record_data, $this->moduleKey); }

    public function isVisible(IsoCatalogField $field): bool
    {
        if ($field->required_rule !== 'conditional') return true;
        $condition = (string)($field->required_condition ?? '');
        return $condition === '' || $this->evaluator->evaluate($condition, $this->record_data, $this->moduleKey);
    }

    public function label(IsoCatalogField $field): string
    {
        return $this->translate((string)$field->label_key, (string)($field->label_en ?? $field->technical_key));
    }

    public function fieldHelp(IsoCatalogField $field): string
    {
        $key = (string)($field->help_key ?? '');
        if ($key === '') return '';
        return $this->translate($key, (string)($field->help_source_en ?? ''));
    }

    public function systemManagedLabel(): string { return $this->translate('flinkiso_catalog.system_managed', 'System managed'); }

    public function inputType(IsoCatalogField $field): string
    {
        $type = (string)$field->data_type;
        if ($type === 'boolean') return 'checkbox';
        if ($type === 'integer') return 'number';
        if ($type === 'decimal') return 'number';
        if ($type === 'date') return 'date';
        if ($type === 'datetime') return 'datetime-local';
        if ($type === 'attachment') return 'file';
        return 'text';
    }

    public function isTextarea(IsoCatalogField $field): bool { return $field->data_type === 'text'; }
    public function isJson(IsoCatalogField $field): bool { return $field->data_type === 'json'; }
    public function isAttachment(IsoCatalogField $field): bool { return $field->data_type === 'attachment'; }
    public function isEnum(IsoCatalogField $field): bool { return $field->data_type === 'enum'; }
    public function isRelation(IsoCatalogField $field): bool { return str_starts_with((string)$field->data_type, 'relation:'); }

    public function fieldValue(IsoCatalogField $field): string
    {
        $value = $this->record_data[$field->technical_key] ?? null;
        if ($value instanceof \DateTimeInterface) {
            return $field->data_type === 'datetime' ? $value->format('Y-m-d\TH:i') : $value->format('Y-m-d');
        }
        if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $value === null ? '' : (string)$value;
    }

    public function jsonValue(IsoCatalogField $field): string
    {
        $value = $this->record_data[$field->technical_key] ?? [];
        if (is_string($value)) return $value;
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<int, array{value:string,label:string}> */
    public function lookupOptions(IsoCatalogField $field): array
    {
        $field->loadMissing('lookup.activeValues');
        $values = $field->lookup?->activeValues ?? collect();
        return $values->map(fn ($v) => [
            'value' => (string)$v->value_key,
            'label' => $this->translate((string)($v->label_key['en'] ?? ''), (string)$v->value_key, (string)$v->value_key),
        ])->all();
    }

    /** @return array<int, array{value:string,label:string}> */
    public function relationOptions(IsoCatalogField $field): array { return $this->schema->relationOptions($field); }

    public function jsonSchema(IsoCatalogField $field): ?array { return $this->schema->jsonSchemaFor($field); }

    public function maxLength(IsoCatalogField $field): ?int
    {
        if (preg_match('/^string:(\d+)$/', (string)$field->data_type, $m)) return (int)$m[1];
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-002') continue;
            $p = (array)($rule->pivot?->parameters ?? []);
            if (is_string($p)) $p = json_decode($p, true) ?: [];
            if (isset($p['max'])) return (int)$p['max'];
        }
        return null;
    }

    /** @return array<string, mixed> */
    public function validationParameters(IsoCatalogField $field): array { return (array)($field->validation_parameters ?? []); }

    public function requiredCondition(IsoCatalogField $field): string { return (string)($field->required_condition ?? ''); }

    public function referenceField(IsoCatalogField $field): ?string
    {
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-021') continue;
            $p = (array)($rule->pivot?->parameters ?? []);
            if (is_string($p)) $p = json_decode($p, true) ?: [];
            if (!empty($p['reference_field'])) return (string)$p['reference_field'];
        }
        return null;
    }

    /** @return array<int, string> */
    public function allowedMime(IsoCatalogField $field): array
    {
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-010') continue;
            $p = (array)($rule->pivot?->parameters ?? []);
            if (is_string($p)) $p = json_decode($p, true) ?: [];
            if (!empty($p['allowed_mime'])) return array_map('strval', (array)$p['allowed_mime']);
        }
        return [];
    }

    public function maxFiles(IsoCatalogField $field): int
    {
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-010') continue;
            $p = (array)($rule->pivot?->parameters ?? []);
            if (is_string($p)) $p = json_decode($p, true) ?: [];
            if (isset($p['max_files'])) return (int)$p['max_files'];
        }
        return 5;
    }

    public function maxSizeMb(IsoCatalogField $field): int
    {
        foreach ($field->validationRules as $rule) {
            if ($rule->rule_id !== 'VR-010') continue;
            $p = (array)($rule->pivot?->parameters ?? []);
            if (is_string($p)) $p = json_decode($p, true) ?: [];
            if (isset($p['max_size_mb'])) return (int)$p['max_size_mb'];
        }
        return 20;
    }

    private function translate(string $key, string $fallback = '', ?string $keyFallback = null): string
    {
        if ($key === '') return $fallback;
        $translated = __($key);
        if ($translated === $key || trim((string)$translated) === '') return $fallback;
        return (string)$translated;
    }
}
