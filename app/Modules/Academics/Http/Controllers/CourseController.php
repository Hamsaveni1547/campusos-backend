<?php

namespace App\Modules\Academics\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Enums\CourseType;
use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Http\AcademicsPresenter;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Services\AcademicsService;
use App\Modules\Institution\Enums\RecordStatus;
use App\Modules\Institution\Models\Department;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * @tags Academics: courses
 */
class CourseController extends Controller
{
    public function __construct(private AcademicsService $academics) {}

    /**
     * Option lists so clients never hard-code them.
     */
    public function options(): JsonResponse
    {
        return ApiResponse::data([
            'course_types' => collect(CourseType::cases())->map(fn (CourseType $type): array => ['value' => $type->value, 'label' => $type->label()])->values(),
            'components' => collect(TeachingComponent::cases())->map(fn (TeachingComponent $component): array => ['value' => $component->value, 'label' => ucfirst($component->value)])->values(),
            'curriculum_statuses' => collect(CurriculumStatus::cases())->map(fn (CurriculumStatus $status): array => ['value' => $status->value, 'label' => ucfirst($status->value)])->values(),
            'categories' => collect((array) config('campusos.academics.course_categories'))->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values(),
        ]);
    }

    /**
     * Courses. Filters: `filter[search]`, `filter[department]`, `filter[type]`, `filter[status]`, `filter[regulation]`.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $departments = DepartmentScope::for($request->user(), AcademicsPermissions::View, homeDepartment: true);

        $courses = Course::query()
            ->when($departments !== null, fn ($query) => $query->whereIn('department_id', $departments))
            ->with('department')
            ->when($request->input('filter.department'), fn ($query, $id) => $query->whereHas('department', fn ($query) => $query->where('ulid', $id)))
            ->when($request->input('filter.type'), fn ($query, $type) => $query->where('type', $type))
            ->when($request->input('filter.status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->input('filter.regulation'), fn ($query, $regulation) => $query->where('regulation', $regulation))
            ->when($request->input('filter.search'), fn ($query, $search) => $query->where(fn ($query) => $query->where('code', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%")))
            ->orderBy('code')
            ->paginate(min((int) $request->integer('per_page', 50), 200));

        return ApiResponse::paginated($courses, fn (Course $course): array => AcademicsPresenter::course($course));
    }

    public function show(Course $course): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $this->inDepartment($course->department_id, AcademicsPermissions::View);

        return ApiResponse::data(AcademicsPresenter::course($course->load(['department', 'units.topics']), withSyllabus: true));
    }

    /**
     * Add a subject: `department_id, code, title, type (theory|lab|…), credits, lecture/tutorial/practical hours…`.
     * HODs add subjects to their own department only.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        $attributes = $this->attributes($request->validate($this->rules()));
        $this->inDepartment($attributes['department_id'] ?? null, AcademicsPermissions::CoursesManage);
        $course = Course::query()->create($attributes);

        return ApiResponse::data(AcademicsPresenter::course($course->load(['department', 'units.topics']), withSyllabus: true), 201);
    }

    public function update(Request $request, Course $course): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        $this->inDepartment($course->department_id, AcademicsPermissions::CoursesManage);
        $attributes = $this->attributes($request->validate($this->rules($course)));

        if (array_key_exists('department_id', $attributes)) {
            $this->inDepartment($attributes['department_id'], AcademicsPermissions::CoursesManage);
        }

        $course->update($attributes);

        return $this->show($course);
    }

    public function destroy(Course $course): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        $this->inDepartment($course->department_id, AcademicsPermissions::CoursesManage);

        return ApiResponse::deleteUnlessUsed($course, ['offerings' => 'offerings', 'curriculumEntries' => 'curricula using it'], 'course');
    }

    /**
     * @param  string|list<string>  $permissions
     */
    private function inDepartment(?int $departmentId, string|array $permissions): void
    {
        /** @var User $user */
        $user = request()->user();
        DepartmentScope::authorize($user, $permissions, $departmentId);
    }

    /**
     * Replace the syllabus: `units[]` of `{title, hours, topics[]: {title, hours}}`.
     */
    public function syllabus(Request $request, Course $course): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        $this->inDepartment($course->department_id, AcademicsPermissions::CoursesManage);

