<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Term;
use App\Modules\Timetable\Authorization\TimetablePermissions as P;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\TimeSlot;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Modules\Timetable\Models\TimetableGeneration;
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
     * Generate draft timetables: `term_id`, `department_id?` (HODs: their own), `slot_template_id?` (default template),
     * `overwrite` (replace unlocked periods of draft timetables, default true), `max_per_day` (teacher, default 5), `seed?`.
     */
    public function store(Request $request, TimetableGenerator $generator): JsonResponse
    {
        Gate::authorize(P::Manage);
        $v = $request->validate([
            'term_id' => ['required', 'string', 'size:26'], 'department_id' => ['nullable', 'string', 'size:26'], 'slot_template_id' => ['nullable', 'string', 'size:26'],
            'overwrite' => ['nullable', 'boolean'], 'max_per_day' => ['nullable', 'integer', 'min:2', 'max:8'], 'seed' => ['nullable', 'integer', 'min:1', 'max:999999'],
        ]);
        $term = Term::query()->where('ulid', $v['term_id'])->firstOrFail();
        $department = isset($v['department_id']) ? Department::query()->where('ulid', $v['department_id'])->firstOrFail() : null;
        $departments = DepartmentScope::for($this->user($request), P::Manage);

        if ($departments !== null && ($department === null || ! in_array($department->id, $departments, true))) {
            throw new BusinessRuleException('Choose your own department.', 'DEPARTMENT_REQUIRED', 403);
        }

        $template = isset($v['slot_template_id']) ? SlotTemplate::query()->where('ulid', $v['slot_template_id'])->firstOrFail()
            : (SlotTemplate::query()->where('is_default', true)->first() ?? throw new BusinessRuleException('Set up a default period template first.', 'NO_TEMPLATE', 422));

        $generation = $generator->generate($term, $template, $department?->id, ['overwrite' => $v['overwrite'] ?? true, 'max_per_day' => $v['max_per_day'] ?? 5, 'seed' => $v['seed'] ?? null], $this->user($request));

        return ApiResponse::data($this->present($generation->load('term', 'department')), 201);
    }

    public function show(TimetableGeneration $generation): JsonResponse
    {
        Gate::authorize(P::Manage);

        return ApiResponse::data($this->present($generation->load('term', 'department')));
    }

    /**
     * Keep a period fixed when the generator runs again: `locked` true|false.
     */
    public function lock(Request $request, TimetableEntry $timetableEntry): JsonResponse
    {
        Gate::authorize(P::Manage);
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
        $template = SlotTemplate::query()->with('slots')->where('is_default', true)->firstOrFail();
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
        $template = SlotTemplate::query()->with('slots')->where('is_default', true)->first();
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
