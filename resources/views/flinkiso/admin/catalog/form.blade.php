@php
    $singular = ['standards'=>'standard','editions'=>'edition','clauses'=>'clause','modules'=>'module','field-groups'=>'field_group','fields'=>'field','lookups'=>'lookup','validation-rules'=>'validation_rule'][$definition['entity']];
    $routeParameters = array_merge(request()->query(), request()->route()->parameters());
    if ($record) $routeParameters[$singular] = $record->id;
    $action = route($definition['route'].'.'.($record ? 'update' : 'store'), $routeParameters);
@endphp
<section class="section"><div class="section-header"><h1>{{ $record ? __('flinkiso_catalog.edit') : __('flinkiso_catalog.create') }} — {{ $definition['title'] }}</h1></div>
<div class="section-body"><div class="card"><div class="card-body">
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form method="post" action="{{ $action }}">
        @csrf @if($record) @method('PUT') @endif
        @foreach($definition['fields'] as $field)
            @php
                $name = $field['name'];
                $value = old($name, $record?->getAttribute($name) ?? ($defaults[$name] ?? ''));
                if ($record && $name === 'data_type' && str_starts_with((string)$value, 'relation:')) $value = 'relation';
                if ($record && $name === 'relation_target' && !$value && preg_match('/^relation:(users|departments|processes)$/', (string)$record->data_type, $relationMatch)) $value = $relationMatch[1];
                if ($record && $name === 'clause_ids') $value = old($name, $record->clauses->modelKeys());
                if ($record && $name === 'edition_ids') $value = old($name, $record->editions->modelKeys());
                if ($record && $name === 'validation_rule_ids') $value = old($name, $record->validationRules->modelKeys());
                if (in_array($name, ['name','description','title','label_key','validation_parameters','locale_coverage','parameters'], true) && is_array($value)) {
                    if ($record && is_array($value) && array_key_exists('el', $value)) unset($value['el']);
                    $value = json_encode($value, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                }
                $immutable = $record && (in_array($name, ['technical_key','code','version_year','standard_id','clause_number','value_key','rule_id'], true) || ($definition['entity'] === 'clauses' && $name === 'edition_id'));
            @endphp
            <div class="form-group" @if($name==='lookup_key') data-catalog-when="data_type:enum" @elseif($name==='relation_target') data-catalog-when="data_type:relation" @endif>
                <label for="field-{{ $name }}">{{ __($field['label']) }}</label>
                @if($field['type'] === 'select' || $field['type'] === 'multiselect')
                    @php($choices = $definition['options'][$field['options']] ?? [])
                    <select id="field-{{ $name }}" name="{{ $name }}{{ $field['type']==='multiselect' ? '[]' : '' }}" class="form-control" {{ $field['type']==='multiselect' ? 'multiple' : '' }} {{ $immutable ? 'disabled' : '' }}>
                        @if($field['type'] !== 'multiselect')<option value="">{{ __('flinkiso_catalog.choose') }}</option>@endif
                        @foreach($choices as $choiceKey => $choiceLabel)
                            @if(is_object($choiceLabel))
                                @php($optionKey = $choiceLabel->id ?? $choiceLabel->technical_key ?? $choiceLabel->code ?? $choiceLabel->version_year)
                                @php($optionLabel = $choiceLabel->technical_key ?? $choiceLabel->code ?? $choiceLabel->version_year ?? $choiceLabel->id)
                            @else @php($optionKey = $choiceKey) @php($optionLabel = is_array($choiceLabel) ? ($choiceLabel[app()->getLocale()] ?? $choiceLabel['en'] ?? reset($choiceLabel)) : $choiceLabel) @endif
                            <option value="{{ $optionKey }}" @selected($field['type']==='multiselect' ? in_array((string)$optionKey, array_map('strval', (array)$value), true) : (string)$value === (string)$optionKey)>{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                @elseif($field['type'] === 'checkbox')
                    <input type="hidden" name="{{ $name }}" value="0"><div class="custom-control custom-checkbox"><input id="field-{{ $name }}" class="custom-control-input" type="checkbox" name="{{ $name }}" value="1" @checked((bool)$value)><label class="custom-control-label" for="field-{{ $name }}">{{ __('flinkiso_catalog.enabled') }}</label></div>
                @elseif($field['type'] === 'json' || $field['type'] === 'textarea')
                    <textarea id="field-{{ $name }}" name="{{ $name }}" class="form-control" rows="{{ $field['type']==='json' ? 6 : 3 }}" @if($immutable) readonly @endif>{{ $value }}</textarea>
                @else
                    <input id="field-{{ $name }}" class="form-control" type="{{ $field['type'] }}" name="{{ $name }}" value="{{ is_array($value) ? '' : $value }}" @if($immutable) disabled @endif>
                @endif
                @if($name === 'required_condition')<small class="form-text text-muted">{{ __('flinkiso_catalog.condition_help') }}</small>@endif
                @error($name)<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
        @endforeach
        @if($definition['entity'] === 'fields')<p class="text-muted">{{ __('flinkiso_catalog.greek_preserved_help') }}</p>@endif
        <button type="submit" class="btn btn-primary">{{ __('flinkiso_catalog.save') }}</button>
        <a class="btn btn-light" href="{{ route($definition['route'].'.index', array_merge(request()->query(), request()->route()->parameters())) }}">{{ __('flinkiso_catalog.cancel') }}</a>
    </form>
</div></div></div></section>
<script>
document.addEventListener('change', function (event) {
    if (event.target && event.target.name === 'data_type') {
        document.querySelectorAll('[data-catalog-when]').forEach(function (node) {
            var rule = node.getAttribute('data-catalog-when').split(':');
            node.hidden = document.querySelector('[name="' + rule[0] + '"]')?.value !== rule[1];
        });
    }
});
function refreshCatalogConditionals() {
    document.querySelectorAll('[data-catalog-when]').forEach(function (node) {
        var rule = node.getAttribute('data-catalog-when').split(':');
        var selected = document.querySelector('[name="' + rule[0] + '"]')?.value || '';
        node.hidden = rule[1] === 'relation' ? !selected.startsWith('relation') : selected !== rule[1];
    });
}
document.querySelector('[name="data_type"]')?.addEventListener('change', refreshCatalogConditionals);
refreshCatalogConditionals();
</script>
