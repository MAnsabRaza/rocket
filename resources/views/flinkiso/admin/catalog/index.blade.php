<section class="section">
    <div class="section-header d-flex justify-content-between align-items-center">
        <h1>{{ $definition['title'] }}</h1>
        <div>
            @can('admin_iso_catalog_import_export')
                <a class="btn btn-outline-primary" href="{{ route('admin.flinkiso.catalog.export', ['entity' => $definition['entity'], 'format' => 'csv']) }}">{{ __('flinkiso_catalog.export_csv') }}</a>
                <a class="btn btn-outline-primary" href="{{ route('admin.flinkiso.catalog.export', ['entity' => $definition['entity'], 'format' => 'xlsx']) }}">{{ __('flinkiso_catalog.export_xlsx') }}</a>
                <form class="d-inline-flex" method="post" enctype="multipart/form-data" action="{{ route('admin.flinkiso.catalog.import', $definition['entity']) }}">
                    @csrf <input class="form-control" type="file" name="file" accept=".csv,.xlsx" required aria-label="{{ __('flinkiso_catalog.import_file') }}">
                    <button class="btn btn-outline-secondary" type="submit">{{ __('flinkiso_catalog.import') }}</button>
                </form>
            @endcan
            @can('admin_iso_catalog_manage')
                <a class="btn btn-primary" href="{{ route($definition['route'].'.create', array_merge(request()->query(), request()->route()->parameters())) }}">{{ __('flinkiso_catalog.create') }}</a>
            @endcan
        </div>
    </div>
    <div class="section-body">
        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        <form method="get" class="card card-body mb-3"><div class="form-row">
            <div class="col-md-8"><label for="catalog-search">{{ __('flinkiso_catalog.search') }}</label><input id="catalog-search" class="form-control" type="search" name="q" value="{{ $search }}"></div>
            <div class="col-md-2"><label for="catalog-status">{{ __('flinkiso_catalog.field_labels.status') }}</label><select id="catalog-status" name="status" class="form-control"><option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>@foreach(['proposed','active','inactive','retired','unverified','verified'] as $status)<option value="{{ $status }}" @selected(request('status')===$status)>{{ __('flinkiso_catalog.'.$status) }}</option>@endforeach</select></div>
            <div class="col-md-2"><label for="catalog-page-size">{{ __('flinkiso_catalog.per_page') }}</label><select id="catalog-page-size" name="per_page" class="form-control"><option>25</option><option>50</option><option>100</option></select></div>
            <div class="col-md-2 align-self-end"><button class="btn btn-secondary" type="submit">{{ __('flinkiso_catalog.search') }}</button></div>
        </div></form>
        <div class="table-responsive"><table class="table table-striped table-hover"><thead><tr><th>{{ __('flinkiso_catalog.id') }}</th>
            @foreach($definition['columns'] as $column)<th>{{ __('flinkiso_catalog.field_labels.'.$column) }}</th>@endforeach<th>{{ __('flinkiso_catalog.actions') }}</th>
        </tr></thead><tbody>
        @forelse($rows as $row)<tr><td>{{ $row->id }}</td>
            @foreach($definition['columns'] as $column)
                @php($value = $row->getAttribute($column))
                @if($column === 'label_key' && $definition['entity'] === 'fields') @php($value = $row->label_en ?: $row->technical_key) @endif
                @if(is_array($value)) @php($value = $value[app()->getLocale()] ?? $value['en'] ?? reset($value)) @endif
                <td>@if($column==='clause_number')<span style="padding-inline-start:{{ substr_count((string)$value,'.') }}rem">{{ $value }}</span>@else{{ is_bool($value) || in_array($column, ['is_active','rtl_rendering'], true) ? ($value ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no')) : $value }}@endif</td>
            @endforeach
            <td class="text-nowrap">
                @php($singular = ['standards'=>'standard','editions'=>'edition','clauses'=>'clause','modules'=>'module','field-groups'=>'field_group','fields'=>'field','lookups'=>'lookup','validation-rules'=>'validation_rule'][$definition['view_key']])
                <a class="btn btn-sm btn-info" href="{{ route($definition['route'].'.show', array_merge(request()->query(), request()->route()->parameters(), [$singular => $row->id])) }}">{{ __('flinkiso_catalog.view') }}</a>
                @can('admin_iso_catalog_manage')<a class="btn btn-sm btn-warning" href="{{ route($definition['route'].'.edit', array_merge(request()->query(), request()->route()->parameters(), [$singular => $row->id])) }}">{{ __('flinkiso_catalog.edit') }}</a>
                <form class="d-inline" method="post" action="{{ route($definition['route'].'.destroy', array_merge(request()->query(), request()->route()->parameters(), [$singular => $row->id])) }}" onsubmit="return confirm('{{ __('flinkiso_catalog.confirm_delete') }}')">@csrf @method('DELETE')<button class="btn btn-sm btn-danger">{{ __('flinkiso_catalog.delete') }}</button></form>@endcan
                @if($definition['entity'] === 'clauses')<a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.flinkiso.catalog.clauses.equivalences', $row->id) }}">{{ __('flinkiso_catalog.equivalences') }}</a>@endif
                @if($definition['entity'] === 'fields')<a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.flinkiso.catalog.fields.dependencies', $row->id) }}">{{ __('flinkiso_catalog.dependencies') }}</a>@endif
                @if($definition['entity'] === 'lookups')<a class="btn btn-sm btn-outline-secondary" href="{{ route('admin.flinkiso.catalog.lookups.values.index', $row->id) }}">{{ __('flinkiso_catalog.lookup_values') }}</a>@endif
                @if($definition['entity'] === 'standards')@can('admin_iso_catalog_publish')<a class="btn btn-sm btn-success" href="{{ route($definition['route'].'.show', $row->id) }}">{{ __('flinkiso_catalog.publish') }}</a>@endcan @endif
            </td></tr>
        @empty<tr><td colspan="{{ count($definition['columns']) + 2 }}">{{ __('flinkiso_catalog.no_rows') }}</td></tr>@endforelse
        </tbody></table></div>
        {{ $rows->links() }}
    </div>
</section>