        $validated = $request->validate([
            'units' => ['present', 'array', 'max:20'],
            'units.*.title' => ['required', 'string', 'max:200'],
            'units.*.hours' => ['nullable', 'integer', 'min:0', 'max:200'],
            'units.*.topics' => ['sometimes', 'array', 'max:60'],
            'units.*.topics.*.title' => ['required', 'string', 'max:255'],
            'units.*.topics.*.hours' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'textbooks' => ['sometimes', 'array', 'max:20'],
            'textbooks.*' => ['string', 'max:300'],
        ]);

        $this->academics->replaceSyllabus($course, $validated['units']);
        $course->update(array_intersect_key($validated, array_flip(['description', 'textbooks'])));

        return $this->show($course);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Course $course = null): array
    {
        $required = $course === null ? 'required' : 'sometimes';

        return [
            'department_id' => [$required, 'string', 'size:26'],
            'code' => [$required, 'string', 'max:20', 'regex:/^[A-Za-z0-9\-_.]+$/', Rule::unique('courses', 'code')->where('institution_id', app(CurrentInstitution::class)->id())->ignore($course?->id)],
            'title' => [$required, 'string', 'max:200'],
            'type' => [$required, Rule::enum(CourseType::class)],
            'credits' => [$required, 'numeric', 'min:0', 'max:30'],
            'lecture_hours' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'tutorial_hours' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'practical_hours' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'regulation' => ['sometimes', 'nullable', 'string', 'max:50'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', Rule::enum(RecordStatus::class)],
            'evaluation' => ['sometimes', 'nullable', 'array'],
            'evaluation.cie' => ['required_with:evaluation', 'numeric', 'min:0', 'max:500'],
            'evaluation.see' => ['required_with:evaluation', 'numeric', 'min:0', 'max:500'],
            'evaluation.see_paper_marks' => ['required_with:evaluation', 'numeric', 'min:0', 'max:500'],
            'evaluation.see_hours' => ['required_with:evaluation', 'numeric', 'min:0', 'max:6'],
            'evaluation.components' => ['sometimes', 'array', 'max:5'],
            'evaluation.components.*.kind' => ['required', Rule::in(['theory', 'lab', 'project', 'viva', 'seminar'])],
            'evaluation.components.*.cie' => ['required', 'numeric', 'min:0', 'max:500'],
            'evaluation.components.*.see' => ['required', 'numeric', 'min:0', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        if (isset($validated['department_id'])) {
            $department = Department::query()->where('ulid', $validated['department_id'])->first();

            if ($department === null) {
                throw new BusinessRuleException('Choose a department.', 'DEPARTMENT_INVALID', 422);
            }

            $validated['department_id'] = $department->id;
        }

        if (isset($validated['evaluation'])) {
            $e = $validated['evaluation'];
            $components = array_values($e['components'] ?? []);

            if ((float) $e['cie'] + (float) $e['see'] <= 0) {
                throw new BusinessRuleException('CIE and SEE marks cannot both be 0.', 'EVALUATION_INVALID', 422);
            }

            if ((float) $e['see'] > 0 && ((float) $e['see_paper_marks'] <= 0 || (float) $e['see_hours'] <= 0)) {
                throw new BusinessRuleException('Give the SEE paper marks and duration.', 'EVALUATION_INVALID', 422);
            }

            if ($components !== [] && (abs(array_sum(array_column($components, 'cie')) - (float) $e['cie']) > 0.001 || abs(array_sum(array_column($components, 'see')) - (float) $e['see']) > 0.001)) {
                throw new BusinessRuleException('The components must add up to the CIE and SEE marks.', 'EVALUATION_INVALID', 422);
            }

            $validated['evaluation'] = ['cie' => (float) $e['cie'], 'see' => (float) $e['see'], 'see_paper_marks' => (float) $e['see_paper_marks'], 'see_hours' => (float) $e['see_hours'], 'components' => $components];
        }

        if (isset($validated['code'])) {
            $validated['code'] = strtoupper($validated['code']);
        }

        return $validated;
    }
}
