<?php

namespace App\Modules\Learning\Services;

use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Attendance\Services\AttendanceService;
use App\Modules\Institution\Models\Term;
use App\Modules\Learning\Models\LearningGoal;
use App\Modules\Learning\Support\CareerTracks;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A student's learning picture without AI: score per course outcome (CO) from internal assessments compared with
 * the class, attendance, past grades, and how well their results fit a career track.
 */
class LearningProfile
{
    /** Below this a CO "needs work"; at or above STRONG it is a strength. */
    public const TARGET = 50;

    public const STRONG = 70;

    public function __construct(private AttendanceService $attendance) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Student $student): array
    {
        $term = Term::query()->where('is_current', true)->first();
        $courses = $term === null ? collect() : $this->currentCourses($student, $term);
        $goal = LearningGoal::query()->where('student_id', $student->id)->value('track');
        $past = $this->pastResults($student);

        return [
            'term' => $term?->name,
            'courses' => $courses->values()->all(),
            'weak_outcomes' => $courses->flatMap(fn (array $c) => collect($c['outcomes'])->where('level', 'needs_work')->map(fn (array $o) => ['course_id' => $c['id'], 'course' => $c['code'].' '.$c['title'], ...$o]))->values()->all(),
            'past' => ['cgpa' => $past['cgpa'], 'courses' => $past['courses']->count(), 'backlogs' => $past['backlogs']],
            'goal' => $goal,
            'tracks' => collect(CareerTracks::TRACKS)->map(fn (array $t, string $key) => ['key' => $key, 'label' => $t['label'], 'summary' => $t['summary'], ...$this->fit($key, $courses, $past['courses'])])
                ->sortByDesc('fit')->values()->all(),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function currentCourses(Student $student, Term $term): Collection
    {
        $registration = TermRegistration::query()->where('student_id', $student->id)->where('term_id', $term->id)->first();

        if ($registration === null) {
            return collect();
        }

        $offerings = CourseOffering::query()->with('course.units')->whereIn('id', $registration->courses()->pluck('course_offering_id'))->get();
        $attendance = collect($this->attendance->studentSummary($student, $term->id))->keyBy(fn (array $c) => $c['course']['code']);

        return $offerings->map(function (CourseOffering $offering) use ($student, $attendance): array {
            $course = $offering->course;
            $outcomes = CourseOutcome::query()->where('course_id', $course->id)->orderBy('code')->get();
            $mine = $this->outcomeScores($offering->id, $student->id);
            $class = $this->outcomeScores($offering->id, null);

            $rows = $outcomes->map(function (CourseOutcome $o) use ($mine, $class): array {
                $score = $mine[$o->code] ?? null;

                return [
                    'code' => $o->code,
                    'description' => $o->description,
                    'bloom_level' => $o->bloom_level,
                    'score' => $score,
                    'class_average' => $class[$o->code] ?? null,
                    'level' => $score === null ? 'not_assessed' : ($score >= self::STRONG ? 'strong' : ($score >= self::TARGET ? 'on_track' : 'needs_work')),
                ];
            });
            $assessed = $rows->whereNotNull('score');

            return [
                'id' => $course->ulid,
                'code' => $course->code,
                'title' => $course->title,
                'overall' => $assessed->isEmpty() ? null : round($assessed->avg('score'), 1),
                'attendance' => $attendance[$course->code]['percentage'] ?? null,
                'outcomes' => $rows->values()->all(),
                'units' => $course->units->sortBy('number')->map(fn ($u) => ['number' => $u->number, 'title' => $u->title])->values()->all(),
                'textbooks' => $course->textbooks ?? [],
            ];
        })->sortBy('code')->values();
    }

    /**
     * Average % per CO over the offering's assessments, for one student (or the whole class when $studentId is null).
     *
     * @return array<string, float>
     */
    public function outcomeScores(int $offeringId, ?int $studentId): array
    {
        $rows = DB::table('assessment_marks')
            ->join('assessments', 'assessments.id', '=', 'assessment_marks.assessment_id')
            ->join('assessment_groups', 'assessment_groups.id', '=', 'assessments.assessment_group_id')
            ->where('assessment_groups.course_offering_id', $offeringId)
            ->whereNotNull('assessment_marks.marks')->where('assessments.max_marks', '>', 0)
            ->when($studentId !== null, fn ($q) => $q->where('assessment_marks.student_id', $studentId))
            ->get(['assessment_marks.marks', 'assessments.max_marks', 'assessments.outcome_codes']);

        $totals = [];

        foreach ($rows as $row) {
            $pct = (float) $row->marks * 100 / (float) $row->max_marks;

            foreach ((array) json_decode((string) $row->outcome_codes, true) as $code) {
                $totals[$code][] = $pct;
            }
        }

        return array_map(fn (array $list): float => round(array_sum($list) / count($list), 1), $totals);
    }

    /**
     * @return array{cgpa: float|null, backlogs: int, courses: Collection<int, array{title: string, percent: float|null, passed: bool}>}
     */
    private function pastResults(Student $student): array
    {
        $published = DB::table('exam_cycles')->where('status', 'published')->pluck('id');
        $courses = DB::table('exam_registrations')->join('courses', 'courses.id', '=', 'exam_registrations.course_id')
            ->where('exam_registrations.student_id', $student->id)->whereIn('exam_registrations.exam_cycle_id', $published)
            ->get(['courses.title', 'exam_registrations.total_percent', 'exam_registrations.grade_points'])
            ->map(fn ($r) => ['title' => (string) $r->title, 'percent' => $r->total_percent === null ? null : (float) $r->total_percent, 'passed' => (float) $r->grade_points > 0]);
        $result = DB::table('exam_results')->where('student_id', $student->id)->whereIn('exam_cycle_id', $published)->orderByDesc('exam_cycle_id')->first(['cgpa', 'backlogs']);

        return ['cgpa' => $result?->cgpa === null ? null : (float) $result->cgpa, 'backlogs' => (int) ($result->backlogs ?? 0), 'courses' => $courses];
    }

    /**
     * Fit for a track (0–100): weighted performance in related courses (past exam % or current IA %),
     * scaled down when few related courses are done yet.
     *
     * @param  Collection<int, array<string, mixed>>  $current
     * @param  Collection<int, array{title: string, percent: float|null, passed: bool}>  $past
     * @return array{fit: int|null, level: string, related: list<array{title: string, score: float, weight: int}>}
     */
    private function fit(string $track, Collection $current, Collection $past): array
    {
        $related = $past->filter(fn (array $c) => $c['percent'] !== null)->map(fn (array $c) => ['title' => $c['title'], 'score' => $c['percent']])
            ->concat($current->filter(fn (array $c) => $c['overall'] !== null)->map(fn (array $c) => ['title' => $c['title'], 'score' => (float) $c['overall']]))
            ->map(fn (array $c) => [...$c, 'weight' => CareerTracks::weight($track, $c['title'])])
            ->filter(fn (array $c) => $c['weight'] > 0)->values();

        if ($related->isEmpty()) {
            return ['fit' => null, 'level' => 'not_enough_data', 'related' => []];
        }

        $performance = $related->sum(fn (array $c) => $c['score'] * $c['weight']) / $related->sum('weight');
        $coverage = min(1, $related->sum('weight') / 9);
        $fit = (int) round($performance * (0.6 + 0.4 * $coverage));

        return [
            'fit' => $fit,
            'level' => $fit >= 70 ? 'strong' : ($fit >= 50 ? 'developing' : 'early'),
            'related' => $related->sortByDesc('weight')->take(6)->map(fn (array $c) => ['title' => $c['title'], 'score' => round($c['score'], 1), 'weight' => $c['weight']])->values()->all(),
        ];
    }

    /**
     * Class view for a teacher: average and share of students below target, per CO.
     *
     * @return list<array{code: string, description: string, average: float|null, below_target: int, students: int}>
     */
    public function classOutcomes(CourseOffering $offering, array $studentIds): array
    {
        $per = collect($studentIds)->mapWithKeys(fn (int $id) => [$id => $this->outcomeScores($offering->id, $id)]);

        return CourseOutcome::query()->where('course_id', $offering->course_id)->orderBy('code')->get()
            ->map(function (CourseOutcome $o) use ($per): array {
                $scores = $per->map(fn (array $s) => $s[$o->code] ?? null)->filter(fn ($s) => $s !== null);

                return [
                    'code' => $o->code,
                    'description' => $o->description,
                    'average' => $scores->isEmpty() ? null : round($scores->avg(), 1),
                    'below_target' => $scores->filter(fn ($s) => $s < self::TARGET)->count(),
                    'students' => $scores->count(),
                ];
            })->values()->all();
    }

    public static function course(string $ulid): Course
    {
        return Course::query()->where('ulid', $ulid)->firstOrFail();
    }
}
