<?php

namespace App\Modules\Assessment\Http\Controllers;

use App\Modules\Academics\Models\Course;
use App\Modules\Assessment\Authorization\AssessmentPermissions;
use App\Modules\Assessment\Models\CoPoMapping;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Assessment\Models\ProgrammeOutcome;
use App\Modules\Institution\Models\Programme;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Programme outcomes (PO / PSO) and the CO–PO mapping of a course (NBA style: 1 low, 2 medium, 3 high).
 */
class OutcomeMappingController extends Controller
{
    /** NBA graduate attributes for engineering programmes. */
    public const NBA = [
        ['PO1', 'Engineering knowledge'], ['PO2', 'Problem analysis'], ['PO3', 'Design / development of solutions'],
        ['PO4', 'Conduct investigations of complex problems'], ['PO5', 'Modern tool usage'], ['PO6', 'The engineer and society'],
        ['PO7', 'Environment and sustainability'], ['PO8', 'Ethics'], ['PO9', 'Individual and team work'],
        ['PO10', 'Communication'], ['PO11', 'Project management and finance'], ['PO12', 'Life-long learning'],
    ];

    public function index(string $programme): JsonResponse
    {
        $model = Programme::query()->where('ulid', $programme)->firstOrFail();

        return ApiResponse::list($this->outcomesOf($model), fn (ProgrammeOutcome $o) => $this->present($o));
    }

    /**
     * Replace a programme's outcomes: `outcomes[] {code, title, description?, is_specific?}`. Mappings of codes
     * that stay are kept.
     */
    public function update(Request $request, string $programme): JsonResponse
    {
        Gate::authorize(AssessmentPermissions::SchemesManage);
        $model = Programme::query()->where('ulid', $programme)->firstOrFail();
        $v = $request->validate([
            'outcomes' => ['present', 'array', 'max:30'], 'outcomes.*.code' => ['required', 'string', 'max:10', 'distinct'],
            'outcomes.*.title' => ['required', 'string', 'max:120'], 'outcomes.*.description' => ['nullable', 'string', 'max:600'], 'outcomes.*.is_specific' => ['boolean'],
        ]);

        DB::transaction(function () use ($model, $v): void {
            $codes = array_column($v['outcomes'], 'code');
            ProgrammeOutcome::query()->where('programme_id', $model->id)->whereNotIn('code', $codes)->delete();

            foreach (array_values($v['outcomes']) as $i => $o) {
                ProgrammeOutcome::query()->updateOrCreate(['programme_id' => $model->id, 'code' => strtoupper($o['code'])], [
                    'title' => $o['title'], 'description' => $o['description'] ?? null, 'is_specific' => (bool) ($o['is_specific'] ?? str_starts_with(strtoupper($o['code']), 'PSO')), 'position' => $i,
                ]);
            }
        });

        return ApiResponse::list($this->outcomesOf($model), fn (ProgrammeOutcome $o) => $this->present($o));
    }

    /**
     * Fill a programme with PO1–PO12 (NBA) and two PSOs to rename, keeping any it already has.
     */
    public function defaults(string $programme): JsonResponse
    {
        Gate::authorize(AssessmentPermissions::SchemesManage);
        $model = Programme::query()->where('ulid', $programme)->firstOrFail();
        $rows = [...self::NBA, ['PSO1', 'Programme-specific outcome 1'], ['PSO2', 'Programme-specific outcome 2']];

        foreach ($rows as $i => [$code, $title]) {
            ProgrammeOutcome::query()->firstOrCreate(['programme_id' => $model->id, 'code' => $code], ['title' => $title, 'is_specific' => str_starts_with($code, 'PSO'), 'position' => $i]);
        }

        return ApiResponse::list($this->outcomesOf($model), fn (ProgrammeOutcome $o) => $this->present($o));
    }

    /**
     * The CO–PO matrix of a course for one of its department's programmes (`?programme=`, default the first):
     * COs, POs, cells and the average level per PO (over the COs that map to it).
     */
    public function matrix(Request $request, string $course): JsonResponse
    {
        $model = Course::query()->where('ulid', $course)->firstOrFail();

        return ApiResponse::data($this->matrixData($model, $request->query('programme')));
    }

