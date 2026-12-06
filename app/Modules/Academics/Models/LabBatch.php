<?php

namespace App\Modules\Academics\Models;

use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One practical group of a section in a term (B1–B4). All batches of a section have their labs at the same time.
 *
 * @property int $term_id
 * @property int $section_id
 * @property string $name
 * @property int|null $capacity
 * @property-read Section $section
 * @property-read Term $term
 */
#[Fillable(['term_id', 'section_id', 'name', 'capacity'])]
class LabBatch extends TenantModel
{
    protected string $auditLog = 'academics';

    protected function casts(): array
    {
        return ['capacity' => 'integer'];
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /**
     * @return BelongsTo<Term, $this>
     */
    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }

    /**
     * @return HasMany<LabBatchStudent, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(LabBatchStudent::class);
    }
}
