<?php

namespace App\Modules\AI\Http\Controllers;

use App\Models\User;
use App\Modules\AI\Prompts\TextTagger;
use App\Modules\AI\Services\TextAnalytics;
use App\Modules\Feedback\Authorization\FeedbackPermissions;
use App\Modules\Institution\Models\Department;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * Sentiment and topics across feedback comments and complaints (feedback results viewers).
 *
 * @tags AI
 */
class TextInsightsController extends Controller
{
    public function __construct(private TextAnalytics $analytics) {}

    /**
     * Mood trend by month, by department, top topics, complaint categories, teachers (above the anonymity minimum).
     * Query: `months` 3–12 (default 6), `department_id?`.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(FeedbackPermissions::ResultsView);
        $v = $request->validate(['months' => ['nullable', 'integer', 'min:3', 'max:12'], 'department_id' => ['nullable', 'string', 'size:26']]);
        $department = isset($v['department_id']) ? Department::query()->where('ulid', $v['department_id'])->firstOrFail()->id : null;

        return ApiResponse::data($this->analytics->summary($this->user($request), (int) ($v['months'] ?? 6), $department));
    }

    /**
     * Tag new comments now instead of waiting for the nightly run: one batch per request, so the AI calls stay inside
     * the request's time limit (the nightly run tags the rest).
     */
    public function analyse(Request $request): JsonResponse
    {
        Gate::authorize(FeedbackPermissions::ResultsView);
        $tagged = $this->analytics->analysePending($this->user($request), TextTagger::BATCH);

        return ApiResponse::data(['tagged' => $tagged, 'pending' => $this->analytics->pendingCount()]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
