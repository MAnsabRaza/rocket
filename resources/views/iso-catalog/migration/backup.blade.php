@extends('iso-catalog.admin.layouts.app')

@section('content')
    <h4 class="mb-1">{{ __('flinkiso_catalog.migration_backup.title') }}</h4>
    <p class="text-muted">{{ __('flinkiso_catalog.migration_backup.description') }}</p>

    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($error)
        <div class="alert alert-danger">{{ $error }}</div>
    @endif

    <form method="POST" action="{{ route('iso-catalog.migration.backup') }}" class="mb-4">
        @csrf
        <div class="form-group">
            <label for="database">{{ __('flinkiso_catalog.migration_backup.database') }}</label>
            <input type="text" id="database" name="database" class="form-control" value="{{ $database ?? config('database.connections.' . config('database.default') . '.database') }}" readonly>
            <small class="text-muted">{{ __('flinkiso_catalog.migration_backup.database_help') }}</small>
        </div>
        <button class="btn btn-primary" type="submit">{{ __('flinkiso_catalog.migration_backup.create') }}</button>
    </form>

    @if($result)
        <div class="alert alert-success">
            <div><strong>{{ __('flinkiso_catalog.migration_backup.created') }}:</strong> <code>{{ $result['path'] }}</code></div>
            <div><strong>{{ __('flinkiso_catalog.migration_backup.size') }}:</strong> {{ number_format($result['size']) }} {{ __('flinkiso_catalog.migration_backup.bytes') }}</div>
            <div><strong>SHA-256:</strong> <code>{{ $result['checksum'] }}</code></div>
            <div><strong>{{ __('flinkiso_catalog.migration_backup.verified') }}:</strong> {{ $result['verified'] ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no') }}</div>
        </div>
    @endif

    <div class="card">
        <div class="card-header">{{ __('flinkiso_catalog.migration_backup.existing') }}</div>
        <div class="table-responsive">
            <table class="table table-sm table-striped mb-0">
                <thead><tr><th>{{ __('flinkiso_catalog.migration_backup.file') }}</th><th>{{ __('flinkiso_catalog.migration_backup.size') }}</th><th>{{ __('flinkiso_catalog.migration_backup.created_at') }}</th><th>SHA-256</th><th>{{ __('flinkiso_catalog.migration_backup.verified') }}</th></tr></thead>
                <tbody>
                    @forelse($history as $item)
                        <tr>
                            <td><code>{{ basename($item['path']) }}</code></td>
                            <td>{{ number_format($item['size']) }}</td>
                            <td>{{ $item['created_at'] }}</td>
                            <td><small>{{ $item['checksum'] ?? '—' }}</small></td>
                            <td>{{ $item['verified'] ? __('flinkiso_catalog.yes') : __('flinkiso_catalog.no') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted">{{ __('flinkiso_catalog.migration_backup.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <p class="mt-3"><a href="{{ route('iso-catalog.migration.index') }}">&larr; {{ __('flinkiso_catalog.migration_backup.back') }}</a></p>
@endsection
