<?php

namespace App\Modules\QuestionBank\Services;

use App\Models\User;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Exams\Models\ExamSchedule;
use App\Modules\Identity\Authorization\SystemRole;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\QuestionBank\Authorization\QuestionBankPermissions;
use App\Modules\QuestionBank\Models\PaperAccessLog;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Models\Question;
use App\Modules\QuestionBank\Models\QuestionPaper;
use App\Modules\QuestionBank\Models\QuestionPaperItem;
use App\Modules\QuestionBank\Notifications\PaperSettingUpdateNotification;
use App\Modules\QuestionBank\Support\PaperCrypto;
use App\Modules\QuestionBank\Support\PaperGenerator;
use App\Modules\QuestionBank\Support\PaperLayout;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Files\FileStorage;
use App\Shared\Settings\SettingsRepository;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Question bank, paper generation, review, sealing and time-locked release.
 */
class QuestionBankService
{
    public function __construct(private PaperCrypto $crypto, private SettingsRepository $settings, private CurrentInstitution $institutions, private FileStorage $files) {}

    // ----- access ----------------------------------------------------------

    /**
     * A course this user may work on in the question bank, or 403.
     */
    public function accessibleCourse(User $user, string $ulid): Course
    {
        $course = Course::query()->where('ulid', $ulid)->firstOrFail();
        $allowed = $this->allowedCourseIds($user);
        abort_if($allowed !== null && ! in_array($course->id, $allowed, true), 403, 'You can only work on the question bank of your own courses.');

        return $course;
    }

