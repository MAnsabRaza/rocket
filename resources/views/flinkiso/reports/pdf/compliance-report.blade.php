@extends('flinkiso.reports.pdf.layouts.report')
@section('report-body')
<table><thead><tr><th>Record</th><th>Department</th><th>Requirement</th><th>Legal reference</th><th>Compliance</th><th>Evaluation date</th><th>Next review</th><th>Status</th></tr></thead><tbody>
@foreach($rows as $row)<tr><td><bdo dir="ltr">{{ $row['technical_key'] ?? '' }}</bdo></td><td>{{ $row['department'] ?? '' }}</td><td>{{ $row['compenv_requirement_source'] ?? '' }}</td><td><bdo dir="ltr">{{ $row['compenv_legal_reference'] ?? '' }}</bdo></td><td>{{ $row['compenv_compliance_status'] ?? '' }}</td><td><bdo dir="ltr">{{ $row['compenv_evaluation_date'] ?? '' }}</bdo></td><td><bdo dir="ltr">{{ $row['compenv_next_review_date'] ?? '' }}</bdo></td><td>{{ $row['status'] ?? '' }}</td></tr>@endforeach
</tbody></table>
@endsection
