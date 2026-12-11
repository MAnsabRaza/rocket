@extends('iso-catalog.admin.layouts.app')

@section('content')
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-1">{{ __('M14.1 Legacy Data Migration Utilities') }}</h4>
            <p class="text-muted mb-0">{{ __('Read-only classification of legacy ISO overlay and content-library records. No record is migrated, archived or deleted by this screen.') }}</p>
        </div>
    </div>

    @if($error)
        <div class="alert alert-danger">{{ $error }}</div>
    @endif

    @if($report)
        <div class="row mb-3">
            @foreach(['A' => 'Demo/test', 'B' => 'Training', 'C' => 'Production/operational', 'D' => 'Unknown'] as $code => $label)
                <div class="col-md-3 mb-2">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="text-muted small">{{ $code }} — {{ __($label) }}</div>
                            <div class="h3 mb-0">{{ $report['categories'][$code] ?? 0 }}</div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between">
                <span>{{ __('Read-only inventory') }}</span>
                <span class="text-muted small">
                    {{ __('Connection') }}: {{ $report['connection'] }}
                    @if($report['database']) · {{ __('Database') }}: {{ $report['database'] }} @endif
                    · {{ __('Total') }}: {{ $report['total_records'] }}
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-striped mb-0">
                    <thead>
                        <tr>
                            <th>{{ __('Table') }}</th>
                            <th>{{ __('Total') }}</th>
                            <th>A</th><th>B</th><th>C</th><th>D</th>
                            <th>{{ __('First created') }}</th>
                            <th>{{ __('Last created') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($report['tables'] as $table)
                            <tr>
                                <td><code>{{ $table['module'] }}</code></td>
                                <td>{{ $table['total'] }}</td>
                                <td>{{ $table['categories']['A'] ?? 0 }}</td>
                                <td>{{ $table['categories']['B'] ?? 0 }}</td>
                                <td>{{ $table['categories']['C'] ?? 0 }}</td>
                                <td>{{ $table['categories']['D'] ?? 0 }}</td>
                                <td>{{ $table['first_created'] ?? '—' }}</td>
                                <td>{{ $table['last_created'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header">{{ __('Records') }}</div>
            <div class="table-responsive" style="max-height: 520px; overflow-y: auto;">
                <table class="table table-sm table-bordered mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>{{ __('Table') }}</th>
                            <th>{{ __('ID') }}</th>
                            <th>{{ __('Technical key') }}</th>
                            <th>{{ __('Category') }}</th>
                            <th>{{ __('Created at') }}</th>
                            <th>{{ __('Created by') }}</th>
                            <th>{{ __('Assignments / references') }}</th>
                            <th>{{ __('Evidence') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($report['records'] as $record)
                            <tr>
                                <td><code>{{ $record['module'] }}</code></td>
                                <td>{{ $record['record_id'] }}</td>
                                <td>{{ $record['technical_key'] }}</td>
                                <td><span class="badge badge-{{ $record['category'] === 'A' ? 'warning' : ($record['category'] === 'C' ? 'success' : ($record['category'] === 'B' ? 'info' : 'secondary')) }}">{{ $record['category'] }}</span></td>
                                <td>{{ $record['created_at'] ?? '—' }}</td>
                                <td>{{ $record['created_by_name'] ?? '—' }}</td>
                                <td>
                                    @foreach($record['assignments'] as $assignment)
                                        <div><small>{{ $assignment['target_type'] }}:{{ $assignment['target_ref'] }} {{ !empty($assignment['is_active']) ? '[active]' : '[inactive]' }}</small></div>
                                    @endforeach
                                    @foreach($record['referenced_by'] as $reference)
                                        <div><small>{{ $reference['module'] }}#{{ $reference['record_id'] }}</small></div>
                                    @endforeach
                                </td>
                                <td><small>{{ implode(', ', $record['evidence']) }}</small></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header">{{ __('Next steps (tools only — nothing is migrated here)') }}</div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <form method="POST" action="{{ route('iso-catalog.migration.dry-run') }}">
                            @csrf
                            <input type="hidden" name="records" value="[]">
                            <button class="btn btn-outline-primary btn-block" type="submit">{{ __('Open dry-run') }}</button>
                        </form>
                    </div>
                    <div class="col-md-4 mb-3">
                        <form method="POST" action="{{ route('iso-catalog.migration.backup') }}">
                            @csrf
                            <button class="btn btn-outline-secondary btn-block" type="submit">{{ __('Create pre-migration backup') }}</button>
                        </form>
                    </div>
                    <div class="col-md-4 mb-3">
                        <form method="POST" action="{{ route('iso-catalog.migration.rollback') }}">
                            @csrf
                            <button class="btn btn-outline-danger btn-block" type="submit">{{ __('Open rollback') }}</button>
                        </form>
                    </div>
                </div>
                <p class="text-muted small mb-0">{{ __('Client approval is required before archiving or migrating any category C/D record. Option 1 (keep unchanged) is the default.') }}</p>
            </div>
        </div>
    @endif
@endsection
