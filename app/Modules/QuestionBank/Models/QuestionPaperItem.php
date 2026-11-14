<?php

namespace App\Modules\QuestionBank\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $question_paper_id
 * @property int $question_id
 * @property int $section
 * @property int $position
 * @property string|null $slot_key place in the paper pattern ("3.b")
 * @property bool $locked kept by the composer when auto-filling or making samples
 * @property-read Question $question
 */
#[Fillable(['question_paper_id', 'question_id', 'section', 'position', 'slot_key', 'locked'])]
class QuestionPaperItem extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['locked' => 'boolean'];
    }

    /**
     * @return BelongsTo<Question, $this>
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
