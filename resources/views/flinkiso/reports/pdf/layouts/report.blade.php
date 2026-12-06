<!doctype html>
<html lang="{{ $locale ?? app()->getLocale() }}" dir="{{ !empty($rtl) ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><style>
@page { size: A4; margin: 22mm 14mm 20mm 14mm; }
body { font-family: dejavusans, sans-serif; font-size: 9pt; direction: {{ !empty($rtl) ? 'rtl' : 'ltr' }}; }
h1 { font-size: 17pt; border-bottom: 1px solid #555; padding-bottom: 5px; }
table { border-collapse: collapse; width: 100%; } th,td { border: 1px solid #777; padding: 5px; vertical-align: top; }
th { background: #e8edf2; } .ltr { direction:ltr; unicode-bidi:bidi-override; } .page-break { page-break-before: always; }
</style></head><body>
<h1>{{ $title ?? 'Report' }}</h1>
<p>{{ __('Generated') }}: {{ $generated_at ?? now()->toDateTimeString() }} | {{ __('Records') }}: {{ $record_count ?? count($rows ?? []) }}</p>
@yield('report-body')
</body></html>
