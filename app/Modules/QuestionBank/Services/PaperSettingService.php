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
use App\Modules\QuestionBank\Support\PaperGenerator;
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
     * Build `count` candidate papers by algorithm from the pooled questions, with no question repeated across them.
     *
     * @return Collection<int, QuestionPaper>
     */
    public function generate(PaperRequest $request, int $count, User $user): Collection
    {
        $this->assertBuildable($request);
        $pool = $this->pool($request);

        return DB::transaction(function () use ($request, $count, $pool): Collection {
            $taken = [];
            $papers = collect();

            for ($i = 0; $i < $count; $i++) {
                $seed = random_int(1, 2_000_000_000);
                $result = PaperGenerator::generate($this->sections($request->blueprint), $this->rows($pool), $taken, $seed);
                $this->assertFilled($request->blueprint, $result['short']);
                $papers->push($this->createPaper($request, $result['sections'], 'generated', $seed));
                $taken = [...$taken, ...array_merge(...$result['sections'])];
            }

            return $papers;
        });
    }

    /**
     * Equivalent samples of one paper: same pattern and the same unit spread per section, different questions where possible.
     *
     * @return Collection<int, QuestionPaper>
     */
    public function variants(PaperRequest $request, QuestionPaper $base, int $count): Collection
    {
        $this->assertBuildable($request);
        abort_unless($base->paper_request_id === $request->id, 404);
        $pool = $this->pool($request);
        $baseItems = $base->items()->with('question')->get()->groupBy('section');
        $taken = $base->items()->pluck('question_id')->all();
        $papers = collect();

        for ($i = 0; $i < $count; $i++) {
            $seed = random_int(1, 2_000_000_000);
            $sections = collect($this->sections($request->blueprint))->map(fn (array $s, int $index) => [...$s, 'units' => $baseItems->get($index, collect())->pluck('question.unit')->filter()->unique()->values()->all() ?: $s['units']])->all();
            $result = PaperGenerator::generate($sections, $this->rows($pool), $taken, $seed);

            if ($result['short'] !== null) {
                $result = PaperGenerator::generate($this->sections($request->blueprint), $this->rows($pool), $taken, $seed);
            }

            $this->assertFilled($request->blueprint, $result['short']);
            $papers->push($this->createPaper($request, $result['sections'], 'variant', $seed));
            $taken = [...$taken, ...array_merge(...$result['sections'])];
        }

        return $papers;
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

        DB::transaction(function () use ($request, $paper, $user): void {
            $request->papers()->whereKeyNot($paper->id)->where('status', 'draft')->each(function (QuestionPaper $other): void {
                $other->items()->delete();
                $other->delete();
            });
            Question::query()->whereIn('id', $paper->items()->select('question_id'))->update(['status' => 'active']);
            $request->forceFill(['status' => 'finalised', 'final_paper_id' => $paper->id])->save();
            $this->bank->submit($paper, $user);
        });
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

    /**
     * @return list<array{type: string, marks: float, count: int, units: list<int>|null, bloom_levels: list<string>|null, difficulty: string|null}>
     */
    private function sections(PaperBlueprint $blueprint): array
    {
        return array_map(fn (array $s): array => ['type' => $s['type'], 'marks' => (float) $s['marks'], 'count' => (int) $s['count'], 'units' => $s['units'] ?? null, 'bloom_levels' => $s['bloom_levels'] ?? null, 'difficulty' => $s['difficulty'] ?? null], $blueprint->sections);
    }

    /**
     * Higher-weightage questions first, so the generator prefers what setters marked important.
     *
     * @param  Collection<int, Question>  $pool
     * @return list<array{id: int, type: string, marks: float, unit: int|null, bloom_level: string|null, difficulty: string}>
     */
    private function rows(Collection $pool): array
    {
        return $pool->sortByDesc(fn (Question $q) => $q->weightage ?? 0)->map(fn (Question $q): array => ['id' => $q->id, 'type' => $q->type, 'marks' => (float) $q->marks, 'unit' => $q->unit, 'bloom_level' => $q->bloom_level, 'difficulty' => $q->difficulty])->values()->all();
    }

    private function assertFilled(PaperBlueprint $blueprint, ?int $short): void
    {
        if ($short !== null) {
            $name = $blueprint->sections[$short]['name'];

            throw new BusinessRuleException('The submitted questions are not enough for "'.$name.'". Ask setters for more, or pick by hand.', 'NOT_ENOUGH_QUESTIONS', 422, ['section' => $name]);
        }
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
