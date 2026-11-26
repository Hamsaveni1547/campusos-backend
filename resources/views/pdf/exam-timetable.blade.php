@extends('pdf.layout')
@section('content')
    @php($oneTime = count($t['sessions']) === 1)
    <table class="info">
        <tr><td class="k">College</td><td colspan="3"><strong>{{ $institution->name }}</strong></td></tr>
        <tr><td class="k">Examination</td><td colspan="3"><strong>{{ $t['cycle'] }}</strong></td></tr>
        <tr><td class="k">Course</td><td>{{ $t['programme'] }}</td><td class="k" style="width: 14%;">Semester</td><td><strong>{{ $t['semester'] }}</strong></td></tr>
        <tr><td class="k">Session and timing</td><td colspan="3">{{ $oneTime ? $t['sessions'][0] : implode(' · ', $t['sessions']).' (see each exam)' }}</td></tr>
    </table>

    <h2>Examination schedule</h2>
    <table class="grid">
        <thead>
            <tr>
                <th class="c" style="width: 7%;">Sl. No.</th>
                <th style="width: 15%;">Date</th>
                <th style="width: 11%;">Day</th>
                <th style="width: 15%;">Subject Code</th>
                <th>Subject Name</th>
                @unless ($oneTime)<th style="width: 20%;">Time</th>@endunless
            </tr>
        </thead>
        <tbody>
            @foreach ($t['rows'] as $row)
                <tr style="page-break-inside: avoid;">
                    <td class="c">{{ $loop->iteration }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d M Y') }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($row['date'])->format('l') }}</td>
                    <td><strong>{{ $row['code'] }}</strong></td>
                    <td>{{ $row['title'] }}</td>
                    @unless ($oneTime)<td>{{ $row['time'] }}</td>@endunless
                </tr>
            @endforeach
        </tbody>
    </table>

    <ol class="muted" style="margin-top: 14px;">
        <li>Students must carry their hall ticket and college ID card to every examination.</li>
        <li>Be seated 15 minutes before the start. No entry 30 minutes after the start.</li>
    </ol>

    <table class="stamp" style="margin-top: 56px;">
        <tr>
            <td>Date: {{ now()->format('d M Y') }}</td>
            <td class="r">
                <div style="border-top: 1px solid #9ca3af; display: inline-block; width: 200px; padding-top: 4px; text-align: center;">Controller of Examinations</div>
            </td>
        </tr>
    </table>
@endsection
