{{-- M14.3 branded PDF header. Existing M12.6 variables are preserved. --}}
<htmlpageheader name="flinkiso-report-header">
    <table style="width:100%; border-collapse:collapse; border-bottom:2px solid {{ $primary_color ?? '#0B5FFF' }}; font-size:8pt; color:#333;">
        <tr>
            @if(!empty($logo_data_uri))
                <td style="width:64px; vertical-align:middle; padding:3px 6px 3px 0; text-align:{{ $rtl ? 'right' : 'left' }};">
                    <img src="{{ $logo_data_uri }}" style="max-height:42px; max-width:58px;" alt="">
                </td>
            @endif
            <td style="vertical-align:middle; text-align:{{ $rtl ? 'right' : 'left' }};">
                <div style="font-size:12pt; font-weight:bold; color:{{ $primary_color ?? '#0B5FFF' }};">{{ $organization }}</div>
                @if(!empty($organization_address))
                    <div style="font-size:7pt; color:#555;">{{ $organization_address }}</div>
                @endif
                @if(!empty($organization_contact))
                    <div style="font-size:7pt; color:#555;">{{ $organization_contact }}</div>
                @endif
            </td>
            <td style="vertical-align:middle; text-align:{{ $rtl ? 'left' : 'right' }};">
                <div style="font-weight:bold;">{{ $pdf_header }}</div>
                <div style="font-size:7pt; color:#555;">
                    @if(!empty($standard)) <bdo dir="ltr">{{ $standard }}</bdo> @endif
                    @if(!empty($edition)) | <bdo dir="ltr">{{ $edition }}</bdo> @endif
                    @if(!empty($catalog_version)) | {{ $labels['catalog_version'] ?? 'Catalog version' }}: <bdo dir="ltr">{{ $catalog_version }}</bdo> @endif
                    @if(!empty($document_version)) | {{ $labels['document_version'] ?? 'Document version' }}: <bdo dir="ltr">{{ $document_version }}</bdo> @endif
                </div>
            </td>
        </tr>
    </table>
</htmlpageheader>
