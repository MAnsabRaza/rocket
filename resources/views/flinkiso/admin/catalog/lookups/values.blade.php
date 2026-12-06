@extends('flinkiso.admin.catalog.layouts.app')
@section('catalog_content')
<section class="section"><div class="section-header"><h1>{{ __('flinkiso_catalog.lookup_values') }} — {{ $record->technical_key }}</h1></div><div class="section-body">
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @can('admin_iso_catalog_manage')
    <div class="card"><div class="card-header"><h2>{{ __('flinkiso_catalog.add_value') }}</h2></div><div class="card-body">
        <form method="post" action="{{ route('admin.flinkiso.catalog.lookups.values.store', $record->id) }}">@csrf
            <input type="hidden" name="lookup_id" value="{{ $record->id }}">
            <div class="form-row">
                <div class="form-group col-md-4"><label>{{ __('flinkiso_catalog.field_labels.value_key') }}</label><input class="form-control" name="value_key" required></div>
                <div class="form-group col-md-4"><label>{{ __('flinkiso_catalog.field_labels.label_key') }} ({{ __('flinkiso_catalog.locale_json_map') }})</label><textarea class="form-control" name="label_key" required>{"en":""}</textarea></div>
                <div class="form-group col-md-2"><label>{{ __('flinkiso_catalog.field_labels.sort_order') }}</label><input class="form-control" type="number" name="sort_order" value="0"></div>
                <div class="form-group col-md-2"><label>{{ __('flinkiso_catalog.field_labels.is_active') }}</label><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" checked></div>
            </div><button class="btn btn-primary">{{ __('flinkiso_catalog.save') }}</button>
        </form>
    </div></div>
    @endcan
    <div class="card mt-3"><div class="card-body"><table class="table"><thead><tr><th>{{ __('flinkiso_catalog.field_labels.value_key') }}</th><th>{{ __('flinkiso_catalog.field_labels.label_key') }}</th><th>{{ __('flinkiso_catalog.field_labels.sort_order') }}</th><th>{{ __('flinkiso_catalog.field_labels.is_active') }}</th><th>{{ __('flinkiso_catalog.actions') }}</th></tr></thead><tbody>
    @foreach($record->values as $value)
        @php($updateForm = 'lookup-value-'.$value->id)
        <tr>
            <td><bdi>{{ $value->value_key }}</bdi></td>
            <td><textarea form="{{ $updateForm }}" class="form-control" name="label_key">{{ json_encode(array_diff_key($value->label_key ?? [], ['el'=>true]), JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) }}</textarea></td>
            <td><input form="{{ $updateForm }}" class="form-control" type="number" name="sort_order" value="{{ $value->sort_order }}"></td>
            <td><input form="{{ $updateForm }}" type="hidden" name="is_active" value="0"><input form="{{ $updateForm }}" type="checkbox" name="is_active" value="1" @checked($value->is_active)></td>
            <td>
                @can('admin_iso_catalog_manage')
                    <form id="{{ $updateForm }}" method="post" action="{{ route('admin.flinkiso.catalog.lookups.values.update', [$record->id,$value->id]) }}">@csrf @method('PUT')<input type="hidden" name="lookup_id" value="{{ $record->id }}"></form>
                    <button form="{{ $updateForm }}" class="btn btn-sm btn-primary">{{ __('flinkiso_catalog.save') }}</button>
                    <form class="d-inline" method="post" action="{{ route('admin.flinkiso.catalog.lookups.values.destroy', [$record->id,$value->id]) }}">@csrf @method('DELETE')<button class="btn btn-sm btn-warning">{{ __('flinkiso_catalog.deactivate') }}</button></form>
                @endcan
            </td>
        </tr>
    @endforeach
    </tbody></table></div></div>
</div></section>
@endsection
