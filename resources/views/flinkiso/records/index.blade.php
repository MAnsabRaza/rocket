@php
    $locale = app()->getLocale();
    $dir = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $localized = function ($value) use ($locale) {
        if (is_array($value)) {
            return (string) ($value[$locale] ?? $value['en'] ?? (reset($value) ?: ''));
        }
        return (string) $value;
    };
    $statusClass = fn ($status) => match ($status) {
        'submitted' => 'badge-info',
        'reviewed' => 'badge-primary',
        'approved', 'published' => 'badge-success',
        'archived' => 'badge-dark',
        'returned' => 'badge-warning',
        default => 'badge-secondary',
    };
@endphp

@extends('admin.layouts.app')

@section('content')
    <div class="flinkiso-records-admin" dir="{{ $dir }}">
        <section class="section">
            <div class="section-header d-flex justify-content-between align-items-center">
                <h1>ISO Records</h1>
            </div>

            <div class="section-body">
                @include('flinkiso.records._messages')

                <div class="card">
                    <div class="card-header">
                        <h4>{{ __('flinkiso_catalog.create') }} — ISO record</h4>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('flinkiso.records.create') }}" class="form-row align-items-end">
                            <div class="form-group col-md-4 mb-md-0">
                                <label for="create-module">{{ __('flinkiso_catalog.modules') }}</label>
                                <select id="create-module" name="module_id" class="form-control" required>
                                    <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                                    @foreach ($modules as $module)
                                        <option value="{{ $module->id }}" @selected((string) old('module_id') === (string) $module->id)>
                                            {{ $localized($module->name) }} ({{ $module->technical_key }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col-md-3 mb-md-0">
                                <label for="create-standard">{{ __('flinkiso_catalog.standards') }}</label>
                                <select id="create-standard" name="standard_id" class="form-control" required>
                                    <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                                    @foreach ($standards as $standard)
                                        <option value="{{ $standard->id }}">{{ $standard->code }} — {{ $standard->title }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col-md-3 mb-md-0">
                                <label for="create-edition">{{ __('flinkiso_catalog.editions') }}</label>
                                <select id="create-edition" name="edition_id" class="form-control" required>
                                    <option value="">{{ __('flinkiso_catalog.choose') }}</option>
                                    @foreach ($editions as $edition)
                                        <option value="{{ $edition->id }}">
                                            {{ $edition->standard?->code }} — {{ $edition->version_year }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group col-md-2 mb-md-0">
                                <button type="submit" class="btn btn-primary btn-block">{{ __('flinkiso_catalog.create') }}</button>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h4>{{ __('flinkiso_catalog.search') }}</h4>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('flinkiso.records.index') }}">
                            <div class="form-row">
                                <div class="form-group col-md-3">
                                    <label for="filter-module">{{ __('flinkiso_catalog.modules') }}</label>
                                    <select id="filter-module" name="module_id" class="form-control">
                                        <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                                        @foreach ($modules as $module)
                                            <option value="{{ $module->id }}" @selected((string) request('module_id') === (string) $module->id)>
                                                {{ $localized($module->name) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="filter-standard">{{ __('flinkiso_catalog.standards') }}</label>
                                    <select id="filter-standard" name="standard_id" class="form-control">
                                        <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                                        @foreach ($standards as $standard)
                                            <option value="{{ $standard->id }}" @selected((string) request('standard_id') === (string) $standard->id)>
                                                {{ $standard->code }} — {{ $standard->title }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="filter-edition">{{ __('flinkiso_catalog.editions') }}</label>
                                    <select id="filter-edition" name="edition_id" class="form-control">
                                        <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                                        @foreach ($editions as $edition)
                                            <option value="{{ $edition->id }}" @selected((string) request('edition_id') === (string) $edition->id)>
                                                {{ $edition->standard?->code }} — {{ $edition->version_year }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="filter-status">{{ __('flinkiso_catalog.field_labels.status') }}</label>
                                    <select id="filter-status" name="status" class="form-control">
                                        <option value="">{{ __('flinkiso_catalog.all_statuses') }}</option>
                                        @foreach (['draft', 'submitted', 'reviewed', 'approved', 'published', 'archived', 'returned'] as $status)
                                            <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="filter-department">Department</label>
                                    <input id="filter-department" type="text" name="department" class="form-control" maxlength="64" value="{{ request('department') }}">
                                </div>
                                <div class="form-group col-md-3">
                                    <label for="filter-process">Process</label>
                                    <input id="filter-process" type="text" name="process" class="form-control" maxlength="64" value="{{ request('process') }}">
                                </div>
                                <div class="form-group col-md-2">
                                    <label for="filter-date-from">{{ __('flinkiso_catalog.field_labels.published_date') }} / From</label>
                                    <input id="filter-date-from" type="date" name="date_from" class="form-control" value="{{ request('date_from') }}">
                                </div>
                                <div class="form-group col-md-2">
                                    <label for="filter-date-to">To</label>
                                    <input id="filter-date-to" type="date" name="date_to" class="form-control" value="{{ request('date_to') }}">
                                </div>
                                <div class="form-group col-md-2 d-flex align-items-end">
                                    <button type="submit" class="btn btn-primary mr-2">{{ __('flinkiso_catalog.search') }}</button>
                                    <a href="{{ route('flinkiso.records.index') }}" class="btn btn-light">{{ __('flinkiso_catalog.cancel') }}</a>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h4>ISO Records</h4>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover">
                                <thead>
                                <tr>
                                    <th>{{ __('flinkiso_catalog.field_labels.technical_key') }}</th>
                                    <th>{{ __('flinkiso_catalog.modules') }}</th>
                                    <th>{{ __('flinkiso_catalog.standards') }}</th>
                                    <th>{{ __('flinkiso_catalog.field_labels.status') }}</th>
                                    <th>Department</th>
                                    <th>Process</th>
                                    <th>Responsible</th>
                                    <th>Updated</th>
                                    <th class="text-right">{{ __('flinkiso_catalog.actions') }}</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse ($records as $record)
                                    <tr>
                                        <td><bdi>{{ $record->technical_key }}</bdi></td>
                                        <td>{{ $record->module?->technical_key ?? '—' }}</td>
                                        <td>
                                            {{ $record->standard?->code ?? '—' }}
                                            @if ($record->edition)
                                                <span class="text-muted">/ {{ $record->edition->version_year }}</span>
                                            @endif
                                        </td>
                                        <td><span class="badge {{ $statusClass($record->status) }}">{{ ucfirst($record->status) }}</span></td>
                                        <td>{{ $record->common_department ?: '—' }}</td>
                                        <td>{{ $record->common_process ?: '—' }}</td>
                                        <td>{{ $record->responsiblePerson?->full_name ?? $record->common_responsible_person ?? '—' }}</td>
                                        <td>{{ $record->updated_at?->format('Y-m-d H:i') }}</td>
                                        <td class="text-right text-nowrap">
                                            <a class="btn btn-sm btn-info" href="{{ route('flinkiso.records.show', $record) }}">{{ __('flinkiso_catalog.view') }}</a>
                                            @can('admin_iso_records_manage')
                                                @if (in_array($record->status, ['draft', 'returned'], true))
                                                    <a class="btn btn-sm btn-warning" href="{{ route('flinkiso.records.edit', $record) }}">{{ __('flinkiso_catalog.edit') }}</a>
                                                @endif
                                            @endcan
                                            <a class="btn btn-sm btn-light" href="{{ route('flinkiso.records.versions', $record) }}">{{ __('iso_overlay.versions') }}</a>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="9" class="text-center text-muted">{{ __('flinkiso_catalog.no_rows') }}</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                        {{ $records->links() }}
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
