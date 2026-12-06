@extends('pdf.layout')
@section('content')
    @foreach ($pages as $page)
        <div style="{{ $loop->last ? '' : 'page-break-after: always;' }}">
            <table class="info">
                <tr>
                    <td class="k" style="width: 14%;">College</td><td><strong>{{ $institution->name }}</strong></td>
                    <td class="k" style="width: 14%;">Academic year</td><td>{{ $term->academicYear?->name }} · {{ $term->name }}</td>
                </tr>
                @foreach (collect($page['info'])->chunk(2) as $pair)
                    <tr>
                        @foreach ($pair as $label => $value)
                            <td class="k">{{ $label }}</td><td><strong>{{ $value }}</strong></td>
                        @endforeach
                        @if ($pair->count() === 1)<td></td><td></td>@endif
                    </tr>
                @endforeach
            </table>

            <table class="grid" style="margin-top: 10px; table-layout: fixed;">
                <thead>
                    <tr>
                        <th style="width: 9%;">Day</th>
                        @foreach ($page['columns'] as $column)
                            <th class="c" style="{{ $column['is_break'] ? 'width: 5%;' : '' }}">{{ $column['label'] }}<br><span class="muted" style="font-weight: normal; font-size: 8px;">{{ $column['time'] }}</span></th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($page['days'] as $day => $dayName)
                        <tr style="page-break-inside: avoid;">
                            <td><strong>{{ $dayName }}</strong></td>
                            @foreach ($page['columns'] as $column)
                                @if ($column['is_break'])
                                    <td class="c muted" style="background: #f9fafb; font-size: 8px;">{{ $loop->parent->first ? 'Break' : '' }}</td>
                                @else
                                    <td class="c" style="font-size: 8px; height: 38px;">
                                        @foreach ($page['cells'][$day][$column['key']] ?? [] as $cell)
                                            <div style="{{ $loop->first ? '' : 'border-top: 1px dotted #d1d5db; margin-top: 2px; padding-top: 2px;' }}{{ $cell['lab'] ? ' color: #1e3a8a;' : '' }}">
                                                <strong>{{ $cell['code'] }}</strong>
                                                @foreach (array_filter($cell['lines']) as $line)<br>{{ $line }}@endforeach
                                            </div>
                                        @endforeach
                                    </td>
                                @endif
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <h2>Subjects</h2>
            <table class="grid">
                <thead>
                    <tr>
                        <th style="width: 14%;">Subject Code</th>
                        <th>Subject Name</th>
                        <th style="width: 12%;">Type</th>
                        <th class="c" style="width: 12%;">Periods / week</th>
                        @if (collect($page['subjects'])->contains(fn ($s) => $s['teachers'] !== ''))<th style="width: 30%;">Faculty</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($page['subjects'] as $subject)
                        <tr>
                            <td><strong>{{ $subject['code'] }}</strong></td>
                            <td>{{ $subject['title'] }}</td>
                            <td>{{ $subject['type'] }}</td>
                            <td class="c">{{ $subject['periods'] }}</td>
                            @if ($subject['teachers'] !== '')<td>{{ $subject['teachers'] }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <table class="stamp" style="margin-top: 30px;">
                <tr>
                    <td>Date: {{ now()->format('d M Y') }}</td>
                    <td class="r">
                        <div style="border-top: 1px solid #9ca3af; display: inline-block; width: 180px; padding-top: 4px; text-align: center;">Head of the Department</div>
                        &nbsp;&nbsp;
                        <div style="border-top: 1px solid #9ca3af; display: inline-block; width: 180px; padding-top: 4px; text-align: center;">Principal</div>
                    </td>
                </tr>
            </table>
        </div>
    @endforeach
@endsection
