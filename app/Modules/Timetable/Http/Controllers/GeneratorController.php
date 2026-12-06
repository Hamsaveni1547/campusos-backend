<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Term;
use App\Modules\Timetable\Authorization\TimetablePermissions as P;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\TimeSlot;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Modules\Timetable\Models\TimetableGeneration;
use App\Modules\Timetable\Services\SemesterReadiness;
use App\Modules\Timetable\Services\TimetableGenerator;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Timetable generator, teacher availability, locking entries and the utilisation report.
 *
 * @tags Timetable
 */
class GeneratorController extends Controller
{
    /**
     * Recent generator runs I can see.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(P::Manage);
        $departments = DepartmentScope::for($this->user($request), P::Manage);

        return ApiResponse::list(TimetableGeneration::query()->with('term', 'department')->when($departments !== null, fn ($q) => $q->whereIn('department_id', $departments))->latest('id')->limit(20)->get(), fn (TimetableGeneration $g) => $this->present($g));
    }

    /**
     * Generate draft timetables: `term_id`, `programme_id?` + `semester?` (one programme's semester; the department
     * follows from the programme), `department_id?` (HODs: their own), `slot_template_id?` (default template),
     * `overwrite` (replace unlocked periods of draft timetables, default true), `max_per_day` (teacher, default 5), `seed?`.
     */
    public function store(Request $request, TimetableGenerator $generator): JsonResponse
    {
        Gate::authorize(P::Manage);
        $v = $request->validate([
            ...$this->scopeRules(),
            'overwrite' => ['nullable', 'boolean'], 'max_per_day' => ['nullable', 'integer', 'min:2', 'max:8'], 'seed' => ['nullable', 'integer', 'min:1', 'max:999999'],
        ]);
        [$term, $department, $programme, $template] = $this->scope($request, $v);

        // A programme's semester is generated only when everything it needs is in place.
        if ($programme !== null && isset($v['semester'])) {
            $readiness = app(SemesterReadiness::class)->check($term, $programme, (int) $v['semester'], $template);

            if (! $readiness['ready']) {
                throw new BusinessRuleException("Complete the {$readiness['errors']} missing item(s) before generating.", 'NOT_READY', 422, ['readiness' => $readiness]);
            }
        }

        $generation = $generator->generate($term, $template, $department?->id, [
            'overwrite' => $v['overwrite'] ?? true, 'max_per_day' => $v['max_per_day'] ?? 5, 'seed' => $v['seed'] ?? null,
            'programme_id' => $programme?->id, 'semester' => isset($v['semester']) ? (int) $v['semester'] : null,
        ], $this->user($request));

        return ApiResponse::data($this->present($generation->load('term', 'department')), 201);
    }

    /**
     * What a generation would use, without changing anything: the sections of the programme's semester with their
     * classes, teachers and lab batches, rooms, teaching weeks in the term, and warnings (teachers over their limits,
     * syllabus that cannot be finished in the term).
     */
    public function preview(Request $request, TimetableGenerator $generator): JsonResponse
    {
        Gate::authorize(P::Manage);
        $v = $request->validate($this->scopeRules());
        [$term, $department, $programme, $template] = $this->scope($request, $v);

        return ApiResponse::data($generator->preview($term, $template, $department?->id, $programme?->id, isset($v['semester']) ? (int) $v['semester'] : null));
    }

    /**
     * Whether a programme's semester can be generated: `term_id`, `programme_id`, `semester`, `slot_template_id?`.
     * Returns `ready` and checks (students, subjects, faculty allocation, configuration) with errors and warnings.
     */
    public function readiness(Request $request, SemesterReadiness $readiness): JsonResponse
    {
        Gate::authorize(P::Manage);
        $v = $request->validate([...$this->scopeRules(), 'programme_id' => ['required', 'string', 'size:26'], 'semester' => ['required', 'integer', 'min:1', 'max:12']]);
        [$term, , $programme, $template] = $this->scope($request, $v);

        return ApiResponse::data($readiness->check($term, $programme, (int) $v['semester'], $template));
    }

