<?php

namespace App\Modules\QuestionBank\Services;

use App\Models\User;
use App\Modules\Academics\Models\Course;
use App\Modules\Exams\Models\ExamSchedule;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Models\PaperRequest;
use App\Modules\QuestionBank\Models\PaperRequestSetter;
use App\Modules\QuestionBank\Models\Question;
use App\Modules\QuestionBank\Models\QuestionPaper;
use App\Modules\QuestionBank\Models\QuestionPaperItem;
use App\Modules\QuestionBank\Notifications\PaperSettingNotification;
use App\Modules\QuestionBank\Notifications\PaperSettingUpdateNotification;
use App\Modules\QuestionBank\Support\PaperComposer;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Paper setting the university way: the HOD or exam cell asks selected faculty (setters) to submit questions
 * unit-wise for a blueprint; once enough setters have submitted, candidate papers are built from the pooled
 * questions (by algorithm, by hand, or as equivalent variants of one paper), compared, and one is chosen
 * and sent into the usual review → seal → timed release flow.
 */
class PaperSettingService
{
    public function __construct(private QuestionBankService $bank) {}

    // ----- request ----------------------------------------------------------

    /**
     * @param  array{title: string, deadline: string, instructions?: string|null, min_submissions: int}  $data
     * @param  Collection<int, User>  $setters
     */
    public function create(Course $course, PaperBlueprint $blueprint, array $data, Collection $setters, User $by): PaperRequest
    {
        if ($blueprint->course_id !== $course->id) {
            throw new BusinessRuleException('That blueprint belongs to another course.', 'BLUEPRINT_MISMATCH', 422);
        }

        if ($data['min_submissions'] > $setters->count()) {
            throw new BusinessRuleException('Ask at least as many setters as the submissions you need.', 'TOO_FEW_SETTERS', 422);
        }

        if ($blueprint->pattern()->issues() !== []) {
            throw new BusinessRuleException('Fix the paper pattern first: '.$blueprint->pattern()->issues()[0]['message'], 'PATTERN_INVALID', 422);
        }

        if (isset($data['exam_schedule_id'])) {
            $schedule = ExamSchedule::query()->findOrFail($data['exam_schedule_id']);

            if ($schedule->course_id !== $course->id) {
                throw new BusinessRuleException('That exam is for another course.', 'SCHEDULE_MISMATCH', 422);
            }
        } elseif (blank($data['exam_title'] ?? null) || blank($data['exam_date'] ?? null) || blank($data['starts_at'] ?? null) || blank($data['ends_at'] ?? null)) {
            throw new BusinessRuleException('Choose the exam from the timetable, or give the test name, date and time.', 'EXAM_REQUIRED', 422);
        }

        $request = DB::transaction(function () use ($course, $blueprint, $data, $setters): PaperRequest {
            $request = PaperRequest::query()->create([...$data, 'course_id' => $course->id, 'paper_blueprint_id' => $blueprint->id]);

            foreach ($setters as $setter) {
                PaperRequestSetter::query()->create(['paper_request_id' => $request->id, 'user_id' => $setter->id]);
            }

            return $request;
        });

        Notification::send($setters, new PaperSettingNotification([
            'title' => $request->title, 'course' => $course->code.' '.$course->title, 'deadline' => $request->deadline->format('d M Y'), 'by' => $by->name,
        ], '/paper-setting/'.$request->ulid.'/mine', 'Set questions'));

        return $request;
    }

    // ----- setter -----------------------------------------------------------

    /**
     * A setter's question: kept out of the open bank (status "submission") until the paper is final.
     *
     * @param  array<string, mixed>  $data  question fields + weightage
     */
    public function saveQuestion(PaperRequestSetter $setter, array $data, User $user, ?Question $question = null): Question
    {
        $this->assertEditable($setter);
        abort_if($question !== null && $question->paper_request_setter_id !== $setter->id, 404);

        $saved = $this->bank->saveQuestion($setter->request->course, $data, $user, $question);
        $saved->forceFill(['status' => 'submission', 'paper_request_setter_id' => $setter->id, 'weightage' => $data['weightage'] ?? null])->save();

        if ($setter->status === 'invited') {
            $setter->forceFill(['status' => 'in_progress'])->save();
        }

        return $saved;
    }

