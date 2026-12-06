{{-- Shared M12.6 report body: exact columns only, RTL-safe technical keys. --}}
<h1 style="font-size:14pt; margin:8px 0;">{{ $title }}</h1>
@if(!empty($filters))
    <p style="font-size:8pt; color:#555;">
        @foreach($filters as $filter => $value)
            <bdo dir="ltr">{{ $filter }}={{ is_array($value) ? json_encode($value) : $value }}</bdo>@if(!$loop->last) | @endif
        @endforeach
    </p>
@endif
@if(!empty($heat_map))
    <p style="font-size:8pt;">
        @foreach($heat_map as $band => $count)
            <bdo dir="ltr">{{ $band }}={{ $count }}</bdo>@if(!$loop->last) | @endif
        @endforeach
    </p>
@endif
<table style="width:100%; border-collapse:collapse; font-size:7pt;" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
    <thead>
        <tr>
            @foreach($columns as $column)
                <th style="border:1px solid #777; padding:3px; background:#eee; text-align:{{ $rtl ? 'right' : 'left' }};">
                    {{ $column_labels[$column] ?? $column }}
                </th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse($rows as $row)
            <tr>
                @foreach($columns as $column)
                    <td style="border:1px solid #999; padding:3px; vertical-align:top;">
                        @php($cell = $row[$column] ?? null)
                        @if(is_array($cell))
                            <bdo dir="ltr">{{ json_encode($cell, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</bdo>
                        @else
                            <bdo dir="ltr">{{ $cell === null ? '' : $cell }}</bdo>
                        @endif
                    </td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ count($columns) }}" style="border:1px solid #999; padding:3px;">{{ __('flinkiso_catalog.no_rows') }}</td></tr>
        @endforelse
    </tbody>
</table>
