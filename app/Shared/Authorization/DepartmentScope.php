<?php

namespace App\Shared\Authorization;

use App\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Identity\Models\RoleAssignment;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Database\Eloquent\Builder;

/**
 * Departments a user may act on for a permission: all of them (null) when any role giving that
 * permission is institution-wide, otherwise only the departments those roles are limited to (e.g. a HOD).
 */
final class DepartmentScope
{
    /**
     * @param  string|list<string>  $permissions  any of
     * @param  bool  $homeDepartment  kept for callers; per-department roles (HOD, Faculty) granted without a department
     *                                always use the person's own department from their staff record
     * @return list<int>|null null = no limit
     */
    public static function for(User $user, string|array $permissions, bool $homeDepartment = false): ?array
    {
        $assignments = RoleAssignment::query()
            ->with('role:id,is_department_scoped')
            ->effective()
            ->where('institution_id', app(CurrentInstitution::class)->id())
            ->where('user_id', $user->id)
            ->whereHas('role.permissions', fn (Builder $query) => $query->whereIn('name', (array) $permissions))
            ->get(['id', 'role_id', 'department_id']);

        if ($assignments->isEmpty()) {
            return null;
        }

        $home = null;
        $departments = [];

        foreach ($assignments as $assignment) {
            if ($assignment->department_id !== null) {
                $departments[] = (int) $assignment->department_id;

                continue;
            }

            if (! $assignment->role->is_department_scoped) {
                return null;
            }

            // A per-department role (HOD, Faculty) granted without a department means the person's own department,
            // never every department: an HOD who also teaches must not see other departments through Faculty.
            $home ??= Employee::query()->where('user_id', $user->id)->value('department_id') ?? false;

            if ($home !== false) {
                $departments[] = (int) $home;
            } else {
                $unknownHome = true;
            }
        }

        // No department anywhere (staff record without one): keep the old behaviour rather than show nothing.
        return $departments === [] && ($unknownHome ?? false) ? null : array_values(array_unique($departments));
    }

    /**
     * True when the department is inside the user's scope for the permission.
     *
     * @param  string|list<string>  $permissions
     */
    public static function allows(User $user, string|array $permissions, ?int $departmentId): bool
    {
        $departments = self::for($user, $permissions);

        return $departments === null || in_array($departmentId, $departments, true);
    }

    /**
     * Refuse (403 OUTSIDE_DEPARTMENT) when the record's department is outside the user's scope for the permission.
     * Admins and college-wide roles pass; an HOD passes only for their own department.
     *
     * @param  string|list<string>  $permissions
     */
    public static function authorize(User $user, string|array $permissions, ?int $departmentId): void
    {
        if (! self::allows($user, $permissions, $departmentId)) {
            throw new BusinessRuleException('This belongs to another department.', 'OUTSIDE_DEPARTMENT', 403);
        }
    }

    /**
     * True when every role giving the user these permissions is the named role (e.g. only Faculty).
     *
     * @param  string|list<string>  $permissions
     */
    public static function onlyRole(User $user, string|array $permissions, string $roleName): bool
    {
        $roles = RoleAssignment::query()
            ->effective()
            ->where('institution_id', app(CurrentInstitution::class)->id())
            ->where('user_id', $user->id)
            ->whereHas('role.permissions', fn (Builder $query) => $query->whereIn('name', (array) $permissions))
            ->with('role:id,name')
            ->get()
            ->pluck('role.name')
            ->unique();

        return $roles->isNotEmpty() && $roles->every(fn ($name): bool => $name === $roleName);
    }
}
