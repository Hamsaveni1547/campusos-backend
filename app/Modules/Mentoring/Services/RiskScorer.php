<?php

namespace App\Modules\Mentoring\Services;

use App\Modules\Attendance\Services\AttendanceService;
use App\Modules\Finance\Services\FinanceService;
use App\Modules\Institution\Models\Term;
use App\Modules\Mentoring\Models\StudentConcern;
use App\Modules\Mentoring\Models\StudentRisk;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Explainable at-risk score (0–100) from attendance, internal marks, backlogs, CGPA, overdue fees and open concerns.
 * Points per factor are fixed and shown as reasons, so staff can see exactly why a student is flagged.
 * Decision support only: a mentor decides what to do.
 */
class RiskScorer
{
    public const HIGH = 50;

    public const MEDIUM = 25;

    public function __construct(private AttendanceService $attendance, private FinanceService $finance) {}

    /**
     * Score and save the students. Returns how many were scored.
     *
     * @param  Collection<int, Student>  $students
     */
    public function refresh(Collection $students): int
    {
        if ($students->isEmpty()) {
            return 0;
        }

        $term = Term::query()->where('is_current', true)->first();
        $ids = $students->pluck('id');
        $marks = $term === null ? collect() : DB::table('assessment_marks')
            ->join('assessments', 'assessments.id', '=', 'assessment_marks.assessment_id')
            ->join('assessment_groups', 'assessment_groups.id', '=', 'assessments.assessment_group_id')
            ->join('course_offerings', 'course_offerings.id', '=', 'assessment_groups.course_offering_id')
            ->where('course_offerings.term_id', $term->id)->whereIn('assessment_marks.student_id', $ids)->whereNotNull('assessment_marks.marks')
            ->groupBy('assessment_marks.student_id')
            ->selectRaw('assessment_marks.student_id, sum(assessment_marks.marks) * 100 / sum(assessments.max_marks) as pct')
            ->pluck('pct', 'student_id');
        $results = DB::table('exam_results')->join('exam_cycles', 'exam_cycles.id', '=', 'exam_results.exam_cycle_id')->where('exam_cycles.status', 'published')
            ->whereIn('exam_results.student_id', $ids)->orderBy('exam_results.exam_cycle_id')->get(['exam_results.student_id', 'exam_results.cgpa', 'exam_results.backlogs'])->keyBy('student_id');
        $concerns = StudentConcern::query()->whereIn('student_id', $ids)->where('status', 'open')->selectRaw('student_id, count(*) as total')->groupBy('student_id')->pluck('total', 'student_id');
        $previous = StudentRisk::query()->whereIn('student_id', $ids)->pluck('score', 'student_id');

        foreach ($students as $student) {
            $classes = $term === null ? collect() : collect($this->attendance->studentSummary($student, $term->id));
            $held = $classes->sum('held');
            $result = $results->get($student->id);

            [$score, $reasons, $factors] = $this->score([
                'attendance' => $held > 0 ? round($classes->sum('attended') * 100 / $held, 1) : null,
                'short_courses' => $classes->where('standing', 'shortage')->count(),
                'internal' => isset($marks[$student->id]) ? round((float) $marks[$student->id], 1) : null,
                'backlogs' => (int) ($result->backlogs ?? 0),
                'cgpa' => $result?->cgpa === null ? null : (float) $result->cgpa,
                'fees_overdue' => (float) $this->finance->totals($student)['overdue'],
                'concerns' => (int) ($concerns[$student->id] ?? 0),
            ]);

            StudentRisk::query()->updateOrCreate(['student_id' => $student->id], [
                'institution_id' => $student->institution_id,
                'score' => $score,
                'level' => $this->level($score),
                'factors' => $factors,
                'reasons' => $reasons,
                'previous_score' => $previous[$student->id] ?? null,
                'computed_at' => now(),
            ]);
        }

        return $students->count();
    }

    /**
     * @param  array{attendance: float|null, short_courses: int, internal: float|null, backlogs: int, cgpa: float|null, fees_overdue: float, concerns: int}  $f
     * @return array{0: int, 1: list<string>, 2: array<string, float|int|null>}
     */
    public function score(array $f): array
    {
        $points = 0;
        $reasons = [];

        if ($f['attendance'] !== null && $f['attendance'] < 85) {
            $p = $f['attendance'] < 65 ? 30 : ($f['attendance'] < 75 ? 18 : 6);
            $points += $p;
            $reasons[] = "Attendance {$f['attendance']}%".($f['short_courses'] > 0 ? ", short in {$f['short_courses']} course(s)" : '')." (+{$p})";
        }

        if ($f['internal'] !== null && $f['internal'] < 60) {
            $p = $f['internal'] < 40 ? 30 : ($f['internal'] < 50 ? 20 : 8);
            $points += $p;
            $reasons[] = "Internal marks {$f['internal']}% this semester (+{$p})";
        }

        if ($f['backlogs'] > 0) {
            $p = min(25, 10 * $f['backlogs']);
            $points += $p;
            $reasons[] = "{$f['backlogs']} backlog(s) to clear (+{$p})";
        }

        if ($f['cgpa'] !== null && $f['cgpa'] < 6) {
            $p = $f['cgpa'] < 5 ? 10 : 5;
            $points += $p;
            $reasons[] = "CGPA {$f['cgpa']} (+{$p})";
        }

        if ($f['fees_overdue'] > 0) {
            $points += 5;
            $reasons[] = 'Fees overdue: ₹'.number_format($f['fees_overdue']).' (+5)';
        }

        if ($f['concerns'] > 0) {
            $p = min(10, 5 * $f['concerns']);
            $points += $p;
            $reasons[] = "{$f['concerns']} open concern(s) raised by staff (+{$p})";
        }

        return [min(100, $points), $reasons, $f];
    }

    public function level(int $score): string
    {
        return $score >= self::HIGH ? 'high' : ($score >= self::MEDIUM ? 'medium' : ($score > 0 ? 'low' : 'none'));
    }
}
