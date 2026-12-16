@extends('admin.layouts.app')

@section('content')
    @php
        $columns = (array) ($data['columns'] ?? []);
        $rows = (array) ($data['rows'] ?? []);
        $queryWithoutFormat = collect($query ?? [])->except('format')->all();
        $display = function ($value) {
            if (is_array($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_bool($value)) return $value ? 'Yes' : 'No';
            return (string) ($value ?? '');
        };
    @endphp

    <div class="section">
        <div class="section-header d-flex justify-content-between align-items-center flex-wrap">
            <h1 class="mb-0">{{ $data['title'] ?? $reportId }} <small class="text-muted font-12">{{ $reportId }}</small></h1>
            <a class="btn btn-light" href="{{ route('iso-catalog.reports.index', ['format' => 'html']) }}">Back to reports</a>
        </div>

        <div class="section-body">
            @if (!empty($definition['filters']))
                <div class="card">
                    <div class="card-header"><h4>Filters</h4></div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('iso-catalog.reports.show', ['reportId' => $reportId]) }}" class="form-row align-items-end">
                            <input type="hidden" name="format" value="html">
                            @foreach ($definition['filters'] as $filter)
                                <div class="form-group col-md-3">
                                    <label for="filter-{{ $filter }}">{{ ucwords(str_replace('_', ' ', $filter)) }}</label>
                                    <input
                                        id="filter-{{ $filter }}"
                                        name="{{ $filter }}"
                                        class="form-control"
                                        type="{{ str_contains($filter, 'date') ? 'date' : 'text' }}"
                                        value="{{ $query[$filter] ?? '' }}"
                                    >
                                </div>
                            @endforeach
                            <div class="form-group col-md-3">
                                <button type="submit" class="btn btn-primary mr-2">Apply</button>
                                <a href="{{ route('iso-catalog.reports.show', ['reportId' => $reportId, 'format' => 'html']) }}" class="btn btn-light">Reset</a>
                            </div>
                        </form>
                    </div>
                </div>
            @endif

            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                    <h4 class="mb-0">{{ count($rows) }} records</h4>
                    <div class="text-nowrap">
                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.csv', array_merge(['reportId' => $reportId], $queryWithoutFormat)) }}">CSV</a>
                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.xlsx', array_merge(['reportId' => $reportId], $queryWithoutFormat)) }}">XLSX</a>
                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.pdf', array_merge(['reportId' => $reportId], $queryWithoutFormat)) }}">PDF</a>
                    </div>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped">
                            <thead>
                            <tr>
                                @foreach ($columns as $column)
                                    <th>{{ $data['column_labels'][$column] ?? $column }}</th>
                                @endforeach
                            </tr>
                            </thead>
                            <tbody>
                            @forelse ($rows as $row)
                                <tr>
                                    @foreach ($columns as $column)
                                        <td class="text-break"><bdi>{{ $display($row[$column] ?? null) }}</bdi></td>
                                    @endforeach
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ max(1, count($columns)) }}" class="text-muted">No records found.</td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
