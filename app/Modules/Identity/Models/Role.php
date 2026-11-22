<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Authorization\SystemRole;
use App\Shared\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * System roles have institution_id NULL and are shared by every institution.
 * Custom roles belong to one institution.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $institution_id
 * @property string $name
 * @property string|null $display_name
 * @property string|null $description
 * @property bool $is_system
 * @property bool $is_active
 * @property bool $is_department_scoped
 * @property bool $is_customised edited by the platform admin; the permission sync keeps its grants
 * @property int|null $customised_from_id a college's copy of this built-in role (same name, the college's own permissions)
 * @property-read Role|null $customisedFrom
 */
class Role extends SpatieRole
{
    use HasPublicId, LogsActivity;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'is_department_scoped' => 'boolean',
            'is_customised' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('identity')
            ->logOnly(['name', 'display_name', 'description', 'is_active', 'is_department_scoped'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * The built-in role a college copy was made from.
     *
     * @return BelongsTo<Role, $this>
     */
    public function customisedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'customised_from_id');
    }

    /**
     * The role to give for a built-in role name in an institution: the college's own copy when it changed the
     * built-in role, otherwise the shared built-in role.
     */
    public static function builtIn(string $name, int $institutionId): self
    {
        return self::query()->where('name', $name)
            ->where(fn (Builder $q) => $q->whereNull('institution_id')->orWhere(fn (Builder $q) => $q->where('institution_id', $institutionId)->whereNotNull('customised_from_id')))
            ->orderByRaw('institution_id is null')->firstOrFail();
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * Roles visible to an institution: system roles plus its own custom roles.
     *
     * @param  Builder<Role>  $query
     */
    public function scopeAvailableTo(Builder $query, int $institutionId): void
    {
        $query->where(function (Builder $query) use ($institutionId): void {
            $query->whereNull('institution_id')->orWhere('institution_id', $institutionId);
        });
    }

    public function systemRole(): ?SystemRole
    {
        return $this->is_system ? SystemRole::tryFrom($this->name) : null;
    }

    public function label(): string
    {
        return $this->display_name ?? $this->name;
    }
}
