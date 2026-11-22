<?php

namespace App\Modules\Assessment\Models;

use App\Modules\Institution\Models\Programme;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Programme outcome: a graduate attribute (PO1–PO12, NBA) or a programme-specific outcome (PSO).
 *
 * @property int $programme_id
 * @property string $code
 * @property string $title
 * @property string|null $description
 * @property bool $is_specific PSO
 * @property int $position
 * @property-read Programme $programme
 */
#[Fillable(['programme_id', 'code', 'title', 'description', 'is_specific', 'position'])]
class ProgrammeOutcome extends TenantModel
{
    protected string $auditLog = 'assessment';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_specific' => 'boolean', 'position' => 'integer'];
    }

    /**
     * @return BelongsTo<Programme, $this>
     */
    public function programme(): BelongsTo
    {
        return $this->belongsTo(Programme::class);
    }
}
