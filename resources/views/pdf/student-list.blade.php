@extends('pdf.layout')
@section('content')
    <table class="info">
        <tr><td class="k">College</td><td colspan="3"><strong>{{ $institution->name }}</strong></td></tr>
        @foreach ($heading as $label => $value)
            @if ($value !== null)
                <tr><td class="k">{{ $label }}</td><td colspan="3"><strong>{{ $value }}</strong></td></tr>
            @endif
        @endforeach
        @if ($term)
            <tr><td class="k">Academic year</td><td>{{ $term->academicYear?->name }}</td><td class="k" style="width: 14%;">Term</td><td>{{ $term->name }}</td></tr>
        @endif
        <tr><td class="k">Total students</td><td colspan="3"><strong>{{ $total }}</strong></td></tr>
    </table>

    @forelse ($groups as $group => $students)
        @if ($grouped)<h2>{{ $group }} <span class="muted">({{ $students->count() }})</span></h2>@endif
        <table class="grid" style="{{ $grouped ? '' : 'margin-top: 14px;' }}">
            <thead>
                <tr>
                    <th class="c" style="width: 8%;">Sl. No.</th>
                    <th style="width: 22%;">Register No.</th>
                    <th>Student Name</th>
                    <th class="c" style="width: 10%;">Roll No.</th>
                    @if ($showBatch)<th class="c" style="width: 12%;">Batch</th>@endif
                </tr>
            </thead>
            <tbody>
                @foreach ($students as $student)
                    <tr style="page-break-inside: avoid;">
                        <td class="c">{{ $loop->iteration }}</td>
                        <td><strong>{{ $student->register_no }}</strong></td>
                        <td>{{ $student->user->name }}</td>
                        <td class="c">{{ $student->roll_no ?? '—' }}</td>
                        @if ($showBatch)<td class="c">{{ $student->batch?->admission_year }}</td>@endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @empty
        <p class="muted" style="margin-top: 14px;">No active students in this list.</p>
    @endforelse

    <p style="margin-top: 12px;"><strong>Total: {{ $total }} {{ $total === 1 ? 'student' : 'students' }}</strong></p>

    <table class="stamp" style="margin-top: 48px;">
        <tr>
            <td>Date: {{ now()->format('d M Y') }}</td>
            <td class="r">
                <div style="border-top: 1px solid #9ca3af; display: inline-block; width: 200px; padding-top: 4px; text-align: center;">Head of the Department</div>
            </td>
        </tr>
    </table>
@endsection
