{{-- M12.3 dynamic, data-driven form. No hardcoded field list. --}}
@php
    $errorBag = $errors ?? null;
@endphp
<div
    class="flinkiso-dynamic-record-form"
    data-flinkiso-form
    dir="{{ $dir }}"
    data-locale="{{ $locale }}"
    data-module-key="{{ $moduleKey }}"
    data-catalog-version-id="{{ $catalogVersionId ?? '' }}"
    data-release-version="{{ $releaseVersion }}"
>
    @if ($dir === 'rtl')
        <style>
            .flinkiso-dynamic-record-form[dir="rtl"] .technical-key,
            .flinkiso-dynamic-record-form[dir="rtl"] .numeric-ltr,
            .flinkiso-dynamic-record-form[dir="rtl"] input[type="number"] {
                direction: ltr;
                unicode-bidi: isolate;
            }
        </style>
    @endif
    <div class="form-header mb-3">
        <label class="sr-only" for="flinkiso-locale">{{ __('flinkiso_catalog.choose') }}</label>
        <select name="locale" id="flinkiso-locale" class="form-control form-control-sm" style="max-width: 120px;" data-locale-switcher data-flinkiso-locale>
            @foreach (['en' => 'en', 'el' => 'el', 'ar' => 'ar'] as $localeCode => $localeName)
                <option value="{{ $localeCode }}" @selected($locale === $localeCode)>{{ $localeName }}</option>
            @endforeach
        </select>
    </div>

    <form method="{{ in_array($formMethod, ['GET', 'POST'], true) ? $formMethod : 'POST' }}" @if ($formAction !== '') action="{{ $formAction }}" @endif enctype="multipart/form-data">
        @csrf
        @if (!in_array($formMethod, ['GET', 'POST'], true))
            @method($formMethod)
        @endif
        <input type="hidden" name="module_id" value="{{ $module_id }}">
        @if ($standard_id !== null)
            <input type="hidden" name="standard_id" value="{{ $standard_id }}">
        @endif
        <input type="hidden" name="edition_id" value="{{ $edition_id }}">
        <input type="hidden" name="record_id" value="{{ $record_id ?? '' }}">
        <input type="hidden" name="catalog_version_id" value="{{ $catalogVersionId ?? '' }}">

        @if ($record_id === null)
            <div class="form-group">
                <label for="flinkiso-technical-key">{{ __('flinkiso_catalog.field_labels.technical_key') }}</label>
                <input id="flinkiso-technical-key" type="text" name="technical_key" class="form-control" maxlength="191" value="{{ old('technical_key', $technical_key ?? '') }}">
                <small class="form-text text-muted">{{ __('flinkiso_catalog.technical_key_immutable') }}</small>
            </div>
        @elseif ($technical_key !== null && $technical_key !== '')
            <input type="hidden" name="technical_key" value="{{ $technical_key }}">
        @endif

        @foreach ($fields as $field)
            @php
                $key = $field->technical_key;
                $visible = $isVisible($field);
                $required = $isRequired($field);
                $protected = $isReadonly($field);
                $conditionExpression = $requiredCondition($field);
                $dynamicConditional = $field->required_rule === 'conditional'
                    && $conditionExpression !== ''
                    && !str_starts_with($conditionExpression, 'status_in(')
                    && !str_starts_with($conditionExpression, 'module_in(');
                $renderField = $visible || $dynamicConditional;
                $name = $inputName($field);
                $oldKey = $inputKey($field);
                $help = $fieldHelp($field);
                $helpId = 'flinkiso-help-' . $key;
                $errorId = 'flinkiso-error-' . $key;
                $serverError = $errorBag && method_exists($errorBag, 'first')
                    ? (string) ($errorBag->first($key) ?: $errorBag->first($oldKey))
                    : '';
                $rawValue = $protected ? $fieldValue($field) : old($oldKey, $fieldValue($field));
                if (is_array($rawValue)) $rawValue = json_encode($rawValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $value = $rawValue === null ? '' : (string) $rawValue;
                $jsonFieldValue = $jsonValue($field);
                if (!$protected) {
                    $oldJson = old($oldKey);
                    if ($oldJson !== null) {
                        $jsonFieldValue = is_array($oldJson) ? json_encode($oldJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) $oldJson;
                    }
                }
                $isInvalid = $serverError !== '';
            @endphp

            @if ($renderField)
                <div
                    class="form-group @if ($isInvalid) has-error @endif"
                    data-field-key="{{ $key }}"
                    data-field-type="{{ $field->data_type }}"
                    data-write-policy="{{ $field->write_policy ?? 'ordinary' }}"
                    @if ($dynamicConditional) data-conditional-field="true" @endif
                    @if (!$visible) style="display: none;" @endif
                    data-required-condition="{{ $conditionExpression }}"
                    data-required="{{ $required ? 'true' : 'false' }}"
                    data-validation="{{ json_encode($validationParameters($field), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}"
                    @if ($field->validationRules->contains(fn ($rule) => $rule->rule_id === 'VR-028')) data-vr028="true" @endif
                >
                    <label for="flinkiso-field-{{ $key }}" class="font-weight-bold">
                        {{ $label($field) }}
                        <span class="text-danger required-marker" aria-hidden="true" @if (!$required) style="display: none;" @endif>*</span>
                        @if ($protected)
                            <span class="badge badge-secondary ml-1">{{ $systemManagedLabel() }}</span>
                        @endif
                        @if ($dir === 'rtl')
                            <span class="sr-only"><bdi class="technical-key">{{ $key }}</bdi></span>
                        @endif
                    </label>

                    @if ($protected)
                        <span class="field-tooltip sr-only" title="{{ $systemManagedLabel() }}" aria-label="{{ $systemManagedLabel() }}">{{ $systemManagedLabel() }}</span>
                    @endif

                    @if ($isJson($field))
                        @include('components.flinkiso.json-schema-editor', [
                            'field' => $field,
                            'key' => $key,
                            'inputName' => $name,
                            'jsonValue' => $jsonFieldValue,
                            'schema' => $jsonSchema($field),
                            'readonly' => $protected,
                            'required' => $required,
                        ])
                    @elseif ($isEnum($field))
                        <select
                            id="flinkiso-field-{{ $key }}"
                            @if ($name !== '') name="{{ $name }}" @endif
                            class="form-control @if ($isInvalid) is-invalid @endif"
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                            data-field="{{ $key }}"
                        >
                            <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                            @foreach ($lookupOptions($field) as $option)
                                <option value="{{ $option['value'] }}" @selected($value === $option['value'])>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    @elseif ($isRelation($field))
                        <select
                            id="flinkiso-field-{{ $key }}"
                            @if ($name !== '') name="{{ $name }}" @endif
                            class="form-control @if ($isInvalid) is-invalid @endif"
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                            data-field="{{ $key }}"
                            data-relation="{{ str_replace('relation:', '', $field->data_type) }}"
                        >
                            <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                            @foreach ($relationOptions($field) as $option)
                                <option value="{{ $option['value'] }}" @selected($value === $option['value'])>{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    @elseif ($isAttachment($field))
                        <input
                            id="flinkiso-field-{{ $key }}"
                            type="file"
                            @if ($name !== '') name="{{ $name }}[]" @endif
                            class="form-control-file"
                            multiple
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            @if (count($allowedMime($field))) accept="{{ implode(',', $allowedMime($field)) }}" @endif
                            data-max-files="{{ $maxFiles($field) }}"
                            data-max-size-mb="{{ $maxSizeMb($field) }}"
                            data-field="{{ $key }}"
                            data-rule="VR-010"
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                        >
                    @elseif ($isTextarea($field))
                        <textarea
                            id="flinkiso-field-{{ $key }}"
                            @if ($name !== '') name="{{ $name }}" @endif
                            class="form-control @if ($isInvalid) is-invalid @endif"
                            rows="4"
                            @if ($maxLength($field)) maxlength="{{ $maxLength($field) }}" @endif
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                            data-field="{{ $key }}"
                            data-rule="VR-002"
                        >{{ $value }}</textarea>
                    @elseif ($field->data_type === 'boolean')
                        @if ($name !== '' && !$protected)
                            <input type="hidden" name="{{ $name }}" value="0">
                        @endif
                        <div class="form-check">
                            <input
                                id="flinkiso-field-{{ $key }}"
                                type="checkbox"
                                class="form-check-input @if ($isInvalid) is-invalid @endif"
                                @if ($name !== '') name="{{ $name }}" @endif
                                value="1"
                                @checked($value === '1' || $value === 'true')
                                @if ($required) required @endif
                                @if ($protected) readonly aria-readonly="true" @endif
                                aria-describedby="{{ $helpId }} {{ $errorId }}"
                                data-field="{{ $key }}"
                                data-rule="{{ $field->data_type }}"
                                data-required="{{ $required ? 'true' : 'false' }}"
                                data-reference-field="{{ $referenceField($field) ?? '' }}"
                            >
                        </div>
                    @else
                        <input
                            id="flinkiso-field-{{ $key }}"
                            type="{{ $inputType($field) }}"
                            @if ($name !== '') name="{{ $name }}" @endif
                            value="{{ $value }}"
                            class="form-control @if ($isInvalid) is-invalid @endif @if ($field->data_type === 'integer' || $field->data_type === 'decimal') numeric-ltr @endif"
                            @if ($maxLength($field)) maxlength="{{ $maxLength($field) }}" @endif
                            @if ($field->data_type === 'integer') step="1" @endif
                            @if ($field->data_type === 'decimal') step="0.0001" @endif
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                            data-field="{{ $key }}"
                            data-rule="{{ $field->data_type }}"
                            data-required="{{ $required ? 'true' : 'false' }}"
                            data-reference-field="{{ $referenceField($field) ?? '' }}"
                        >
                    @endif

                    @if ($help !== '')
                        <small id="{{ $helpId }}" class="form-text text-muted">{{ $help }}</small>
                    @endif
                    <span id="{{ $errorId }}" class="invalid-feedback @if ($isInvalid) d-block @endif" role="alert">{{ $serverError }}</span>
                </div>
            @endif
        @endforeach

        <div class="form-group mt-4 mb-0">
            <button type="submit" class="btn btn-primary">{{ $submitLabel ?: __('flinkiso_catalog.save') }}</button>
            @if ($cancelUrl)
                <a href="{{ $cancelUrl }}" class="btn btn-light">{{ __('flinkiso_catalog.cancel') }}</a>
            @endif
        </div>
    </form>
    <script src="{{ asset('js/flinkiso-json-schema-validator.js') }}"></script>
    <script src="{{ asset('js/flinkiso-dynamic-form.js') }}"></script>
</div>
