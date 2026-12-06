<?php

namespace App\Modules\Academics\Services;

use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Enums\RegistrationStatus;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\CurriculumCourse;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\LabBatchStudent;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use Illuminate\Support\Collection;

/**
 * One programme's semester in one academic term: its students (from their registrations for that term, so the
 * term decides which semester runs, not the semester number alone), sections, lab batches, subjects offered to those
 * sections and who teaches each section and lab batch.
 */
class SemesterPlan
{
    /** Subject types that are timetabled; others (project, internship…) are listed but not scheduled. */
    public const SCHEDULED = ['theory', 'theory_lab', 'lab'];

    /**
     * Students registered (submitted or approved) for the term in this semester of the programme.
     *
     * @return Collection<int, Student>
     */
    public function students(Term $term, Programme $programme, int $semester): Collection
    {
        return Student::query()->where('programme_id', $programme->id)->where('status', StudentStatus::Active)
            ->whereIn('id', TermRegistration::query()->where('term_id', $term->id)->where('term_number', $semester)
                ->where('status', '!=', RegistrationStatus::Rejected)->select('student_id'))
            ->get();
    }

    /**
     * The sections of the semester: those its registered students are in. Before anyone registers, the sections whose
     * students are in this semester and that are offered subjects in the term.
     *
     * @return Collection<int, Section>
     */
    public function sections(Term $term, Programme $programme, int $semester): Collection
    {
        $ids = $this->students($term, $programme, $semester)->pluck('section_id')->filter()->unique();

        if ($ids->isEmpty()) {
            $ids = Section::query()->whereHas('batch', fn ($q) => $q->where('programme_id', $programme->id))
                ->whereIn('id', OfferingSection::query()->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->select('section_id'))
                ->pluck('id')
                ->filter(fn (int $id) => (int) Student::query()->where('section_id', $id)->where('status', StudentStatus::Active)
                    ->selectRaw('current_term_number, count(*) as total')->groupBy('current_term_number')->orderByDesc('total')->value('current_term_number') === $semester);
        }

        return Section::query()->with('batch.programme')->whereIn('id', $ids)->orderBy('name')->get();
    }

