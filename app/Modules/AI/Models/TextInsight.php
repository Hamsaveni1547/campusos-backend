<?php

namespace App\Modules\AI\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * AI tags for one piece of free text.
 *
 * @property int $id
 * @property int $institution_id
 * @property string $source survey|complaint
 * @property int $source_id survey_answers.id or complaints.id
 * @property string|null $label survey title or complaint category
 * @property int|null $department_id
 * @property int|null $employee_id teacher the comment is about
 * @property string $sentiment positive|neutral|negative
 * @property string $language en|kn|mixed|other
 * @property list<string> $topics
 * @property Carbon $written_on
 */
#[Fillable(['institution_id', 'source', 'source_id', 'label', 'department_id', 'employee_id', 'sentiment', 'language', 'topics', 'written_on'])]
class TextInsight extends Model
{
    public const SENTIMENTS = ['positive', 'neutral', 'negative'];

    public const LANGUAGES = ['en', 'kn', 'mixed', 'other'];

    protected function casts(): array
    {
        return ['topics' => 'array', 'written_on' => 'date'];
    }
}
