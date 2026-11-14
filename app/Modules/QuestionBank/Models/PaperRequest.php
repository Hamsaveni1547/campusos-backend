<?php

namespace App\Modules\QuestionBank\Models;

use App\Modules\Academics\Models\Course;
use App\Modules\Exams\Models\ExamSchedule;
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
 * @property int|null $exam_schedule_id semester-end exam in the exam timetable
 * @property string|null $exam_title IA test or other exam not in the timetable (with exam_date, starts_at, ends_at)
 * @property Carbon|null $exam_date
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property string $margin questions asked of each setter per place in the paper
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
#[Fillable(['course_id', 'paper_blueprint_id', 'exam_schedule_id', 'exam_title', 'exam_date', 'starts_at', 'ends_at', 'title', 'deadline', 'instructions', 'min_submissions', 'margin'])]
class PaperRequest extends TenantModel
{
    protected string $auditLog = 'qbank';

    protected function casts(): array
    {
        return ['deadline' => 'date', 'exam_date' => 'date', 'min_submissions' => 'integer', 'margin' => 'decimal:1'];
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
     * @return BelongsTo<ExamSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ExamSchedule::class, 'exam_schedule_id');
    }

    /**
     * The exam this paper is for, whether from the timetable or entered on the request.
     *
     * @return array{title: string, date: string|null, starts_at: string|null, ends_at: string|null, scheduled: bool}
     */
    public function exam(): array
    {
        $s = $this->schedule;

        return $s !== null
            ? ['title' => $s->cycle->name, 'date' => $s->exam_date->toDateString(), 'starts_at' => substr($s->starts_at, 0, 5), 'ends_at' => substr($s->ends_at, 0, 5), 'scheduled' => true]
            : ['title' => (string) $this->exam_title, 'date' => $this->exam_date?->toDateString(), 'starts_at' => $this->starts_at === null ? null : substr($this->starts_at, 0, 5), 'ends_at' => $this->ends_at === null ? null : substr($this->ends_at, 0, 5), 'scheduled' => false];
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