    public function deleteQuestion(PaperRequestSetter $setter, Question $question): void
    {
        $this->assertEditable($setter);
        abort_unless($question->paper_request_setter_id === $setter->id, 404);
        $question->delete();
    }

    public function submit(PaperRequestSetter $setter): void
    {
        $this->assertEditable($setter);

        if (! $setter->questions()->exists()) {
            throw new BusinessRuleException('Add your questions before submitting.', 'NO_QUESTIONS', 422);
        }

        $setter->forceFill(['status' => 'submitted', 'submitted_at' => now()])->save();

        $request = $setter->request;
        $owner = User::query()->find($request->created_by);

        if ($owner !== null) {
            $done = $request->setters()->where('status', 'submitted')->count();
            $owner->notify(new PaperSettingUpdateNotification([
                'title' => $request->title, 'course' => $request->course->code,
                'message' => $setter->user->name." submitted questions for \"{$request->title}\" ({$done} of {$request->setters()->count()} setters done; {$request->min_submissions} needed to build the paper).",
            ], '/paper-setting/'.$request->ulid, 'Open board'));
        }
    }

    /**
     * Remind setters who have not submitted. Returns how many were reminded.
     */
    public function remind(PaperRequest $request): int
    {
        $pending = $request->setters()->with('user')->where('status', '!=', 'submitted')->get();
        $days = (int) today()->diffInDays($request->deadline, false);

        Notification::send($pending->pluck('user'), new PaperSettingUpdateNotification([
            'title' => $request->title, 'course' => $request->course->code,
            'message' => 'Reminder: please submit your questions for "'.$request->title.'" '.($days > 0 ? "within {$days} day(s)" : ($days === 0 ? 'today' : 'as soon as possible (the deadline has passed)')).'.',
        ], '/paper-setting/'.$request->ulid.'/mine', 'Set questions'));

        return $pending->count();
    }

    // ----- demand -----------------------------------------------------------

    /**
     * What each setter is asked for, from the pattern: one row per kind of place (same marks and constraints) with
     * how many questions are needed (places × margin, rounded up) and how many of the given questions fit it.
     * A question counts once, towards the most specific row it fits.
     *
     * @param  Collection<int, Question>|null  $questions
     * @return array{rows: list<array{marks: float, type: string|null, units: list<int>, cos: list<string>, bloom: list<string>, difficulty: string|null, places: int, needed: int, have: int}>, needed: int, have: int, complete: bool}
     */
    public function demand(PaperRequest $request, ?Collection $questions = null): array
    {
        $rows = collect($request->blueprint->pattern()->leaves())
            ->groupBy(fn (array $leaf) => json_encode([$leaf['marks'], $leaf['constraints']]))
            ->map(fn (Collection $leaves) => [
                'marks' => (float) $leaves->first()['marks'], ...$leaves->first()['constraints'],
                'places' => $leaves->count(), 'needed' => (int) ceil($leaves->count() * (float) $request->margin), 'have' => 0,
            ])
            ->sortByDesc(fn (array $r) => count($r['units']) + count($r['cos']) + count($r['bloom']) + ($r['difficulty'] ? 1 : 0) + ($r['type'] ? 1 : 0))
            ->values()->all();

        foreach ($questions ?? [] as $q) {
            foreach ($rows as $i => $row) {
                if ($rows[$i]['have'] < $row['needed'] && $this->fits($q, $row)) {
                    $rows[$i]['have']++;

                    break;
                }
            }
        }

        $needed = array_sum(array_column($rows, 'needed'));
        $have = array_sum(array_column($rows, 'have'));

        return ['rows' => $rows, 'needed' => $needed, 'have' => $have, 'complete' => $have >= $needed];
    }

    /**
     * @param  array<string, mixed>  $c  marks + constraints
     */
    public function fits(Question $q, array $c): bool
    {
        return abs((float) $q->marks - (float) $c['marks']) < 0.001
            && ($c['type'] === null || $q->type === $c['type'])
            && ($c['units'] === [] || in_array($q->unit, $c['units'], true))
            && ($c['cos'] === [] || in_array($q->co_code, $c['cos'], true))
            && ($c['bloom'] === [] || in_array($q->bloom_level, $c['bloom'], true))
            && ($c['difficulty'] === null || $q->difficulty === $c['difficulty']);
    }

