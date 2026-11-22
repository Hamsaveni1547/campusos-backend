<?php

namespace App\Modules\Assessment\Models;

use App\Shared\Concerns\BelongsToInstitution;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * How strongly a course outcome supports a programme outcome: 1 low, 2 medium, 3 high.
 *
 * @property int $course_outcome_id
 * @property int $programme_outcome_id
 * @property int $level
 */
#[Fillable(['course_outcome_id', 'programme_outcome_id', 'level'])]
class CoPoMapping extends Model
{
    use BelongsToInstitution;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['level' => 'integer'];
    }
}
