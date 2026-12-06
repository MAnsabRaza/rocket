{{-- M12.8 ISO Catalog Administration --}}
@can('admin_iso_catalog_list')
    <li class="menu-header">{{ __('flinkiso_catalog.navigation') }}</li>

    <li class="{{ request()->routeIs('iso-catalog.admin.standards.*', 'iso-catalog.admin.editions.*', 'iso-catalog.admin.clauses.*', 'iso-catalog.admin.modules.*', 'iso-catalog.admin.field-groups.*', 'iso-catalog.admin.fields.*', 'iso-catalog.admin.lookup-sets.*', 'iso-catalog.admin.validation-rules.*', 'iso-catalog.admin.dependencies.*') ? 'active' : '' }}">
        <a class="nav-link" href="{{ route('iso-catalog.admin.standards.index') }}">
            <i class="fas fa-book"></i>
            <span>{{ __('flinkiso_catalog.navigation') }}</span>
        </a>
    </li>

    <li class="{{ request()->routeIs('iso-catalog.admin.versions.*') ? 'active' : '' }}">
        <a class="nav-link" href="{{ route('iso-catalog.admin.versions.index') }}">
            <i class="fas fa-code-branch"></i>
            <span>{{ __('flinkiso_catalog.version_history') }}</span>
        </a>
    </li>

    @can('admin_iso_catalog_import_export')
        <li class="{{ request()->routeIs('iso-catalog.admin.exchange.*') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('iso-catalog.admin.exchange.index') }}">
                <i class="fas fa-exchange-alt"></i>
                <span>{{ __('flinkiso_catalog.import') }} / {{ __('flinkiso_catalog.export_json') }}</span>
            </a>
        </li>
    @endcan
@endcan
