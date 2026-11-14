<?php

namespace App\Modules\Mentoring\Http\Controllers;

use App\Models\User;
use App\Modules\AI\Prompts\RiskAdvisor;
use App\Modules\AI\Services\AiGateway;
use App\Modules\Learning\Services\LearningProfile;
use App\Modules\Mentoring\Authorization\MentoringPermissions as P;
use App\Modules\Mentoring\Models\StudentConcern;
use App\Modules\Mentoring\Models\StudentRisk;
use App\Modules\Mentoring\Services\MentoringService;
use App\Modules\Mentoring\Services\RiskScorer;
use App\Modules\Students\Models\Student;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * At-risk scoring on demand, an AI explanation of the at-risk list, and an AI action plan for one mentee.
 *
 * @tags Mentoring
 */
class RiskController extends Controller
{
    /** Reason kinds, matched by the start of each plain-language reason. */
    private const KINDS = ['Attendance' => 'Low attendance', 'Internal marks' => 'Low internal marks', 'backlog' => 'Backlogs', 'CGPA' => 'Low CGPA', 'Fees' => 'Fees overdue', 'open concern' => 'Open concerns'];

    public function __construct(private AiGateway $ai, private RiskAdvisor $advisor) {}

    /**
     * Recompute scores now for the students I can see (same filters as the at-risk list).
     */
    public function refresh(Request $request, MentoringController $mentoring, RiskScorer $scorer): JsonResponse
    {
        Gate::authorize(P::ReportsView);

        return ApiResponse::data(['scored' => $scorer->refresh($mentoring->riskScope($request)->get())]);
    }

    /**
     * Counts by level and reason, by section, plus an AI summary with department actions: `language` en|kn.
     */
    public function insights(Request $request, MentoringController $mentoring): JsonResponse
    {
        Gate::authorize(P::ReportsView);
        $language = $request->validate(['language' => ['nullable', Rule::in(['en', 'kn'])]])['language'] ?? 'en';
        $students = $mentoring->riskScope($request)->get()->keyBy('id');
        $risks = StudentRisk::query()->whereIn('student_id', $students->keys())->get();

        if ($risks->isEmpty()) {
            throw new BusinessRuleException('Scores are not ready yet. Refresh the list first.', 'NO_SCORES', 422);
        }

        $counts = ['high' => $risks->where('level', 'high')->count(), 'medium' => $risks->where('level', 'medium')->count(), 'low' => $risks->where('level', 'low')->count(), 'total' => $risks->count()];
        $reasons = collect(self::KINDS)->mapWithKeys(fn (string $label, string $prefix) => [$label => $risks->where('score', '>', 0)->filter(fn (StudentRisk $r) => collect($r->reasons)->contains(fn (string $x) => str_contains($x, $prefix)))->count()])
            ->filter()->sortDesc()->all();
        $sections = $risks->groupBy(fn (StudentRisk $r) => $students[$r->student_id]->section === null ? '—' : $students[$r->student_id]->section->batch->name.' '.$students[$r->student_id]->section->name)
            ->map(fn ($set, string $name) => ['section' => $name, 'high' => $set->where('level', 'high')->count(), 'medium' => $set->where('level', 'medium')->count()])
            ->sortByDesc('high')->values()->all();

        $key = 'risk-insights:'.$this->user($request)->id.':'.$language.':'.md5((string) json_encode([$counts, $reasons, $sections]));
        $answer = Cache::get($key) ?? tap(
            (array) $this->ai->run('mentoring', $this->user($request), fn ($m) => $this->advisor->explain($m, $counts, $reasons, $sections, $language))->json,
            fn (array $a) => Cache::put($key, $a, now()->addHours(6)),
        );

        return ApiResponse::data([
            'counts' => $counts, 'reasons' => $reasons, 'sections' => $sections,
            'summary' => (string) ($answer['summary'] ?? ''), 'actions' => array_values(array_map('strval', (array) ($answer['actions'] ?? []))),
        ]);
    }

    /**
     * AI four-week action plan for a mentee (mentor, counsellor or reports viewer): `language` en|kn.
     */
    public function actionPlan(Request $request, Student $student, MentoringService $mentoring, RiskScorer $scorer, LearningProfile $learning): JsonResponse
    {
        abort_unless($mentoring->canSee($this->user($request), $student), 403);
        $language = $request->validate(['language' => ['nullable', Rule::in(['en', 'kn'])]])['language'] ?? 'en';

        $risk = StudentRisk::query()->where('student_id', $student->id)->first();
        if ($risk === null) {
            $scorer->refresh(collect([$student]));
            $risk = StudentRisk::query()->where('student_id', $student->id)->firstOrFail();
        }

        $weak = collect($learning->for($student)['weak_outcomes'])->map(fn (array $o) => $o['course'].' '.$o['code'].' ('.$o['description'].')')->take(8)->all();
        $concerns = StudentConcern::query()->where('student_id', $student->id)->where('status', 'open')->pluck('category')->unique()->values()->all();

        $plan = (array) $this->ai->run('mentoring', $this->user($request), fn ($m) => $this->advisor->actionPlan($m, $risk->present(), $weak, $concerns, $language))->json;
        $list = fn (string $key) => array_values(array_map('strval', (array) ($plan[$key] ?? [])));

        return ApiResponse::data([
            'risk' => $risk->present(),
            'summary' => (string) ($plan['summary'] ?? ''),
            'goals' => $list('goals'),
            'weekly' => $list('weekly'),
            'talking_points' => $list('talking_points'),
            'involve' => (string) ($plan['involve'] ?? ''),
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
