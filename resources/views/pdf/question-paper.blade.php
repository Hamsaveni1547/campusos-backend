@extends('pdf.layout')
@section('content')
    <table class="info">
        <tr><td class="k">Course</td><td><strong>{{ $paper->course->code }} — {{ $paper->course->title }}</strong></td><td class="k">Set</td><td><strong>{{ $paper->set_code }}</strong></td></tr>
        <tr>
            <td class="k">Duration</td><td>{{ intdiv($paper->blueprint->duration_minutes, 60) }} h {{ $paper->blueprint->duration_minutes % 60 ? ($paper->blueprint->duration_minutes % 60).' min' : '' }}</td>
            <td class="k">Max. marks</td><td><strong>{{ rtrim(rtrim(number_format($paper->blueprint->totalMarks(), 1), '0'), '.') }}</strong></td>
        </tr>
        @if ($paper->schedule)
            <tr><td class="k">Examination</td><td colspan="3">{{ $paper->schedule->cycle->name }} · {{ $paper->schedule->exam_date->format('D, d M Y') }} · {{ substr($paper->schedule->starts_at, 0, 5) }}</td></tr>
        @endif
    </table>

    @if ($answers)
        <p class="muted"><strong>Scheme of evaluation / answer key. Confidential: for examiners only.</strong></p>
    @else
        <p class="muted">Instructions: answer as directed in each part. Write the question number clearly. Figures to the right indicate full marks.</p>
    @endif

    @foreach ($sections as $section)
        <h2>{{ $section['name'] }} @if ($section['attempt'])(answer any {{ $section['attempt'] }} of {{ $section['count'] }})@endif · {{ rtrim(rtrim(number_format($section['marks'], 1), '0'), '.') }} marks each</h2>
        <table class="grid">
            @foreach ($section['questions'] as $q)
                <tr>
                    <td style="width: 28px; vertical-align: top;">{{ $loop->iteration }}.</td>
                    <td>
                        {!! nl2br(e($q['text'])) !!}
                        @if (! empty($q['options']))
                            <div class="muted">@foreach ($q['options'] as $o => $option)({{ chr(97 + $o) }}) {{ $option }}&nbsp;&nbsp; @endforeach</div>
                        @endif
                        @if ($answers)
                            <div style="margin-top: 4px; color: #065f46;"><strong>Answer:</strong> {!! nl2br(e($q['answer'] ?? '—')) !!}</div>
                        @endif
                    </td>
                    <td style="width: 70px; text-align: right; vertical-align: top;" class="muted">{{ $q['co_code'] ?? '' }} · {{ rtrim(rtrim(number_format($q['marks'], 1), '0'), '.') }}</td>
                </tr>
            @endforeach
        </table>
    @endforeach
@endsection
