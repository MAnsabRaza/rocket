{{-- M12/M15 ISO Records and Reports --}}
@canany(['admin_iso_records_list', 'admin_iso_records_export'])
    <li class="menu-header">ISO Records</li>

    @can('admin_iso_records_list')
        <li class="{{ request()->routeIs('flinkiso.records.*') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('flinkiso.records.index') }}">
                <i class="fas fa-file-alt"></i>
                <span>ISO Records</span>
            </a>
        </li>
    @endcan

    @can('admin_iso_records_export')
        <li class="{{ request()->routeIs('iso-catalog.reports.*') ? 'active' : '' }}">
            <a class="nav-link" href="{{ route('iso-catalog.reports.index', ['format' => 'html']) }}">
                <i class="fas fa-chart-bar"></i>
                <span>ISO Reports</span>
            </a>
        </li>
    @endcan
@endcanany
