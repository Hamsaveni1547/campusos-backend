@php
    $h = $layout['header'];
    $c = $layout['columns'];
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    $span = 2 + ($c['marks'] ? 1 : 0) + ($c['level'] ? 1 : 0) + ($c['co'] ? 1 : 0);
    $duration = intdiv($h['duration_minutes'], 60).' h'.($h['duration_minutes'] % 60 ? ' '.($h['duration_minutes'] % 60).' min' : '');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $documentTitle }}</title>
    <style>
        @page { margin: 30px 36px 46px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #111; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; padding: 0; }
        .usn td { width: 18px; height: 18px; border: 1px solid #111; }
        .usn td.label { width: auto; border: 0; padding-right: 6px; font-weight: bold; vertical-align: middle; }
        .set { border: 1.5px solid #111; padding: 3px 8px; font-weight: bold; font-size: 12px; }
        .inst { text-align: center; font-size: 14px; font-weight: bold; text-transform: uppercase; }
        .aff { text-align: center; font-size: 9px; color: #333; }
        .exam { text-align: center; font-size: 12px; font-weight: bold; margin-top: 6px; }
        .course { text-align: center; font-size: 11px; margin-top: 2px; }
        .meta td { padding: 3px 0; font-size: 10px; }
        .rule { border-top: 1.5px solid #111; margin: 6px 0; }
        .confidential { text-align: center; font-weight: bold; letter-spacing: 1px; border: 1.5px solid #111; padding: 3px; margin: 6px 0; }
        .instructions { font-size: 9.5px; margin: 4px 0 8px; }
        .instructions ol { margin: 2px 0 0 16px; padding: 0; }
        table.q th { font-size: 9.5px; border-top: 1px solid #111; border-bottom: 1px solid #111; padding: 3px 4px; text-align: left; }
        table.q td { padding: 4px; }
        table.q td.n { width: 26px; font-weight: bold; }
        table.q td.p { width: 16px; }
        table.q td.m, table.q td.l, table.q td.co { width: 28px; text-align: center; }
        table.q th.m, table.q th.l, table.q th.co { text-align: center; }
        tr.sec td { padding-top: 10px; font-weight: bold; text-align: center; font-size: 11px; }
        tr.sec .r { font-weight: normal; font-style: italic; font-size: 9.5px; }
        tr.or td { text-align: center; font-weight: bold; padding: 2px; letter-spacing: 2px; }
        tr.row { page-break-inside: avoid; }
        .opts td { width: 50%; padding: 1px 0; }
        .ans { margin-top: 3px; padding: 3px 5px; border-left: 2px solid #555; background: #f3f3f3; }
        .empty { color: #999; font-style: italic; }
        .foot { position: fixed; bottom: -28px; left: 0; right: 0; font-size: 8.5px; color: #444; border-top: 1px solid #999; padding-top: 3px; }
        .foot .pg:after { content: "Page " counter(page) " of " counter(pages); }
    </style>
</head>
<body>
    <table>
        <tr>
            <td style="width: 70%;">
                <table class="usn"><tr><td class="label">USN</td>@for ($i = 0; $i < 10; $i++)<td></td>@endfor</tr></table>
            </td>
            <td style="text-align: right;"><span class="set">SET {{ $h['set_code'] }}</span></td>
        </tr>
    </table>

    <table style="margin-top: 8px;">
        <tr>
            @if ($h['logo'])<td style="width: 54px;"><img src="{{ $h['logo'] }}" style="width: 48px; height: 48px;" alt=""></td>@endif
            <td>
                <div class="inst">{{ $h['institution'] }}</div>
                @if ($h['affiliation'])<div class="aff">{{ $h['affiliation'] }}</div>@endif
                @if ($h['department'])<div class="aff">Department of {{ $h['department'] }}</div>@endif
            </td>
            @if ($h['logo'])<td style="width: 54px;"></td>@endif
        </tr>
    </table>
    <div class="exam">{{ $h['exam'] }}</div>
    <div class="course">{{ $h['course_code'] }} — {{ $h['course_title'] }}</div>

    <table class="meta" style="margin-top: 6px;">
        <tr>
            <td>Date: <strong>{{ $h['date'] ? \Illuminate\Support\Carbon::parse($h['date'])->format('d M Y') : '' }}</strong></td>
            <td style="text-align: center;">Time: <strong>{{ $h['starts_at'] ? $h['starts_at'].($h['ends_at'] ? ' – '.$h['ends_at'] : '') : '' }}</strong> ({{ $duration }})</td>
            <td style="text-align: right;">Max. Marks: <strong>{{ $num($h['max_marks']) }}</strong></td>
        </tr>
    </table>
    <div class="rule"></div>

    @if ($layout['answers'])
        <div class="confidential">SCHEME OF EVALUATION — CONFIDENTIAL</div>
    @endif

    @if ($layout['instructions'] !== [])
        <div class="instructions"><strong>Instructions:</strong>
            <ol>@foreach ($layout['instructions'] as $line)<li>{{ $line }}</li>@endforeach</ol>
        </div>
    @endif

    <table class="q">
        <thead>
            <tr>
                <th>Q.No</th><th colspan="2">Question</th>
                @if ($c['marks'])<th class="m">M</th>@endif
                @if ($c['level'])<th class="l">L</th>@endif
                @if ($c['co'])<th class="co">C</th>@endif
            </tr>
        </thead>
        <tbody>
            @foreach ($layout['sections'] as $section)
                @if (count($layout['sections']) > 1 || $section['rule'] !== 'Answer all questions')
                    <tr class="sec"><td colspan="{{ $span + 1 }}">{{ $section['title'] }} <span class="r">({{ $section['rule'] }}@if ($section['marks'] > 0) · {{ $num($section['marks']) }} marks @endif)</span></td></tr>
                @endif
                @foreach ($section['rows'] as $row)
                    @if ($row['or_before'])
                        <tr class="or"><td colspan="{{ $span + 1 }}">OR</td></tr>
                    @endif
                    @if ($row['set_before'] ?? null)
                        <tr class="sec"><td colspan="{{ $span + 1 }}" style="text-align: left; text-decoration: underline;">{{ $row['set_before'] }}</td></tr>
                    @endif
                    <tr class="row">
                        <td class="n">{{ $row['number'] }}</td>
                        <td class="p">{{ $row['part'] ? $row['part'].')' : '' }}</td>
                        <td>
                            @if ($row['text'] !== null)
                                {!! nl2br(e($row['text'])) !!}
                                @if (! empty($row['options']))
                                    <table class="opts">
                                        @foreach (array_chunk($row['options'], 2) as $p => $pair)
                                            <tr>@foreach ($pair as $o => $option)<td>({{ chr(97 + $p * 2 + $o) }}) {{ $option }}</td>@endforeach</tr>
                                        @endforeach
                                    </table>
                                @endif
                                @if ($layout['answers'])
                                    <div class="ans"><strong>Answer / scheme:</strong> {!! nl2br(e($row['answer'] ?? '—')) !!}</div>
                                @endif
                            @else
                                <span class="empty">(not set)</span>
                            @endif
                        </td>
                        @if ($c['marks'])<td class="m">{{ $num($row['marks']) }}</td>@endif
                        @if ($c['level'])<td class="l">{{ $row['level'] }}</td>@endif
                        @if ($c['co'])<td class="co">{{ $row['co'] }}</td>@endif
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
    <p style="text-align: center; margin-top: 14px; font-size: 9px;">*** END ***</p>

    <div class="foot">
        <table><tr>
            <td>{{ $h['course_code'] }} · Set {{ $h['set_code'] }}</td>
            <td style="text-align: center;"><span class="pg"></span></td>
            <td style="text-align: right;">Verify: {{ $verificationCode }}</td>
        </tr></table>
    </div>
</body>
</html>
