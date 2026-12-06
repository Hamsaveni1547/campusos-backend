<?php

namespace App\Modules\Academics\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Http\AcademicsPresenter;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Academics\Services\AcademicsService;
use App\Modules\Academics\Services\WorkloadService;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Enums\RecordStatus;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use App\Shared\Settings\SettingsRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * @tags Academics: offerings & allocation
 */
class OfferingController extends Controller
{
    private const RELATIONS = ['course.department', 'term', 'sections.section.batch', 'sections.allocations.employee.user'];

    public function __construct(private AcademicsService $academics) {}

    /**
     * Courses offered in a term. Filters: `filter[term]` (default: current term), `filter[department]`,
     * `filter[section]`, `filter[search]`, `filter[unallocated]=1` (classes without a teacher).
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $term = $this->term($request->input('filter.term'));

        $offerings = CourseOffering::query()
            ->with(self::RELATIONS)
            ->where('term_id', $term->id ?? 0)
            ->when(DepartmentScope::for($request->user(), AcademicsPermissions::View, homeDepartment: true), fn ($query, $departments) => $query->whereHas('course', fn ($query) => $query->whereIn('department_id', $departments)))
            ->when($request->input('filter.department'), fn ($query, $id) => $query->whereHas('course.department', fn ($query) => $query->where('ulid', $id)))
            ->when($request->input('filter.section'), fn ($query, $id) => $query->whereHas('sections.section', fn ($query) => $query->where('ulid', $id)))
            ->when($request->boolean('filter.unallocated'), fn ($query) => $query->whereHas('sections', fn ($query) => $query->doesntHave('allocations')))
            ->when($request->input('filter.search'), fn ($query, $search) => $query->whereHas('course', fn ($query) => $query->where('code', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%")))
            ->get()
            ->sortBy(fn (CourseOffering $offering): string => $offering->course->code)
            ->values();

        return ApiResponse::list($offerings, fn (CourseOffering $offering): array => AcademicsPresenter::offering($offering, $this->coverage($offering)));
    }

    public function show(CourseOffering $courseOffering): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $this->inDepartment([$courseOffering->course()->value('department_id')], [AcademicsPermissions::View, AcademicsPermissions::OfferingsManage]);
        $courseOffering->load(self::RELATIONS);

        return ApiResponse::data(AcademicsPresenter::offering($courseOffering, $this->coverage($courseOffering)));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::OfferingsManage);
        $validated = $request->validate([
            'course_id' => ['required', 'string', 'size:26'],
            'term_id' => ['required', 'string', 'size:26'],
            'section_ids' => ['present', 'array'],
            'section_ids.*' => ['string', 'size:26'],
            'is_elective' => ['sometimes', 'boolean'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $course = Course::query()->where('ulid', $validated['course_id'])->firstOrFail();
        $sectionIds = $this->sectionIds($validated['section_ids']);
        $this->inDepartment([$course->department_id], AcademicsPermissions::OfferingsManage);
        $this->sectionsInDepartment($sectionIds, AcademicsPermissions::OfferingsManage);

        $offering = $this->academics->offer(
            $course,
            Term::query()->where('ulid', $validated['term_id'])->firstOrFail(),
            $sectionIds,
            (bool) ($validated['is_elective'] ?? false),
            $validated['capacity'] ?? null,
        );

        return ApiResponse::data(AcademicsPresenter::offering($offering->load(self::RELATIONS)), 201);
    }

    public function update(Request $request, CourseOffering $courseOffering): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::OfferingsManage);
        $validated = $request->validate([
            'section_ids' => ['sometimes', 'array'],
            'section_ids.*' => ['string', 'size:26'],
            'is_elective' => ['sometimes', 'boolean'],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'status' => ['sometimes', Rule::enum(RecordStatus::class)],
        ]);
        $this->inDepartment([$courseOffering->course()->value('department_id')], AcademicsPermissions::OfferingsManage);

        if (isset($validated['section_ids'])) {
            $sectionIds = $this->sectionIds($validated['section_ids']);
            $this->sectionsInDepartment(array_diff($sectionIds, $courseOffering->sections()->pluck('section_id')->all()), AcademicsPermissions::OfferingsManage);
            $this->academics->syncSections($courseOffering, $sectionIds);
        }

        $courseOffering->update(array_intersect_key($validated, array_flip(['is_elective', 'capacity', 'status'])));

        return $this->show($courseOffering->refresh());
    }

    public function destroy(CourseOffering $courseOffering): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::OfferingsManage);
        $this->inDepartment([$courseOffering->course()->value('department_id')], AcademicsPermissions::OfferingsManage);
        $this->academics->syncSections($courseOffering, []);
        $courseOffering->delete();

        return ApiResponse::message('Offering removed.');
    }

    /**
     * Offer all courses of one curriculum term to sections: `curriculum_id, term_id, term_number, section_ids[]`.
     */
    public function generate(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::OfferingsManage);
        $validated = $request->validate([
            'curriculum_id' => ['required', 'string', 'size:26'],
            'term_id' => ['required', 'string', 'size:26'],
            'term_number' => ['required', 'integer', 'min:1', 'max:21'],
            'section_ids' => ['required', 'array', 'min:1'],
            'section_ids.*' => ['string', 'size:26'],
        ]);

