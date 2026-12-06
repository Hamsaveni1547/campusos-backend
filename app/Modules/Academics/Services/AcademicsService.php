<?php

namespace App\Modules\Academics\Services;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Academics\Models\CurriculumCourse;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Academics\Models\TopicCoverage;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\StaffType;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Enums\PeriodStatus;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Curriculum versions, term offerings, faculty allocation, syllabus coverage.
 */
class AcademicsService
{
    public function __construct(private WorkloadService $workload) {}

    // ----- syllabus --------------------------------------------------------

    /**
     * Replace the whole syllabus: units with their topics.
     *
     * @param  list<array{title: string, hours?: int|null, topics?: list<array{title: string, hours?: float|int|null}>}>  $units
     */
    public function replaceSyllabus(Course $course, array $units): void
    {
        if (TopicCoverage::query()->whereIn('syllabus_topic_id', $course->topics()->select('syllabus_topics.id'))->exists()) {
            throw new BusinessRuleException('Topics of this syllabus are already marked as taught. Add a new course version instead.', 'SYLLABUS_IN_USE', 409);
        }

        DB::transaction(function () use ($course, $units): void {
            $course->units()->delete();

            foreach ($units as $index => $unit) {
                $model = $course->units()->create([
                    'institution_id' => $course->institution_id,
                    'number' => $index + 1,
                    'title' => $unit['title'],
                    'hours' => (int) ($unit['hours'] ?? 0),
                ]);

                foreach ($unit['topics'] ?? [] as $position => $topic) {
                    $model->topics()->create([
                        'institution_id' => $course->institution_id,
                        'title' => $topic['title'],
                        'hours' => $topic['hours'] ?? 1,
                        'position' => $position,
                    ]);
                }
            }
        });
    }

    // ----- curriculum ------------------------------------------------------

    /**
     * New draft version for a programme + regulation, optionally copying an earlier version's courses.
     */
    public function createCurriculum(int $programmeId, string $regulation, ?Curriculum $copyFrom = null): Curriculum
    {
        return DB::transaction(function () use ($programmeId, $regulation, $copyFrom): Curriculum {
            $version = (int) Curriculum::query()->where('programme_id', $programmeId)->where('regulation', $regulation)->max('version') + 1;

            $curriculum = Curriculum::query()->create(['programme_id' => $programmeId, 'regulation' => $regulation, 'version' => $version]);

            foreach ($copyFrom->entries ?? [] as $entry) {
                $curriculum->entries()->create([
                    'institution_id' => $curriculum->institution_id,
                    'course_id' => $entry->course_id,
                    'term_number' => $entry->term_number,
                    'category' => $entry->category,
                    'is_elective' => $entry->is_elective,
                ]);
            }

            return $curriculum;
        });
    }

    /**
     * @param  list<array{course_id: int, term_number: int, category?: string|null, is_elective?: bool}>  $entries
     */
    public function replaceEntries(Curriculum $curriculum, array $entries): void
    {
        if (! $curriculum->status->isEditable()) {
            throw new BusinessRuleException('Only a draft curriculum can be changed. Create a new version.', 'CURRICULUM_LOCKED', 409);
        }

        $maxTerm = $curriculum->programme->total_terms;

        foreach ($entries as $entry) {
            if ($entry['term_number'] > $maxTerm) {
                throw new BusinessRuleException("The programme has only {$maxTerm} terms.", 'TERM_OUT_OF_RANGE', 422);
            }
        }

        DB::transaction(function () use ($curriculum, $entries): void {
            $curriculum->entries()->delete();

            foreach ($entries as $entry) {
                $curriculum->entries()->create([
                    'institution_id' => $curriculum->institution_id,
                    'course_id' => $entry['course_id'],
                    'term_number' => $entry['term_number'],
                    'category' => $entry['category'] ?? 'core',
                    'is_elective' => (bool) ($entry['is_elective'] ?? false),
                ]);
            }
        });
    }

    public function submitCurriculum(Curriculum $curriculum): Curriculum
    {
        if ($curriculum->status !== CurriculumStatus::Draft) {
            throw new BusinessRuleException('Only a draft can be submitted.', 'INVALID_STATUS', 409);
        }

        if (! $curriculum->entries()->exists()) {
            throw new BusinessRuleException('Add courses before submitting.', 'CURRICULUM_EMPTY', 422);
        }

        $curriculum->forceFill(['status' => CurriculumStatus::Submitted, 'remarks' => null])->save();

        return $curriculum;
    }

