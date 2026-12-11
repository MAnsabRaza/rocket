@extends('iso-catalog.admin.layouts.app')

@section('content')
    <h4 class="mb-1">{{ __('M14.1 Rollback') }}</h4>
    <p class="text-muted">{{ __('Select a verified backup from storage/app/backups. A rollback is refused unless the SHA-256 sidecar matches and you type ROLLBACK.') }}</p>

    @if($error)
        <div class="alert alert-danger">{{ $error }}</div>
    @endif

    @if($done)
        <div class="alert alert-success">
            {{ __('Rollback completed.') }}
            <strong>{{ __('Verification') }}:</strong> {{ $verified ? __('passed') : __('failed') }}
        </div>
    @endif

    <form method="POST" action="{{ route('iso-catalog.migration.rollback') }}" class="mb-4">
        @csrf
        <div class="form-group">
            <label for="backup_file">{{ __('Backup file') }}</label>
            <select name="backup_file" id="backup_file" class="form-control">
                <option value="">{{ __('Select a backup') }}</option>
                @foreach($history as $item)
                    <option value="{{ basename($item['path']) }}">{{ basename($item['path']) }} — {{ number_format($item['size']) }} bytes — {{ $item['verified'] ? __('verified') : __('not verified') }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-group">
            <label for="confirm">{{ __('Type ROLLBACK to confirm') }}</label>
            <input type="text" name="confirm" id="confirm" class="form-control" autocomplete="off" placeholder="ROLLBACK">
        </div>
        <button class="btn btn-danger" type="submit" onclick="return confirm('{{ __('This restores the database from the selected backup. Continue?') }}');">{{ __('Rollback database') }}</button>
    </form>

    @if($dry)
        <div class="card mb-3">
            <div class="card-header">{{ __('Dry-run verification') }}</div>
            <div class="card-body">
                <table class="table table-sm mb-0">
                    <tr><th style="width: 240px">{{ __('Backup file') }}</th><td><code>{{ $dry['backup_file'] ?? '' }}</code></td></tr>
                    <tr><th>{{ __('Size') }}</th><td>{{ number_format($dry['size_bytes'] ?? 0) }} bytes</td></tr>
                    <tr><th>SHA-256</th><td><code>{{ $dry['checksum_sha256'] ?? '' }}</code></td></tr>
                    <tr><th>{{ __('Checksum verified') }}</th><td>{{ !empty($dry['checksum_verified']) ? __('yes') : __('no') }}</td></tr>
                    <tr><th>{{ __('Statements') }}</th><td>{{ $dry['statement_count'] ?? 0 }}</td></tr>
                    <tr><th>{{ __('Tables') }}</th><td>{{ $dry['table_count'] ?? 0 }}</td></tr>
                    <tr><th>{{ __('Would restore') }}</th><td>{{ !empty($dry['would_restore']) ? __('yes') : __('no') }}</td></tr>
                    <tr><th>{{ __('Estimated time') }}</th><td>{{ $dry['estimated_seconds'] ?? 0 }}s</td></tr>
                </table>
                @if(!empty($dry['warnings']))
                    <div class="alert alert-warning mt-3 mb-0">
                        <ul class="mb-0">@foreach($dry['warnings'] as $warning)<li>{{ $warning }}</li>@endforeach</ul>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-header">{{ __('Required legacy tables after restore') }}</div>
        <div class="card-body">
            @foreach($required_tables as $table)
                <span class="badge badge-light border mr-1 mb-1">{{ $table }}</span>
            @endforeach
        </div>
    </div>

    <p class="mt-3"><a href="{{ route('iso-catalog.migration.index') }}">&larr; {{ __('Back to classification') }}</a></p>
@endsection
