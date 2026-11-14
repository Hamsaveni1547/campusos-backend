<?php

namespace App\Modules\QuestionBank\Models;

use App\Modules\Academics\Models\Course;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A request to selected faculty (paper setters) to submit questions for one course's paper.
 *
 * @property int $course_id
 * @property int $paper_blueprint_id
 * @property string $title
 * @property Carbon $deadline
 * @property string|null $instructions
 * @property int $min_submissions
 * @property string $status open|finalised|cancelled
 * @property int|null $final_paper_id
 * @property int|null $created_by
 * @property-read Course $course
 * @property-read PaperBlueprint $blueprint
 * @property-read QuestionPaper|null $finalPaper
 */
#[Fillable(['course_id', 'paper_blueprint_id', 'title', 'deadline', 'instructions', 'min_submissions'])]
class PaperRequest extends TenantModel
{
    protected string $auditLog = 'qbank';

    protected function casts(): array
    {
        return ['deadline' => 'date', 'min_submissions' => 'integer'];
    }

    /**
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * @return BelongsTo<PaperBlueprint, $this>
     */
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(PaperBlueprint::class, 'paper_blueprint_id');
    }

    /**
     * @return BelongsTo<QuestionPaper, $this>
     */
    public function finalPaper(): BelongsTo
    {
        return $this->belongsTo(QuestionPaper::class, 'final_paper_id');
    }

    /**
     * @return HasMany<PaperRequestSetter, $this>
     */
    public function setters(): HasMany
    {
        return $this->hasMany(PaperRequestSetter::class);
    }

    /**
     * @return HasMany<QuestionPaper, $this>
     */
    public function papers(): HasMany
    {
        return $this->hasMany(QuestionPaper::class);
    }
}
