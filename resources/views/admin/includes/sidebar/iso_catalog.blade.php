{{-- M12.8 ISO Catalog Administration --}}
@can('admin_iso_catalog_list')
    @php
        $isoCatalogRoutes = [
            'iso-catalog.admin.standards.*',
            'iso-catalog.admin.editions.*',
            'iso-catalog.admin.clauses.*',
            'iso-catalog.admin.modules.*',
            'iso-catalog.admin.field-groups.*',
            'iso-catalog.admin.fields.*',
            'iso-catalog.admin.lookup-sets.*',
            'iso-catalog.admin.validation-rules.*',
            'iso-catalog.admin.dependencies.*',
            'iso-catalog.admin.versions.*',
        ];
        if (app(\Illuminate\Contracts\Auth\Access\Gate::class)->check('admin_iso_catalog_import_export')) {
            $isoCatalogRoutes[] = 'iso-catalog.admin.exchange.*';
        }
        if (app(\Illuminate\Contracts\Auth\Access\Gate::class)->check('admin_iso_catalog_migrate')) {
            $isoCatalogRoutes[] = 'iso-catalog.migration.*';
        }
        $isoCatalogActive = request()->routeIs(...$isoCatalogRoutes);
    @endphp

    <li class="menu-header">{{ __('flinkiso_catalog.navigation') }}</li>
    <li class="nav-item dropdown {{ $isoCatalogActive ? 'active' : '' }}">
        <a href="#" class="nav-link has-dropdown" data-toggle="dropdown">
            <i class="fas fa-book"></i>
            <span>{{ __('flinkiso_catalog.navigation') }}</span>
        </a>
        <ul class="dropdown-menu">
            @foreach([
                'standards' => 'standards',
                'editions' => 'editions',
                'clauses' => 'clauses',
                'modules' => 'modules',
                'field-groups' => 'field-groups',
                'fields' => 'fields',
                'lookup-sets' => 'lookups',
                'validation-rules' => 'validation-rules',
                'dependencies' => 'dependencies',
            ] as $routeKey => $labelKey)
                <li class="{{ request()->routeIs('iso-catalog.admin.'.$routeKey.'.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('iso-catalog.admin.'.$routeKey.'.index') }}">{{ __('flinkiso_catalog.'.$labelKey) }}</a>
                </li>
            @endforeach

            <li class="{{ request()->routeIs('iso-catalog.admin.versions.*') ? 'active' : '' }}">
                <a class="nav-link" href="{{ route('iso-catalog.admin.versions.index') }}">{{ __('flinkiso_catalog.version_history') }}</a>
            </li>

            @can('admin_iso_catalog_import_export')
                <li class="{{ request()->routeIs('iso-catalog.admin.exchange.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('iso-catalog.admin.exchange.index') }}">{{ __('flinkiso_catalog.import') }} / {{ __('flinkiso_catalog.export_json') }}</a>
                </li>
            @endcan

            @can('admin_iso_catalog_migrate')
                <li class="{{ request()->routeIs('iso-catalog.migration.*') ? 'active' : '' }}">
                    <a class="nav-link" href="{{ route('iso-catalog.migration.index') }}">{{ __('flinkiso_catalog.migration') }}</a>
                </li>
            @endcan
        </ul>
    </li>
@endcan