    /**
     * Courses this user may use in the question bank: all (null) for the exam cell and admin; a HOD's department;
     * a teacher's allocated courses.
     *
     * @return list<int>|null
     */
    public function allowedCourseIds(User $user): ?array
    {
        $permissions = [QuestionBankPermissions::QuestionsContribute, QuestionBankPermissions::QuestionsManage, QuestionBankPermissions::PapersSet, QuestionBankPermissions::PapersReview, QuestionBankPermissions::PapersView];

        if (DepartmentScope::onlyRole($user, $permissions, SystemRole::Faculty->value)) {
            return FacultyAllocation::query()->join('employees', 'employees.id', '=', 'faculty_allocations.employee_id')
                ->join('offering_sections', 'offering_sections.id', '=', 'faculty_allocations.offering_section_id')
                ->join('course_offerings', 'course_offerings.id', '=', 'offering_sections.course_offering_id')
                ->where('employees.user_id', $user->id)->distinct()->pluck('course_offerings.course_id')->map(fn ($id): int => (int) $id)->all();
        }

        $departments = DepartmentScope::for($user, $permissions, homeDepartment: true);

        return $departments === null ? null : Course::query()->whereIn('department_id', $departments)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    // ----- questions -------------------------------------------------------

    /**
     * @param  array{unit?: int|null, type: string, marks: float, co_code?: string|null, bloom_level?: string|null, difficulty: string, text: string, options?: list<string>|null, answer?: string|null}  $data
     */
    public function saveQuestion(Course $course, array $data, User $user, ?Question $question = null): Question
    {
        if ($data['type'] === 'mcq' && count(array_filter($data['options'] ?? [], 'filled')) < 2) {
            throw new BusinessRuleException('A multiple-choice question needs at least two options.', 'OPTIONS_REQUIRED', 422);
        }

        $units = $course->units()->pluck('number')->all();

        if (isset($data['unit']) && $units !== [] && ! in_array((int) $data['unit'], $units, true)) {
            throw new BusinessRuleException('Choose one of the course\'s units.', 'UNIT_INVALID', 422);
        }

        $outcomes = CourseOutcome::query()->where('course_id', $course->id)->pluck('code')->all();

        if (filled($data['co_code'] ?? null) && $outcomes !== [] && ! in_array($data['co_code'], $outcomes, true)) {
            throw new BusinessRuleException('Choose one of the course\'s outcomes.', 'OUTCOME_INVALID', 422);
        }

        $body = ['text' => trim($data['text']), 'options' => $data['type'] === 'mcq' ? array_values(array_filter($data['options'] ?? [], 'filled')) : null, 'answer' => $data['answer'] ?? null];
        $hash = hash('sha256', mb_strtolower(preg_replace('/\s+/', ' ', $body['text']) ?? $body['text']));

        if ($question !== null && $this->isSealed($question) && ($hash !== $question->body_hash || (float) $data['marks'] !== (float) $question->marks)) {
            throw new BusinessRuleException('This question is in a sealed paper. Add a new question instead.', 'QUESTION_IN_USE', 409);
        }

        $duplicate = Question::query()->where('course_id', $course->id)->where('body_hash', $hash)->when($question, fn ($q) => $q->whereKeyNot($question?->id))->exists();

        if ($duplicate) {
            throw new BusinessRuleException('The same question is already in the bank.', 'DUPLICATE_QUESTION', 409);
        }

        $question ??= new Question(['course_id' => $course->id]);
        $question->fill(collect($data)->only(['unit', 'type', 'marks', 'co_code', 'bloom_level', 'difficulty'])->all());
        $question->forceFill(['encrypted_body' => $this->crypto->encrypt((string) json_encode($body)), 'body_hash' => $hash])->save();

        return $question;
    }

    /**
     * @return array{text: string, options: list<string>|null, answer: string|null}
     */
    public function body(Question $question): array
    {
        /** @var array{text: string, options: list<string>|null, answer: string|null} */
        return json_decode($this->crypto->decrypt($question->encrypted_body), true);
    }

    public function canEdit(User $user, Question $question): bool
    {
        return $user->can(QuestionBankPermissions::QuestionsManage) || ($user->can(QuestionBankPermissions::QuestionsContribute) && $question->created_by === $user->id);
    }

    public function isSealed(Question $question): bool
    {
        return QuestionPaperItem::query()->where('question_id', $question->id)->whereIn('question_paper_id', QuestionPaper::query()->where('status', 'sealed')->select('id'))->exists();
    }

    // ----- papers ----------------------------------------------------------

    /**
     * Generates 1–4 sets (A, B…) from a blueprint, preferring questions not used in recent papers or other sets.
     *
     * @return Collection<int, QuestionPaper>
     */
    public function generate(PaperBlueprint $blueprint, int $sets, ?ExamSchedule $schedule): Collection
    {
        if ($schedule !== null && $schedule->course_id !== $blueprint->course_id) {
            throw new BusinessRuleException('That exam is for another course.', 'SCHEDULE_MISMATCH', 422);
        }

        $bank = Question::query()->where('course_id', $blueprint->course_id)->where('status', 'active')->get()
            ->map(fn (Question $q): array => ['id' => $q->id, 'type' => $q->type, 'marks' => (float) $q->marks, 'unit' => $q->unit, 'bloom_level' => $q->bloom_level, 'difficulty' => $q->difficulty])->values()->all();
        $recentPapers = QuestionPaper::query()->where('course_id', $blueprint->course_id)->whereIn('status', ['approved', 'sealed'])->latest('id')->limit($blueprint->avoid_recent_papers)->pluck('id');
        $avoid = QuestionPaperItem::query()->whereIn('question_paper_id', $recentPapers)->pluck('question_id')->all();
        $sections = array_map(fn (array $s): array => ['type' => $s['type'], 'marks' => (float) $s['marks'], 'count' => (int) $s['count'], 'units' => $s['units'] ?? null, 'bloom_levels' => $s['bloom_levels'] ?? null, 'difficulty' => $s['difficulty'] ?? null], $blueprint->sections);

        $generated = [];
        $inOtherSets = [];

        for ($set = 0; $set < $sets; $set++) {
            $seed = random_int(1, 2_000_000_000);
            $result = PaperGenerator::generate($sections, $bank, [...$avoid, ...$inOtherSets], $seed);

            if ($result['short'] !== null) {
                $name = $blueprint->sections[$result['short']]['name'];
                throw new BusinessRuleException('Not enough matching questions in the bank for "'.$name.'".', 'NOT_ENOUGH_QUESTIONS', 422, ['section' => $name]);
            }

            $generated[] = ['seed' => $seed, 'sections' => $result['sections']];

            foreach ($result['sections'] as $ids) {
                $inOtherSets = [...$inOtherSets, ...$ids];
            }
        }

        return DB::transaction(function () use ($blueprint, $schedule, $generated): Collection {
            $used = QuestionPaper::query()->where('paper_blueprint_id', $blueprint->id)->pluck('set_code')->all();
            $codes = array_values(array_diff(range('A', 'Z'), $used));

            return collect($generated)->map(function (array $set, int $index) use ($blueprint, $schedule, $codes): QuestionPaper {
                $paper = QuestionPaper::query()->create(['paper_blueprint_id' => $blueprint->id, 'course_id' => $blueprint->course_id, 'exam_schedule_id' => $schedule?->id, 'set_code' => $codes[$index], 'seed' => $set['seed']]);

                foreach ($set['sections'] as $section => $ids) {
                    foreach ($ids as $position => $id) {
                        QuestionPaperItem::query()->create(['question_paper_id' => $paper->id, 'question_id' => $id, 'section' => $section, 'position' => $position + 1]);
                    }
                }

                return $paper;
            });
        });
    }

    public function submit(QuestionPaper $paper, User $user): void
    {
        $this->assertStatus($paper, 'draft');
        $paper->forceFill(['status' => 'submitted', 'submitted_by' => $user->id])->save();
    }

    public function review(QuestionPaper $paper, bool $approve, ?string $remarks, User $user): void
    {
        $this->assertStatus($paper, 'submitted');

        if ($paper->created_by === $user->id || $paper->submitted_by === $user->id) {
            throw new BusinessRuleException('The paper setter cannot approve their own paper.', 'SAME_PERSON', 409);
        }

        if (! $approve && blank($remarks)) {
            throw new BusinessRuleException('Say what needs to change.', 'REMARKS_REQUIRED', 422);
        }

        DB::transaction(function () use ($paper, $approve, $remarks, $user): void {
            $paper->forceFill($approve
                ? ['status' => 'approved', 'approved_by' => $user->id, 'approved_at' => now(), 'remarks' => $remarks]
                : ['status' => 'draft', 'remarks' => $remarks])->save();

            // A returned paper-setting paper goes back to the board, where it can be changed in the composer.
            if (! $approve && $paper->request !== null) {
                $paper->request->forceFill(['status' => 'open', 'final_paper_id' => null])->save();
            }
        });

        $label = $this->label($paper);

        if ($approve) {
            $this->tell($this->owner($paper), $paper, "{$label} was approved by {$user->name}. It can now be sealed.");
            $this->tell($this->holders(QuestionBankPermissions::PapersSeal, $paper)->reject(fn (User $u) => $u->is($user)), $paper, "{$label} is approved and waiting to be sealed.", 'Seal paper');
        } else {
            $this->tell($this->owner($paper), $paper, "{$user->name} returned {$label}: {$remarks}", $paper->request !== null ? 'Open composer' : 'Open paper', $paper->request !== null ? '/paper-setting/'.$paper->request->ulid.'/compose?paper='.$paper->ulid : null);
        }
    }

    /**
     * Tell the people who must act next that a paper has been chosen for review.
     */
    public function askForReview(QuestionPaper $paper, User $by): void
    {
        $this->tell($this->holders(QuestionBankPermissions::PapersReview, $paper)->reject(fn (User $u) => $u->is($by)), $paper, "{$by->name} sent {$this->label($paper)} for review.", 'Review paper');
    }

    /**
     * Seals an approved paper: its full content is encrypted with a new data key and becomes immutable.
     */
    public function seal(QuestionPaper $paper, User $user, ?string $ip): void
    {
        $this->assertStatus($paper, 'approved');
        $sealed = $this->crypto->seal((string) json_encode($this->build($paper, withAnswers: true)));

        DB::transaction(function () use ($paper, $sealed, $user, $ip): void {
            $paper->forceFill(['status' => 'sealed', 'sealed_by' => $user->id, 'sealed_at' => now(), 'encrypted_payload' => $sealed['payload'], 'wrapped_key' => $sealed['wrapped_key'], 'payload_hash' => $sealed['hash']])->save();
            $this->log($paper, $user, 'sealed', $ip);
        });

        [$opens] = $this->window($paper);
        $this->tell($this->owner($paper), $paper, "{$this->label($paper)} is sealed".($opens !== null ? '. It can be opened for printing from '.$opens->format('d M Y, H:i').'.' : '.'));
    }

    /**
     * Users holding a permission through a current role assignment in the paper's institution, for all departments
     * or the paper's course department.
     *
     * @return Collection<int, User>
     */
    public function holders(string $permission, QuestionPaper $paper): Collection
    {
        $ids = RoleAssignment::query()->withoutGlobalScopes()->effective()
            ->where('institution_id', $paper->course->institution_id)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $paper->course->department_id))
            ->whereHas('role.permissions', fn ($q) => $q->where('name', $permission))
            ->pluck('user_id')->unique();