    /**
     * Approve (the previously approved version of the same regulation is archived) or send back to draft.
     */
    public function decideCurriculum(Curriculum $curriculum, bool $approve, ?string $remarks, User $approver): Curriculum
    {
        if ($curriculum->status !== CurriculumStatus::Submitted) {
            throw new BusinessRuleException('Only a submitted curriculum can be approved or returned.', 'INVALID_STATUS', 409);
        }

        if (! $approve && blank($remarks)) {
            throw new BusinessRuleException('Say what needs to change.', 'REMARKS_REQUIRED', 422);
        }

        return DB::transaction(function () use ($curriculum, $approve, $remarks, $approver): Curriculum {
            if ($approve) {
                Curriculum::query()
                    ->where('programme_id', $curriculum->programme_id)
                    ->where('regulation', $curriculum->regulation)
                    ->where('status', CurriculumStatus::Approved)
                    ->update(['status' => CurriculumStatus::Archived]);

                $curriculum->forceFill(['status' => CurriculumStatus::Approved, 'remarks' => $remarks, 'approved_by' => $approver->id, 'approved_at' => now()])->save();
            } else {
                $curriculum->forceFill(['status' => CurriculumStatus::Draft, 'remarks' => $remarks])->save();
            }

            return $curriculum;
        });
    }

    // ----- offerings -------------------------------------------------------

    /**
     * @param  list<int>  $sectionIds
     */
    public function offer(Course $course, Term $term, array $sectionIds, bool $isElective = false, ?int $capacity = null, ?int $curriculumId = null): CourseOffering
    {
        if ($term->status === PeriodStatus::Closed) {
            throw new BusinessRuleException('This term is closed.', 'TERM_CLOSED', 409);
        }

        if (CourseOffering::query()->where('course_id', $course->id)->where('term_id', $term->id)->exists()) {
            throw new BusinessRuleException('This course is already offered in the term. Add sections to it instead.', 'OFFERING_EXISTS', 409);
        }

        return DB::transaction(function () use ($course, $term, $sectionIds, $isElective, $capacity, $curriculumId): CourseOffering {
            $offering = CourseOffering::query()->create([
                'course_id' => $course->id,
                'term_id' => $term->id,
                'curriculum_id' => $curriculumId,
                'is_elective' => $isElective,
                'capacity' => $capacity,
            ]);

            $this->syncSections($offering, $sectionIds);

            return $offering;
        });
    }

    /**
     * @param  list<int>  $sectionIds
     */
    public function syncSections(CourseOffering $offering, array $sectionIds): void
    {
        $sectionIds = array_values(array_unique($sectionIds));
        $removed = $offering->sections()->whereNotIn('section_id', $sectionIds)->get();

        foreach ($removed as $offeringSection) {
            if ($offeringSection->allocations()->exists() || $offeringSection->coverage()->exists()) {
                throw new BusinessRuleException('Section '.$offeringSection->section->name.' already has faculty or syllabus progress.', 'SECTION_IN_USE', 409);
            }

            $offeringSection->delete();
        }

        $existing = $offering->sections()->pluck('section_id')->all();

        foreach (array_diff($sectionIds, $existing) as $sectionId) {
            $offering->sections()->create(['section_id' => $sectionId, 'institution_id' => $offering->institution_id]);
        }
    }

    /**
     * Offer every course of one term of an approved curriculum to the given sections.
     *
     * @param  list<int>  $sectionIds
     * @return array{created: int, skipped: int}
     */
    public function generateFromCurriculum(Curriculum $curriculum, Term $term, int $termNumber, array $sectionIds): array
    {
        if ($curriculum->status !== CurriculumStatus::Approved) {
            throw new BusinessRuleException('Only an approved curriculum can be used.', 'CURRICULUM_NOT_APPROVED', 409);
        }

        $sectionsOk = Section::query()->whereIn('id', $sectionIds)->whereHas('batch', fn ($query) => $query->where('programme_id', $curriculum->programme_id))->count();

        if ($sectionsOk !== count(array_unique($sectionIds))) {
            throw new BusinessRuleException('Choose sections of this programme only.', 'SECTION_MISMATCH', 422);
        }

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($curriculum, $term, $termNumber, $sectionIds, &$created, &$skipped): void {
            $entries = $curriculum->entries()->with('course')->where('term_number', $termNumber)->get();

            foreach ($entries as $entry) {
                /** @var CurriculumCourse $entry */
                $offering = CourseOffering::query()->where('course_id', $entry->course_id)->where('term_id', $term->id)->first();

                if ($offering === null) {
                    $this->offer($entry->course, $term, $sectionIds, $entry->is_elective, null, $curriculum->id);
                    $created++;
                } else {
                    $this->syncSections($offering, array_values(array_unique([...$offering->sections()->pluck('section_id')->all(), ...$sectionIds])));
                    $skipped++;
                }
            }
        });

