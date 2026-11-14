<?php

namespace App\Modules\Mentoring\Models;

use App\Modules\Students\Models\Student;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Latest at-risk score of a student (0–100) with its level, factor values and plain-language reasons.
 *
 * @property int $id
 * @property int $institution_id
 * @property int $student_id
 * @property int $score
 * @property string $level high|medium|low|none
 * @property array<string, float|int|null> $factors
 * @property list<string> $reasons
 * @property int|null $previous_score
 * @property Carbon $computed_at
 * @property-read Student $student
 */
#[Fillable(['institution_id', 'student_id', 'score', 'level', 'factors', 'reasons', 'previous_score', 'computed_at'])]
class StudentRisk extends Model
{
    public const LEVELS = ['high', 'medium', 'low', 'none'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['factors' => 'array', 'reasons' => 'array', 'computed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(): array
    {
        return [
            'score' => $this->score,
            'level' => $this->level,
            'trend' => $this->previous_score === null ? null : $this->score - $this->previous_score,
            'reasons' => $this->reasons,
            'factors' => $this->factors,
            'computed_at' => $this->computed_at->toIso8601String(),
        ];
    }
}