        return User::query()->whereIn('id', $ids)->get();
    }

    /**
     * The person who asked for the paper (paper-setting request), else whoever submitted it.
     */
    private function owner(QuestionPaper $paper): ?User
    {
        return User::query()->find($paper->request?->created_by ?? $paper->submitted_by ?? $paper->created_by);
    }

    private function label(QuestionPaper $paper): string
    {
        return $paper->course->code.' Set '.$paper->set_code.($paper->request !== null ? ' ("'.$paper->request->title.'")' : '');
    }

    /**
     * @param  User|Collection<int, User>|null  $to
     */
    private function tell(User|Collection|null $to, QuestionPaper $paper, string $message, string $linkText = 'Open paper', ?string $path = null): void
    {
        $to = $to instanceof User ? collect([$to]) : collect($to);

        if ($to->isNotEmpty()) {
            Notification::send($to, new PaperSettingUpdateNotification(['title' => $paper->request->title ?? 'Set '.$paper->set_code, 'course' => $paper->course->code, 'message' => $message], $path ?? '/question-papers/'.$paper->ulid, $linkText));
        }
    }

    /**
     * Paper content. Before sealing, setters and reviewers see it with answers. A sealed paper opens only for
     * release holders inside the window before its exam, without answers. Every opening is logged.
     *
     * @return array{sections: list<array<string, mixed>>, answers: bool}
     */
    public function content(QuestionPaper $paper, User $user, ?string $ip): array
    {
        if ($paper->status !== 'sealed') {
            $viewerOnly = ! $user->canAny([QuestionBankPermissions::PapersSet, QuestionBankPermissions::PapersReview]);
            abort_if($viewerOnly && ! ($paper->status === 'approved' && $user->can(QuestionBankPermissions::PapersView)), 403);
            $this->log($paper, $user, 'viewed', $ip);

            return ['sections' => $this->build($paper, withAnswers: true), 'answers' => true];
        }

        abort_unless($user->can(QuestionBankPermissions::PapersRelease), 403);
        [$opens, $closes] = $this->window($paper);

        if ($opens === null || now()->lt($opens) || now()->gt($closes)) {
            $this->log($paper, $user, 'release_refused', $ip);

            throw new BusinessRuleException($opens === null ? 'This paper is not linked to an exam in the timetable.' : 'This paper can be opened from '.$opens->format('d M Y H:i').' to '.$closes?->format('H:i').'.', 'OUTSIDE_RELEASE_WINDOW', 403);
        }

        /** @var list<array<string, mixed>> $sections */
        $sections = json_decode($this->crypto->open((string) $paper->encrypted_payload, (string) $paper->wrapped_key, (string) $paper->payload_hash), true);
        $this->log($paper, $user, 'released', $ip);

        return ['sections' => array_map(fn (array $s): array => [...$s, 'questions' => array_map(fn (array $q): array => [...$q, 'answer' => null], $s['questions'])], $sections), 'answers' => false];
    }

    /**
     * @return array{0: Carbon|null, 1: Carbon|null}
     */
    public function window(QuestionPaper $paper): array
    {
        $schedule = $paper->schedule;
        // A timetabled exam, or an IA test whose date and time came from the paper-setting request.
        [$date, $from, $to] = $schedule !== null
            ? [$schedule->exam_date->toDateString(), $schedule->starts_at, $schedule->ends_at]
            : [$paper->exam_date?->toDateString(), $paper->starts_at, $paper->ends_at];

        if ($date === null || $from === null || $to === null) {
            return [null, null];
        }

        $starts = Carbon::parse($date.' '.$from);

        return [$starts->copy()->subMinutes((int) $this->settings->get('qbank', 'release_minutes_before')), Carbon::parse($date.' '.$to)];
    }

    /**
     * Answer key. Before sealing: setters, reviewers and request owners. A sealed paper's key opens only for
     * release holders from the start of the release window. Every opening is logged.
     *
     * @return list<array<string, mixed>>
     */
    public function answerKey(QuestionPaper $paper, User $user, ?string $ip): array
    {
        if ($paper->status !== 'sealed') {
            abort_unless($user->canAny([QuestionBankPermissions::PapersSet, QuestionBankPermissions::PapersReview, QuestionBankPermissions::RequestsManage]), 403);
            $this->log($paper, $user, 'answer_key', $ip);

            return $this->build($paper, withAnswers: true);
        }

        abort_unless($user->can(QuestionBankPermissions::PapersRelease), 403);
        [$opens] = $this->window($paper);

        if ($opens === null || now()->lt($opens)) {
            $this->log($paper, $user, 'release_refused', $ip);

            throw new BusinessRuleException('The answer key opens with the paper\'s release window.', 'OUTSIDE_RELEASE_WINDOW', 403);
        }

        $this->log($paper, $user, 'answer_key', $ip);

        /** @var list<array<string, mixed>> */
        return json_decode($this->crypto->open((string) $paper->encrypted_payload, (string) $paper->wrapped_key, (string) $paper->payload_hash), true);
    }

    /**
     * Record that a paper was printed (its PDF downloaded).
     */
    public function logPrint(QuestionPaper $paper, User $user, ?string $ip): void
    {
        $this->log($paper, $user, 'printed', $ip);
    }

    /**
     * Full content with answers, for building and comparing candidate papers (never for sealed papers).
     *
     * @return list<array<string, mixed>>
     */
    public function preview(QuestionPaper $paper): array
    {
        abort_if($paper->status === 'sealed', 403);

        return $this->build($paper, withAnswers: true);
    }

    // ----- internals -------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function build(QuestionPaper $paper, bool $withAnswers): array
    {
        $items = $paper->items()->with('question')->get()->groupBy('section');

        return collect($paper->blueprint->sections)->map(fn (array $section, int $index): array => [
            'name' => $section['name'],
            'marks' => (float) $section['marks'],
            'count' => (int) $section['count'],
            'attempt' => $section['attempt'] ?? null,
            'questions' => $items->get($index, collect())->map(function (QuestionPaperItem $item) use ($withAnswers): array {
                $body = $this->body($item->question);

                return [
                    'number' => $item->position,
                    'text' => $body['text'],
                    'options' => $body['options'],
                    'answer' => $withAnswers ? $body['answer'] : null,
                    'marks' => (float) $item->question->marks,
                    'co_code' => $item->question->co_code,
                    'bloom_level' => $item->question->bloom_level,
                    'slot' => $item->slot_key,
                ];
            })->values()->all(),
        ])->values()->all();
    }

    /**
     * The printed layout of a paper (A4 preview and PDF) from content already fetched through content() or answerKey().
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, mixed>
     */
    public function layout(QuestionPaper $paper, array $sections, bool $answers, bool $withLogo = false): array
    {
        $paper->loadMissing('course.department', 'blueprint', 'schedule.cycle');
        $institution = $this->institutions->require();
        $exam = $paper->schedule !== null
            ? ['title' => $paper->schedule->cycle->name, 'date' => $paper->schedule->exam_date->toDateString(), 'starts_at' => substr($paper->schedule->starts_at, 0, 5), 'ends_at' => substr($paper->schedule->ends_at, 0, 5)]
            : ['title' => (string) $paper->exam_title, 'date' => $paper->exam_date?->toDateString(), 'starts_at' => $paper->starts_at === null ? null : substr($paper->starts_at, 0, 5), 'ends_at' => $paper->ends_at === null ? null : substr($paper->ends_at, 0, 5)];
        $logo = null;

        if ($withLogo && $institution->logo !== null) {
            try {
                $logo = 'data:'.$institution->logo->mime_type.';base64,'.base64_encode($this->files->contents($institution->logo));
            } catch (\Throwable) {
                $logo = null;
            }
        }

        return PaperLayout::make($paper->blueprint->pattern(), $sections, [
            'institution' => $institution->name, 'affiliation' => $institution->affiliation, 'logo' => $logo,
            'exam' => $exam['title'] ?: ($paper->blueprint->name), 'date' => $exam['date'], 'starts_at' => $exam['starts_at'], 'ends_at' => $exam['ends_at'],
            'duration_minutes' => (int) $paper->blueprint->duration_minutes,
            'course_code' => $paper->course->code, 'course_title' => $paper->course->title, 'department' => $paper->course->department?->name,
            'set_code' => $paper->set_code,
        ], $answers);
    }

    private function log(QuestionPaper $paper, User $user, string $action, ?string $ip): void
    {
        PaperAccessLog::query()->create(['question_paper_id' => $paper->id, 'user_id' => $user->id, 'action' => $action, 'ip' => $ip]);
    }

    private function assertStatus(QuestionPaper $paper, string $status): void
    {
        if ($paper->status !== $status) {
            throw new BusinessRuleException('This paper is not at that stage.', 'INVALID_STATUS', 409);
        }
    }
}