        $curriculum = Curriculum::query()->with('programme')->where('ulid', $validated['curriculum_id'])->firstOrFail();
        $sectionIds = $this->sectionIds($validated['section_ids']);
        $this->inDepartment([$curriculum->programme->department_id], AcademicsPermissions::OfferingsManage);
        $this->sectionsInDepartment($sectionIds, AcademicsPermissions::OfferingsManage);

        $result = $this->academics->generateFromCurriculum(
            $curriculum,
            Term::query()->where('ulid', $validated['term_id'])->firstOrFail(),
            (int) $validated['term_number'],
            $sectionIds,
        );

        return ApiResponse::data($result + ['message' => "{$result['created']} course(s) offered, {$result['skipped']} already offered."]);
    }

    /**
     * Allocate a teacher to a class: `employee_id, component (theory|lab|tutorial), weekly_hours`. Over the teacher's
     * limit it is refused with WORKLOAD_LIMIT (409, `context.workload`) unless `override_reason` is given by someone
     * holding `academics.allocations.override`.
     */
    public function allocate(Request $request, string $offeringSection): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::AllocationsManage);
        $validated = $request->validate([
            'employee_id' => ['required', 'string', 'size:26'],
            'component' => ['required', Rule::enum(TeachingComponent::class)],
            'weekly_hours' => ['required', 'integer', 'min:1', 'max:30'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'lab_batch_id' => ['nullable', 'string', 'size:26'],
        ]);

        $class = OfferingSection::query()->with(['offering.course', 'section.batch.programme'])->where('ulid', $offeringSection)->firstOrFail();
        $labBatch = isset($validated['lab_batch_id']) ? LabBatch::query()->where('ulid', $validated['lab_batch_id'])->firstOrFail() : null;
        $employee = Employee::query()->with('user')->where('ulid', $validated['employee_id'])->first() ?? throw new BusinessRuleException('Choose a teacher.', 'FACULTY_INVALID', 422);
        // An HOD allocates their own department's teachers to their own department's classes.
        $this->inDepartment([$class->section->batch->programme->department_id, $class->offering->course->department_id], AcademicsPermissions::AllocationsManage);
        $this->inDepartment([$employee->department_id], AcademicsPermissions::AllocationsManage);

        /** @var User $user */
        $user = $request->user();
        $result = $this->academics->allocate($class, $employee, TeachingComponent::from($validated['component']), (int) $validated['weekly_hours'], $user, $validated['override_reason'] ?? null, $labBatch);

        return ApiResponse::data(AcademicsPresenter::allocation($result['allocation']->load('employee.user', 'labBatch')) + ['warning' => $result['warning'], 'workload' => $result['workload']], 201);
    }

    /**
     * Replace the teacher of an allocation: `employee_id`, `override_reason?`. For theory, all of the old teacher's
     * hours of the class move; draft timetable periods follow. Same workload rules as allocating.
     */
    public function replace(Request $request, string $facultyAllocation): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::AllocationsManage);
        $validated = $request->validate(['employee_id' => ['required', 'string', 'size:26'], 'override_reason' => ['nullable', 'string', 'max:500']]);
        $allocation = FacultyAllocation::query()->with(['offeringSection.offering.course', 'offeringSection.section.batch.programme'])->where('ulid', $facultyAllocation)->firstOrFail();
        $employee = Employee::query()->with('user')->where('ulid', $validated['employee_id'])->first() ?? throw new BusinessRuleException('Choose a teacher.', 'FACULTY_INVALID', 422);
        $this->inDepartment([$allocation->offeringSection->section->batch->programme->department_id, $allocation->offeringSection->offering->course->department_id], AcademicsPermissions::AllocationsManage);
        $this->inDepartment([$employee->department_id], AcademicsPermissions::AllocationsManage);

        /** @var User $user */
        $user = $request->user();
        $result = $this->academics->replaceTeacher($allocation, $employee, $user, $validated['override_reason'] ?? null);

        return ApiResponse::data(AcademicsPresenter::allocation($result['allocation']->load('employee.user', 'labBatch')) + ['warning' => $result['warning'], 'workload' => $result['workload']]);
    }

    /**
     * A teacher's load in a term before allocating: `term_id` (default current), `add_hours` (the hours about to be
     * added). Returns current, new total, limits and warnings, and the classes already allocated.
     */
    public function employeeWorkload(Request $request, string $employee, WorkloadService $workload): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $v = $request->validate(['term_id' => ['nullable', 'string', 'size:26'], 'add_hours' => ['nullable', 'integer', 'min:0', 'max:30']]);
        $teacher = Employee::query()->with('user')->where('ulid', $employee)->firstOrFail();
        $this->inDepartment([$teacher->department_id], [AcademicsPermissions::View, AcademicsPermissions::AllocationsManage]);
        $term = $this->term($v['term_id'] ?? null) ?? throw new BusinessRuleException('Set a current term first.', 'NO_TERM', 422);
        $classes = FacultyAllocation::query()->with(['offeringSection.offering.course', 'offeringSection.section.batch'])->where('employee_id', $teacher->id)
            ->whereHas('offeringSection.offering', fn ($query) => $query->where('term_id', $term->id))->get();

        return ApiResponse::data([
            'employee' => ['id' => $teacher->ulid, 'name' => $teacher->user->name],
            'own_limits' => ['weekly' => $teacher->max_weekly_hours, 'daily' => $teacher->max_daily_hours],
            ...$workload->check($teacher, $term->id, (int) ($v['add_hours'] ?? 0)),
            'can_override' => $request->user()->can(AcademicsPermissions::AllocationsOverride),
            'classes' => $classes->map(fn (FacultyAllocation $a): array => [
                'course' => $a->offeringSection->offering->course->code,
                'section' => $a->offeringSection->section->batch->name.' '.$a->offeringSection->section->name,
                'component' => $a->component->value,
                'weekly_hours' => $a->weekly_hours,
            ])->values()->all(),
        ]);
    }

    /**
     * Set a teacher's own limits: `max_weekly_hours`, `max_daily_hours` (null = use the institution's settings).
     */
    public function workloadLimits(Request $request, string $employee): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::AllocationsOverride);
        $v = $request->validate(['max_weekly_hours' => ['present', 'nullable', 'integer', 'min:1', 'max:60'], 'max_daily_hours' => ['present', 'nullable', 'integer', 'min:1', 'max:12']]);
        $teacher = Employee::query()->where('ulid', $employee)->firstOrFail();
        $this->inDepartment([$teacher->department_id], AcademicsPermissions::AllocationsOverride);
        $teacher->fill($v)->save();

        return ApiResponse::data(['id' => $teacher->ulid, 'max_weekly_hours' => $teacher->max_weekly_hours, 'max_daily_hours' => $teacher->max_daily_hours]);
    }

    public function deallocate(string $facultyAllocation): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::AllocationsManage);
        $allocation = FacultyAllocation::query()->with(['offeringSection.offering.course', 'offeringSection.section.batch.programme'])->where('ulid', $facultyAllocation)->firstOrFail();
        $this->inDepartment([$allocation->offeringSection->section->batch->programme->department_id, $allocation->offeringSection->offering->course->department_id], AcademicsPermissions::AllocationsManage);
        $allocation->delete();

        return ApiResponse::message('Teacher removed from the class.');
    }

    /**
     * Weekly teaching hours per teacher in a term. Filter: `filter[term]` (default current), `filter[department]`.
     */
    public function workload(Request $request, SettingsRepository $settings, WorkloadService $workload): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $term = $this->term($request->input('filter.term'));
        $limit = (int) $settings->get('academics', 'max_weekly_hours');
        // Periods actually in the term's timetables (lab batches make a lab teacher's periods differ from allocated hours).
        $periods = TimetableEntry::query()->whereNotNull('employee_id')->whereHas('timetable', fn ($q) => $q->where('term_id', $term->id ?? 0))
            ->selectRaw('employee_id, day_of_week, count(*) as total')->groupBy('employee_id', 'day_of_week')->toBase()->get()->groupBy('employee_id');

        $rows = FacultyAllocation::query()
            ->with(['employee.user', 'employee.department', 'offeringSection.offering.course', 'offeringSection.section'])
            ->whereHas('offeringSection.offering', fn ($query) => $query->where('term_id', $term->id ?? 0))
            ->when($request->input('filter.department'), fn ($query, $id) => $query->whereHas('employee.department', fn ($query) => $query->where('ulid', $id)))
            // HODs see their own department's teachers.
            ->when(DepartmentScope::for($request->user(), AcademicsPermissions::View, homeDepartment: true), fn ($query, $departments) => $query->whereHas('employee', fn ($query) => $query->whereIn('department_id', $departments)))
            ->get()
            ->groupBy('employee_id')
            ->map(function ($allocations) use ($workload, $periods): array {
                $employee = $allocations->first()->employee;
                $hours = (int) $allocations->sum('weekly_hours');
                $limits = $workload->limits($employee);
                $days = collect($periods->get($employee->id, []));
                $timetabled = (int) $days->sum('total');
                $busiestDay = (int) $days->max('total');

                return [
                    'employee_id' => $employee->ulid,
                    'name' => $employee->user->name,
                    'department' => $employee->department?->name,
                    'weekly_hours' => $hours,
                    'timetabled' => $timetabled,
                    'busiest_day' => $busiestDay,
                    'limit' => $limits['weekly'],
                    'daily_limit' => $limits['daily'],
                    'over_limit' => ($limits['weekly'] > 0 && max($hours, $timetabled) > $limits['weekly']) || ($limits['weekly_capacity'] !== null && $hours > $limits['weekly_capacity']),
                    'over_daily' => $limits['daily'] > 0 && $busiestDay > $limits['daily'],
                    'overridden' => $allocations->contains(fn (FacultyAllocation $allocation): bool => $allocation->override_reason !== null),
                    'classes' => $allocations->map(fn (FacultyAllocation $allocation): array => [
                        'course' => $allocation->offeringSection->offering->course->code,
                        'section' => $allocation->offeringSection->section->name,
                        'component' => $allocation->component->value,
                        'weekly_hours' => $allocation->weekly_hours,
                    ])->values()->all(),
                ];
            })
            ->sortByDesc('weekly_hours')
            ->values();

        return ApiResponse::data(['term' => $term === null ? null : ['id' => $term->ulid, 'name' => $term->name], 'limit' => $limit, 'faculty' => $rows]);
    }

    private function term(?string $ulid): ?Term
    {
        return $ulid ? Term::query()->where('ulid', $ulid)->first() : Term::query()->where('is_current', true)->first();
    }

    /**
     * @param  list<string>  $ulids
     * @return list<int>
     */
    private function sectionIds(array $ulids): array
    {
        $ids = Section::query()->whereIn('ulid', $ulids)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($ids) !== count(array_unique($ulids))) {
            throw new BusinessRuleException('One of the sections was not found.', 'SECTION_INVALID', 422);
        }

        return $ids;
    }

    /**
     * Passes when any of the departments is in the user's scope (a class belongs to the course's and the section's
     * department); admins and college-wide roles always pass.
     *
     * @param  list<int|null>  $departmentIds
     * @param  string|list<string>  $permissions
     */
    private function inDepartment(array $departmentIds, string|array $permissions): void
    {
        /** @var User $user */
        $user = request()->user();

        foreach ($departmentIds as $departmentId) {
            if (DepartmentScope::allows($user, $permissions, $departmentId)) {
                return;
            }
        }

        throw new BusinessRuleException('This belongs to another department.', 'OUTSIDE_DEPARTMENT', 403);
    }

    /**
     * @param  list<int>  $sectionIds
     * @param  string|list<string>  $permissions
     */
    private function sectionsInDepartment(array $sectionIds, string|array $permissions): void
    {
        foreach (Section::query()->with('batch.programme')->whereIn('id', $sectionIds)->get() as $section) {
            $this->inDepartment([$section->batch->programme->department_id], $permissions);
        }
    }

    /**
     * @return array<int, int>
     */
    private function coverage(CourseOffering $offering): array
    {
        return $offering->sections->mapWithKeys(fn (OfferingSection $section): array => [$section->id => $this->academics->coveragePercent($section->setRelation('offering', $offering))])->all();
    }
}
