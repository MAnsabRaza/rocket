@extends('admin.layouts.app')

@section('content')
<div class="container-fluid" dir="{{ in_array(app()->getLocale(), ['ar', 'ur'], true) ? 'rtl' : 'ltr' }}">
    <div class="row">
        <aside class="col-lg-2 mb-3">
            <nav class="list-group" aria-label="{{ __('flinkiso_catalog.navigation') }}">
                @foreach(['standards','editions','clauses','modules','field-groups','fields','lookups','validation-rules'] as $catalogNav)
                    @can('admin_iso_catalog_list')
                    <a class="list-group-item list-group-item-action" href="{{ route('admin.flinkiso.catalog.'.$catalogNav.'.index') }}">{{ __('flinkiso_catalog.'.$catalogNav) }}</a>
                    @endcan
                @endforeach
            </nav>
        </aside>
        <main class="col-lg-10">@yield('catalog_content')</main>
    </div>
</div>
@endsection
