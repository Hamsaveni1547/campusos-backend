<?php

namespace App\Modules\Identity\Actions\Roles;

use App\Models\User;
use App\Modules\Identity\Authorization\SystemRole;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Services\RoleSynchronizer;
use App\Shared\Audit\SecurityEventType;
use App\Shared\Audit\SecurityLogger;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Institution-defined roles, and a college's own version of a built-in role: the first change to a built-in role
 * makes a college copy with the same name (holders in this college move to it); "reset" goes back to the built-in one.
 */
class ManageCustomRoles
{
    public function __construct(
        private CurrentInstitution $currentInstitution,
        private PrivilegeGuard $privilegeGuard,
        private RoleSynchronizer $synchronizer,
        private SecurityLogger $securityLogger,
    ) {}

    /**
     * @param  array{display_name: string, name?: string|null, description?: string|null, is_department_scoped?: bool}  $data
     * @param  array<int, string>  $permissions
     */
    public function create(array $data, array $permissions, User $actor): Role
    {
        $institution = $this->currentInstitution->require();
        $this->privilegeGuard->assertHoldsAll($actor, $permissions);

        $name = Str::slug($data['name'] ?? $data['display_name'], '_');

        if (SystemRole::tryFrom($name) !== null) {
            throw new BusinessRuleException('This name is reserved for a built-in role.', 'ROLE_NAME_RESERVED', 422);
        }

        $exists = Role::query()->where('institution_id', $institution->id)->where('name', $name)->exists();

        if ($exists) {
            throw new BusinessRuleException('A role with this name already exists.', 'ROLE_NAME_TAKEN', 409);
        }

        return DB::transaction(function () use ($institution, $name, $data, $permissions): Role {
            /** @var Role $role */
            $role = Role::query()->create([
                'institution_id' => $institution->id,
                'name' => $name,
                'guard_name' => 'web',
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
                'is_active' => true,
                'is_department_scoped' => (bool) ($data['is_department_scoped'] ?? false),
            ]);

            $role->syncPermissions($permissions);

            return $role;
        });
    }

    /**
     * @param  array{display_name?: string, description?: string|null, is_department_scoped?: bool, is_active?: bool}  $data
     * @param  array<int, string>|null  $permissions
     */
    public function update(Role $role, array $data, ?array $permissions, User $actor): Role
    {
        if ($role->is_system || $role->customised_from_id !== null) {
            // Built-in roles keep their name, scope and status; a college changes only what the role may do.
            $data = array_intersect_key($data, array_flip(['description']));
            $role = $role->is_system ? $this->collegeCopy($role, $actor, $permissions !== null) : $role;
        }

        $this->assertCustom($role);

        if ($permissions !== null) {
            $current = $role->permissions->pluck('name')->all();
            $this->privilegeGuard->assertHoldsAll($actor, array_values(array_diff($permissions, $current)));
            $this->privilegeGuard->assertHoldsAll($actor, array_values(array_diff($current, $permissions)), 'You cannot remove permissions you do not have.');
        }

        $activeChanged = array_key_exists('is_active', $data) && (bool) $data['is_active'] !== $role->is_active;

        DB::transaction(function () use ($role, $data, $permissions, $actor): void {
            $role->fill(array_intersect_key($data, array_flip(['display_name', 'description', 'is_department_scoped', 'is_active'])))->save();

            if ($permissions !== null) {
                $before = $role->permissions->pluck('name')->sort()->values()->all();
                $role->syncPermissions($permissions);
                $after = collect($permissions)->sort()->values()->all();

                if ($before !== $after) {
                    $this->securityLogger->log(SecurityEventType::RolePermissionsChanged, null, [
                        'role' => $role->name,
                        'added' => array_values(array_diff($after, $before)),
                        'removed' => array_values(array_diff($before, $after)),
                        'by' => $actor->ulid,
                    ]);
                }
            }
        });

        if ($activeChanged) {
            $this->synchronizer->syncRoleHolders($role);
        }

        return $role->refresh()->load('permissions');
    }

