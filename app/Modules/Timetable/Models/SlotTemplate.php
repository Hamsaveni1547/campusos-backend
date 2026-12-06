<?php

namespace App\Modules\Timetable\Models;

use App\Modules\Institution\Models\Department;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The day's periods and breaks, e.g. "Regular day: 8 periods, Monday–Saturday".
 *
 * @property string $name
 * @property list<int> $working_days 1 = Monday … 7 = Sunday
 * @property bool $is_default the default of its department (or of the college when department_id is empty)
 * @property int|null $department_id null = college-wide template
 */
#[Fillable(['name', 'working_days', 'is_default', 'department_id'])]
class SlotTemplate extends TenantModel
{
    protected string $auditLog = 'timetable';

    /**
     * The template to use for a department: its own default, else the college default.
     */
    public static function defaultFor(?int $departmentId): ?self
    {
        return ($departmentId === null ? null : self::query()->where('department_id', $departmentId)->where('is_default', true)->first())
            ?? self::query()->whereNull('department_id')->where('is_default', true)->first();
    }

    protected function casts(): array
    {
        return ['working_days' => 'array', 'is_default' => 'boolean'];
    }

    /**
     * @return HasMany<TimeSlot, $this>
     */
    public function slots(): HasMany
    {
        return $this->hasMany(TimeSlot::class)->orderBy('position');
    }

    /**
     * @return HasMany<Timetable, $this>
     */
    public function timetables(): HasMany
    {
        return $this->hasMany(Timetable::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
