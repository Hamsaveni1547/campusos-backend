<?php

namespace Database\Seeders\Demo;

use App\Models\User;
use App\Modules\Academics\Models\Course;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\HR\Models\Employee;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Models\PaperRequest;
use App\Modules\QuestionBank\Models\PaperRequestSetter;
use App\Modules\QuestionBank\Services\PaperSettingService;
use App\Modules\QuestionBank\Services\QuestionBankService;
use App\Modules\QuestionBank\Support\PaperPattern;
use App\Modules\QuestionBank\Support\PatternTemplates;
use Database\Seeders\Support\CampusSeeder;

/**
 * Question papers v2 for the DBMS course: a VTU-style semester-end pattern and a 50-mark IA pattern; an IA2 request
 * where three setters wrote what the pattern asked, the HOD composed sets, chose one, and the exam cell approved
 * and sealed it; and an IA3 request in progress (two setters submitted, one still writing), ready to compose live.
 */
class PaperSettingSeeder extends CampusSeeder
{
    /** DBMS topics by syllabus unit. */
    private const TOPICS = [
        1 => ['data independence', 'the three-schema architecture', 'a weak entity set', 'generalisation and specialisation', 'a database administrator', 'participation constraints'],
        2 => ['a foreign key', 'relational algebra selection', 'the natural join', 'an aggregate function in SQL', 'a correlated subquery', 'a view'],
        3 => ['a functional dependency', 'Boyce–Codd normal form', 'a lossless-join decomposition', 'the closure of an attribute set', 'a multivalued dependency', 'a canonical cover'],
        4 => ['the ACID properties', 'conflict serializability', 'two-phase locking', 'a deadlock', 'a cascading rollback', 'timestamp ordering'],
        5 => ['a dense index', 'a B+ tree', 'extendible hashing', 'write-ahead logging', 'a checkpoint', 'shadow paging'],
    ];

    /** Short-answer stems (2 marks). */
    private const SHORT = ['Define %s.', 'What is %s? Give one example.', 'State the purpose of %s.', 'List two properties of %s.'];

    /** Long questions that apply a concept (10 marks). */
    private const APPLY = [
        1 => ['Draw an ER diagram for a college library showing %s, and map it to relations.', 'Design an ER model for a hospital that uses %s. State all assumptions.'],
        2 => ['Write SQL queries on the EMPLOYEE–DEPARTMENT schema that use %s, with the expected output.', 'Using the SAILORS–BOATS–RESERVES schema, solve three queries with %s.'],
        3 => ['Normalise the given relation R(A, B, C, D, E) up to BCNF using %s, showing each step.', 'For the given set of dependencies, compute %s and use it to find all candidate keys.'],
        4 => ['For the given schedule, apply %s and state whether it can be accepted. Justify each step.', 'Show how %s works on the given set of transactions with a timeline.'],
        5 => ['Insert the keys 8, 5, 1, 7, 3, 12, 9, 6 into %s of order 3 and show the structure after each split.', 'Explain recovery after a crash using %s on the given log.'],
    ];

    /** Long questions that analyse or compare (10 marks). */
    private const ANALYSE = [
        1 => ['Compare %s with the file-processing approach. Which suits a bank, and why?', 'Analyse how %s affects the design of a university database.'],
        2 => ['Compare %s with an equivalent relational algebra expression and analyse their cost.', 'Analyse when %s gives a different result from a join. Illustrate with data.'],
        3 => ['Analyse whether %s always preserves dependencies. Support your answer with an example.', 'Compare 3NF and BCNF using %s. When would you stop at 3NF?'],
        4 => ['Analyse the given schedules and decide which are conflict serializable using %s.', 'Compare %s with timestamp-based protocols for throughput and deadlocks.'],
        5 => ['Compare %s with a sparse index for range queries on a large table.', 'Analyse the cost of a search, insert and delete in %s.'],
    ];

    private int $cursor = 0;

    /** @var array<string, true> texts already written (the bank refuses duplicates) */
    private array $used = [];

