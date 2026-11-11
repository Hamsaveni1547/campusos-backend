<?php

namespace App\Modules\AI\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\SyllabusUnit;
use App\Modules\AI\Prompts\QuestionWriter;
use App\Modules\AI\Services\AiGateway;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\QuestionBank\Authorization\QuestionBankPermissions as P;
use App\Modules\QuestionBank\Models\Question;
use App\Modules\QuestionBank\Services\QuestionBankService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * AI help in the question bank: draft questions from the syllabus and outcomes, and suggest tags for a question.
 * Only people who may add questions to the course can use it. Nothing is saved until the teacher accepts a draft.
 *
 * @tags AI
 */
class AiQuestionController extends Controller
{
    public function __construct(private AiGateway $ai, private QuestionBankService $bank) {}

    /**
     * Draft questions: `unit?`, `co_code?`, `type`, `marks`, `bloom_level`, `difficulty`, `count` (1–10), `focus?`.
     */
    public function generate(Request $request, string $course, QuestionWriter $writer): JsonResponse
    {
        Gate::authorize(P::QuestionsContribute);
        $model = $this->bank->accessibleCourse($this->user($request), $course);
        $v = $request->validate([
            'unit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'co_code' => ['nullable', 'string', 'max:10'],
            'type' => ['required', Rule::in(Question::TYPES)],
            'marks' => ['required', 'numeric', 'min:0.5', 'max:100'],
            'bloom_level' => ['required', Rule::in(Question::BLOOM_LEVELS)],
            'difficulty' => ['required', Rule::in(Question::DIFFICULTIES)],
            'count' => ['required', 'integer', 'min:1', 'max:10'],
            'focus' => ['nullable', 'string', 'max:300'],
        ]);

        $unit = isset($v['unit']) ? SyllabusUnit::query()->where('course_id', $model->id)->where('number', $v['unit'])->with('topics')->first() : null;
        $outcome = isset($v['co_code']) ? CourseOutcome::query()->where('course_id', $model->id)->where('code', $v['co_code'])->first() : null;

        $reply = $this->ai->run('questions', $this->user($request), fn ($m) => $writer->generate($m, [
            'code' => $model->code, 'title' => $model->title,
            'unit' => $unit === null ? null : ['number' => $unit->number, 'title' => $unit->title, 'topics' => $unit->topics->pluck('title')->take(15)->all()],
            'outcome' => $outcome === null ? null : ['code' => $outcome->code, 'description' => $outcome->description],
            'type' => $v['type'], 'marks' => (float) $v['marks'], 'bloom_level' => $v['bloom_level'], 'difficulty' => $v['difficulty'],
            'count' => (int) $v['count'], 'focus' => $v['focus'] ?? null,
        ]));

        $drafts = collect((array) ($reply->json['questions'] ?? []))
            ->filter(fn ($q): bool => is_array($q) && filled($q['text'] ?? null))
            ->take((int) $v['count'])
            ->map(fn (array $q): array => [
                'unit' => $v['unit'] ?? null,
                'co_code' => $v['co_code'] ?? null,
                'type' => $v['type'],
                'marks' => (float) $v['marks'],
                'bloom_level' => $v['bloom_level'],
                'difficulty' => $v['difficulty'],
                'text' => trim((string) $q['text']),
                'options' => $v['type'] === 'mcq' ? array_values(array_map('strval', array_slice((array) ($q['options'] ?? []), 0, 6))) : null,
                'answer' => filled($q['answer'] ?? null) ? trim((string) $q['answer']) : null,
            ])->values();

        return ApiResponse::data(['questions' => $drafts]);
    }

    /**
     * Suggested unit, CO, Bloom level, difficulty, type and marks for a question's text: `text`.
     */
    public function suggestTags(Request $request, string $course, QuestionWriter $writer): JsonResponse
    {
        Gate::authorize(P::QuestionsContribute);
        $model = $this->bank->accessibleCourse($this->user($request), $course);
        $text = $request->validate(['text' => ['required', 'string', 'min:10', 'max:5000']])['text'];

        $units = SyllabusUnit::query()->where('course_id', $model->id)->orderBy('number')->get(['number', 'title'])->map(fn (SyllabusUnit $u): array => ['number' => $u->number, 'title' => $u->title])->all();
        $outcomes = CourseOutcome::query()->where('course_id', $model->id)->orderBy('code')->get(['code', 'description'])->map(fn (CourseOutcome $o): array => ['code' => $o->code, 'description' => $o->description])->all();

        $json = (array) $this->ai->run('questions', $this->user($request), fn ($m) => $writer->tag($m, $this->label($model), $text, $units, $outcomes))->json;

        $unit = (int) ($json['unit'] ?? 0);
        $co = (string) ($json['co_code'] ?? '');

        return ApiResponse::data([
            'unit' => in_array($unit, array_column($units, 'number'), true) ? $unit : null,
            'co_code' => in_array($co, array_column($outcomes, 'code'), true) ? $co : null,
            'bloom_level' => in_array($json['bloom_level'] ?? null, Question::BLOOM_LEVELS, true) ? $json['bloom_level'] : null,
            'difficulty' => in_array($json['difficulty'] ?? null, Question::DIFFICULTIES, true) ? $json['difficulty'] : null,
            'type' => in_array($json['type'] ?? null, Question::TYPES, true) ? $json['type'] : null,
            'marks' => is_numeric($json['marks'] ?? null) ? max(0.5, min(100, (float) $json['marks'])) : null,
            'reason' => (string) ($json['reason'] ?? ''),
        ]);
    }

    private function label(Course $course): string
    {
        return $course->code.' '.$course->title;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