    /**
     * Save the matrix: `programme_id`, `cells[] {co, po, level}` with level 0 (none) to 3.
     */
    public function saveMatrix(Request $request, string $course): JsonResponse
    {
        Gate::authorize(AssessmentPermissions::SchemesManage);
        $model = Course::query()->where('ulid', $course)->firstOrFail();
        $v = $request->validate(['programme_id' => ['required', 'string', 'size:26'], 'cells' => ['present', 'array'], 'cells.*.co' => ['required', 'string', 'size:26'], 'cells.*.po' => ['required', 'string', 'size:26'], 'cells.*.level' => ['required', 'integer', 'min:0', 'max:3']]);
        $cos = CourseOutcome::query()->where('course_id', $model->id)->pluck('id', 'ulid');
        $programme = Programme::query()->where('ulid', $v['programme_id'])->firstOrFail();
        $pos = ProgrammeOutcome::query()->where('programme_id', $programme->id)->pluck('id', 'ulid');

        DB::transaction(function () use ($v, $cos, $pos): void {
            CoPoMapping::query()->whereIn('course_outcome_id', $cos->values())->whereIn('programme_outcome_id', $pos->values())->delete();

            foreach ($v['cells'] as $cell) {
                if ((int) $cell['level'] > 0 && isset($cos[$cell['co']], $pos[$cell['po']])) {
                    CoPoMapping::query()->create(['course_outcome_id' => $cos[$cell['co']], 'programme_outcome_id' => $pos[$cell['po']], 'level' => (int) $cell['level']]);
                }
            }
        });

        return ApiResponse::data($this->matrixData($model, $programme->ulid));
    }

    /**
     * @return array<string, mixed>
     */
    private function matrixData(Course $course, ?string $programmeId): array
    {
        $programmes = Programme::query()->where('department_id', $course->department_id)->orderBy('name')->get();
        $programme = $programmes->firstWhere('ulid', $programmeId) ?? $programmes->first();
        $cos = CourseOutcome::query()->where('course_id', $course->id)->orderBy('code')->get();
        $pos = $programme === null ? collect() : $this->outcomesOf($programme);
        $cells = CoPoMapping::query()->whereIn('course_outcome_id', $cos->pluck('id'))->whereIn('programme_outcome_id', $pos->pluck('id'))->get();
        $coUlid = $cos->pluck('ulid', 'id');
        $poUlid = $pos->pluck('ulid', 'id');

        return [
            'course' => ['id' => $course->ulid, 'code' => $course->code, 'title' => $course->title],
            'programmes' => $programmes->map(fn (Programme $p) => ['id' => $p->ulid, 'name' => $p->name, 'code' => $p->code])->values(),
            'programme' => $programme === null ? null : ['id' => $programme->ulid, 'name' => $programme->name],
            'cos' => $cos->map(fn (CourseOutcome $o) => ['id' => $o->ulid, 'code' => $o->code, 'description' => $o->description])->values(),
            'pos' => $pos->map(fn (ProgrammeOutcome $o) => $this->present($o))->values(),
            'cells' => $cells->map(fn (CoPoMapping $c) => ['co' => $coUlid[$c->course_outcome_id], 'po' => $poUlid[$c->programme_outcome_id], 'level' => $c->level])->values(),
            'averages' => $pos->mapWithKeys(fn (ProgrammeOutcome $o) => [$o->ulid => ($l = $cells->where('programme_outcome_id', $o->id)->avg('level')) === null ? null : round((float) $l, 2)]),
        ];
    }

    /**
     * @return Collection<int, ProgrammeOutcome>
     */
    private function outcomesOf(Programme $programme): Collection
    {
        return ProgrammeOutcome::query()->where('programme_id', $programme->id)->orderBy('position')->orderBy('code')->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ProgrammeOutcome $o): array
    {
        return ['id' => $o->ulid, 'code' => $o->code, 'title' => $o->title, 'description' => $o->description, 'is_specific' => $o->is_specific];
    }
}
