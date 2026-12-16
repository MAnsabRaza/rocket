{{-- M12/M15 ISO Records and Reports --}}
@can('admin_iso_records_list')
    <li class="menu-header">ISO Records</li>

    <li class="{{ request()->routeIs('flinkiso.records.*') ? 'active' : '' }}">
        <a class="nav-link" href="{{ route('flinkiso.records.index') }}">
            <i class="fas fa-file-alt"></i>
            <span>ISO Records</span>
        </a>
    </li>
@endcan
