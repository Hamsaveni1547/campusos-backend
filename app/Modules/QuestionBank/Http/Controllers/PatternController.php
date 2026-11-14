<?php

namespace App\Modules\QuestionBank\Http\Controllers;

use App\Models\User;
use App\Modules\QuestionBank\Authorization\QuestionBankPermissions as P;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Services\QuestionBankService;
use App\Modules\QuestionBank\Support\PaperPattern;
use App\Modules\QuestionBank\Support\PatternTemplates;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;

/**
 * Paper patterns (the advanced blueprint): sections, numbered questions with any marks, parts a/b/c,
 * and choice rules (any N, either/or, a choice of whole sections). Stored on paper_blueprints.structure.
 *
 * @tags Question bank
 */
class PatternController extends Controller
{
    public function __construct(private QuestionBankService $bank) {}

    /**
     * Ready-made patterns to start from.
     */
    public function templates(Request $request): JsonResponse
    {
        $this->authorizeDesign($request);

        return ApiResponse::list(collect(PatternTemplates::all())->map(fn (array $t, string $key) => ['key' => $key, ...$t, 'summary' => $this->summary(PaperPattern::fromArray($t['structure']))])->values(), fn (array $t) => $t);
    }

    /**
     * Check a pattern while it is being built (nothing is saved): normalised tree, problems, marks and instructions.
     */
    public function check(Request $request): JsonResponse
    {
        $this->authorizeDesign($request);
        $pattern = PaperPattern::fromArray((array) $request->validate(['structure' => ['required', 'array']])['structure']);

        return ApiResponse::data(['structure' => $pattern->toArray(), ...$this->summary($pattern)]);
    }

    /**
     * One pattern (old flat blueprints come back converted).
     */
    public function show(Request $request, PaperBlueprint $blueprint): JsonResponse
    {
        abort_unless($this->user($request)->canAny([P::PapersSet, P::RequestsManage, P::PapersReview, P::QuestionsContribute]), 403);
        $this->bank->accessibleCourse($this->user($request), $blueprint->course->ulid);

        return ApiResponse::data($this->present($blueprint));
    }

    /**
     * Save a new pattern for a course: `name`, `duration_minutes`, `avoid_recent_papers?`, `structure` (or `template` key to copy).
     */
    public function store(Request $request, string $course): JsonResponse
    {
        $this->authorizeDesign($request);
        $model = $this->bank->accessibleCourse($this->user($request), $course);
        $blueprint = new PaperBlueprint(['course_id' => $model->id]);
        $this->fill($blueprint, $request);

        return ApiResponse::data($this->present($blueprint), 201);
    }

    public function update(Request $request, PaperBlueprint $blueprint): JsonResponse
    {
        $this->authorizeDesign($request);
        $this->bank->accessibleCourse($this->user($request), $blueprint->course->ulid);

        if ($blueprint->papers()->whereIn('status', ['approved', 'sealed'])->exists()) {
            throw new BusinessRuleException('Approved or sealed papers use this pattern. Save it as a new pattern instead.', 'PATTERN_IN_USE', 409);
        }

        $this->fill($blueprint, $request);

        return ApiResponse::data($this->present($blueprint));
    }

    private function fill(PaperBlueprint $blueprint, Request $request): void
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:600'],
            'avoid_recent_papers' => ['nullable', 'integer', 'min:0', 'max:20'],
            'template' => ['nullable', Rule::in(array_keys(PatternTemplates::all()))],
            'structure' => ['required_without:template', 'array'],
        ]);
        $template = isset($v['template']) ? PatternTemplates::all()[$v['template']] : null;
        $pattern = PaperPattern::fromArray($v['structure'] ?? $template['structure']);
        $issues = $pattern->issues();

        if ($issues !== []) {
            throw new BusinessRuleException($issues[0]['message'], 'PATTERN_INVALID', 422, ['issues' => $issues]);
        }

        $blueprint->fill([
            'name' => $v['name'],
            'exam_kind' => $pattern->toArray()['exam_kind'],
            'duration_minutes' => $v['duration_minutes'] ?? $template['duration_minutes'] ?? 180,
            'avoid_recent_papers' => $v['avoid_recent_papers'] ?? 2,
            'structure' => $pattern->toArray(),
            'sections' => $pattern->legacySections(),
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PaperBlueprint $blueprint): array
    {
        $pattern = $blueprint->pattern();

        return [
            'id' => $blueprint->ulid,
            'course_id' => $blueprint->course->ulid,
            'name' => $blueprint->name,
            'duration_minutes' => $blueprint->duration_minutes,
            'avoid_recent_papers' => $blueprint->avoid_recent_papers,
            'structure' => $pattern->toArray(),
            'converted' => $blueprint->structure === null,
            ...$this->summary($pattern),
        ];
    }

    /**
     * @return array{issues: list<array{path: string, message: string}>, answerable_marks: float, section_marks: list<float>, printed_marks: float, questions: int, places: int, instructions: list<string>}
     */
    private function summary(PaperPattern $pattern): array
    {
        $tree = $pattern->toArray();

        return [
            'issues' => $pattern->issues(),
            'answerable_marks' => $pattern->answerableMarks(),
            'section_marks' => array_map(fn (int $i) => $pattern->sectionMarks($i), array_keys($tree['sections'])),
            'printed_marks' => $pattern->printedMarks(),
            'questions' => collect($tree['sections'])->sum(fn ($s) => count($s['slots'])),
            'places' => count($pattern->leaves()),
            'instructions' => $pattern->instructions(),
        ];
    }

    private function authorizeDesign(Request $request): void
    {
        abort_unless($this->user($request)->canAny([P::PapersSet, P::RequestsManage]), 403);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
