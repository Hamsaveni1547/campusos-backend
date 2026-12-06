<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Models\User;
use App\Modules\Institution\Models\Department;
use App\Modules\Timetable\Authorization\TimetablePermissions;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\TimeSlot;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Period templates (the bell schedule).
 *
 * @tags Timetable: periods
 */
class SlotTemplateController extends Controller
{
    /**
     * College-wide templates, plus department templates (HODs see their own department's).
     */
    public function index(Request $request): JsonResponse
    {
        $departments = $this->departments($request);

        return ApiResponse::list(
            SlotTemplate::query()->with(['slots', 'department'])
                ->when($departments !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('department_id')->orWhereIn('department_id', $departments)))
                ->orderBy('department_id')->orderByDesc('is_default')->orderBy('name')->get(),
            fn (SlotTemplate $template): array => self::present($template),
        );
    }

    /**
     * `name, working_days[] (1 = Mon … 7 = Sun), is_default, slots[]: {label, starts_at (HH:MM), ends_at, is_break}`,
     * `department_id?` (an HOD's templates always belong to their department; empty = college-wide, admins only).
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize(TimetablePermissions::Manage);
        $validated = $request->validate($this->rules());
        $departmentId = isset($validated['department_id']) ? Department::query()->where('ulid', $validated['department_id'])->value('id') : null;
        $departments = $this->departments($request);

        // HODs create templates for their own department.
        if ($departmentId === null && $departments !== null) {
            $departmentId = $departments[0] ?? null;
        }

        $this->authorizeTemplate($request, $departmentId);

        $template = DB::transaction(function () use ($validated, $departmentId): SlotTemplate {
            $template = SlotTemplate::query()->create(['name' => $validated['name'], 'department_id' => $departmentId, 'working_days' => $this->days($validated['working_days']), 'is_default' => (bool) ($validated['is_default'] ?? false)]);
            $this->saveSlots($template, $validated['slots']);
            $this->keepOneDefault($template);

            return $template;
        });

        return ApiResponse::data(self::present($template->load('slots')), 201);
    }

    /**
     * Change the template. Periods can only be replaced while no timetable uses it.
     */
    public function update(Request $request, SlotTemplate $slotTemplate): JsonResponse
    {
        Gate::authorize(TimetablePermissions::Manage);
        $this->authorizeTemplate($request, $slotTemplate->department_id);
        $validated = $request->validate($this->rules($slotTemplate, false));

        DB::transaction(function () use ($validated, $slotTemplate): void {
            $slotTemplate->update(array_filter([
                'name' => $validated['name'] ?? null,
                'working_days' => isset($validated['working_days']) ? $this->days($validated['working_days']) : null,
                'is_default' => $validated['is_default'] ?? null,
            ], fn ($value) => $value !== null));

            if (isset($validated['slots'])) {
                if ($slotTemplate->timetables()->exists()) {
                    throw new BusinessRuleException('Timetables use these periods. Create a new template instead.', 'TEMPLATE_IN_USE', 409);
                }

                $slotTemplate->slots()->delete();
                $this->saveSlots($slotTemplate, $validated['slots']);
            }

            $this->keepOneDefault($slotTemplate);
        });

        return ApiResponse::data(self::present($slotTemplate->refresh()->load('slots')));
    }

    public function destroy(Request $request, SlotTemplate $slotTemplate): JsonResponse
    {
        Gate::authorize(TimetablePermissions::Manage);
        $this->authorizeTemplate($request, $slotTemplate->department_id);

        return ApiResponse::deleteUnlessUsed($slotTemplate, ['timetables' => 'timetables'], 'period template');
    }

    /**
     * @return list<int>|null departments the user's timetable rights cover (null = all)
     */
    private function departments(Request $request): ?array
    {
        /** @var User $user */
        $user = $request->user();

        return DepartmentScope::for($user, [TimetablePermissions::View, TimetablePermissions::Manage], homeDepartment: true);
    }

    /**
     * College-wide templates are changed by college-wide roles only; a department's by its HOD (or college-wide roles).
     */
    private function authorizeTemplate(Request $request, ?int $departmentId): void
    {
        $departments = $this->departments($request);

        if ($departments !== null && ($departmentId === null || ! in_array($departmentId, $departments, true))) {
            throw new BusinessRuleException($departmentId === null ? 'The college-wide periods are set by the administrator. Make a template for your department instead.' : 'This belongs to another department.', 'OUTSIDE_DEPARTMENT', 403);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(SlotTemplate $template): array
    {
        return [
            'id' => $template->ulid,
            'name' => $template->name,
            'department' => $template->department_id === null ? null : ['id' => $template->department?->ulid, 'name' => $template->department?->name],
            'working_days' => $template->working_days,
            'is_default' => $template->is_default,
            'slots' => $template->slots->map(fn (TimeSlot $slot): array => [
                'id' => $slot->ulid,
                'position' => $slot->position,
                'label' => $slot->label,
                'starts_at' => substr($slot->starts_at, 0, 5),
                'ends_at' => substr($slot->ends_at, 0, 5),
                'is_break' => $slot->is_break,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?SlotTemplate $template = null, bool $creating = true): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:100', Rule::unique('slot_templates', 'name')->where('institution_id', app(CurrentInstitution::class)->id())->ignore($template?->id)],
            'working_days' => [$required, 'array', 'min:1', 'max:7'],
            'working_days.*' => ['integer', 'between:1,7', 'distinct'],
            'is_default' => ['sometimes', 'boolean'],
            'department_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'slots' => [$required, 'array', 'min:1', 'max:16'],
            'slots.*.label' => ['required', 'string', 'max:30'],
            'slots.*.starts_at' => ['required', 'date_format:H:i'],
            'slots.*.ends_at' => ['required', 'date_format:H:i'],
            'slots.*.is_break' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  list<array{label: string, starts_at: string, ends_at: string, is_break?: bool}>  $slots
     */
    private function saveSlots(SlotTemplate $template, array $slots): void
    {
        $previousEnd = null;

        foreach ($slots as $index => $slot) {
            if ($slot['ends_at'] <= $slot['starts_at'] || ($previousEnd !== null && $slot['starts_at'] < $previousEnd)) {
                throw new BusinessRuleException('Periods must be in order and must not overlap ('.$slot['label'].').', 'SLOTS_INVALID', 422);
            }

            $previousEnd = $slot['ends_at'];
            $template->slots()->create([
                'institution_id' => $template->institution_id,
                'position' => $index + 1,
                'label' => $slot['label'],
                'starts_at' => $slot['starts_at'],
                'ends_at' => $slot['ends_at'],
                'is_break' => (bool) ($slot['is_break'] ?? false),
            ]);
        }
    }

    /**
     * @param  list<int>  $days
     * @return list<int>
     */
    private function days(array $days): array
    {
        $days = array_map('intval', $days);
        sort($days);

        return array_values(array_unique($days));
    }

    private function keepOneDefault(SlotTemplate $template): void
    {
        if ($template->is_default) {
            // One default per department, and one college-wide default.
            SlotTemplate::query()->whereKeyNot($template->id)->where(fn ($q) => $template->department_id === null ? $q->whereNull('department_id') : $q->where('department_id', $template->department_id))->update(['is_default' => false]);
        }
    }
}
