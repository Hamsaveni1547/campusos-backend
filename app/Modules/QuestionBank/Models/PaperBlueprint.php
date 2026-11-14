<?php

namespace App\Modules\QuestionBank\Models;

use App\Modules\Academics\Models\Course;
use App\Modules\QuestionBank\Support\PaperPattern;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $course_id
 * @property string $name
 * @property int $duration_minutes
 * @property list<array{name: string, type: string, marks: float, count: int, attempt: int|null, units: list<int>|null, bloom_levels: list<string>|null, difficulty: string|null}> $sections
 * @property int $avoid_recent_papers
 * @property array<string, mixed>|null $structure pattern tree (version 2, see PaperPattern); null for old flat blueprints
 * @property string|null $exam_kind
 * @property-read Course $course
 */
#[Fillable(['course_id', 'name', 'exam_kind', 'duration_minutes', 'sections', 'structure', 'avoid_recent_papers'])]
class PaperBlueprint extends TenantModel
{
    protected string $auditLog = 'qbank';

    protected function casts(): array
    {
        return ['sections' => 'array', 'structure' => 'array'];
    }

    /**
     * The pattern tree; old flat blueprints are converted on the fly.
     */
    public function pattern(): PaperPattern
    {
        return $this->structure !== null ? PaperPattern::fromArray($this->structure) : PaperPattern::fromLegacy($this->sections);
    }

    /**
     * Total marks a student can score once the choice rules are applied.
     */
    public function totalMarks(): float
    {
        return $this->pattern()->answerableMarks();
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return HasMany<QuestionPaper, $this>
     */
    public function papers(): HasMany
    {
        return $this->hasMany(QuestionPaper::class);
    }
}
