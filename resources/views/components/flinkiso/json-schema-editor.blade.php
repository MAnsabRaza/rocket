{{-- VR-023 + VR-028 dynamic JSON array editor. Schema properties are data-driven. --}}
@php
    $properties = (array)($schema['items']['properties'] ?? $schema['properties'] ?? []);
    $requiredProperties = (array)($schema['items']['required'] ?? $schema['required'] ?? []);
    $usesVr028 = $field->validationRules->contains(fn ($rule) => $rule->rule_id === 'VR-028');
    $vr028 = (array)(((array)($field->validation_parameters ?? []))['VR-028'] ?? []);
    $calculatedFields = (array)($vr028['calculated_fields'] ?? []);
    // Hydrate the editor rows from the existing/old JSON so a failed save or an edit never loses data.
    $decodedRows = is_string($jsonValue) && $jsonValue !== '' ? json_decode($jsonValue, true) : null;
    $jsonRows = is_array($decodedRows) ? array_values(array_filter($decodedRows, 'is_array')) : [];
    if ($jsonRows === []) { $jsonRows = [null]; }
    $propertyValue = function ($row, string $propertyKey): string {
        if (!is_array($row) || !array_key_exists($propertyKey, $row)) { return ''; }
        $value = $row[$propertyKey];
        if (is_bool($value)) { return $value ? '1' : '0'; }
        if (is_scalar($value)) { return (string)$value; }
        return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
@endphp

<div
    class="json-schema-editor"
    data-json-editor
    data-schema="{{ json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}"
    data-schema-ref="{{ $schema['$id'] ?? '' }}"
    data-schema-version="{{ $schema['version'] ?? '1.0.0' }}"
    data-rule="VR-023"
    @if ($usesVr028) data-rule-vr028="true" @endif
>
    <input type="hidden" @if (!$readonly && $inputName !== '') name="{{ $inputName }}" @endif value="{{ $jsonValue }}" data-json-output @if ($required) required @endif>

    <div class="json-rows" data-json-rows>
        {{-- Rows come from the existing/old JSON; JS clones the first row for new entries. --}}
        @foreach ($jsonRows as $jsonRow)
            <div class="json-row" data-json-row>
                @foreach ($properties as $propertyKey => $propertySchema)
                    <label>
                        <bdi class="technical-key">{{ $propertyKey }}</bdi>
                        @if (in_array($propertyKey, $requiredProperties, true)) <span aria-hidden="true">*</span>@endif
                        <input
                            type="{{ in_array($propertySchema['type'] ?? 'string', ['integer','number'], true) ? 'number' : ((($propertySchema['format'] ?? '') === 'date') ? 'date' : 'text') }}"
                            data-json-prop="{{ $propertyKey }}"
                            value="{{ $propertyValue($jsonRow, $propertyKey) }}"
                            @if (in_array($propertySchema['type'] ?? 'string', ['integer','number'], true)) class="numeric-ltr" @endif
                            @if (!empty($propertySchema['enum'])) data-json-enum="{{ implode(',', array_map('strval', (array)$propertySchema['enum'])) }}" @endif
                            @if (isset($propertySchema['minimum'])) min="{{ $propertySchema['minimum'] }}" @endif
                            @if (isset($propertySchema['maximum'])) max="{{ $propertySchema['maximum'] }}" @endif
                            @if (isset($propertySchema['minLength'])) minlength="{{ $propertySchema['minLength'] }}" @endif
                            @if (isset($propertySchema['maxLength'])) maxlength="{{ $propertySchema['maxLength'] }}" @endif
                            @if (in_array($propertyKey, $requiredProperties, true)) required @endif
                            @if ($readonly) readonly aria-readonly="true" @endif
                        >
                    </label>
                @endforeach
                @if (!$readonly)
                    <button type="button" class="remove-json-row" data-remove-json-row>{{ __('flinkiso_catalog.delete') }}</button>
                @endif
            </div>
        @endforeach
    </div>

    @if (!$readonly)
        <button type="button" class="add-json-row" data-add-json-row>{{ __('flinkiso_catalog.add_value') }}</button>
    @endif

    @if ($usesVr028)
        <div class="vr028-preview" data-vr028-preview>
            @foreach ($calculatedFields as $calculated)
                <span data-preview-field="{{ $calculated['field'] ?? '' }}" data-source="{{ $calculated['source'] ?? '' }}"></span>
            @endforeach
        </div>
    @endif
</div>
