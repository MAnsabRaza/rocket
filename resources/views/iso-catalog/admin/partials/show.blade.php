@php
    $colLabel = function (string $column): string {
        $translated = __('flinkiso_catalog.field_labels.'.$column);
        return str_starts_with($translated, 'flinkiso_catalog.') ? ucwords(str_replace('_', ' ', $column)) : $translated;
    };
@endphp
<section class="section">
    <div class="section-header d-flex justify-content-between align-items-center">
        <h1>{{ $definition['title'] }} #{{ $record->getKey() }}</h1>
        <div>
            @can('admin_iso_catalog_manage')
                <a class="btn btn-warning" href="{{ route($definition['route'].'.edit', $record->getKey()) }}">{{ __('flinkiso_catalog.edit') }}</a>
                <form class="d-inline" method="post" action="{{ route($definition['route'].'.destroy', $record->getKey()) }}" onsubmit="return confirm('{{ __('flinkiso_catalog.confirm_delete') }}')">
                    @csrf @method('DELETE')
                    <button class="btn btn-danger">{{ __('flinkiso_catalog.delete') }}</button>
                </form>
            @endcan
            <a class="btn btn-light" href="{{ route($definition['route'].'.index') }}">{{ __('flinkiso_catalog.back') }}</a>
        </div>
    </div>
    <div class="section-body">
        <div class="card"><div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">{{ __('flinkiso_catalog.id') }}</dt><dd class="col-sm-9">{{ $record->getKey() }}</dd>
                @foreach($definition['columns'] as $column)
                    @php($value = $record->getAttribute($column))
                    <dt class="col-sm-3">{{ $colLabel($column) }}</dt>
                    <dd class="col-sm-9">
                        @if(is_array($value))
                            {{ $value[app()->getLocale()] ?? $value['en'] ?? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}
                        @elseif(is_bool($value))
                            {{ $value ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no') }}
                        @else
                            {{ $value }}
                        @endif
                    </dd>
                @endforeach
            </dl>
        </div></div>
    </div>
</section>