        return ['created' => $created, 'skipped' => $skipped];
    }

    // ----- allocation ------------------------------------------------------

    /**
     * Allocate a teacher. Going over the teacher's weekly or daily limit is refused (WORKLOAD_LIMIT) unless someone
     * holding the override permission gives a reason, which is stored on the allocation and in the audit log.
     *
     * @return array{allocation: FacultyAllocation, warning: string|null, workload: array<string, mixed>}
     */
    public function allocate(OfferingSection $offeringSection, Employee $employee, TeachingComponent $component, int $weeklyHours, ?User $actor = null, ?string $overrideReason = null, ?LabBatch $labBatch = null): array
    {
        $this->eligible($employee);
        $termId = $offeringSection->offering->term_id;

        if ($component === TeachingComponent::Lab) {
            // A lab is taught per lab batch (one teacher each), or by one teacher for the whole section when it has none.
            $hasBatches = LabBatch::query()->where('section_id', $offeringSection->section_id)->where('term_id', $termId)->exists();

            if ($hasBatches && $labBatch === null) {
                throw new BusinessRuleException('Choose the lab batch this teacher takes.', 'LAB_BATCH_REQUIRED', 422);
            }

            if ($labBatch !== null && ($labBatch->section_id !== $offeringSection->section_id || $labBatch->term_id !== $termId)) {
                throw new BusinessRuleException('That lab batch is not in this section.', 'LAB_BATCH_INVALID', 422);
            }

            $taken = $offeringSection->allocations()->with('employee.user')->where('component', TeachingComponent::Lab)
                ->when($labBatch !== null, fn ($q) => $q->where('lab_batch_id', $labBatch->id), fn ($q) => $q->whereNull('lab_batch_id'))->first();

            if ($taken !== null) {
                throw new BusinessRuleException(($labBatch !== null ? "Batch {$labBatch->name}" : 'This lab').' already has '.$taken->employee->user->name.'. Replace the teacher instead.', 'ALREADY_ALLOCATED', 409);
            }
        } else {
            $labBatch = null;
            // One teacher per section and subject: theory and tutorial hours belong to the same person.
            $other = $offeringSection->allocations()->with('employee.user')->where('component', '!=', TeachingComponent::Lab)->where('employee_id', '!=', $employee->id)->first();

            if ($other !== null) {
                throw new BusinessRuleException("This subject is already taught to the section by {$other->employee->user->name}. Replace the teacher instead.", 'ONE_TEACHER_PER_CLASS', 409);
            }

            if ($offeringSection->allocations()->where('employee_id', $employee->id)->where('component', $component)->exists()) {
                throw new BusinessRuleException('This teacher already has this part of the class.', 'ALREADY_ALLOCATED', 409);
            }
        }

        [$workload, $override, $overrider] = $this->checkWorkload($employee, $termId, $weeklyHours, $actor, $overrideReason);

        $allocation = $offeringSection->allocations()->create([
            'institution_id' => $offeringSection->institution_id,
            'employee_id' => $employee->id,
            'lab_batch_id' => $labBatch?->id,
            'component' => $component,
            'weekly_hours' => $weeklyHours,
            'override_reason' => $override ? trim((string) $overrideReason) : null,
            'overridden_by' => $override ? $overrider?->id : null,
        ]);

        return [
            'allocation' => $allocation,
            'warning' => $override ? implode(' ', $workload['warnings']).' Allowed: '.trim((string) $overrideReason) : null,
            'workload' => $workload,
        ];
    }

    /**
     * Give the class (or the lab batch) to another teacher. For theory, all of the old teacher's hours of the class
     * move. Draft timetable periods follow the new teacher; a published timetable must be taken back to draft first.
     *
     * @return array{allocation: FacultyAllocation, warning: string|null, workload: array<string, mixed>}
     */
    public function replaceTeacher(FacultyAllocation $allocation, Employee $employee, ?User $actor = null, ?string $overrideReason = null): array
    {
        $this->eligible($employee);
        $old = $allocation->employee_id;

        if ($old === $employee->id) {
            throw new BusinessRuleException('This teacher already has the class.', 'ALREADY_ALLOCATED', 409);
        }

        $class = $allocation->offeringSection()->with('offering')->firstOrFail();
        $moving = $allocation->component === TeachingComponent::Lab
            ? collect([$allocation])
            : $class->allocations()->where('component', '!=', TeachingComponent::Lab)->where('employee_id', $old)->get();
        $periods = DB::table('timetable_entries')->join('timetables', 'timetables.id', '=', 'timetable_entries.timetable_id')
            ->where('timetable_entries.offering_section_id', $class->id)->where('timetable_entries.employee_id', $old)
            ->when($allocation->component === TeachingComponent::Lab, fn ($q) => $allocation->lab_batch_id === null
                ? $q->where('timetable_entries.component', 'lab')
                : $q->where('timetable_entries.lab_batch_id', $allocation->lab_batch_id), fn ($q) => $q->where('timetable_entries.component', '!=', 'lab'));

        if ((clone $periods)->where('timetables.status', 'published')->exists()) {
            throw new BusinessRuleException('The class is in a published timetable. Take it back to draft first.', 'TIMETABLE_PUBLISHED', 409);
        }

        [$workload, $override, $overrider] = $this->checkWorkload($employee, $class->offering->term_id, (int) $moving->sum('weekly_hours'), $actor, $overrideReason);

        DB::transaction(function () use ($moving, $employee, $periods, $override, $overrider, $overrideReason): void {
            foreach ($moving as $item) {
                $item->forceFill([
                    'employee_id' => $employee->id,
                    'override_reason' => $override ? trim((string) $overrideReason) : null,
                    'overridden_by' => $override ? $overrider?->id : null,
                ])->save();
            }

            $periods->update(['timetable_entries.employee_id' => $employee->id]);
        });

        return [
            'allocation' => $allocation->refresh(),
            'warning' => $override ? implode(' ', $workload['warnings']).' Allowed: '.trim((string) $overrideReason) : null,
            'workload' => $workload,
        ];
    }

    private function eligible(Employee $employee): void
    {
        if ($employee->status !== EmployeeStatus::Active || $employee->staff_type !== StaffType::Teaching) {
            throw new BusinessRuleException('Only active teaching staff can be allocated.', 'FACULTY_NOT_ELIGIBLE', 422);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: bool, 2: User|null}
     */
    private function checkWorkload(Employee $employee, int $termId, int $hours, ?User $actor, ?string $overrideReason): array
    {
        $workload = $this->workload->check($employee, $termId, $hours);
        $overrider = $actor !== null && $actor->can(AcademicsPermissions::AllocationsOverride) ? $actor : null;
        $override = $workload['over'] && filled($overrideReason) && $overrider !== null;

        if ($workload['over'] && ! $override) {
            throw new BusinessRuleException(
                implode(' ', $workload['warnings']).($overrider !== null ? ' Give a reason to allow it.' : ' Ask the Principal to allow it, or choose another teacher.'),
                'WORKLOAD_LIMIT',
                409,
                ['workload' => $workload],
            );
        }

        return [$workload, $override, $overrider];
    }

    public function weeklyLoad(Employee $employee, int $termId): int
    {
        return $this->workload->weeklyLoad($employee, $termId);
    }

    // ----- teaching --------------------------------------------------------

    /**
     * May this user teach-side act on the class (track syllabus, share materials)?
     */
    public function teaches(User $user, OfferingSection $offeringSection): bool
    {
        if ($user->can(AcademicsPermissions::OfferingsManage)) {
            return true;
        }

        return $offeringSection->allocations()->whereHas('employee', fn ($query) => $query->where('user_id', $user->id))->exists();
    }

    public function cover(OfferingSection $offeringSection, int $topicId, Carbon $coveredOn, ?string $notes, User $teacher): TopicCoverage
    {
        $belongs = $offeringSection->offering->course->topics()->where('syllabus_topics.id', $topicId)->exists();

        if (! $belongs) {
            throw new BusinessRuleException('This topic is not in the course syllabus.', 'TOPIC_INVALID', 422);
        }

        return TopicCoverage::query()->updateOrCreate(
            ['offering_section_id' => $offeringSection->id, 'syllabus_topic_id' => $topicId],
            ['institution_id' => $offeringSection->institution_id, 'covered_on' => $coveredOn, 'notes' => $notes, 'covered_by' => $teacher->id],
        );
    }

    /**
     * Share of syllabus topics covered for a class, 0–100.
     */
    public function coveragePercent(OfferingSection $offeringSection): int
    {
        $total = $offeringSection->offering->course->topics()->count();

        return $total === 0 ? 0 : (int) round($offeringSection->coverage()->count() * 100 / $total);
    }
}
