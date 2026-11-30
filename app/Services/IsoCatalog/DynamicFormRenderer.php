<?php

namespace App\Services\IsoCatalog;

use App\Models\IsoCatalogEdition;
use App\Models\IsoCatalogField;
use App\Models\IsoCatalogModule;
use App\Models\IsoCatalogStandard;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;

/** Builds a render-ready, locale-aware form schema solely from catalog rows. */
class DynamicFormRenderer
{
    /** @return array{locale:string,direction:string,fields:array<int,array<string,mixed>>} */
    public function forModule(int $moduleId, ?string $locale = null): array
    {
        $module = IsoCatalogModule::active()->findOrFail($moduleId);
        $fields = IsoCatalogField::query()->active()->where(function ($q) use ($module) {
            $q->where('module_key', $module->technical_key)->orWhere('module_key', 'ALL');
        })->with(['fieldGroup', 'lookup.activeValues', 'validationRules', 'dependencies'])->orderBy('display_order')->get();
        return $this->schema($fields, $locale, $module->technical_key);
    }

    /** @return array{locale:string,direction:string,fields:array<int,array<string,mixed>>} */
    public function forStandard(int $standardId, ?int $editionId = null, ?string $locale = null): array
    {
        $standard = IsoCatalogStandard::active()->findOrFail($standardId);
        $query = IsoCatalogField::query()->active()->where(function ($q) use ($standard) {
            $q->where('standard_code', $standard->code)->orWhere('module_key', 'ALL');
        });
        if ($editionId !== null) {
            $edition = IsoCatalogEdition::active()->where('standard_id', $standard->id)->findOrFail($editionId);
            $query->where(function ($editionScope) use ($edition) {
                $editionScope->where('reusable_scope', 'common')
                    ->orWhereHas('editions', fn($q) => $q->whereKey($edition->id));
            });
        }
        return $this->schema($query->with(['fieldGroup', 'lookup.activeValues', 'validationRules', 'dependencies'])->orderBy('display_order')->get(), $locale, $standard->code);
    }

    private function schema($fields, ?string $requestedLocale, string $context): array
    {
        $locale = $this->supportedLocale($requestedLocale ?: App::getLocale());
        $direction = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
        return [
            'context' => $context,
            'locale' => $locale,
            'direction' => $direction,
            'fields' => $fields->map(fn(IsoCatalogField $field) => [
                'technical_key' => $field->technical_key,
                'label' => $this->translate($field->label_key, $field->label_en, $locale),
                'label_key' => $field->label_key,
                'data_type' => $field->data_type,
                'required_rule' => $field->required_rule,
                'required_condition' => $field->required_condition,
                'relation_target' => $field->relation_target ?: (preg_match('/^relation:(users|departments|processes)$/', $field->data_type, $relationMatch) ? $relationMatch[1] : null),
                'rtl_rendering' => (bool) $field->rtl_rendering,
                'validation_parameters' => $field->validation_parameters ?? [],
                'validation_rules' => $field->validationRules->pluck('rule_id')->values()->all(),
                'dependencies' => $field->dependencies->map(fn($dependency) => ['technical_key' => $dependency->technical_key, 'type' => $dependency->pivot->dependency_type, 'expression' => $dependency->pivot->expression])->values()->all(),
                'locale_coverage' => $field->locale_coverage ?? ['en'],
                'direction' => $direction,
                'group' => $field->fieldGroup?->technical_key,
                'lookup' => $field->lookup ? [
                    'technical_key' => $field->lookup->technical_key,
                    'values' => $field->lookup->activeValues->map(fn($v) => [
                        'value' => $v->value_key,
                        'label' => $this->translate($v->label_key, $v->value_key, $locale),
                    ])->values()->all(),
                ] : null,
            ])->values()->all(),
        ];
    }

    private function translate($key, ?string $fallback, string $locale): string
    {
        if (is_array($key)) $key = $key[$locale] ?? $key['en'] ?? reset($key) ?: '';
        if (!is_string($key) || $key === '') return $fallback ?: '';
        $value = __($key, [], $locale);
        if ($value !== $key) return (string)$value;
        if ($locale !== 'en') {
            $english = __($key, [], 'en');
            if ($english !== $key) return (string)$english;
        }
        return $fallback ?: $key;
    }

    private function supportedLocale(string $locale): string
    {
        $available = config('flinkiso.locales', ['en', 'el', 'ar', 'ur']);
        if (!in_array($locale, $available, true)) return 'en';
        return $locale;
    }
}