    /**
     * How a set of questions covers the blueprint: per section needed vs available, units, outcomes and marks.
     *
     * @param  Collection<int, Question>  $questions
     * @return array{sections: list<array{name: string, needed: int, available: int, ok: bool}>, units: array<int|string, int>, outcomes: array<string, int>, marks: float, ready: bool}
     */
    public function coverage(PaperBlueprint $blueprint, Collection $questions): array
    {
        $sections = collect($blueprint->sections)->map(function (array $s) use ($questions): array {
            $available = $questions->filter(fn (Question $q) => $this->matches($q, $s))->count();

            return ['name' => $s['name'], 'needed' => (int) $s['count'], 'available' => $available, 'ok' => $available >= (int) $s['count']];
        })->values()->all();

        return [
            'sections' => $sections,
            'units' => $questions->countBy(fn (Question $q) => $q->unit ?? '—')->sortKeys()->all(),
            'outcomes' => $questions->countBy(fn (Question $q) => $q->co_code ?? '—')->sortKeys()->all(),
            'marks' => (float) $questions->sum('marks'),
            'ready' => collect($sections)->every(fn (array $s) => $s['ok']),
        ];
    }

    // ----- building ---------------------------------------------------------

    /**
     * Pooled questions of setters who have submitted.
     *
     * @return Collection<int, Question>
     */
    public function pool(PaperRequest $request): Collection
    {
        return Question::query()->whereIn('paper_request_setter_id', $request->setters()->where('status', 'submitted')->select('id'))->get();
    }

    /**
     * Questions the composer may use: the setters' pool, or the whole course bank (active questions).
     *
     * @return Collection<int, Question>
     */
    public function source(PaperRequest $request, string $source): Collection
    {
        return $source === 'bank'
            ? Question::query()->where('course_id', $request->course_id)->where('status', 'active')->get()
            : $this->pool($request);
    }

    /**
     * Build `count` candidate papers slot by slot, with no question repeated across them.
     *
     * @return Collection<int, QuestionPaper>
     */
    public function generate(PaperRequest $request, int $count, User $user, string $source = 'pool'): Collection
    {
        $this->assertComposable($request, $source);
        $questions = $this->source($request, $source);

        return DB::transaction(function () use ($request, $count, $questions, $source): Collection {
            $taken = [];
            $papers = collect();

            for ($i = 0; $i < $count; $i++) {
                $seed = random_int(1, 2_000_000_000);
                $placed = $this->fillOrFail($request, $questions, [], $taken, [], $seed);
                $papers->push($this->savePaper($request, null, $placed, [], 'generated', $source, $seed));
                $taken = [...$taken, ...array_values($placed)];
            }

            return $papers;
        });
    }

    /**
     * Equivalent samples of one paper: every place gets a different question with the same unit and CO where the
     * questions allow; locked places stay the same.
     *
     * @return Collection<int, QuestionPaper>
     */
    public function variants(PaperRequest $request, QuestionPaper $base, int $count): Collection
    {
        abort_unless($base->paper_request_id === $request->id, 404);
        $source = $base->source ?? 'pool';
        $this->assertComposable($request, $source);
        $questions = $this->source($request, $source);
        $items = $base->items()->with('question')->whereNotNull('slot_key')->get();

        if ($items->isEmpty()) {
            throw new BusinessRuleException('Compose this paper on the pattern first.', 'NOT_COMPOSED', 422);
        }

        $locked = $items->where('locked', true)->mapWithKeys(fn (QuestionPaperItem $i) => [$i->slot_key => $i->question_id])->all();
        $targets = $items->mapWithKeys(fn (QuestionPaperItem $i) => [$i->slot_key => ['unit' => $i->question->unit, 'co' => $i->question->co_code]])->all();
        $taken = $items->where('locked', false)->pluck('question_id')->all();

        return DB::transaction(function () use ($request, $count, $questions, $locked, $targets, $taken, $source): Collection {
            $papers = collect();

            for ($i = 0; $i < $count; $i++) {
                $seed = random_int(1, 2_000_000_000);
                $placed = $this->fillOrFail($request, $questions, $locked, $taken, $targets, $seed);
                $papers->push($this->savePaper($request, null, $placed, array_keys($locked), 'variant', $source, $seed));
                $taken = [...$taken, ...array_values(array_diff_key($placed, $locked))];
            }

            return $papers;
        });
    }

