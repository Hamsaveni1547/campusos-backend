<?php

namespace App\Modules\Exams\Services;

use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseRegistration;
use App\Modules\Exams\Models\ExamCycle;
use App\Modules\Exams\Support\ExamTimetableGenerator;
use App\Modules\Institution\Models\CalendarEvent;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Exam timetable for a cycle: a generated draft the exam cell reviews and edits, checked for clashes, then saved
 * as the cycle's exam schedule.
 */
class ExamTimetableService
{
    public function __construct(private ExamService $exams) {}

    /**
     * Students per course: the cycle's exam registrations, or, before registration opens, the term's course
     * registrations.
     *
     * @return array<int, list<int>>
     */
    public function students(ExamCycle $cycle): array
    {
        $rows = $cycle->registrations()->get(['course_id', 'student_id']);

        if ($rows->isEmpty()) {
            $rows = CourseRegistration::query()
                ->join('term_registrations', 'term_registrations.id', '=', 'course_registrations.term_registration_id')
                ->join('course_offerings', 'course_offerings.id', '=', 'course_registrations.course_offering_id')
                ->where('term_registrations.term_id', $cycle->term_id)->where('term_registrations.status', '!=', 'rejected')
                ->get(['course_offerings.course_id', 'term_registrations.student_id']);
        }

        return $rows->groupBy('course_id')->map(fn ($g) => $g->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all())->all();
    }

    /**
     * Exam days between two dates: no Sundays (unless asked) and no holidays from the academic calendar.
     *
     * @return list<string>
     */
    public function days(Carbon $from, Carbon $to, bool $sundays = false): array
    {
        if ($to->lt($from) || $from->diffInDays($to) > 60) {
            throw new BusinessRuleException('Choose a date range of up to 60 days.', 'DATES_INVALID', 422);
        }

        $holidays = CalendarEvent::query()->where('is_holiday', true)->whereDate('starts_on', '<=', $to)->whereDate('ends_on', '>=', $from)->get(['starts_on', 'ends_on'])
            ->flatMap(fn ($e) => collect(range(0, (int) $e->starts_on->diffInDays($e->ends_on)))->map(fn ($i) => $e->starts_on->copy()->addDays($i)->toDateString()))
            ->flip();
        $days = [];

        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            if (($sundays || ! $d->isSunday()) && ! $holidays->has($d->toDateString())) {
                $days[] = $d->toDateString();
            }
        }

        return $days;
    }

    /**
     * A draft timetable (not saved): rows per course with date and session, courses that did not fit, and clashes.
     *
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @return array<string, mixed>
     */
    public function draft(ExamCycle $cycle, Carbon $from, Carbon $to, array $sessions, int $gap, bool $sundays, bool $keepExisting): array
    {
        $students = $this->students($cycle);

        if ($students === []) {
            throw new BusinessRuleException('No students are registered for courses in this term yet.', 'NO_COURSES', 422);
        }

        $days = $this->days($from, $to, $sundays);
        $fixed = [];

        if ($keepExisting) {
            foreach ($cycle->schedules()->get() as $s) {
                $session = collect($sessions)->search(fn ($x) => $x['starts_at'] === substr($s->starts_at, 0, 5));
                $fixed[$s->course_id] = ['date' => $s->exam_date->toDateString(), 'session' => $session === false ? 0 : (int) $session];
            }
        }

        $result = ExamTimetableGenerator::generate($students, $days, $sessions, $gap, $fixed);

        return $this->present($students, $result['placed'], $result['unplaced'], $sessions, $gap, $days);
    }

    /**
     * Clashes in a timetable edited by hand.
     *
     * @param  list<array{course_id: int, date: string, session: int}>  $rows
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @return array<string, mixed>
     */
    public function check(ExamCycle $cycle, array $rows, array $sessions, int $gap): array
    {
        $students = $this->students($cycle);
        $placed = collect($rows)->mapWithKeys(fn (array $r) => [$r['course_id'] => ['date' => $r['date'], 'session' => $r['session']]])->all();

        return $this->present($students, $placed, array_values(array_diff(array_keys($students), array_keys($placed))), $sessions, $gap, []);
    }

    /**
     * Save the reviewed timetable as the cycle's exam schedule (replacing what was there).
     *
     * @param  list<array{course_id: int, date: string, session: int}>  $rows
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     */
    public function apply(ExamCycle $cycle, array $rows, array $sessions, int $gap, float $maxMarks): int
    {
        $conflicts = ExamTimetableGenerator::conflicts($this->students($cycle), collect($rows)->mapWithKeys(fn (array $r) => [$r['course_id'] => ['date' => $r['date'], 'session' => $r['session']]])->all(), 0);

        if ($conflicts !== []) {
            throw new BusinessRuleException('Some students would have two exams in the same session. Move those courses first.', 'SCHEDULE_CLASH', 409, ['courses' => array_keys($conflicts)]);
        }

        return DB::transaction(function () use ($cycle, $rows, $sessions, $maxMarks): int {
            // Replace the whole schedule at once, so a course moved into another's old slot is not seen as a clash.
            $marks = $cycle->schedules()->pluck('max_marks', 'course_id');
            $cycle->schedules()->delete();

            foreach ($rows as $r) {
                $session = $sessions[$r['session']] ?? $sessions[0];
                $this->exams->saveSchedule($cycle, [
                    'course_id' => $r['course_id'], 'exam_date' => $r['date'], 'starts_at' => $session['starts_at'], 'ends_at' => $session['ends_at'],
                    'max_marks' => $marks[$r['course_id']] ?? $maxMarks,
                ]);
            }

            return count($rows);
        });
    }

    /**
     * @param  array<int, list<int>>  $students
     * @param  array<int, array{date: string, session: int}>  $placed
     * @param  list<int>  $unplaced
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @param  list<string>  $days
     * @return array<string, mixed>
     */
    private function present(array $students, array $placed, array $unplaced, array $sessions, int $gap, array $days): array
    {
        $courses = Course::query()->whereIn('id', array_keys($students))->get(['id', 'ulid', 'code', 'title'])->keyBy('id');
        $conflicts = ExamTimetableGenerator::conflicts($students, $placed, $gap);
        $course = fn (int $id) => ['id' => $courses[$id]->ulid ?? null, 'code' => $courses[$id]->code ?? '?', 'title' => $courses[$id]->title ?? ''];

        return [
            'sessions' => $sessions,
            'days' => $days,
            'rows' => collect($placed)->map(fn (array $slot, int $id) => [
                'course' => $course($id), 'students' => count($students[$id] ?? []), 'date' => $slot['date'], 'session' => $slot['session'],
                'conflicts' => $conflicts[$id] ?? null,
            ])->sortBy(fn (array $r) => $r['date'].$r['session'].$r['course']['code'])->values()->all(),
            'unplaced' => array_map(fn (int $id) => [...$course($id), 'students' => count($students[$id] ?? [])], $unplaced),
            'clashes' => count($conflicts),
        ];
    }
}
