@php
    $dir = in_array(app()->getLocale(), ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $authUser = auth()->user();
    $catalogNav = [
        'standards' => 'flinkiso_catalog.standards',
        'editions' => 'flinkiso_catalog.editions',
        'clauses' => 'flinkiso_catalog.clauses',
        'modules' => 'flinkiso_catalog.modules',
        'field-groups' => 'flinkiso_catalog.field-groups',
        'fields' => 'flinkiso_catalog.fields',
        'lookup-sets' => 'flinkiso_catalog.lookups',
        'validation-rules' => 'flinkiso_catalog.validation-rules',
        'dependencies' => 'flinkiso_catalog.dependencies',
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $pageTitle ?? __('flinkiso_catalog.navigation') }}</title>
    <link rel="stylesheet" href="/assets/admin/vendor/bootstrap/bootstrap.min.css"/>
    <link rel="stylesheet" href="/assets/vendors/fontawesome/css/all.min.css"/>
    <link rel="stylesheet" href="/assets/admin/css/style.css">
    <link rel="stylesheet" href="/assets/admin/css/custom.css">
    <link rel="stylesheet" href="/assets/admin/css/components.css">
    @if($dir === 'rtl')
        <link rel="stylesheet" href="/assets/admin/css/rtl.css">
    @endif
    @stack('styles_top')
</head>
<body class="{{ $dir === 'rtl' ? 'rtl' : '' }}">
<div class="container-fluid py-3" dir="{{ $dir }}">
    <header class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h1 class="h4 mb-0">{{ __('flinkiso_catalog.navigation') }}</h1>
            <small class="text-muted">FlinkISO v2</small>
        </div>
        <div class="text-right">
            @if($authUser)
                <div class="font-weight-bold">{{ $authUser->full_name }}</div>
                <div class="text-muted small">{{ $authUser->role?->caption ?? $authUser->role_name }}</div>
            @endif
            <a class="btn btn-sm btn-outline-secondary mt-1" href="{{ url('/admin') }}">{{ __('flinkiso_catalog.back') }}</a>
        </div>
    </header>

    <div class="row">
        <aside class="col-lg-2 mb-3">
            <nav class="list-group" aria-label="{{ __('flinkiso_catalog.navigation') }}">
                @foreach($catalogNav as $navKey => $navLabel)
                    @can('admin_iso_catalog_list')
                        <a class="list-group-item list-group-item-action @if(request()->routeIs('iso-catalog.admin.'.$navKey.'.*')) active @endif"
                           href="{{ route('iso-catalog.admin.'.$navKey.'.index') }}">{{ __($navLabel) }}</a>
                    @endcan
                @endforeach
                @can('admin_iso_catalog_list')
                    <a class="list-group-item list-group-item-action @if(request()->routeIs('iso-catalog.admin.versions.*')) active @endif"
                       href="{{ route('iso-catalog.admin.versions.index') }}">{{ __('flinkiso_catalog.publish') }}</a>
                @endcan
                @can('admin_iso_catalog_import_export')
                    <a class="list-group-item list-group-item-action @if(request()->routeIs('iso-catalog.admin.exchange.*')) active @endif"
                       href="{{ route('iso-catalog.admin.exchange.index') }}">{{ __('flinkiso_catalog.import') }} / {{ __('flinkiso_catalog.export_json') }}</a>
                @endcan
            </nav>
        </aside>
        <main class="col-lg-10">
            @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
            @if($errors->any())
                <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
@stack('scripts_bottom')
</body>
</html>
