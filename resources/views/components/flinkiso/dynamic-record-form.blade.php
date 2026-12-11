{{-- M12.3 dynamic, data-driven form. No hardcoded field list. --}}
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
    <div class="form-header">
        <label class="sr-only" for="flinkiso-locale">{{ __('flinkiso_catalog.choose') }}</label>
        <select name="locale" id="flinkiso-locale" data-locale-switcher data-flinkiso-locale>
            @foreach (['en' => 'en', 'el' => 'el', 'ar' => 'ar'] as $localeCode => $localeName)
                <option value="{{ $localeCode }}" @selected($locale === $localeCode)>{{ $localeName }}</option>
            @endforeach
        </select>
    </div>

    <form method="POST" enctype="multipart/form-data">
        @csrf
        <input type="hidden" name="module_id" value="{{ $module_id }}">
        <input type="hidden" name="edition_id" value="{{ $edition_id }}">
        <input type="hidden" name="record_id" value="{{ $record_id ?? '' }}">
        <input type="hidden" name="catalog_version_id" value="{{ $catalogVersionId ?? '' }}">

        @foreach ($fields as $field)
            @php
                $key = $field->technical_key;
                $visible = $isVisible($field);
                $required = $isRequired($field);
                $protected = $isReadonly($field);
                $value = $fieldValue($field);
                $help = $fieldHelp($field);
                $helpId = 'flinkiso-help-' . $key;
                $errorId = 'flinkiso-error-' . $key;
                $inputName = 'record_data[' . $key . ']';
            @endphp

            @if ($visible)
                <div
                    class="form-group"
                    data-field-key="{{ $key }}"
                    data-field-type="{{ $field->data_type }}"
                    data-write-policy="{{ $field->write_policy ?? 'ordinary' }}"
                    data-required-condition="{{ $requiredCondition($field) }}"
                    data-required="{{ $required ? 'true' : 'false' }}"
                    data-validation="{{ json_encode($validationParameters($field), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}"
                    @if ($field->validationRules->contains(fn ($rule) => $rule->rule_id === 'VR-028')) data-vr028="true" @endif
                >
                    <label for="flinkiso-field-{{ $key }}">
                        {{ $label($field) }}
                        @if ($required) <span aria-hidden="true">*</span>@endif
                        @if ($dir === 'rtl')
                            <span class="sr-only"><bdi class="technical-key">{{ $key }}</bdi></span>
                        @endif
                    </label>

                    @if ($protected)
                        <span class="field-tooltip" title="{{ $systemManagedLabel() }}" aria-label="{{ $systemManagedLabel() }}">{{ $systemManagedLabel() }}</span>
                    @endif

                    @if ($isJson($field))
                        @include('components.flinkiso.json-schema-editor', [
                            'field' => $field,
                            'key' => $key,
                            'inputName' => $inputName,
                            'jsonValue' => $jsonValue($field),
                            'schema' => $jsonSchema($field),
                            'readonly' => $protected,
                            'required' => $required,
                        ])
                    @elseif ($isEnum($field))
                        <select
                            id="flinkiso-field-{{ $key }}"
                            name="{{ $inputName }}"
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
                            name="{{ $inputName }}"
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
                            name="{{ $inputName }}[]"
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
                            name="{{ $inputName }}"
                            @if ($maxLength($field)) maxlength="{{ $maxLength($field) }}" @endif
                            @if ($required) required @endif
                            @if ($protected) readonly aria-readonly="true" @endif
                            aria-describedby="{{ $helpId }} {{ $errorId }}"
                            data-field="{{ $key }}"
                            data-rule="VR-002"
                        >{{ $value }}</textarea>
                    @else
                        <input
                            id="flinkiso-field-{{ $key }}"
                            type="{{ $inputType($field) }}"
                            name="{{ $inputName }}"
                            value="{{ $value }}"
                            @if ($maxLength($field)) maxlength="{{ $maxLength($field) }}" @endif
                            @if ($field->data_type === 'integer') step="1" @endif
                            @if ($field->data_type === 'decimal') step="0.0001" @endif
                            @if ($field->data_type === 'integer' || $field->data_type === 'decimal') class="numeric-ltr" @endif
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
                    <span id="{{ $errorId }}" class="invalid-feedback" role="alert"></span>
                </div>
            @endif
        @endforeach
    </form>
    <script src="{{ asset('js/flinkiso-json-schema-validator.js') }}"></script>
    <script src="{{ asset('js/flinkiso-dynamic-form.js') }}"></script>
</div>