    public function delete(Role $role): void
    {
        $this->assertCustom($role);

        if ($role->customised_from_id !== null) {
            throw new BusinessRuleException('Use "Reset to default" to go back to the built-in role.', 'ROLE_IS_BUILT_IN', 409);
        }

        $inUse = RoleAssignment::query()->effective()->where('role_id', $role->id)->exists();

        if ($inUse) {
            throw new BusinessRuleException('Revoke this role from all users before deleting it.', 'ROLE_IN_USE', 409);
        }

        $role->delete();
    }

    /**
     * Undo a college's changes to a built-in role: its holders move back to the built-in role and the copy goes.
     */
    public function reset(Role $copy, User $actor): Role
    {
        $this->assertCustom($copy);

        if ($copy->customised_from_id === null) {
            throw new BusinessRuleException('Only a changed built-in role can be reset.', 'ROLE_NOT_CUSTOMISED', 422);
        }

        /** @var Role $builtIn */
        $builtIn = $copy->customisedFrom;
        $current = $copy->permissions->pluck('name')->all();
        $default = $builtIn->permissions->pluck('name')->all();
        $this->privilegeGuard->assertHoldsAll($actor, array_values(array_diff($default, $current)));
        $this->privilegeGuard->assertHoldsAll($actor, array_values(array_diff($current, $default)), 'You cannot remove permissions you do not have.');

        DB::transaction(function () use ($copy, $builtIn, $actor): void {
            RoleAssignment::query()->withoutGlobalScopes()->where('role_id', $copy->id)->update(['role_id' => $builtIn->id]);
            $this->securityLogger->log(SecurityEventType::RolePermissionsChanged, null, ['role' => $builtIn->name, 'reset_to_default' => true, 'by' => $actor->ulid]);
            $copy->delete();
        });
        $this->synchronizer->syncRoleHolders($builtIn);

        return $builtIn->load('permissions');
    }

    /**
     * This college's copy of a built-in role, made on its first change: same name and permissions, and the college's
     * holders of the built-in role move to it.
     */
    private function collegeCopy(Role $builtIn, User $actor, bool $changingPermissions): Role
    {
        $institution = $this->currentInstitution->require();

        if (in_array($builtIn->name, [SystemRole::InstitutionAdmin->value, SystemRole::Applicant->value], true) && $changingPermissions) {
            throw new BusinessRuleException('The administrator and applicant roles cannot be changed, so nobody is locked out.', 'SYSTEM_ROLE_READ_ONLY', 403);
        }

        $existing = Role::query()->where('institution_id', $institution->id)->where('customised_from_id', $builtIn->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $copy = DB::transaction(function () use ($builtIn, $institution): Role {
            /** @var Role $copy */
            $copy = Role::query()->create([
                'institution_id' => $institution->id, 'customised_from_id' => $builtIn->id, 'name' => $builtIn->name, 'guard_name' => 'web',
                'display_name' => $builtIn->display_name, 'description' => $builtIn->description,
                'is_system' => false, 'is_active' => true, 'is_department_scoped' => $builtIn->is_department_scoped,
            ]);
            $copy->syncPermissions($builtIn->permissions->pluck('name')->all());
            RoleAssignment::query()->withoutGlobalScopes()->where('institution_id', $institution->id)->where('role_id', $builtIn->id)->update(['role_id' => $copy->id]);

            return $copy;
        });
        $this->synchronizer->syncRoleHolders($copy);

        return $copy->load('permissions');
    }

    private function assertCustom(Role $role): void
    {
        if ($role->is_system) {
            throw new BusinessRuleException('Built-in roles cannot be changed. Create a custom role instead.', 'SYSTEM_ROLE_READ_ONLY', 403);
        }

        if ($role->institution_id !== $this->currentInstitution->id()) {
            throw new BusinessRuleException('The requested resource was not found.', 'NOT_FOUND', 404);
        }
    }
}
