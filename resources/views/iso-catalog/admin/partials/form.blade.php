@php
    $action = route($definition['route'].'.'.($record ? 'update' : 'store'), $record ? $record->getKey() : []);
    $options = $definition['options'];
    $valueFor = function (string $name) use ($record, $defaults) {
        if ($record && $name === 'clause_ids') return $record->clauses->modelKeys();
        if ($record && $name === 'edition_ids') return $record->editions->modelKeys();
        if ($record && $name === 'validation_rule_ids') return $record->validationRules->modelKeys();
        return $record?->getAttribute($name) ?? ($defaults[$name] ?? null);
    };
@endphp
<section class="section">
    <div class="section-header">
        <h1>{{ $record ? __('flinkiso_catalog.edit') : __('flinkiso_catalog.create') }} — {{ $definition['title'] }}</h1>
    </div>
    <div class="section-body">
        <div class="card"><div class="card-body">
            <form method="post" action="{{ $action }}">
                @csrf
                @if($record) @method('PUT') @endif

                @foreach($definition['fields'] as $field)
                    @php
                        $name = $field['name'];
                        $type = $field['type'];
                        $value = old($name, $valueFor($name));
                        $isIdentity = !empty($field['identity']);
                        $disabled = $record && $isIdentity;
                        if (in_array($type, ['json', 'textarea'], true) && is_array($value)) {
                            $value = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                        $label = $field['label'];
                        $translatedLabel = __($label);
                        if (str_starts_with($translatedLabel, 'flinkiso_catalog.')) $translatedLabel = ucwords(str_replace('_', ' ', $name));
                    @endphp
                    <div class="form-group">
                        <label for="field-{{ $name }}">{{ $translatedLabel }}</label>

                        @if($type === 'checkbox')
                            <input type="hidden" name="{{ $name }}" value="0">
                            <div class="custom-control custom-checkbox">
                                <input id="field-{{ $name }}" class="custom-control-input" type="checkbox" name="{{ $name }}" value="1" @checked((bool) $value)>
                                <label class="custom-control-label" for="field-{{ $name }}">{{ __('flinkiso_catalog.enabled') }}</label>
                            </div>
                        @elseif($type === 'select')
                            @php
                                $choices = $options[$field['options'] ?? ''] ?? [];
                                if (array_is_list($choices)) $choices = array_combine($choices, $choices);
                            @endphp
                            <select id="field-{{ $name }}" name="{{ $name }}" class="form-control" @if($disabled) disabled @endif>
                                <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                                @foreach($choices as $choiceKey => $choiceLabel)
                                    <option value="{{ $choiceKey }}" @selected((string) $value === (string) $choiceKey)>{{ $choiceLabel }}</option>
                                @endforeach
                            </select>
                        @elseif($type === 'multiselect')
                            @php
                                $choices = $options[$field['options'] ?? ''] ?? [];
                                if (array_is_list($choices)) $choices = array_combine($choices, $choices);
                            @endphp
                            @php($selected = array_map('strval', (array) $value))
                            <select id="field-{{ $name }}" name="{{ $name }}[]" class="form-control" multiple>
                                @foreach($choices as $choiceKey => $choiceLabel)
                                    <option value="{{ $choiceKey }}" @selected(in_array((string) $choiceKey, $selected, true))>{{ $choiceLabel }}</option>
                                @endforeach
                            </select>
                        @elseif($type === 'json' || $type === 'textarea')
                            <textarea id="field-{{ $name }}" name="{{ $name }}" class="form-control" rows="{{ $type === 'json' ? 6 : 3 }}">{{ $value }}</textarea>
                        @else
                            <input id="field-{{ $name }}" class="form-control" type="{{ $type }}" name="{{ $name }}" value="{{ is_array($value) ? '' : $value }}" @if($disabled) disabled @endif>
                        @endif

                        @if($disabled)<small class="form-text text-muted">{{ __('flinkiso_catalog.technical_key_immutable') }}</small>@endif
                        @error($name)<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                @endforeach

                <button type="submit" class="btn btn-primary">{{ __('flinkiso_catalog.save') }}</button>
                <a class="btn btn-light" href="{{ route($definition['route'].'.index') }}">{{ __('flinkiso_catalog.cancel') }}</a>
            </form>
        </div></div>
    </div>
</section>