    /**
     * Compose a paper on the pattern: place questions in chosen places (`placements` key => question id, null to
     * clear), lock places, and optionally auto-fill the rest. Creates a new draft or updates `paper`.
     *
     * @param  array<string, int|null>  $placements
     * @param  list<string>|null  $locked  null keeps the current locks
     * @return array{paper: QuestionPaper, short: list<string>}
     */
    public function compose(PaperRequest $request, ?QuestionPaper $paper, string $source, array $placements, ?array $locked, bool $fill): array
    {
        $this->assertComposable($request, $source);

        if ($paper !== null) {
            abort_unless($paper->paper_request_id === $request->id, 404);

            if ($paper->status !== 'draft') {
                throw new BusinessRuleException('This paper is already sent for review.', 'INVALID_STATUS', 409);
            }

            $source = $paper->source ?? $source;
        }

        $leaves = collect($request->blueprint->pattern()->leaves())->keyBy('key');
        $questions = $this->source($request, $source)->keyBy('id');
        $current = $paper === null ? [] : $paper->items()->whereNotNull('slot_key')->pluck('question_id', 'slot_key')->all();
        $placed = array_filter(array_replace($current, $placements), fn ($id) => $id !== null);

        foreach ($placed as $key => $id) {
            if (! $leaves->has($key)) {
                throw new BusinessRuleException("There is no place \"{$key}\" in this pattern.", 'SLOT_UNKNOWN', 422, ['slot' => $key]);
            }

            if (! isset($questions[$id]) || ! PaperComposer::fits($this->row($questions[$id]), $leaves[$key]['marks'], $leaves[$key]['constraints'])) {
                throw new BusinessRuleException("That question does not fit Q{$key}.", 'QUESTION_MISMATCH', 422, ['slot' => $key]);
            }
        }

        if (count(array_unique($placed)) !== count($placed)) {
            throw new BusinessRuleException('A question is used twice.', 'DUPLICATE_PICK', 422);
        }

        $short = [];

        if ($fill) {
            $seed = random_int(1, 2_000_000_000);
            $result = PaperComposer::fill($leaves->values()->all(), $questions->map(fn (Question $q) => $this->row($q))->values()->all(), $placed, [], [], $seed);
            [$placed, $short] = [$result['placed'], $result['short']];
        }

        $locked ??= $paper === null ? [] : $paper->items()->where('locked', true)->pluck('slot_key')->all();
        $locked = array_values(array_intersect(array_map('strval', $locked), array_map('strval', array_keys($placed))));

        return ['paper' => $this->savePaper($request, $paper, $placed, $locked, $paper?->origin ?? 'manual', $source, $paper?->seed ?? 0), 'short' => $short];
    }

    /**
     * Places still empty in a composed paper.
     *
     * @return list<string>
     */
    public function emptyPlaces(QuestionPaper $paper): array
    {
        $filled = $paper->items()->whereNotNull('slot_key')->pluck('slot_key')->all();

        return array_values(array_diff(array_column($paper->blueprint->pattern()->leaves(), 'key'), $filled));
    }

    /**
     * @param  Collection<int, Question>  $questions
     * @param  array<string, int>  $fixed
     * @param  list<int>  $exclude
     * @param  array<string, array{unit: int|null, co: string|null}>  $targets
     * @return array<string, int>
     */
    private function fillOrFail(PaperRequest $request, Collection $questions, array $fixed, array $exclude, array $targets, int $seed): array
    {
        $result = PaperComposer::fill($request->blueprint->pattern()->leaves(), $questions->map(fn (Question $q) => $this->row($q))->values()->all(), $fixed, $exclude, $targets, $seed);

        if ($result['short'] !== []) {
            $key = $result['short'][0];

            throw new BusinessRuleException("Not enough questions for Q{$key}. Ask setters for more, use the whole bank, or place one by hand.", 'NOT_ENOUGH_QUESTIONS', 422, ['slot' => $key, 'slots' => $result['short']]);
        }

        return $result['placed'];
    }

