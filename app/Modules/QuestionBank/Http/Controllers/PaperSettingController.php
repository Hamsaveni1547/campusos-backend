<?php

namespace App\Modules\QuestionBank\Http\Controllers;

use App\Models\User;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Exams\Models\ExamSchedule;
use App\Modules\HR\Models\Employee;
use App\Modules\QuestionBank\Authorization\QuestionBankPermissions as P;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Models\PaperRequest;
use App\Modules\QuestionBank\Models\PaperRequestSetter;
use App\Modules\QuestionBank\Models\Question;
use App\Modules\QuestionBank\Models\QuestionPaper;
use App\Modules\QuestionBank\Services\PaperSettingService;
use App\Modules\QuestionBank\Services\QuestionBankService;
use App\Modules\QuestionBank\Support\PaperComposer;
use App\Shared\Documents\DocumentPdf;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paper-setting requests: invite setters, collect their questions, build and compare candidate papers,
 * choose the final one, and print the paper and answer key.
 *
 * @tags Question bank
 */
class PaperSettingController extends Controller
{
    public function __construct(private PaperSettingService $setting, private QuestionBankService $bank) {}

    /**
     * Requests I manage (`requests`) and requests where I am a setter (`invitations`).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $allowed = $user->can(P::RequestsManage) ? $this->bank->allowedCourseIds($user) : [];
        $managed = $user->can(P::RequestsManage) ? PaperRequest::query()->with(['course', 'setters'])->when($allowed !== null, fn ($q) => $q->whereIn('course_id', $allowed))->latest('id')->limit(50)->get() : collect();
        $mine = PaperRequestSetter::query()->with('request.course')->where('user_id', $user->id)->latest('id')->limit(50)->get();

        return ApiResponse::data([
            'requests' => $managed->map(fn (PaperRequest $r) => [...$this->summary($r), 'setters' => ['total' => $r->setters->count(), 'submitted' => $r->setters->where('status', 'submitted')->count()]])->values(),
            'invitations' => $mine->map(fn (PaperRequestSetter $s) => [...$this->summary($s->request), 'my_status' => $s->status])->values(),
        ]);
    }

    /**
     * Ask setters: `course_id`, `blueprint_id`, `title`, `deadline`, `instructions?`, `min_submissions` (1–10), `setter_ids[]` (employees).
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize(P::RequestsManage);
        $v = $request->validate([
            'course_id' => ['required', 'string', 'size:26'], 'blueprint_id' => ['required', 'string', 'size:26'], 'title' => ['required', 'string', 'max:150'],
            'deadline' => ['required', 'date', 'after_or_equal:today'], 'instructions' => ['nullable', 'string', 'max:2000'], 'min_submissions' => ['required', 'integer', 'min:1', 'max:10'],
            'setter_ids' => ['required', 'array', 'min:1', 'max:10'], 'setter_ids.*' => ['string', 'size:26'],
            'margin' => ['nullable', 'numeric', 'min:1', 'max:3'],
            'exam_schedule_id' => ['nullable', 'string', 'size:26'],
            'exam_title' => ['nullable', 'string', 'max:150'], 'exam_date' => ['nullable', 'date'],
            'starts_at' => ['nullable', 'date_format:H:i'], 'ends_at' => ['nullable', 'date_format:H:i', 'after:starts_at'],
        ]);
        $course = $this->bank->accessibleCourse($this->user($request), $v['course_id']);
        $blueprint = PaperBlueprint::query()->where('ulid', $v['blueprint_id'])->firstOrFail();
        $setters = Employee::query()->with('user')->whereIn('ulid', $v['setter_ids'])->get()->pluck('user')->filter()->values();

        $schedule = isset($v['exam_schedule_id']) ? ExamSchedule::query()->where('ulid', $v['exam_schedule_id'])->firstOrFail() : null;
        $paperRequest = $this->setting->create($course, $blueprint, [
            'title' => $v['title'], 'deadline' => $v['deadline'], 'instructions' => $v['instructions'] ?? null, 'min_submissions' => (int) $v['min_submissions'], 'margin' => (float) ($v['margin'] ?? 1),
            'exam_schedule_id' => $schedule?->id,
            ...($schedule === null ? ['exam_title' => $v['exam_title'] ?? null, 'exam_date' => $v['exam_date'] ?? null, 'starts_at' => $v['starts_at'] ?? null, 'ends_at' => $v['ends_at'] ?? null] : []),
        ], $setters, $this->user($request));

        return $this->show($request, $paperRequest, 201);
    }

    /**
     * The HOD board: setters with status and coverage, coverage of the pooled questions, and candidate papers with their spread.
     */
    public function show(Request $request, PaperRequest $paperRequest, int $status = 200): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $paperRequest->load(['course', 'blueprint', 'setters.user', 'setters.questions', 'papers']);

