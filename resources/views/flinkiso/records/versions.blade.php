@php
    $locale = app()->getLocale();
    $dir = in_array($locale, ['ar', 'ur'], true) ? 'rtl' : 'ltr';
    $statusClass = function (string $value) {
        return match ($value) {
            'published' => 'badge-success',
            'archived' => 'badge-dark',
            'draft' => 'badge-secondary',
            'returned' => 'badge-warning',
            default => 'badge-info',
        };
    };
    $localized = function ($value) use ($locale) {
        if (is_array($value)) {
            return (string) ($value[$locale] ?? $value['en'] ?? (reset($value) ?: ''));
        }
        return (string) $value;
    };
    $canRollback = auth()->user()?->can('admin_iso_records_rollback') ?? false;
@endphp

@extends('admin.layouts.app')

@section('content')
    <div class="flinkiso-records-admin" dir="{{ $dir }}">
        <section class="section">
            <div class="section-header d-flex justify-content-between align-items-center flex-wrap">
                <h1 class="mb-0">
                    Version history <bdi>{{ $record->technical_key }}</bdi>
                    <span class="badge {{ $statusClass((string) $record->status) }} ml-2">{{ ucfirst((string) $record->status) }}</span>
                </h1>
                <div class="section-header-button">
                    <a href="{{ route('flinkiso.records.show', $record) }}" class="btn btn-light">{{ __('flinkiso_catalog.back') }}</a>
                    <a href="{{ route('flinkiso.records.index') }}" class="btn btn-light">All records</a>
                </div>
            </div>

            <div class="section-body">
                @include('flinkiso.records._messages')

                <div class="card">
                    <div class="card-header">
                        <h4>Record</h4>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-0">
                            <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.technical_key') }}</dt>
                            <dd class="col-sm-9"><bdi>{{ $record->technical_key }}</bdi></dd>
                            <dt class="col-sm-3">{{ __('flinkiso_catalog.modules') }}</dt>
                            <dd class="col-sm-9">{{ $record->module ? $localized($record->module->name) : '—' }}</dd>
                            <dt class="col-sm-3">{{ __('flinkiso_catalog.standards') }}</dt>
                            <dd class="col-sm-9">{{ $record->standard?->code ?? '—' }}</dd>
                            <dt class="col-sm-3">{{ __('flinkiso_catalog.editions') }}</dt>
                            <dd class="col-sm-9">{{ $record->edition?->version_year ?? '—' }}</dd>
                            <dt class="col-sm-3">{{ __('flinkiso_catalog.field_labels.status') }}</dt>
                            <dd class="col-sm-9"><span class="badge {{ $statusClass((string) $record->status) }}">{{ ucfirst((string) $record->status) }}</span></dd>
                        </dl>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h4>{{ __('iso_overlay.versions') }}</h4>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover font-14">
                                <thead>
                                <tr>
                                    <th>{{ __('iso_overlay.version') }}</th>
                                    <th>{{ __('iso_overlay.status') }}</th>
                                    <th>Publisher</th>
                                    <th>Published at</th>
                                    <th>Content hash</th>
                                    <th>Snapshot</th>
                                    <th class="text-right">{{ __('flinkiso_catalog.actions') }}</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse ($versions as $version)
                                    <tr>
                                        <td><strong>#{{ $version->version_no }}</strong></td>
                                        <td><span class="badge {{ $statusClass((string) $version->status) }}">{{ ucfirst((string) $version->status) }}</span></td>
                                        <td>{{ $version->publisher?->full_name ?? ($version->published_by ?: '—') }}</td>
                                        <td class="text-nowrap">{{ $version->published_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
                                        <td style="max-width: 260px; word-break: break-all;">
                                            <code class="small"><bdi>{{ $version->content_hash ?: '—' }}</bdi></code>
                                        </td>
                                        <td style="min-width: 220px;">
                                            <details>
                                                <summary class="small">View snapshot</summary>
                                                <pre class="small bg-light p-2 rounded mb-0 mt-1" style="max-height: 220px; overflow: auto;">{{ json_encode(['metadata' => $version->metadata_snapshot, 'record_data' => $version->record_data_snapshot], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                            </details>
                                        </td>
                                        <td class="text-right text-nowrap">
                                            @if ($canRollback)
                                                <form method="POST" action="{{ route('flinkiso.records.rollback', [$record, $version]) }}" class="d-inline" onsubmit="return confirm('{{ __('flinkiso_catalog.confirm') }}')">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-warning">{{ __('iso_overlay.rollback') }}</button>
                                                </form>
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center text-muted">{{ __('flinkiso_catalog.no_rows') }}</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </div>
@endsection