    protected function seed(): void
    {
        $course = Course::query()->with('department')->where('code', 'like', '%CS51')->first();

        if ($course === null || PaperRequest::query()->exists()) {
            return;
        }

        $hod = $this->user('hod.'.strtolower($course->department->code).'@'.self::DOMAIN);
        $coe = $this->user('coe@'.self::DOMAIN);
        $setters = Employee::query()->with('user')->where('department_id', $course->department_id)->where('staff_type', 'teaching')->where('user_id', '!=', $hod->id)->orderBy('id')->limit(3)->get()->pluck('user');

        if ($setters->count() < 3) {
            return;
        }

        $this->pattern($course, $hod, 'vtu_see_100', 'Semester end examination · 100 marks');
        $ia = $this->pattern($course, $hod, 'ia_50', 'Internal assessment test · 50 marks');
        $service = app(PaperSettingService::class);
        $cos = CourseOutcome::query()->where('course_id', $course->id)->orderBy('code')->pluck('code')->all();

        // IA2: done end to end, sealed for its exam.
        $ia2 = $this->as($hod, fn () => $service->create($course, $ia, [
            'title' => 'IA2 paper · '.$course->code, 'deadline' => now()->subDays(3)->toDateString(), 'min_submissions' => 2, 'margin' => 1.5,
            'instructions' => 'Cover units 3 to 5 for Part B; keep Part A to definitions.',
            'exam_title' => 'Second Internal Assessment Test', 'exam_date' => now()->addDays(6)->toDateString(), 'starts_at' => '10:00', 'ends_at' => '11:30',
        ], $setters, $this->fresh($hod)));

        foreach ($setters as $setter) {
            $this->write($service, $ia2, $setter, $cos, submit: true);
        }

        $this->as($hod, function () use ($service, $ia2, $hod): void {
            $papers = $service->generate($ia2->refresh(), 1, $this->fresh($hod));
            $service->variants($ia2->refresh(), $papers->first(), 2);
            $service->finalise($ia2->refresh(), $papers->first()->refresh(), $this->fresh($hod));
        });
        $final = $ia2->refresh()->finalPaper;
        $bank = app(QuestionBankService::class);
        $this->as($coe, function () use ($bank, $final, $coe): void {
            $bank->review($final->refresh(), true, 'Balanced across units 3–5; OR pairs are equivalent.', $this->fresh($coe));
            $bank->seal($final->refresh(), $this->fresh($coe), '127.0.0.1');
        });

        // IA3: in progress — two setters submitted, the third is still writing. Ready to compose.
        $ia3 = $this->as($hod, fn () => $service->create($course, $ia, [
            'title' => 'IA3 paper · '.$course->code, 'deadline' => now()->addDays(4)->toDateString(), 'min_submissions' => 2, 'margin' => 2,
            'instructions' => 'Include at least one numerical in Part B.',
            'exam_title' => 'Third Internal Assessment Test', 'exam_date' => now()->addDays(20)->toDateString(), 'starts_at' => '14:00', 'ends_at' => '15:30',
        ], $setters, $this->fresh($hod)));

        foreach ($setters->values() as $n => $setter) {
            $this->write($service, $ia3, $setter, $cos, submit: $n < 2, limit: $n < 2 ? null : 6);
        }
    }

    private function pattern(Course $course, User $hod, string $template, string $name): PaperBlueprint
    {
        $t = PatternTemplates::all()[$template];
        $pattern = PaperPattern::fromArray($t['structure']);

        return $this->as($hod, fn () => PaperBlueprint::query()->create([
            'course_id' => $course->id, 'name' => $name, 'exam_kind' => $pattern->toArray()['exam_kind'], 'duration_minutes' => $t['duration_minutes'],
            'avoid_recent_papers' => 2, 'structure' => $pattern->toArray(), 'sections' => $pattern->legacySections(),
        ]));
    }

    /**
     * A setter writes what the demand asks for, row by row, with clean exam-style questions.
     *
     * @param  list<string>  $cos
     */
    private function write(PaperSettingService $service, PaperRequest $request, User $setter, array $cos, bool $submit, ?int $limit = null): void
    {
        $row = PaperRequestSetter::query()->where('paper_request_id', $request->id)->where('user_id', $setter->id)->firstOrFail();
        $written = 0;

        $this->as($setter, function () use ($service, $request, $row, $setter, $cos, $submit, $limit, &$written): void {
            foreach ($service->demand($request)['rows'] as $demand) {
                for ($i = 0; $i < $demand['needed'] && ($limit === null || $written < $limit); $i++, $written++) {
                    $service->saveQuestion($row, $this->question($demand, $cos), $this->fresh($setter));
                }
            }

            if ($submit) {
                $service->submit($row->refresh());
            }
        });
    }

    /**
     * @param  array<string, mixed>  $demand
     * @param  list<string>  $cos
     * @return array<string, mixed>
     */
    private function question(array $demand, array $cos): array
    {
        do {
            $question = $this->draft($demand, $cos, $this->cursor++);
        } while (isset($this->used[$question['text']]) && $this->cursor < 5000);

        $this->used[$question['text']] = true;

        return $question;
    }

    /**
     * @param  array<string, mixed>  $demand
     * @param  list<string>  $cos
     * @return array<string, mixed>
     */
    private function draft(array $demand, array $cos, int $n): array
    {
        $unit = $demand['units'][0] ?? ($demand['marks'] <= 2 ? 1 + $n % 5 : 3 + $n % 3);
        $bloom = $demand['bloom'][$n % max(1, count($demand['bloom']))] ?? ($demand['marks'] <= 2 ? 'remember' : ($n % 2 ? 'analyse' : 'apply'));
        $topics = self::TOPICS[$unit];
        $topic = $topics[($n + intdiv($n, 7)) % count($topics)];

        [$text, $answer] = match (true) {
            $demand['marks'] <= 2 => [sprintf(self::SHORT[$n % count(self::SHORT)], $topic), 'Correct definition or statement of '.$topic.' (1), with an example or second point (1).'],
            $bloom === 'analyse' => [sprintf(self::ANALYSE[$unit][$n % 2], $topic), 'Points of comparison (4), worked illustration (4), conclusion with justification (2).'],
            default => [sprintf(self::APPLY[$unit][$n % 2], $topic), 'Correct method (4), working shown step by step (4), final answer (2).'],
        };

        return [
            'unit' => $unit, 'type' => $demand['type'] ?? ($demand['marks'] <= 2 ? 'short' : 'long'), 'marks' => $demand['marks'],
            'co_code' => $demand['cos'][0] ?? ($cos[min(count($cos) - 1, max(0, $unit - 1))] ?? null), 'bloom_level' => $bloom,
            'difficulty' => $demand['difficulty'] ?? ($demand['marks'] <= 2 ? 'easy' : ($n % 3 === 0 ? 'hard' : 'medium')),
            'weightage' => 1 + $n % 5, 'text' => ucfirst($text), 'answer' => $answer,
        ];
    }
}
