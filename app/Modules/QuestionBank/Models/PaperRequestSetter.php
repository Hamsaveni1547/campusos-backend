<?php

namespace App\Modules\QuestionBank\Models;

use App\Models\User;
use App\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One setter's part in a paper-setting request. Their questions stay out of the open bank until the paper is final.
 *
 * @property int $paper_request_id
 * @property int $user_id
 * @property string $status invited|in_progress|submitted
 * @property Carbon|null $submitted_at
 * @property-read PaperRequest $request
 * @property-read User $user
 */
#[Fillable(['paper_request_id', 'user_id'])]
class PaperRequestSetter extends TenantModel
{
    protected function casts(): array
    {
        return ['submitted_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<PaperRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(PaperRequest::class, 'paper_request_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Question, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }
}
