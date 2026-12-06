<htmlpageheader name="flinkiso-report-header">
    <table style="width:100%; border-bottom:1px solid #999; font-size:8pt; color:#333;">
        <tr>
            <td style="text-align:{{ $rtl ? 'right' : 'left' }};">
                <strong>{{ $organization }}</strong> |
                {{ $pdf_header }}
            </td>
            <td style="text-align:{{ $rtl ? 'left' : 'right' }};">
                @if(!empty($standard)) <bdo dir="ltr">{{ $standard }}</bdo> @endif
                @if(!empty($edition)) | <bdo dir="ltr">{{ $edition }}</bdo> @endif
                @if(!empty($catalog_version)) | {{ __('flinkiso_catalog.navigation') }}: <bdo dir="ltr">{{ $catalog_version }}</bdo> @endif
            </td>
        </tr>
    </table>
</htmlpageheader>