    /**
     * @return array{id: int, marks: float, type: string, unit: int|null, co: string|null, bloom: string|null, difficulty: string, weightage: int|null}
     */
    public function row(Question $q): array
    {
        return ['id' => $q->id, 'marks' => (float) $q->marks, 'type' => $q->type, 'unit' => $q->unit, 'co' => $q->co_code, 'bloom' => $q->bloom_level, 'difficulty' => $q->difficulty, 'weightage' => $q->weightage];
    }

    /**
     * @param  array<string, int>  $placed  place key => question id
     * @param  list<string>  $locked
     */
    private function savePaper(PaperRequest $request, ?QuestionPaper $paper, array $placed, array $locked, string $origin, string $source, int $seed): QuestionPaper
    {
        return DB::transaction(function () use ($request, $paper, $placed, $locked, $origin, $source, $seed): QuestionPaper {
            $paper ??= $this->createPaper($request, [], $origin, $seed);
            $paper->forceFill(['source' => $source])->save();
            $paper->items()->delete();
            $legacy = $request->blueprint->pattern()->legacyIndex();
            $order = array_flip(array_keys($legacy));

            foreach ($placed as $key => $id) {
                QuestionPaperItem::query()->create(['question_paper_id' => $paper->id, 'question_id' => $id, 'section' => $legacy[$key] ?? 0, 'position' => ($order[$key] ?? 0) + 1, 'slot_key' => (string) $key, 'locked' => in_array((string) $key, $locked, true)]);
            }

            return $paper;
        });
    }

    private function assertComposable(PaperRequest $request, string $source): void
    {
        if ($source === 'pool') {
            $this->assertBuildable($request);
        } elseif ($request->status !== 'open') {
            throw new BusinessRuleException('This request is already decided.', 'INVALID_STATUS', 409);
        }
    }

    /**
     * A paper picked by hand: `sections[]` of question ids in blueprint order.
     *
     * @param  list<list<int>>  $sections
     */
    public function manual(PaperRequest $request, array $sections): QuestionPaper
    {
        $this->assertBuildable($request);
        $pool = $this->pool($request)->keyBy('id');

        foreach ($request->blueprint->sections as $index => $section) {
            $ids = $sections[$index] ?? [];

            if (count($ids) !== (int) $section['count']) {
                throw new BusinessRuleException('"'.$section['name'].'" needs exactly '.$section['count'].' questions.', 'SECTION_COUNT', 422, ['section' => $section['name']]);
            }

            foreach ($ids as $id) {
                if (! isset($pool[$id]) || ! $this->matches($pool[$id], $section)) {
                    throw new BusinessRuleException('A question in "'.$section['name'].'" does not fit that section.', 'QUESTION_MISMATCH', 422, ['section' => $section['name']]);
                }
            }
        }

        if (count(array_unique(array_merge(...array_values($sections)))) !== count(array_merge(...array_values($sections)))) {
            throw new BusinessRuleException('A question is used twice.', 'DUPLICATE_PICK', 422);
        }

        return $this->createPaper($request, array_values($sections), 'manual', 0);
    }

    /**
     * Spread of a candidate paper for side-by-side comparison.
     *
     * @return array<string, mixed>
     */
    public function stats(QuestionPaper $paper): array
    {
        $questions = $paper->items()->with('question')->get()->pluck('question');

        return [
            'marks' => (float) $questions->sum('marks'),
            'units' => $questions->groupBy(fn (Question $q) => $q->unit ?? '—')->map(fn ($set) => (float) $set->sum('marks'))->sortKeys()->all(),
            'outcomes' => $questions->groupBy(fn (Question $q) => $q->co_code ?? '—')->map(fn ($set) => (float) $set->sum('marks'))->sortKeys()->all(),
            'bloom' => $questions->countBy(fn (Question $q) => $q->bloom_level ?? '—')->all(),
            'difficulty' => $questions->countBy('difficulty')->all(),
            'weightage' => $questions->whereNotNull('weightage')->isEmpty() ? null : round((float) $questions->whereNotNull('weightage')->avg('weightage'), 1),
            'setters' => $questions->pluck('paper_request_setter_id')->filter()->unique()->count(),
        ];
    }

