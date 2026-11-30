<h1>FlinkISO Reports</h1><ul>@foreach($reports as $report)<li><a href="{{ route('flinkiso.reports.show',$report) }}">{{ ucwords(str_replace('-',' ',$report)) }}</a></li>@endforeach</ul>
