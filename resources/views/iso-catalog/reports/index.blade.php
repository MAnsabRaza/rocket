@extends('admin.layouts.app')

@section('content')
    <div class="section">
        <div class="section-header">
            <h1>ISO Reports</h1>
        </div>

        <div class="section-body">
            <div class="card">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead>
                            <tr>
                                <th>Report</th>
                                <th>ID</th>
                                <th>Columns</th>
                                <th>Filters</th>
                                <th class="text-right">Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach ($reports as $id => $report)
                                <tr>
                                    <td>{{ $report['title'] }}</td>
                                    <td><bdi>{{ $id }}</bdi></td>
                                    <td>{{ count($report['columns']) }}</td>
                                    <td>{{ implode(', ', $report['filters']) }}</td>
                                    <td class="text-right text-nowrap">
                                        <a class="btn btn-sm btn-primary" href="{{ route('iso-catalog.reports.show', ['reportId' => $id, 'format' => 'html']) }}">View</a>
                                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.csv', $id) }}">CSV</a>
                                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.xlsx', $id) }}">XLSX</a>
                                        <a class="btn btn-sm btn-light" href="{{ route('iso-catalog.reports.export.pdf', $id) }}">PDF</a>
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-muted mb-0">JSON API: open the same URL without <code>format=html</code>.</p>
                </div>
            </div>
        </div>
    </div>
@endsection
