@extends('flinkiso.admin.catalog.layouts.app')
@section('catalog_content')
<section class="section"><div class="section-header"><h1>{{ __('flinkiso_catalog.equivalences') }} — {{ $record->clause_number }}</h1></div><div class="section-body">
    @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <form method="post" action="{{ route('admin.flinkiso.catalog.clauses.equivalences.sync', $record->id) }}">@csrf
        <div class="card"><div class="card-header"><h2>{{ __('flinkiso_catalog.available_equivalent_clauses') }}</h2></div><div class="card-body">
            @foreach($clauses as $clause)
                @php($existing=$record->equivalents->firstWhere('id',$clause->id))
                <div class="border rounded p-3 mb-2" data-equivalence-row><div class="custom-control custom-checkbox"><input class="custom-control-input" id="eq-{{ $clause->id }}" type="checkbox" name="equivalences[{{ $loop->index }}][target_clause_id]" value="{{ $clause->id }}" @checked($existing)><label class="custom-control-label" for="eq-{{ $clause->id }}">{{ $clause->edition->version_year }} · {{ $clause->clause_number }} · {{ is_array($clause->title) ? ($clause->title[app()->getLocale()] ?? $clause->title['en'] ?? '') : $clause->title }}</label></div>
                <select class="form-control mt-2" name="equivalences[{{ $loop->index }}][equivalence_type]"><option value="equivalent">{{ __('flinkiso_catalog.equivalent') }}</option><option value="partial" @selected($existing?->pivot?->equivalence_type==='partial')>{{ __('flinkiso_catalog.partial') }}</option><option value="broader" @selected($existing?->pivot?->equivalence_type==='broader')>{{ __('flinkiso_catalog.broader') }}</option><option value="narrower" @selected($existing?->pivot?->equivalence_type==='narrower')>{{ __('flinkiso_catalog.narrower') }}</option></select>
                <input class="form-control mt-2" name="equivalences[{{ $loop->index }}][notes]" value="{{ $existing?->pivot?->notes }}" placeholder="{{ __('flinkiso_catalog.notes') }}"></div>
            @endforeach
        </div></div><button class="btn btn-primary">{{ __('flinkiso_catalog.save') }}</button>
    </form>
    <script>document.querySelectorAll('[data-equivalence-row]').forEach(function(row){var box=row.querySelector('input[type=checkbox]');function toggle(){row.querySelectorAll('select,input:not([type=checkbox])').forEach(function(input){input.disabled=!box.checked;});}box.addEventListener('change',toggle);toggle();});</script>
</div></section>
@endsection
