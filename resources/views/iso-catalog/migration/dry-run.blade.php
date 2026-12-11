@extends('iso-catalog.admin.layouts.app')

@section('content')
    <h4 class="mb-1">{{ __('M14.1 Migration Dry-Run') }}</h4>
    <p class="text-muted">{{ __('Paste legacy records as a JSON array. This only simulates mapping and validation; it never writes to the database.') }}</p>

    @if($error)
        <div class="alert alert-danger">{{ $error }}</div>
    @endif

    <form method="POST" action="{{ route('iso-catalog.migration.dry-run') }}" class="mb-4">
        @csrf
        <div class="form-group">
            <label for="records">{{ __('Legacy records (JSON)') }}</label>
            <textarea name="records" id="records" class="form-control" rows="12" spellcheck="false">{{ $payload !== '' ? $payload : '[{"id":1,"technical_key":"DOC-001","qms_doc_version":"1.0","qms_doc_status":"approved","qms_doc_owner":"quality@example.com","qms_doc_created_date":"2026-01-01","qms_doc_approval_state":"approved"}]' }}</textarea>
        </div>
        <button class="btn btn-primary" type="submit">{{ __('Run dry-run') }}</button>
    </form>

    @if($result)
        <div class="row mb-3">
            <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">{{ __('Total records') }}</div><div class="h4 mb-0">{{ $result['total_records'] }}</div></div></div></div>
            <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">{{ __('Would migrate') }}</div><div class="h4 mb-0 text-success">{{ $result['would_migrate'] }}</div></div></div></div>
            <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">{{ __('Would fail') }}</div><div class="h4 mb-0 text-danger">{{ $result['would_fail'] }}</div></div></div></div>
            <div class="col-md-3"><div class="card"><div class="card-body"><div class="text-muted small">{{ __('Estimated time') }}</div><div class="h4 mb-0">{{ $result['estimated_seconds'] }}s</div></div></div></div>
        </div>

        <div class="alert alert-info">{{ __('Dry-run only: no database changes were made.') }}</div>

        <div class="card mb-3">
            <div class="card-header">{{ __('Field mappings used') }}</div>
            <div class="card-body">
                @forelse($result['field_mappings'] as $source => $count)
                    @php
                        $definition = (array) (config('iso_catalog_migration.mappings')[$source] ?? []);
                        $targets = [];
                        foreach ($definition as $key => $value) {
                            $targets[] = is_int($key) ? $value : $key;
                        }
                    @endphp
                    <span class="badge badge-light border mr-1 mb-1">{{ $source }} → {{ implode(', ', $targets) }} ({{ $count }})</span>
                @empty
                    <span class="text-muted">{{ __('No mapped legacy fields were present.') }}</span>
                @endforelse
            </div>
        </div>

        <div class="card">
            <div class="card-header">{{ __('Record results') }}</div>
            <div class="table-responsive">
                <table class="table table-sm table-striped mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>{{ __('Record') }}</th>
                            <th>{{ __('Technical key') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th>{{ __('Mapped fields') }}</th>
                            <th>{{ __('Failure') }}</th>
                            <th>{{ __('Suggested fix') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($result['records'] as $record)
                            <tr>
                                <td>{{ $record['sequence'] }}</td>
                                <td>{{ $record['record_id'] ?? '—' }}</td>
                                <td>{{ $record['technical_key'] ?? '—' }}</td>
                                <td>
                                    @if($record['status'] === 'would_migrate')
                                        <span class="badge badge-success">{{ __('would migrate') }}</span>
                                    @else
                                        <span class="badge badge-danger">{{ __('failed') }}</span>
                                    @endif
                                </td>
                                <td><small>{{ implode(', ', $record['mapped_fields']) }}</small></td>
                                <td><small>{{ $record['failure']['failure_reason'] ?? '' }}</small></td>
                                <td><small>{{ $record['failure']['suggested_fix'] ?? '' }}</small></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <p class="mt-3"><a href="{{ route('iso-catalog.migration.index') }}">&larr; {{ __('Back to classification') }}</a></p>
@endsection
