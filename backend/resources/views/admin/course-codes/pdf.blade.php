<!DOCTYPE html>
<html lang="ar">
<head>
    <meta charset="UTF-8">
    <title>أكواد الكورسات</title>
    <style>
        @page { margin: 25pt; }
        body { font: 11pt "DejaVu Sans", sans-serif; color: #111827; }
        header { background: #172554; color: #fff; text-align: center; padding: 14pt; }
        h1 { margin: 0 0 4pt; font-size: 18pt; }
        .summary { font-size: 9pt; margin-top: 5pt; }
        table { width: 100%; border-spacing: 6pt; table-layout: fixed; }
        tr { page-break-inside: avoid; }
        td { width: 50%; vertical-align: top; }
        .card { text-align: center; padding: 10pt; border: 1pt solid #2563eb; }
        .name { font-weight: bold; }
        .label { color: #374151; font-size: 9pt; margin-top: 3pt; }
        .code { font-size: 15pt; font-weight: bold; color: #1d4ed8; margin: 6pt 0; }
    </style>
</head>
<body>
@inject('arabic', 'ArPHP\I18N\Arabic')
@php
    $line = static fn (string $text): string => $arabic->utf8Glyphs($text, max(1, mb_strlen($text) + 1), false);
@endphp
<header>
    <h1>{{ $line('أكواد الكورسات') }}</h1>
    <div>{{ $line($platform_name) }}</div>
    <div class="summary">{{ $export_date }} &nbsp; {{ $line('إجمالي الأكواد') }} {{ $total_codes }}</div>
</header>
<table>
    @foreach($course_codes->chunk(2) as $pair)
        <tr>
            @for($column = 1; $column >= 0; $column--)
                <td>
                    @if($code = $pair->values()->get($column))
                        <div class="card">
                            <div class="name">{{ $line($code->name) }}</div>
                            <div>{{ $line($code->target_content_name) }}</div>
                            <div class="label">{{ $line(match ($code->type) {
                                'course' => $code->is_grant ? 'منحة جهة' : 'كود إتاحة كورس',
                                'lesson' => 'كود مقطع',
                                default => 'كود مقاطع متعددة',
                            }) }}</div>
                            <div class="code" dir="ltr">{{ $code->code }}</div>
                            <div>{{ $line($platform_name) }}</div>
                            <div class="label">{{ $code->max_uses }} &nbsp; {{ $line('عدد الاستخدامات') }}</div>
                        </div>
                    @endif
                </td>
            @endfor
        </tr>
    @endforeach
</table>
</body>
</html>