    /**
     * @return array<string, list<string>>
     */
    private function scopeRules(): array
    {
        return [
            'term_id' => ['required', 'string', 'size:26'], 'department_id' => ['nullable', 'string', 'size:26'], 'slot_template_id' => ['nullable', 'string', 'size:26'],
            'programme_id' => ['nullable', 'required_with:semester', 'string', 'size:26'], 'semester' => ['nullable', 'integer', 'min:1', 'max:21'],
        ];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array{0: Term, 1: Department|null, 2: Programme|null, 3: SlotTemplate}
     */
    private function scope(Request $request, array $v): array
    {
        $term = Term::query()->where('ulid', $v['term_id'])->firstOrFail();
        $programme = isset($v['programme_id']) ? Programme::query()->where('ulid', $v['programme_id'])->firstOrFail() : null;
        $department = $programme !== null ? Department::query()->findOrFail($programme->department_id)
            : (isset($v['department_id']) ? Department::query()->where('ulid', $v['department_id'])->firstOrFail() : null);
        $departments = DepartmentScope::for($this->user($request), P::Manage);

        if ($departments !== null && ($department === null || ! in_array($department->id, $departments, true))) {
            throw new BusinessRuleException('Choose your own department.', 'DEPARTMENT_REQUIRED', 403);
        }

        // The department's own default periods, else the college's; a chosen template must be the college's or this department's.
        $template = isset($v['slot_template_id']) ? SlotTemplate::query()->where('ulid', $v['slot_template_id'])->firstOrFail()
            : (SlotTemplate::defaultFor($department?->id) ?? throw new BusinessRuleException('Set up a default period template first.', 'NO_TEMPLATE', 422));

        if ($template->department_id !== null && $template->department_id !== $department?->id) {
            throw new BusinessRuleException('These periods belong to another department.', 'OUTSIDE_DEPARTMENT', 403);
        }

        return [$term, $department, $programme, $template];
    }

    public function show(Request $request, TimetableGeneration $generation): JsonResponse
    {
        Gate::authorize(P::Manage);
        DepartmentScope::authorize($this->user($request), P::Manage, $generation->department_id);

        return ApiResponse::data($this->present($generation->load('term', 'department')));
    }

    /**
     * Keep a period fixed when the generator runs again: `locked` true|false.
     */
    public function lock(Request $request, TimetableEntry $timetableEntry): JsonResponse
    {
        Gate::authorize(P::Manage);
        DepartmentScope::authorize($this->user($request), P::Manage, $timetableEntry->timetable()->with('section.batch.programme')->firstOrFail()->section->batch->programme->department_id);
        $locked = (bool) $request->validate(['locked' => ['required', 'boolean']])['locked'];
        $timetableEntry->forceFill(['is_locked' => $locked])->save();

        return ApiResponse::data(['id' => $timetableEntry->ulid, 'is_locked' => $locked]);
    }

    /**
     * A teacher's weekly availability on the default template: `cells[]` of unavailable {day, slot_id}.
     */
    public function availability(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeAvailability($request, $employee);
        $template = SlotTemplate::defaultFor($employee->department_id)?->load('slots') ?? abort(404, 'Set up a default period template first.');
        $slots = $template->slots->sortBy('position')->values();

        return ApiResponse::data([
            'employee' => ['id' => $employee->ulid, 'name' => $employee->user->name],
            'days' => array_values($template->working_days),
            'slots' => $slots->map(fn (TimeSlot $s) => ['id' => $s->ulid, 'label' => $s->label, 'starts_at' => substr($s->starts_at, 0, 5), 'ends_at' => substr($s->ends_at, 0, 5), 'is_break' => $s->is_break])->all(),
            'unavailable' => DB::table('teacher_unavailability')->where('employee_id', $employee->id)->whereIn('time_slot_id', $slots->pluck('id'))->get()
                ->map(fn ($u) => ['day' => (int) $u->day_of_week, 'slot_id' => $slots->firstWhere('id', $u->time_slot_id)?->ulid])->values()->all(),
        ]);
    }

    /**
     * Replace the unavailable cells: `cells[]` {day 1–7, slot_id}.
     */
    public function saveAvailability(Request $request, Employee $employee): JsonResponse
    {
        $this->authorizeAvailability($request, $employee);
        $cells = $request->validate(['cells' => ['present', 'array', 'max:80'], 'cells.*.day' => ['required', 'integer', 'min:1', 'max:7'], 'cells.*.slot_id' => ['required', 'string', 'size:26']])['cells'];
        $slots = TimeSlot::query()->whereIn('ulid', array_column($cells, 'slot_id'))->pluck('id', 'ulid');

        DB::transaction(function () use ($employee, $cells, $slots): void {
            DB::table('teacher_unavailability')->where('employee_id', $employee->id)->delete();
            DB::table('teacher_unavailability')->insert(collect($cells)->filter(fn ($c) => isset($slots[$c['slot_id']]))
                ->unique(fn ($c) => $c['day'].':'.$c['slot_id'])
                ->map(fn ($c) => ['institution_id' => $employee->institution_id, 'employee_id' => $employee->id, 'day_of_week' => $c['day'], 'time_slot_id' => $slots[$c['slot_id']]])->values()->all());
        });

        return $this->availability($request, $employee);
    }

    /**
     * Periods used per week by each teacher or room in a term, against the periods available.
     * Query: `term_id`, `type` teacher|room, `department_id?`.
     */
    public function utilisation(Request $request): JsonResponse
    {
        Gate::authorize(P::View);
        $v = $request->validate(['term_id' => ['required', 'string', 'size:26'], 'type' => ['required', 'in:teacher,room'], 'department_id' => ['nullable', 'string', 'size:26']]);
        $term = Term::query()->where('ulid', $v['term_id'])->firstOrFail();
        $departmentId = isset($v['department_id']) ? Department::query()->where('ulid', $v['department_id'])->value('id') : null;
        // HODs see their own department's teachers and rooms.
        $departments = DepartmentScope::for($this->user($request), [P::View, P::Manage], homeDepartment: true);

        if ($departments !== null) {
            $departmentId = $departmentId !== null && in_array($departmentId, $departments, true) ? $departmentId : $departments[0] ?? 0;
        }

        $template = SlotTemplate::defaultFor($departmentId)?->load('slots');
        $capacity = $template === null ? 0 : count($template->working_days) * $template->slots->where('is_break', false)->count();
        $column = $v['type'] === 'teacher' ? 'employee_id' : 'room_id';
        $used = TimetableEntry::query()->whereNotNull($column)->whereHas('timetable', fn ($q) => $q->where('term_id', $term->id))->selectRaw("{$column} as id, count(*) as total")->groupBy($column)->pluck('total', 'id');

        $rows = $v['type'] === 'teacher'
            ? Employee::query()->with('user')->where('staff_type', 'teaching')->where('status', 'active')->when($departmentId, fn ($q, $d) => $q->where('department_id', $d))->get()->map(fn (Employee $e) => ['id' => $e->ulid, 'name' => $e->user->name, 'used' => (int) ($used[$e->id] ?? 0)])
            : Room::query()->where('status', 'active')->whereIn('type', ['classroom', 'laboratory'])->when($departmentId, fn ($q, $d) => $q->where('department_id', $d))->get()->map(fn (Room $r) => ['id' => $r->ulid, 'name' => $r->code.' ('.$r->type->value.')', 'used' => (int) ($used[$r->id] ?? 0)]);

        return ApiResponse::data([
            'capacity' => $capacity,
            'rows' => $rows->map(fn (array $r) => [...$r, 'percent' => $capacity > 0 ? (int) round($r['used'] * 100 / $capacity) : 0])->sortByDesc('used')->values()->all(),
        ]);
    }

    private function authorizeAvailability(Request $request, Employee $employee): void
    {
        $user = $this->user($request);
        abort_unless($employee->user_id === $user->id || $user->can(P::Manage), 403);

        if ($employee->user_id !== $user->id) {
            DepartmentScope::authorize($user, P::Manage, $employee->department_id);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(TimetableGeneration $g): array
    {
        return [
            'id' => $g->ulid, 'term' => $g->term->name, 'department' => $g->department?->name, 'seed' => $g->seed, 'options' => $g->options,
            'report' => $g->report, 'created_at' => $g->created_at->toIso8601String(),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
