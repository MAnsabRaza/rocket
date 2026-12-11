{{-- M14.3 signature section: renders only when the record has signatures. --}}
@php($signatureRows = $signatures ?? collect())
@if($signatureRows instanceof \Illuminate\Support\Collection && $signatureRows->isNotEmpty())
    <div style="margin:12px 0 8px 0;" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
        <h2 style="font-size:11pt; color:{{ $primary_color ?? '#0B5FFF' }}; margin:0 0 5px 0;">
            {{ $labels['signatures'] ?? 'Signatures' }}
        </h2>
        <table style="width:100%; border-collapse:collapse; font-size:8pt;">
            <thead>
                <tr style="background:#f2f2f2;">
                    <th style="border:1px solid #777; padding:4px; text-align:{{ $rtl ? 'right' : 'left' }};">{{ $labels['signatory_name'] ?? 'Name' }}</th>
                    <th style="border:1px solid #777; padding:4px; text-align:{{ $rtl ? 'right' : 'left' }};">{{ $labels['signatory_title'] ?? 'Title' }}</th>
                    <th style="border:1px solid #777; padding:4px; text-align:{{ $rtl ? 'right' : 'left' }};">{{ $labels['signature_date'] ?? 'Date' }}</th>
                    <th style="border:1px solid #777; padding:4px; text-align:{{ $rtl ? 'right' : 'left' }};">{{ $labels['signature_image'] ?? 'Signature' }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($signatureRows as $signature)
                    <tr>
                        <td style="border:1px solid #999; padding:4px; vertical-align:bottom;">{{ $signature->signatory_name }}</td>
                        <td style="border:1px solid #999; padding:4px; vertical-align:bottom;">{{ $signature->signatory_title }}</td>
                        <td style="border:1px solid #999; padding:4px; vertical-align:bottom;">
                            <bdo dir="ltr">{{ $signature->signature_date instanceof \DateTimeInterface ? $signature->signature_date->format('Y-m-d') : $signature->signature_date }}</bdo>
                        </td>
                        <td style="border:1px solid #999; padding:4px; vertical-align:bottom; min-height:28px;">
                            @if(!empty($signature->signature_image_data_uri))
                                <img src="{{ $signature->signature_image_data_uri }}" style="max-height:34px; max-width:140px;" alt="">
                            @else
                                <span style="color:#999;">__________________________</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
