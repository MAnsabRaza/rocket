{{-- M14.2 PDF template: risk-summary-report (landscape + heat map) --}}
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><style>body{font-family:dejavusans;font-size:9pt;}</style></head>
<body>
@include("reports.pdf._signature")
@php($bands = ['low' => '#d9ead3', 'medium' => '#fff2cc', 'high' => '#fce5cd', 'critical' => '#f4cccc'])
<table style="width:100%; border-collapse:collapse; font-size:8pt; margin:4px 0 10px 0;">
    <thead>
        <tr>
            @foreach($bands as $band => $color)
                <th style="border:1px solid #777; padding:4px; background:{{ $color }}; text-align:center;">
                    {{ $level_labels[$band] ?? ucfirst($band) }}
                </th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        <tr>
            @foreach($bands as $band => $color)
                <td style="border:1px solid #777; padding:4px; text-align:center;">
                    <bdo dir="ltr">{{ $heat_map[$band] ?? 0 }}</bdo>
                </td>
            @endforeach
        </tr>
    </tbody>
</table>
{{-- The colored heat map above replaces the inline _table band line. --}}
@include("reports.pdf._table", ["heat_map" => null])
</body>
</html>