    /**
     * Choose the final paper: other candidates are removed, its questions join the bank, and it goes for review.
     */
    public function finalise(PaperRequest $request, QuestionPaper $paper, User $user): void
    {
        abort_unless($paper->paper_request_id === $request->id, 404);

        if ($request->status !== 'open' || $paper->status !== 'draft') {
            throw new BusinessRuleException('This request is already decided.', 'INVALID_STATUS', 409);
        }

        if ($paper->items()->whereNotNull('slot_key')->exists() && ($empty = $this->emptyPlaces($paper)) !== []) {
            throw new BusinessRuleException('Fill every place first: Q'.implode(', Q', $empty).' empty.', 'PAPER_INCOMPLETE', 422, ['slots' => $empty]);
        }

        DB::transaction(function () use ($request, $paper, $user): void {
            $request->papers()->whereKeyNot($paper->id)->where('status', 'draft')->each(function (QuestionPaper $other): void {
                $other->items()->delete();
                $other->delete();
            });
            Question::query()->whereIn('id', $paper->items()->select('question_id'))->update(['status' => 'active']);
            $request->forceFill(['status' => 'finalised', 'final_paper_id' => $paper->id])->save();
            $this->bank->submit($paper, $user);
        });

        $this->bank->askForReview($paper->refresh(), $user);
    }

    // ----- internals --------------------------------------------------------

    /**
     * @param  list<list<int>>  $sections
     */
    private function createPaper(PaperRequest $request, array $sections, string $origin, int $seed): QuestionPaper
    {
        return DB::transaction(function () use ($request, $sections, $origin, $seed): QuestionPaper {
            $used = QuestionPaper::query()->where('paper_blueprint_id', $request->paper_blueprint_id)->pluck('set_code')->all();
            $code = array_values(array_diff(range('A', 'Z'), $used))[0] ?? throw new BusinessRuleException('Too many papers for this blueprint.', 'TOO_MANY_SETS', 422);
            $paper = QuestionPaper::query()->create([
                'paper_blueprint_id' => $request->paper_blueprint_id, 'course_id' => $request->course_id, 'set_code' => $code, 'seed' => $seed, 'paper_request_id' => $request->id, 'origin' => $origin,
                'exam_schedule_id' => $request->exam_schedule_id, 'exam_title' => $request->exam_title, 'exam_date' => $request->exam_date, 'starts_at' => $request->starts_at, 'ends_at' => $request->ends_at,
            ]);

            foreach ($sections as $section => $ids) {
                foreach ($ids as $position => $id) {
                    QuestionPaperItem::query()->create(['question_paper_id' => $paper->id, 'question_id' => $id, 'section' => $section, 'position' => $position + 1]);
                }
            }

            return $paper;
        });
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private function matches(Question $q, array $section): bool
    {
        return $q->type === $section['type'] && abs((float) $q->marks - (float) $section['marks']) < 0.001
            && (empty($section['units']) || in_array($q->unit, $section['units'], true))
            && (empty($section['bloom_levels']) || in_array($q->bloom_level, $section['bloom_levels'], true))
            && (empty($section['difficulty']) || $q->difficulty === $section['difficulty']);
    }

    private function assertBuildable(PaperRequest $request): void
    {
        if ($request->status !== 'open') {
            throw new BusinessRuleException('This request is already decided.', 'INVALID_STATUS', 409);
        }

        $submitted = $request->setters()->where('status', 'submitted')->count();

        if ($submitted < $request->min_submissions) {
            throw new BusinessRuleException("Waiting for setters: {$submitted} of {$request->min_submissions} have submitted.", 'WAITING_FOR_SETTERS', 422);
        }
    }

    private function assertEditable(PaperRequestSetter $setter): void
    {
        if ($setter->status === 'submitted' || $setter->request->status !== 'open') {
            throw new BusinessRuleException('Your questions are already submitted.', 'ALREADY_SUBMITTED', 409);
        }
    }
}
