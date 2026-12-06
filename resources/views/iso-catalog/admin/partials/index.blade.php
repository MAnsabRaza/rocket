@php
    $colLabel = function (string $column): string {
        $translated = __('flinkiso_catalog.field_labels.'.$column);
        return str_starts_with($translated, 'flinkiso_catalog.') ? ucwords(str_replace('_', ' ', $column)) : $translated;
    };
@endphp
<section class="section">
    <div class="section-header d-flex justify-content-between align-items-center">
        <h1>{{ $definition['title'] }}</h1>
        <div>
            @can('admin_iso_catalog_import_export')
                <a class="btn btn-outline-primary" href="{{ route('iso-catalog.admin.exchange.index') }}">{{ __('flinkiso_catalog.import') }} / {{ __('flinkiso_catalog.export_csv') }}</a>
            @endcan
            @can('admin_iso_catalog_manage')
                <a class="btn btn-primary" href="{{ route($definition['route'].'.create') }}">{{ __('flinkiso_catalog.create') }}</a>
            @endcan
        </div>
    </div>
    <div class="section-body">
        <form method="get" class="card card-body mb-3">
            <div class="form-row">
                <div class="col-md-8">
                    <label for="catalog-search">{{ __('flinkiso_catalog.search') }}</label>
                    <input id="catalog-search" class="form-control" type="search" name="q" value="{{ $search ?? '' }}">
                </div>
                @if(in_array('status', $definition['columns'], true))
                    <div class="col-md-2">
                        <label for="catalog-status">{{ __('flinkiso_catalog.field_labels.status') }}</label>
                        <select id="catalog-status" class="form-control" name="status">
                            <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                            @foreach(($definition['options']['version_statuses'] ?? ['active','inactive','retired']) as $status)
                                <option value="{{ $status }}" @selected(request('status') === $status)>{{ $status }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="col-md-2 align-self-end">
                    <button class="btn btn-secondary" type="submit">{{ __('flinkiso_catalog.search') }}</button>
                </div>
            </div>
        </form>

        <div class="table-responsive">
            <table class="table table-striped table-hover">
                <thead>
                <tr>
                    <th>{{ __('flinkiso_catalog.id') }}</th>
                    @foreach($definition['columns'] as $column)
                        <th>{{ $colLabel($column) }}</th>
                    @endforeach
                    <th>{{ __('flinkiso_catalog.actions') }}</th>
                </tr>
                </thead>
                <tbody>
                @forelse($rows as $row)
                    <tr>
                        <td>{{ $row->getKey() }}</td>
                        @foreach($definition['columns'] as $column)
                            @php($value = $row->getAttribute($column))
                            <td>
                                @if(is_array($value))
                                    {{ $value[app()->getLocale()] ?? $value['en'] ?? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}
                                @elseif(is_bool($value))
                                    {{ $value ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no') }}
                                @else
                                    {{ $value }}
                                @endif
                            </td>
                        @endforeach
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-info" href="{{ route($definition['route'].'.show', $row->getKey()) }}">{{ __('flinkiso_catalog.view') }}</a>
                            @can('admin_iso_catalog_manage')
                                <a class="btn btn-sm btn-warning" href="{{ route($definition['route'].'.edit', $row->getKey()) }}">{{ __('flinkiso_catalog.edit') }}</a>
                                <form class="d-inline" method="post" action="{{ route($definition['route'].'.destroy', $row->getKey()) }}" onsubmit="return confirm('{{ __('flinkiso_catalog.confirm_delete') }}')">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-sm btn-danger">{{ __('flinkiso_catalog.delete') }}</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ count($definition['columns']) + 2 }}">{{ __('flinkiso_catalog.no_rows') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    </div>
</section>
