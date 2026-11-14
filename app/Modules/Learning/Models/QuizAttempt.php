<?php

namespace App\Modules\Learning\Models;

use App\Modules\Academics\Models\Course;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A 5-question practice quiz on one course outcome. Questions keep their answers server-side.
 *
 * @property int $id
 * @property string $ulid
 * @property int $institution_id
 * @property int $student_id
 * @property int $course_id
 * @property string|null $co_code
 * @property list<array{text: string, options: list<string>, answer: int, hint: string, source: string}> $questions
 * @property list<int|null>|null $answers
 * @property int|null $score
 * @property int $total
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property-read Course $course
 */
#[Fillable(['institution_id', 'student_id', 'course_id', 'co_code', 'questions', 'total'])]
class QuizAttempt extends Model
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
        return ['questions' => 'array', 'answers' => 'array', 'completed_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }
}