    /**
     * Everything the allocation screen and the readiness check need.
     *
     * @return array{sections: list<array<string, mixed>>, subjects: list<array<string, mixed>>, not_offered: list<array{code: string, title: string, type: string}>, registered: int, without_section: int}
     */
    public function plan(Term $term, Programme $programme, int $semester): array
    {
        $students = $this->students($term, $programme, $semester);
        $sections = $this->sections($term, $programme, $semester);
        $batches = LabBatch::query()->withCount('members')->where('term_id', $term->id)->whereIn('section_id', $sections->pluck('id'))->orderBy('name')->get()->groupBy('section_id');
        $classes = OfferingSection::query()->with(['offering.course', 'allocations.employee.user', 'allocations.labBatch'])
            ->whereIn('section_id', $sections->pluck('id'))->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->get();
        $inBatch = LabBatchStudent::query()->where('term_id', $term->id)->pluck('student_id')->flip();

        $sectionRows = $sections->map(fn (Section $s): array => [
            'id' => $s->ulid, 'pk' => $s->id, 'name' => $s->name, 'batch' => $s->batch->name,
            'students' => $students->where('section_id', $s->id)->count() ?: Student::query()->where('section_id', $s->id)->where('status', StudentStatus::Active)->count(),
            'without_lab_batch' => $students->where('section_id', $s->id)->filter(fn (Student $st) => ! isset($inBatch[$st->id]))->count(),
            'lab_batches' => ($batches[$s->id] ?? collect())->map(fn (LabBatch $b): array => ['id' => $b->ulid, 'pk' => $b->id, 'name' => $b->name, 'students' => $b->members_count])->values()->all(),
        ])->values();

        $subjects = $classes->groupBy('offering.course_id')->map(function (Collection $group) use ($sectionRows): array {
            $course = $group->first()->offering->course;
            $type = $course->type->value;
            $lab = $type === 'lab';

            return [
                'offering_id' => $group->first()->offering->ulid,
                'code' => $course->code, 'title' => $course->title, 'type' => $type, 'scheduled' => in_array($type, self::SCHEDULED, true),
                // The course's L-T-P hours; when they are not set, the hours the teachers were allocated.
                'weekly_hours' => ($lab ? (int) $course->practical_hours : (int) $course->lecture_hours + (int) $course->tutorial_hours)
                    ?: (int) $group->map(fn (OfferingSection $c) => $lab ? (int) $c->allocations->max('weekly_hours') : (int) $c->allocations->where('component', '!=', TeachingComponent::Lab)->sum('weekly_hours'))->max(),
                'classes' => $group->sortBy('section.name')->map(function (OfferingSection $class) use ($sectionRows, $lab): array {
                    $section = $sectionRows->firstWhere('pk', $class->section_id);
                    $teaching = $class->allocations->where('component', '!=', TeachingComponent::Lab);
                    $labs = $class->allocations->where('component', TeachingComponent::Lab);

                    return [
                        'id' => $class->ulid, 'section' => ['id' => $section['id'] ?? null, 'name' => $section['name'] ?? ''],
                        'teachers' => $teaching->groupBy('employee_id')->map(fn (Collection $a) => $this->allocation($a->first(), (int) $a->sum('weekly_hours')))->values()->all(),
                        // Labs: one row per lab batch (or one for the whole section when it has none).
                        // A batch's own teacher; allocations made before the batches existed are shared in turn
                        // (B1 the first, B2 the next…), as the generator does.
                        'lab_batches' => ! $lab ? [] : collect($section['lab_batches'] ?? [])->whenEmpty(fn () => collect([['id' => null, 'pk' => null, 'name' => null]]))
                            ->values()->map(function (array $b, int $n) use ($labs): array {
                                $own = $labs->first(fn (FacultyAllocation $x) => $x->lab_batch_id !== null && $x->lab_batch_id === $b['pk']);
                                $shared = $labs->whereNull('lab_batch_id')->values();
                                $a = $own ?? ($shared->isNotEmpty() ? $shared[$n % $shared->count()] : null);

                                return ['id' => $b['id'], 'name' => $b['name'], 'teacher' => $a === null ? null : [...$this->allocation($a, $a->weekly_hours), 'shared' => $own === null && $b['pk'] !== null]];
                            })->all(),
                    ];
                })->values()->all(),
            ];
        })->sortBy('code')->values()->all();

        $offered = $classes->pluck('offering.course_id')->unique()->all();
        $curriculum = CurriculumCourse::query()->with('course')->where('term_number', $semester)
            ->whereHas('curriculum', fn ($q) => $q->where('programme_id', $programme->id)->where('status', CurriculumStatus::Approved))->get();

        return [
            'sections' => $sectionRows->map(fn (array $s) => [...$s, 'lab_batches' => array_map(fn ($b) => array_diff_key($b, ['pk' => 1]), $s['lab_batches'])])->map(fn (array $s) => array_diff_key($s, ['pk' => 1]))->values()->all(),
            'subjects' => $subjects,
            'not_offered' => $curriculum->reject(fn (CurriculumCourse $c) => in_array($c->course_id, $offered, true))
                ->map(fn (CurriculumCourse $c) => ['code' => $c->course->code, 'title' => $c->course->title, 'type' => $c->course->type->value])->unique('code')->values()->all(),
            'registered' => $students->count(),
            'without_section' => $students->whereNull('section_id')->count(),
        ];
    }

    /**
     * @return array{allocation_id: string, employee: array{id: string, name: string}, weekly_hours: int, override_reason: string|null}
     */
    private function allocation(FacultyAllocation $allocation, int $hours): array
    {
        return [
            'allocation_id' => $allocation->ulid, 'employee' => ['id' => $allocation->employee->ulid, 'name' => $allocation->employee->user->name],
            'weekly_hours' => $hours, 'override_reason' => $allocation->override_reason,
        ];
    }
}