        return ApiResponse::data([
            ...$this->summary($paperRequest),
            'instructions' => $paperRequest->instructions,
            'min_submissions' => $paperRequest->min_submissions,
            'blueprint' => ['id' => $paperRequest->blueprint->ulid, 'name' => $paperRequest->blueprint->name, 'sections' => $paperRequest->blueprint->sections, 'total_marks' => $paperRequest->blueprint->totalMarks(), 'duration_minutes' => $paperRequest->blueprint->duration_minutes, 'pattern' => (fn ($pt) => ['structure' => $pt->toArray(), 'instructions' => $pt->instructions(), 'answerable_marks' => $pt->answerableMarks()])($paperRequest->blueprint->pattern())],
            'margin' => (float) $paperRequest->margin,
            'demand' => $this->setting->demand($paperRequest),
            'setters' => $paperRequest->setters->map(fn (PaperRequestSetter $s) => [
                'id' => $s->ulid, 'name' => $s->user->name, 'status' => $s->status, 'submitted_at' => $s->submitted_at?->toIso8601String(),
                'questions' => $s->questions->count(), 'coverage' => $this->setting->coverage($paperRequest->blueprint, $s->questions),
                'demand' => (fn ($d) => ['needed' => $d['needed'], 'have' => $d['have'], 'complete' => $d['complete']])($this->setting->demand($paperRequest, $s->questions)),
            ])->values(),
            'pool' => $this->setting->coverage($paperRequest->blueprint, $this->setting->pool($paperRequest)),
            'papers' => $paperRequest->papers->sortBy('set_code')->map(fn (QuestionPaper $p) => ['id' => $p->ulid, 'set_code' => $p->set_code, 'origin' => $p->origin, 'status' => $p->status, 'final' => $p->id === $paperRequest->final_paper_id, 'stats' => $this->setting->stats($p)])->values(),
        ], $status);
    }

    /**
     * Pooled questions (with answers) for picking a paper by hand.
     */
    public function pool(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $setters = $paperRequest->setters()->with('user')->get()->keyBy('id');

        return ApiResponse::list($this->setting->pool($paperRequest)->sortBy(['unit', 'marks']), fn (Question $q) => [...$this->question($q), 'setter' => $setters[$q->paper_request_setter_id]->user->name ?? null]);
    }

    /**
     * Build candidates: `mode` generate (`count` 1–3) | variants (`base_paper_id`, `count` 1–3) | manual (`sections[][]` of question ids).
     */
    public function build(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $v = $request->validate([
            'mode' => ['required', Rule::in(['generate', 'variants', 'manual'])], 'count' => ['nullable', 'integer', 'min:1', 'max:3'], 'source' => ['nullable', Rule::in(['pool', 'bank'])],
            'base_paper_id' => ['required_if:mode,variants', 'nullable', 'string', 'size:26'], 'sections' => ['required_if:mode,manual', 'array'], 'sections.*' => ['array'], 'sections.*.*' => ['string', 'size:26'],
        ]);
        $count = (int) ($v['count'] ?? ($v['mode'] === 'variants' ? 2 : 3));
        $ids = Question::query()->whereIn('ulid', array_merge(...array_values($v['sections'] ?? [[]])))->pluck('id', 'ulid');

        match ($v['mode']) {
            'generate' => $this->setting->generate($paperRequest, $count, $this->user($request), $v['source'] ?? 'pool'),
            'variants' => $this->setting->variants($paperRequest, QuestionPaper::query()->where('ulid', $v['base_paper_id'])->firstOrFail(), $count),
            'manual' => $this->setting->manual($paperRequest, array_map(fn (array $section) => array_map(fn (string $ulid) => (int) ($ids[$ulid] ?? 0), array_values($section)), array_values($v['sections']))),
        };

        return $this->show($request, $paperRequest->refresh(), 201);
    }

    /**
     * The composer: every place of the pattern with its constraints and the question placed there (for `paper`, a
     * draft of this request), plus the questions available from `source` (pool | bank) and which places each fits.
     */
    public function composer(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $v = $request->validate(['paper' => ['nullable', 'string', 'size:26'], 'source' => ['nullable', Rule::in(['pool', 'bank'])]]);
        $paper = isset($v['paper']) ? $paperRequest->papers()->where('ulid', $v['paper'])->firstOrFail() : null;

        return ApiResponse::data($this->composerData($paperRequest, $paper, $paper?->source ?? ($v['source'] ?? 'pool')));
    }

    /**
     * Compose: `paper_id?` (else a new draft), `source` pool | bank, `placements` {place key: question id | null},
     * `locked[]` place keys, `fill` (auto-fill empty places). Returns the composer for the paper, with `short[]`
     * places auto-fill could not fill.
     */
    public function compose(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $v = $request->validate([
            'paper_id' => ['nullable', 'string', 'size:26'], 'source' => ['nullable', Rule::in(['pool', 'bank'])],
            'placements' => ['nullable', 'array'], 'placements.*' => ['nullable', 'string', 'size:26'],
            'locked' => ['nullable', 'array'], 'locked.*' => ['string', 'max:12'], 'fill' => ['boolean'],
        ]);
        $paper = isset($v['paper_id']) ? $paperRequest->papers()->where('ulid', $v['paper_id'])->firstOrFail() : null;
        $ids = Question::query()->whereIn('ulid', array_filter($v['placements'] ?? []))->pluck('id', 'ulid');
        $placements = collect($v['placements'] ?? [])->mapWithKeys(fn (?string $ulid, $key) => [(string) $key => $ulid === null ? null : (int) ($ids[$ulid] ?? 0)])->all();

        $result = $this->setting->compose($paperRequest, $paper, $v['source'] ?? 'pool', $placements, isset($v['locked']) ? array_values($v['locked']) : null, (bool) ($v['fill'] ?? false));

        return ApiResponse::data([...$this->composerData($paperRequest, $result['paper'], $result['paper']->source ?? 'pool'), 'short' => $result['short']], $paper === null ? 201 : 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function composerData(PaperRequest $paperRequest, ?QuestionPaper $paper, string $source): array
    {
        $pattern = $paperRequest->blueprint->pattern();
        $leaves = $pattern->leaves();
        $items = $paper === null ? collect() : $paper->items()->whereNotNull('slot_key')->get()->keyBy('slot_key');
        $questions = $this->setting->source($paperRequest, $source)->merge($paper === null ? [] : Question::query()->whereIn('id', $items->pluck('question_id'))->get())->unique('id')->sortBy(['unit', 'marks']);
        $setters = $paperRequest->setters()->with('user')->get()->keyBy('id');
        $byId = $questions->keyBy('id');

        return [
            'pattern' => ['structure' => $pattern->toArray(), 'instructions' => $pattern->instructions(), 'answerable_marks' => $pattern->answerableMarks()],
            'source' => $source,
            'paper' => $paper === null ? null : ['id' => $paper->ulid, 'set_code' => $paper->set_code, 'origin' => $paper->origin, 'status' => $paper->status, 'stats' => $this->setting->stats($paper), 'empty' => $this->setting->emptyPlaces($paper)],
            'places' => array_map(fn (array $leaf) => [
                ...$leaf,
                'question' => isset($items[$leaf['key']]) ? ($byId[$items[$leaf['key']]->question_id]->ulid ?? null) : null,
                'locked' => (bool) ($items[$leaf['key']]->locked ?? false),
            ], $leaves),
            'questions' => $questions->map(fn (Question $q) => [
                ...$this->question($q), 'setter' => $setters[$q->paper_request_setter_id]->user->name ?? null,
                'fits' => array_values(array_column(array_filter($leaves, fn (array $leaf) => PaperComposer::fits($this->setting->row($q), $leaf['marks'], $leaf['constraints'])), 'key')),
            ])->values()->all(),
        ];
    }

    /**
     * A candidate paper's content with answers (not for sealed papers).
     */
    public function paper(Request $request, PaperRequest $paperRequest, QuestionPaper $paper): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        abort_unless($paper->paper_request_id === $paperRequest->id, 404);

        return ApiResponse::data(['id' => $paper->ulid, 'set_code' => $paper->set_code, 'origin' => $paper->origin, 'status' => $paper->status, 'sections' => $sections = $this->bank->preview($paper), 'layout' => $this->bank->layout($paper, $sections, true), 'stats' => $this->setting->stats($paper)]);
    }

    /**
     * Choose the final paper: `paper_id`. It goes to the exam cell for review and sealing.
     */
    public function finalise(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);
        $paper = QuestionPaper::query()->where('ulid', $request->validate(['paper_id' => ['required', 'string', 'size:26']])['paper_id'])->firstOrFail();
        $this->setting->finalise($paperRequest, $paper, $this->user($request));

        return $this->show($request, $paperRequest->refresh());
    }

    /**
     * Remind setters who have not submitted yet.
     */
    public function remind(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->authorizeManage($request, $paperRequest);

        return ApiResponse::data(['reminded' => $this->setting->remind($paperRequest)]);
    }

    // ----- setter -----------------------------------------------------------

    /**
     * My part as a setter: the blueprint, my questions and how they cover it.
     */
    public function mine(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $setter = $this->setter($request, $paperRequest);
        $paperRequest->load('course.units', 'blueprint');
        $questions = $setter->questions()->orderBy('unit')->orderBy('marks')->get();

        return ApiResponse::data([
            ...$this->summary($paperRequest),
            'instructions' => $paperRequest->instructions,
            'my_status' => $setter->status,
            'blueprint' => ['name' => $paperRequest->blueprint->name, 'sections' => $paperRequest->blueprint->sections, 'total_marks' => $paperRequest->blueprint->totalMarks(), 'duration_minutes' => $paperRequest->blueprint->duration_minutes, 'pattern' => (fn ($pt) => ['structure' => $pt->toArray(), 'instructions' => $pt->instructions(), 'answerable_marks' => $pt->answerableMarks()])($paperRequest->blueprint->pattern())],
            'demand' => $this->setting->demand($paperRequest, $questions),
            'questions' => $questions->map(fn (Question $q) => $this->question($q))->values(),
            'coverage' => $this->setting->coverage($paperRequest->blueprint, $questions),
            'units' => $paperRequest->course->units->sortBy('number')->map(fn ($u): array => ['number' => $u->number, 'title' => $u->title])->values(),
            'outcomes' => CourseOutcome::query()->where('course_id', $paperRequest->course_id)->orderBy('code')->get()->map(fn (CourseOutcome $o): array => ['code' => $o->code, 'description' => $o->description])->values(),
        ]);
    }

    public function storeQuestion(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->setting->saveQuestion($this->setter($request, $paperRequest), $this->validatedQuestion($request), $this->user($request));

        return $this->mine($request, $paperRequest);
    }

    public function updateQuestion(Request $request, PaperRequest $paperRequest, Question $question): JsonResponse
    {
        $this->setting->saveQuestion($this->setter($request, $paperRequest), $this->validatedQuestion($request), $this->user($request), $question);

        return $this->mine($request, $paperRequest);
    }

    public function destroyQuestion(Request $request, PaperRequest $paperRequest, Question $question): JsonResponse
    {
        $this->setting->deleteQuestion($this->setter($request, $paperRequest), $question);

        return $this->mine($request, $paperRequest);
    }

    public function submit(Request $request, PaperRequest $paperRequest): JsonResponse
    {
        $this->setting->submit($this->setter($request, $paperRequest));

        return $this->mine($request, $paperRequest);
    }

    // ----- printing ---------------------------------------------------------

    /**
     * Question paper PDF. A sealed paper prints only inside its release window; every print is logged.
     */
    public function printPaper(Request $request, QuestionPaper $paper, DocumentPdf $pdf): Response
    {
        $user = $this->user($request);
        $content = $this->bank->content($paper, $user, $request->ip());
        $this->bank->logPrint($paper, $user, $request->ip());

        return $this->pdf($pdf, $paper, $content['sections'], false);
    }

    /**
     * Answer key PDF (scheme of evaluation). Sealed papers: from the release window on.
     */
    public function printAnswerKey(Request $request, QuestionPaper $paper, DocumentPdf $pdf): Response
    {
        $sections = $this->bank->answerKey($paper, $this->user($request), $request->ip());

        return $this->pdf($pdf, $paper, $sections, true);
    }

    // ----- helpers ----------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $sections
     */
    private function pdf(DocumentPdf $pdf, QuestionPaper $paper, array $sections, bool $answers): Response
    {
        $paper->loadMissing('course', 'blueprint', 'schedule.cycle');
        $kind = $answers ? 'Answer key' : 'Question paper';
        $title = $kind.' — '.$paper->course->code.' '.$paper->course->title;

        return $pdf->download($answers ? 'answer_key' : 'question_paper', $paper->ulid, $title, 'Set '.$paper->set_code, 'pdf.question-paper',
            ['paper' => $paper, 'layout' => $this->bank->layout($paper, $sections, $answers, withLogo: true)],
            ['Course' => $paper->course->code, 'Set' => $paper->set_code, 'Total marks' => $paper->blueprint->totalMarks()],
            strtolower(($answers ? 'answer-key-' : 'question-paper-').$paper->course->code.'-'.$paper->set_code));
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(PaperRequest $r): array
    {
        return ['id' => $r->ulid, 'title' => $r->title, 'course' => ['id' => $r->course->ulid, 'code' => $r->course->code, 'title' => $r->course->title], 'deadline' => $r->deadline->toDateString(), 'exam' => $r->exam(), 'status' => $r->status, 'overdue' => $r->status === 'open' && $r->deadline->isPast() && ! $r->deadline->isToday()];
    }

    /**
     * @return array<string, mixed>
     */
    private function question(Question $q): array
    {
        return ['id' => $q->ulid, 'unit' => $q->unit, 'type' => $q->type, 'marks' => (float) $q->marks, 'co_code' => $q->co_code, 'bloom_level' => $q->bloom_level, 'difficulty' => $q->difficulty, 'weightage' => $q->weightage, ...$this->bank->body($q)];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedQuestion(Request $request): array
    {
        return $request->validate([
            'unit' => ['required', 'integer', 'min:1', 'max:20'], 'type' => ['required', Rule::in(Question::TYPES)], 'marks' => ['required', 'numeric', 'min:0.5', 'max:100'],
            'co_code' => ['nullable', 'string', 'max:10'], 'bloom_level' => ['nullable', Rule::in(Question::BLOOM_LEVELS)], 'difficulty' => ['required', Rule::in(Question::DIFFICULTIES)],
            'weightage' => ['nullable', 'integer', 'min:1', 'max:5'], 'text' => ['required', 'string', 'max:10000'], 'options' => ['nullable', 'array', 'max:6'], 'options.*' => ['nullable', 'string', 'max:1000'], 'answer' => ['nullable', 'string', 'max:5000'],
        ]);
    }

    private function authorizeManage(Request $request, PaperRequest $paperRequest): void
    {
        Gate::authorize(P::RequestsManage);
        $allowed = $this->bank->allowedCourseIds($this->user($request));
        abort_if($allowed !== null && ! in_array($paperRequest->course_id, $allowed, true), 403);
    }

    private function setter(Request $request, PaperRequest $paperRequest): PaperRequestSetter
    {
        return PaperRequestSetter::query()->with('request.course')->where('paper_request_id', $paperRequest->id)->where('user_id', $this->user($request)->id)->first()
            ?? throw new BusinessRuleException('You are not a setter for this paper.', 'NOT_A_SETTER', 403);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
