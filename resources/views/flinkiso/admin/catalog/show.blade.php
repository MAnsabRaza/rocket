<section class="section"><div class="section-header d-flex justify-content-between"><h1>{{ $definition['title'] }}: {{ $record->{$definition['identity']} ?? $record->id }}</h1><div>
    @php($singular = ['standards'=>'standard','editions'=>'edition','clauses'=>'clause','modules'=>'module','field-groups'=>'field_group','fields'=>'field','lookups'=>'lookup','validation-rules'=>'validation_rule'][$definition['view_key']])
    @can('admin_iso_catalog_manage')<a class="btn btn-warning" href="{{ route($definition['route'].'.edit', array_merge(request()->query(), request()->route()->parameters(), [$singular => $record->id])) }}">{{ __('flinkiso_catalog.edit') }}</a>@endcan
    <a class="btn btn-light" href="{{ route($definition['route'].'.index', array_merge(request()->query(), request()->route()->parameters())) }}">{{ __('flinkiso_catalog.back') }}</a>
</div></div><div class="section-body">
    <div class="card"><div class="card-body"><dl class="row">
        @foreach($record->getAttributes() as $key => $value)
            @if(!in_array($key, ['created_at','updated_at']))
                @if($definition['entity']==='fields' && $key==='label_key') @php($value=$record->label_en ?: $record->technical_key) @endif
                @if(in_array($key, ['greek_key','help_key','default_message_key'], true) && is_string($value)) @php($translated=__($value)) @php($value=$translated !== $value ? $translated : __('flinkiso_catalog.translation_missing')) @endif
                @if(is_string($value) && in_array($key, ['name','description','title','label_key','validation_parameters','locale_coverage','parameters'], true)) @php($decoded=json_decode($value,true)) @if(json_last_error()===JSON_ERROR_NONE) @php($value=$decoded) @endif @endif
                @if(is_array($value)) @php($value=$value[app()->getLocale()] ?? $value['en'] ?? json_encode($value,JSON_UNESCAPED_UNICODE)) @endif
                <dt class="col-sm-4">{{ __('flinkiso_catalog.field_labels.'.$key) }}</dt><dd class="col-sm-8"><bdi>{{ $value }}</bdi></dd>
            @endif
        @endforeach
    </dl></div></div>
    @if($definition['entity']==='standards')
        <a class="btn btn-outline-primary mb-3" href="{{ route('admin.flinkiso.catalog.nested.editions.index', $record->id) }}">{{ __('flinkiso_catalog.editions') }}</a>
        @can('admin_iso_catalog_publish')
        <div class="card mt-3"><div class="card-header"><h2>{{ __('flinkiso_catalog.publish') }}</h2></div><div class="card-body"><form method="post" action="{{ route($definition['route'].'.publish', $record->id) }}">@csrf
            <label for="confirmed-by">{{ __('flinkiso_catalog.second_approver') }}</label><select required class="form-control" id="confirmed-by" name="confirmed_by"><option value="">{{ __('flinkiso_catalog.choose') }}</option>@foreach($confirmers ?? [] as $confirmer)<option value="{{ $confirmer->id }}">{{ $confirmer->name }} ({{ $confirmer->email }})</option>@endforeach</select>
            <button class="btn btn-success mt-2">{{ __('flinkiso_catalog.publish') }}</button>
        </form></div></div>
        @endcan
    @endif
</div></section>
