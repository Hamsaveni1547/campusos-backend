<?php

namespace App\Modules\Exams\Services;

use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseRegistration;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Academics\Models\CurriculumCourse;
use App\Modules\Exams\Models\ExamCycle;
use App\Modules\Exams\Models\ExamSchedule;
use App\Modules\Exams\Support\ExamTimetableGenerator;
use App\Modules\Institution\Enums\RoomType;
use App\Modules\Institution\Enums\TermType;
use App\Modules\Institution\Models\Batch;
use App\Modules\Institution\Models\CalendarEvent;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Room;
use App\Modules\Students\Models\Student;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Exam timetable for a cycle: a generated draft the exam cell reviews and edits, checked for clashes (within the
 * cycle and with exams of the term's other cycles) and hall capacity, then saved as the cycle's exam schedule.
 *
 * Subjects come from the chosen departments: every course of the semester each active batch is in (from the
 * approved curriculum), plus any course registered for the cycle.
 */
class ExamTimetableService
{
    public function __construct(private ExamService $exams) {}

    /**
     * Subjects with their students and where they came from.
     *
     * @param  list<int>  $departments  empty = every department
     * @param  int|null  $programme  with $semester: only that programme's subjects of that semester
     * @return array{students: array<int, list<int>>, sources: array<int, string>}
     */
    public function subjects(ExamCycle $cycle, array $departments = [], ?int $programme = null, ?int $semester = null): array
    {
        if ($programme !== null && $semester !== null) {
            return $this->programmeSubjects($cycle, $programme, $semester);
        }

        $students = [];
        $sources = [];
        $inDepartments = fn (int $courseId) => $departments === [] || in_array((int) Course::query()->whereKey($courseId)->value('department_id'), $departments, true);

        // 1. Registered: the cycle's exam registrations, or (before registration opens) the term's course registrations.
        $rows = $this->registrations($cycle);

        foreach ($rows->groupBy('course_id') as $courseId => $group) {
            if ($inDepartments((int) $courseId)) {
                $students[(int) $courseId] = $group->pluck('student_id')->map(fn ($id) => (int) $id)->all();
                $sources[(int) $courseId] = 'registered';
            }
        }

        // 2. Curriculum: core courses of the semester each active batch of the departments is in this term.
        if ($cycle->type === 'regular') {
            $cycle->loadMissing('term.academicYear');
            $batches = Batch::query()->with('programme')->where('status', 'active')
                ->when($departments !== [], fn ($q) => $q->whereHas('programme', fn ($q) => $q->whereIn('department_id', $departments)))->get();

            foreach ($batches as $batch) {
                $semester = $this->semester($batch, $cycle);
                $curriculum = Curriculum::query()->where('programme_id', $batch->programme_id)->where('status', CurriculumStatus::Approved)->orderByDesc('version')->first();

                if ($semester === null || $curriculum === null) {
                    continue;
                }

                $batchStudents = Student::query()->where('batch_id', $batch->id)->where('status', 'active')->pluck('id')->map(fn ($id) => (int) $id)->all();
                $courses = CurriculumCourse::query()->where('curriculum_id', $curriculum->id)->where('term_number', $semester)->where('is_elective', false)->pluck('course_id');

                foreach ($courses as $courseId) {
                    $students[(int) $courseId] = array_values(array_unique([...$students[(int) $courseId] ?? [], ...$batchStudents]));
                    $sources[(int) $courseId] ??= 'curriculum';
                }
            }
        }

        return ['students' => array_map(fn (array $s) => array_values(array_unique($s)), $students), 'sources' => $sources];
    }

    /**
     * One programme's subjects of one semester (from its approved curriculum), never another semester's. Core subjects
     * are written by every active student of the batches in that semester this term, plus anyone registered (repeaters);
     * electives only by the students registered for them.
     *
     * @return array{students: array<int, list<int>>, sources: array<int, string>}
     */
    public function programmeSubjects(ExamCycle $cycle, int $programme, int $semester): array
    {
        $cycle->loadMissing('term.academicYear');
        $curriculum = Curriculum::query()->where('programme_id', $programme)->where('status', CurriculumStatus::Approved)->orderByDesc('version')->first();

        if ($curriculum === null) {
            return ['students' => [], 'sources' => []];
        }

        $batchStudents = Batch::query()->with('programme')->where('programme_id', $programme)->where('status', 'active')->get()
            ->filter(fn (Batch $batch) => $this->semester($batch, $cycle) === $semester)
            ->flatMap(fn (Batch $batch) => Student::query()->where('batch_id', $batch->id)->where('status', 'active')->pluck('id'))
            ->map(fn ($id) => (int) $id)->values()->all();
        $registered = $this->registrations($cycle)->groupBy('course_id');
        $students = [];
        $sources = [];

        foreach (CurriculumCourse::query()->where('curriculum_id', $curriculum->id)->where('term_number', $semester)->get(['course_id', 'is_elective']) as $entry) {
            $id = (int) $entry->course_id;
            $taking = ($registered[$id] ?? collect())->pluck('student_id')->map(fn ($s) => (int) $s)->all();

            if ($entry->is_elective && $taking === []) {
                continue;
            }

            $students[$id] = array_values(array_unique($entry->is_elective ? $taking : [...$batchStudents, ...$taking]));
            $sources[$id] = $taking !== [] ? 'registered' : 'curriculum';
        }

        return ['students' => $students, 'sources' => $sources];
    }

    /**
     * Who writes what: the cycle's exam registrations, or (before registration opens) the term's course registrations.
     *
     * @return Collection<int, Model>
     */
    private function registrations(ExamCycle $cycle): Collection
    {
        $rows = $cycle->registrations()->get(['course_id', 'student_id']);

        if ($rows->isEmpty()) {
            $rows = CourseRegistration::query()
                ->join('term_registrations', 'term_registrations.id', '=', 'course_registrations.term_registration_id')
                ->join('course_offerings', 'course_offerings.id', '=', 'course_registrations.course_offering_id')
                ->where('term_registrations.term_id', $cycle->term_id)->where('term_registrations.status', '!=', 'rejected')
                ->get(['course_offerings.course_id', 'term_registrations.student_id']);
        }

        return $rows->toBase();
    }

    /**
     * Subjects for these settings (programme + semester when chosen, else departments), minus the excluded ones.
     *
     * @param  array<string, mixed>  $settings
     * @return array{students: array<int, list<int>>, sources: array<int, string>}
     */
    private function scoped(ExamCycle $cycle, array $settings): array
    {
        $found = $this->subjects($cycle, $settings['departments'] ?? [], $settings['programme'] ?? null, $settings['semester'] ?? null);
        $found['students'] = array_diff_key($found['students'], array_flip($settings['excluded'] ?? []));

        return $found;
    }

    /**
     * Exams that already take students' time: other cycles of the term, and (when one programme and semester is being
     * planned) this cycle's saved exams of other programmes and semesters.
     *
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @param  array<string, mixed>  $settings
     * @param  list<int>  $planning  course ids being planned now
     * @return list<array{date: string, session: int|null, starts_at: string, ends_at: string, students: list<int>, label: string}>
     */
    private function busy(ExamCycle $cycle, array $sessions, array $settings, array $planning): array
    {
        $others = $this->otherCycleExams($cycle, $sessions);

        if (($settings['programme'] ?? null) === null) {
            return $others;
        }

        $everyone = null;

        foreach ($cycle->schedules()->with('course')->whereNotIn('course_id', $planning)->get() as $s) {
            $everyone ??= $this->subjects($cycle)['students'];
            $from = substr($s->starts_at, 0, 5);
            $to = substr($s->ends_at, 0, 5);
            $session = collect($sessions)->search(fn (array $x) => $x['starts_at'] < $to && $x['ends_at'] > $from);
            $students = $everyone[$s->course_id] ?? [];

            if ($students !== []) {
                $others[] = ['date' => $s->exam_date->toDateString(), 'session' => $session === false ? null : (int) $session, 'starts_at' => $from, 'ends_at' => $to, 'students' => $students, 'label' => $cycle->name.' · '.$s->course->code];
            }
        }

        return $others;
    }

    /**
     * Semester a batch is in during the cycle's term: two per academic year since admission (odd, then even).
     */
    public function semester(Batch $batch, ExamCycle $cycle): ?int
    {
        $year = (int) $cycle->term->academicYear->starts_on->format('Y');
        $semester = ($year - $batch->admission_year) * 2 + ($cycle->term->type === TermType::Even ? 2 : 1);

        return $semester >= 1 && $semester <= (int) ($batch->programme->total_terms ?? 12) ? $semester : null;
    }

    /**
     * The saved exams of one programme's semester in this cycle, for the official timetable.
     *
     * @return array{cycle: string, programme: string, semester: int, sessions: list<string>, rows: list<array{date: string, code: string, title: string, time: string}>}
     */
    public function official(ExamCycle $cycle, Programme $programme, int $semester): array
    {
        $curriculum = Curriculum::query()->where('programme_id', $programme->id)->where('status', CurriculumStatus::Approved)->orderByDesc('version')->first();
        $courses = $curriculum === null ? [] : CurriculumCourse::query()->where('curriculum_id', $curriculum->id)->where('term_number', $semester)->pluck('course_id')->all();
        $rows = $cycle->schedules()->with('course')->whereIn('course_id', $courses)->orderBy('exam_date')->orderBy('starts_at')->get()
            ->map(fn (ExamSchedule $s) => [
                'date' => $s->exam_date->toDateString(), 'code' => $s->course->code, 'title' => $s->course->title,
                'time' => Carbon::parse($s->starts_at)->format('h:i A').' – '.Carbon::parse($s->ends_at)->format('h:i A'),
            ])->values();

        if ($rows->isEmpty()) {
            throw new BusinessRuleException('No exams are saved for this programme and semester yet. Generate and approve the timetable first.', 'NO_SCHEDULE', 422);
        }

        return ['cycle' => $cycle->name, 'programme' => $programme->name, 'semester' => $semester, 'sessions' => $rows->pluck('time')->unique()->values()->all(), 'rows' => $rows->all()];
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
     * Exams of the term's other cycles, each with its students and the session it overlaps (null = none).
     *
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @return list<array{date: string, session: int|null, students: list<int>, starts_at: string, ends_at: string, label: string}>
     */
    public function otherCycleExams(ExamCycle $cycle, array $sessions): array
    {
        return ExamSchedule::query()->with(['cycle', 'course'])
            ->whereHas('cycle', fn ($q) => $q->where('term_id', $cycle->term_id)->whereKeyNot($cycle->id))
            ->get()
            ->map(function (ExamSchedule $s) use ($sessions): array {
                $from = substr($s->starts_at, 0, 5);
                $to = substr($s->ends_at, 0, 5);
                $session = collect($sessions)->search(fn (array $x) => $x['starts_at'] < $to && $x['ends_at'] > $from);

                return [
                    'date' => $s->exam_date->toDateString(), 'session' => $session === false ? null : (int) $session, 'starts_at' => $from, 'ends_at' => $to,
                    'students' => $s->cycle->registrations()->where('course_id', $s->course_id)->pluck('student_id')->map(fn ($id) => (int) $id)->all(),
                    'label' => $s->cycle->name.' · '.$s->course->code,
                ];
            })
            ->filter(fn (array $e) => $e['students'] !== [])->values()->all();
    }

    /**
     * A draft timetable (not saved). Settings are remembered on the cycle.
     *
     * @param  array{from: string, to: string, sessions: list<array{starts_at: string, ends_at: string}>, gap_days: int, sundays: bool, keep_existing: bool, departments: list<int>, excluded: list<int>}  $settings
     * @return array<string, mixed>
     */
    public function draft(ExamCycle $cycle, array $settings): array
    {
        ['students' => $students, 'sources' => $sources] = $this->scoped($cycle, $settings);

        if ($students === []) {
            throw new BusinessRuleException(($settings['programme'] ?? null) !== null
                ? 'No subjects found for this semester: the programme needs an approved curriculum with subjects in this semester.'
                : 'No subjects found: no approved curriculum or registrations for these departments in this term.', 'NO_COURSES', 422);
        }

        $cycle->forceFill(['timetable_settings' => $settings])->save();
        $days = $this->days(Carbon::parse($settings['from']), Carbon::parse($settings['to']), $settings['sundays']);
        $fixed = [];

        if ($settings['keep_existing']) {
            foreach ($cycle->schedules()->whereIn('course_id', array_keys($students))->get() as $s) {
                $session = collect($settings['sessions'])->search(fn ($x) => $x['starts_at'] === substr($s->starts_at, 0, 5));
                $fixed[$s->course_id] = ['date' => $s->exam_date->toDateString(), 'session' => $session === false ? 0 : (int) $session];
            }
        }

        $others = $this->busy($cycle, $settings['sessions'], $settings, array_keys($students));
        $result = ExamTimetableGenerator::generate($students, $days, $settings['sessions'], $settings['gap_days'], $fixed, $others);

        return $this->present($cycle, $students, $sources, $result['placed'], $result['unplaced'], $settings, $days, $others);
    }

    /**
     * Clashes, coverage and capacity of a timetable edited by hand.
     *
     * @param  list<array{course_id: int, date: string, session: int}>  $rows
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public function check(ExamCycle $cycle, array $rows, array $settings): array
    {
        ['students' => $students, 'sources' => $sources] = $this->scoped($cycle, $settings);
        $placed = collect($rows)->mapWithKeys(fn (array $r) => [$r['course_id'] => ['date' => $r['date'], 'session' => $r['session']]])->all();

        return $this->present($cycle, $students, $sources, $placed, array_values(array_diff(array_keys($students), array_keys($placed))), $settings, [], $this->busy($cycle, $settings['sessions'], $settings, array_keys($students)));
    }

    /**
     * Save the reviewed timetable as the cycle's exam schedule (replacing what was there). Refused while a student
     * would sit two exams at once (in this cycle or with another cycle of the term) or a subject is not placed.
     *
     * @param  list<array{course_id: int, date: string, session: int}>  $rows
     * @param  array<string, mixed>  $settings
     */
    public function apply(ExamCycle $cycle, array $rows, array $settings, float $maxMarks): int
    {
        $state = $this->check($cycle, $rows, $settings);
        // Free days are advice; two exams at the same time (in this cycle or with another cycle) are not allowed.
        $clashing = collect($state['rows'])->filter(fn (array $r) => ($r['conflicts']['same_session'] ?? 0) > 0 || $r['other_cycles'] !== []);

        if ($clashing->isNotEmpty()) {
            throw new BusinessRuleException('Some students would have two exams at the same time. Move those courses first.', 'SCHEDULE_CLASH', 409, ['courses' => $clashing->pluck('course.id')->values()->all()]);
        }

        if ($state['unplaced'] !== []) {
            throw new BusinessRuleException('Every subject needs a date: '.collect($state['unplaced'])->pluck('code')->implode(', ').' (or leave them out).', 'SUBJECTS_UNPLACED', 422);
        }

        return DB::transaction(function () use ($cycle, $rows, $settings, $maxMarks): int {
            // Replace the planned subjects at once, so a course moved into another's old slot is not seen as a clash.
            // With one programme and semester chosen, the cycle's other exams stay.
            $planned = ($settings['programme'] ?? null) === null ? null : [...array_keys($this->scoped($cycle, $settings)['students']), ...array_column($rows, 'course_id')];
            $marks = $cycle->schedules()->pluck('max_marks', 'course_id');
            $cycle->schedules()->when($planned !== null, fn ($q) => $q->whereIn('course_id', $planned))->delete();

            foreach ($rows as $r) {
                $session = $settings['sessions'][$r['session']] ?? $settings['sessions'][0];
                $this->exams->saveSchedule($cycle, [
                    'course_id' => $r['course_id'], 'exam_date' => $r['date'], 'starts_at' => $session['starts_at'], 'ends_at' => $session['ends_at'],
                    'max_marks' => $marks[$r['course_id']] ?? (Course::query()->find($r['course_id'])?->evaluation()['see_paper_marks'] ?: $maxMarks),
                ]);
            }

            return count($rows);
        });
    }

    /**
     * @param  array<int, list<int>>  $students
     * @param  array<int, string>  $sources
     * @param  array<int, array{date: string, session: int}>  $placed
     * @param  list<int>  $unplaced
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $days
     * @param  list<array<string, mixed>>  $others
     * @return array<string, mixed>
     */
    private function present(ExamCycle $cycle, array $students, array $sources, array $placed, array $unplaced, array $settings, array $days, array $others): array
    {
        $courses = Course::query()->whereIn('id', array_keys($students))->get(['id', 'ulid', 'code', 'title'])->keyBy('id');
        $conflicts = ExamTimetableGenerator::conflicts($students, $placed, (int) $settings['gap_days']);
        $course = fn (int $id) => ['id' => $courses[$id]->ulid ?? null, 'code' => $courses[$id]->code ?? '?', 'title' => $courses[$id]->title ?? ''];

        // Which classes write each subject ("MCA 2025 · Sem 1"), so two subjects in one session read as different students.
        $cycle->loadMissing('term.academicYear');
        $batchOf = Student::query()->whereIn('id', array_merge([], ...array_values($students)))->pluck('batch_id', 'id');
        $batches = Batch::query()->with('programme')->whereIn('id', $batchOf->unique()->filter()->values())->get()->keyBy('id');
        $groups = fn (int $id) => collect($students[$id] ?? [])->map(fn (int $student) => $batchOf[$student] ?? null)->filter()->unique()
            ->map(fn (int $batch) => isset($batches[$batch]) ? $batches[$batch]->name.(($n = $this->semester($batches[$batch], $cycle)) ? ' · Sem '.$n : '') : null)
            ->filter()->sort()->values()->all();

        // Clashes with exams of other cycles: same date and an overlapping time.
        $cross = [];

        foreach ($placed as $id => $slot) {
            $session = $settings['sessions'][$slot['session']] ?? null;

            foreach ($others as $exam) {
                if ($session !== null && $exam['date'] === $slot['date'] && $exam['starts_at'] < $session['ends_at'] && $exam['ends_at'] > $session['starts_at']) {
                    $shared = count(array_intersect($students[$id] ?? [], $exam['students']));

                    if ($shared > 0) {
                        $cross[$id][] = ['exam' => $exam['label'], 'students' => $shared];
                    }
                }
            }
        }

        // Hall capacity per session.
        $capacity = (int) Room::query()->where('type', RoomType::ExamHall)->where('status', 'active')->sum('capacity');
        $load = collect($placed)->groupBy(fn (array $slot) => $slot['date'].'|'.$slot['session'], true)
            ->map(fn ($group) => collect($group)->keys()->sum(fn ($id) => count($students[$id] ?? [])));
        $over = $capacity === 0 ? [] : $load->filter(fn (int $n) => $n > $capacity)
            ->map(fn (int $n, string $key) => ['date' => explode('|', $key)[0], 'session' => (int) explode('|', $key)[1], 'students' => $n, 'capacity' => $capacity])->values()->all();

        return [
            'sessions' => $settings['sessions'],
            'days' => $days,
            'rows' => collect($placed)->map(fn (array $slot, int $id) => [
                'course' => $course($id), 'source' => $sources[$id] ?? 'registered', 'students' => count($students[$id] ?? []), 'groups' => $groups($id), 'date' => $slot['date'], 'session' => $slot['session'],
                'conflicts' => $conflicts[$id] ?? null, 'other_cycles' => $cross[$id] ?? [],
            ])->sortBy(fn (array $r) => $r['date'].$r['session'].$r['course']['code'])->values()->all(),
            'unplaced' => array_map(fn (int $id) => [...$course($id), 'students' => count($students[$id] ?? [])], $unplaced),
            'clashes' => count(array_unique([...array_keys($conflicts), ...array_keys($cross)])),
            'subjects' => count($students),
            'hall_capacity' => $capacity,
            'over_capacity' => $over,
        ];
    }
}
