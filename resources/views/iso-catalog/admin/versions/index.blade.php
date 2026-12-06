@extends('iso-catalog.admin.layouts.app')

@section('content')
    <section class="section">
        <div class="section-header d-flex justify-content-between align-items-center">
            <h1>{{ __('flinkiso_catalog.publish') }}</h1>
            @can('admin_iso_catalog_manage')
                <a class="btn btn-primary" href="{{ route('iso-catalog.admin.versions.create') }}">{{ __('flinkiso_catalog.create') }}</a>
            @endcan
        </div>
        <div class="section-body">
            <form method="get" class="card card-body mb-3">
                <div class="form-row">
                    <div class="col-md-5">
                        <label for="version-standard">{{ __('flinkiso_catalog.field_labels.standard_id') }}</label>
                        <select id="version-standard" class="form-control" name="standard_id">
                            <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                            @foreach($standards as $standard)
                                <option value="{{ $standard->id }}" @selected((string) request('standard_id') === (string) $standard->id)>{{ $standard->code }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="version-status">{{ __('flinkiso_catalog.field_labels.status') }}</label>
                        <select id="version-status" class="form-control" name="status">
                            <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                            @foreach(['draft', 'returned', 'published', 'retired'] as $status)
                                <option value="{{ $status }}" @selected(request('status') === $status)>{{ $status }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2 align-self-end">
                        <button class="btn btn-secondary" type="submit">{{ __('flinkiso_catalog.search') }}</button>
                    </div>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-striped">
                    <thead><tr>
                        <th>{{ __('flinkiso_catalog.id') }}</th>
                        <th>{{ __('flinkiso_catalog.field_labels.standard_id') }}</th>
                        <th>{{ __('flinkiso_catalog.field_labels.version') }}</th>
                        <th>{{ __('flinkiso_catalog.field_labels.status') }}</th>
                        <th>{{ __('flinkiso_catalog.notes') }}</th>
                        <th>{{ __('flinkiso_catalog.actions') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse($rows as $row)
                        <tr>
                            <td>{{ $row->id }}</td>
                            <td>{{ $row->standard?->code }}</td>
                            <td>{{ $row->version_no }}</td>
                            <td><span class="badge badge-info">{{ $row->status }}</span></td>
                            <td>{{ $row->comments_count ?? 0 }}</td>
                            <td>
                                <a class="btn btn-sm btn-info" href="{{ route('iso-catalog.admin.versions.show', $row->id) }}">{{ __('flinkiso_catalog.view') }}</a>
                                @can('admin_iso_catalog_publish')
                                    @if(in_array($row->status, ['draft', 'returned'], true))
                                        <form class="d-inline" method="post" action="{{ route('iso-catalog.admin.versions.publish', $row->id) }}">
                                            @csrf
                                            <input type="hidden" name="confirmed_by" value="{{ \App\User::where('id', '!=', auth()->id())->orderBy('id')->value('id') }}">
                                            <button class="btn btn-sm btn-success" onclick="return confirm('{{ __('flinkiso_catalog.confirm') }}')">{{ __('flinkiso_catalog.publish') }}</button>
                                        </form>
                                    @elseif($row->status === 'published')
                                        <form class="d-inline" method="post" action="{{ route('iso-catalog.admin.versions.retire', $row->id) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-danger" onclick="return confirm('{{ __('flinkiso_catalog.confirm') }}')">{{ __('flinkiso_catalog.retired') }}</button>
                                        </form>
                                    @endif
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">{{ __('flinkiso_catalog.no_rows') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
        </div>
    </section>
@endsection
