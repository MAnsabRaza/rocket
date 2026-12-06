<htmlpagefooter name="flinkiso-report-footer">
    <table style="width:100%; border-top:1px solid #999; font-size:8pt; color:#333;">
        <tr>
            <td style="text-align:{{ $rtl ? 'right' : 'left' }};">
                {{ $confidentiality }} |
                {{ __('flinkiso.reports.generated_at') }}: <bdo dir="ltr">{{ now()->format('Y-m-d H:i') }}</bdo> |
                {{ __('flinkiso.reports.generated_by') }}: {{ $user_name }}
            </td>
            <td style="text-align:{{ $rtl ? 'left' : 'right' }};">
                {{ $rtl ? 'صفحة' : 'Page' }} <bdo dir="ltr">{PAGENO}</bdo> / <bdo dir="ltr">{nbpg}</bdo>
            </td>
        </tr>
    </table>
</htmlpagefooter>
