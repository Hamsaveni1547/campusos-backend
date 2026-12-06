<?php

namespace App\Modules\Academics\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Services\SemesterPlan;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Term;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * Faculty allocation for one semester: subjects × sections (and lab batches) with their teachers.
 *
 * @tags Academics: offerings & allocation
 */
class SemesterAllocationController extends Controller
{
    /**
     * Query: `term_id`, `programme_id`, `semester`. HODs: their own department's programmes.
     */
    public function show(Request $request, SemesterPlan $plans): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::AllocationsManage);
        $v = $request->validate(['term_id' => ['required', 'string', 'size:26'], 'programme_id' => ['required', 'string', 'size:26'], 'semester' => ['required', 'integer', 'min:1', 'max:12']]);
        $term = Term::query()->with('academicYear')->where('ulid', $v['term_id'])->firstOrFail();
        $programme = Programme::query()->with('department')->where('ulid', $v['programme_id'])->firstOrFail();

        /** @var User $user */
        $user = $request->user();
        DepartmentScope::authorize($user, AcademicsPermissions::AllocationsManage, $programme->department_id);

        return ApiResponse::data([
            'term' => ['id' => $term->ulid, 'name' => $term->name, 'type' => $term->type->value, 'academic_year' => $term->academicYear->name],
            'programme' => ['id' => $programme->ulid, 'code' => $programme->code, 'name' => $programme->name, 'department' => $programme->department->name],
            'semester' => (int) $v['semester'],
            ...$plans->plan($term, $programme, (int) $v['semester']),
            'can_override' => $user->can(AcademicsPermissions::AllocationsOverride),
        ]);
    }
}
