<?php

namespace App\Modules\Timetable\Models;

use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Term;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of the timetable generator, with what it placed and what it could not.
 *
 * @property int $id
 * @property string $ulid
 * @property int $institution_id
 * @property int $term_id
 * @property int|null $department_id
 * @property int $slot_template_id
 * @property array<string, mixed> $options
 * @property int $seed
 * @property array<string, mixed> $report
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read Term $term
 * @property-read Department|null $department
 */
#[Fillable(['institution_id', 'term_id', 'department_id', 'slot_template_id', 'options', 'seed', 'report', 'created_by'])]
class TimetableGeneration extends Model
{
    use HasUlids;

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return ['options' => 'array', 'report' => 'array'];
    }

    /**
     * @return BelongsTo<Term, $this>
     */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
