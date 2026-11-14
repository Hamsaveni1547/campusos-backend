<?php

namespace App\Modules\Learning\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\AI\Prompts\LearningCoach;
use App\Modules\AI\Services\AiGateway;
use App\Modules\Learning\Authorization\LearningPermissions as P;
use App\Modules\Learning\Models\LearningGoal;
use App\Modules\Learning\Models\QuizAttempt;
use App\Modules\Learning\Services\LearningProfile;
use App\Modules\Learning\Support\CareerTracks;
use App\Modules\Mentoring\Models\MentorAssignment;
use App\Modules\Students\Models\Student;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Learning pathway: a student's strengths by course outcome, AI study plans, quick quizzes and a career track;
 * teachers and mentors see the same picture for their students, and weak outcomes per class.
 *
 * @tags Learning
 */
class LearningController extends Controller
{
    private const QUIZ_SIZE = 5;

    public function __construct(private LearningProfile $profile, private AiGateway $ai, private LearningCoach $coach) {}

    /**
     * My pathway: courses with CO scores vs class, weak outcomes, past results, career tracks with fit, recent quizzes.
     */
    public function mine(Request $request): JsonResponse
    {
        $student = $this->me($request);

        return ApiResponse::data([...$this->profile->for($student), 'quizzes' => $this->quizzes($student), 'ai' => $this->ai->enabled('learning')]);
    }

    /**
     * Choose the career track I am preparing for: `track` (key from `tracks[]`).
     */
    public function setGoal(Request $request): JsonResponse
    {
        $student = $this->me($request);
        $track = $request->validate(['track' => ['required', Rule::in(array_keys(CareerTracks::TRACKS))]])['track'];
        LearningGoal::query()->updateOrCreate(['student_id' => $student->id], ['institution_id' => $student->institution_id, 'track' => $track]);

        return ApiResponse::data(['goal' => $track]);
    }

    /**
     * AI two-week plan for one of my courses: `course_id`, `language` en|kn. Cached for a day while scores stay the same.
     */
    public function plan(Request $request): JsonResponse
    {
        $student = $this->me($request);
        $v = $request->validate(['course_id' => ['required', 'string', 'size:26'], 'language' => ['nullable', Rule::in(['en', 'kn'])]]);
        $course = $this->myCourse($student, $v['course_id']);
        $language = $v['language'] ?? 'en';
        $key = 'learning-plan:'.$student->id.':'.$language.':'.md5((string) json_encode($course['outcomes']).$course['attendance']);

        $plan = Cache::get($key) ?? tap(
            (array) $this->ai->run('learning', $this->user($request), fn ($m) => $this->coach->plan($m, $course, $language))->json,
            fn (array $p) => Cache::put($key, $p, now()->addDay()),
        );

        return ApiResponse::data([
            'course' => ['id' => $course['id'], 'code' => $course['code'], 'title' => $course['title']],
            'summary' => (string) ($plan['summary'] ?? ''),
            'weeks' => collect((array) ($plan['weeks'] ?? []))->map(fn ($w) => ['title' => (string) ($w['title'] ?? ''), 'tasks' => array_values(array_map('strval', (array) ($w['tasks'] ?? [])))])->values(),
            'tip' => (string) ($plan['tip'] ?? ''),
        ]);
    }

    /**
     * AI additional learning for my career track (or `track` to preview another): `language` en|kn.
     */
    public function careerAdvice(Request $request): JsonResponse
    {
        $student = $this->me($request);
        $v = $request->validate(['track' => ['nullable', Rule::in(array_keys(CareerTracks::TRACKS))], 'language' => ['nullable', Rule::in(['en', 'kn'])]]);
        $profile = $this->profile->for($student);
        $key = $v['track'] ?? $profile['goal'];

        if ($key === null) {
            throw new BusinessRuleException('Choose a career track first.', 'NO_TRACK', 422);
        }

        $track = CareerTracks::TRACKS[$key];
        $fit = collect($profile['tracks'])->firstWhere('key', $key);
        $weak = collect($profile['weak_outcomes'])->map(fn (array $o) => $o['course'].' '.$o['code'])->all();
        $language = $v['language'] ?? 'en';
        $cacheKey = 'learning-career:'.$student->id.':'.$key.':'.$language.':'.md5((string) json_encode([$fit, $weak]));

        $advice = Cache::get($cacheKey) ?? tap(
            (array) $this->ai->run('learning', $this->user($request), fn ($m) => $this->coach->careerAdvice($m, $track, $fit['fit'] ?? null, $fit['related'] ?? [], $weak, $language))->json,
            fn (array $a) => Cache::put($cacheKey, $a, now()->addDay()),
        );

        return ApiResponse::data([
            'track' => ['key' => $key, 'label' => $track['label'], 'skills' => $track['skills']],
            'fit' => $fit['fit'] ?? null,
            'summary' => (string) ($advice['summary'] ?? ''),
            'strengths' => array_values(array_map('strval', (array) ($advice['strengths'] ?? []))),
            'learn_next' => collect((array) ($advice['learn_next'] ?? []))->map(fn ($l) => ['skill' => (string) ($l['skill'] ?? ''), 'why' => (string) ($l['why'] ?? ''), 'resource' => (string) ($l['resource'] ?? '')])->values(),
            'project' => (string) ($advice['project'] ?? ''),
        ]);
    }

    /**
     * Start a 5-question practice quiz on one outcome of my course: `course_id`, `co_code`. Answers stay on the server.
     */
    public function startQuiz(Request $request): JsonResponse
    {
        $student = $this->me($request);
        $v = $request->validate(['course_id' => ['required', 'string', 'size:26'], 'co_code' => ['required', 'string', 'max:10']]);
        $course = $this->myCourse($student, $v['course_id']);
        $outcome = collect($course['outcomes'])->firstWhere('code', $v['co_code']) ?? abort(404);

        $questions = collect((array) ($this->ai->run('learning', $this->user($request), fn ($m) => $this->coach->quiz($m, $course['code'].' '.$course['title'], $outcome, self::QUIZ_SIZE))->json['questions'] ?? []))
            ->filter(fn ($q) => is_array($q) && filled($q['text'] ?? null) && count((array) ($q['options'] ?? [])) >= 2 && is_numeric($q['answer'] ?? null) && (int) $q['answer'] < count((array) $q['options']))
            ->take(self::QUIZ_SIZE)
            ->map(fn (array $q) => ['text' => trim((string) $q['text']), 'options' => array_values(array_map('strval', array_slice((array) $q['options'], 0, 4))), 'answer' => (int) $q['answer'], 'hint' => (string) ($q['hint'] ?? ''), 'source' => 'ai'])
            ->values();

        if ($questions->isEmpty()) {
            throw new BusinessRuleException('Could not prepare a quiz right now. Please try again.', 'QUIZ_UNAVAILABLE', 503);
        }

        $attempt = QuizAttempt::query()->create([
            'institution_id' => $student->institution_id, 'student_id' => $student->id, 'course_id' => LearningProfile::course($course['id'])->id,
            'co_code' => $outcome['code'], 'questions' => $questions->all(), 'total' => $questions->count(),
        ]);

        return ApiResponse::data($this->presentQuiz($attempt->load('course')), 201);
    }

    /**
     * Submit answers: `answers[]` option index per question (null = skipped) → score, correct answers and hints.
     */
    public function submitQuiz(Request $request, QuizAttempt $attempt): JsonResponse
    {
        $student = $this->me($request);
        abort_unless($attempt->student_id === $student->id, 404);

        if ($attempt->completed_at !== null) {
            throw new BusinessRuleException('This quiz is already finished. Start a new one to practise again.', 'QUIZ_DONE', 422);
        }

        $answers = $request->validate(['answers' => ['required', 'array', 'size:'.$attempt->total], 'answers.*' => ['nullable', 'integer', 'min:0', 'max:5']])['answers'];
        $score = collect($attempt->questions)->filter(fn (array $q, int $i) => isset($answers[$i]) && (int) $answers[$i] === $q['answer'])->count();

        $attempt->forceFill(['answers' => array_values($answers), 'score' => $score, 'completed_at' => now()])->save();

        return ApiResponse::data($this->presentQuiz($attempt->load('course')));
    }

    // ----- staff ------------------------------------------------------------

    /**
     * A student's pathway for their teacher (department), HOD or mentor.
     */
    public function studentPathway(Request $request, Student $student): JsonResponse
    {
        Gate::authorize(P::InsightsView);
        $user = $this->user($request);
        $departments = DepartmentScope::for($user, [P::InsightsView], homeDepartment: true);
        $mentor = MentorAssignment::query()->current()->where('student_id', $student->id)
            ->whereHas('mentor', fn ($q) => $q->where('user_id', $user->id))->exists();
        abort_unless($departments === null || $mentor || in_array($student->programme->department_id, $departments, true), 403);

        return ApiResponse::data([...$this->profile->for($student), 'quizzes' => $this->quizzes($student), 'student' => ['id' => $student->ulid, 'name' => $student->user->name, 'register_no' => $student->register_no]]);
    }

    /**
     * Weak outcomes of one class (offering section) for its teacher or the HOD.
     */
    public function classOutcomes(Request $request, string $class): JsonResponse
    {
        Gate::authorize(P::InsightsView);
        $section = OfferingSection::query()->with('offering.course', 'section')->where('ulid', $class)->firstOrFail();
        $user = $this->user($request);
        $teaches = FacultyAllocation::query()->where('offering_section_id', $section->id)->whereHas('employee', fn ($q) => $q->where('user_id', $user->id))->exists();
        $departments = DepartmentScope::for($user, [P::InsightsView], homeDepartment: true);
        abort_unless($teaches || $departments === null || in_array($section->offering->course->department_id, $departments, true), 403);

        $students = Student::query()->with('user')->where('section_id', $section->section_id)->where('status', 'active')->orderBy('register_no')->get();
        $scores = $students->map(fn (Student $s) => ['student' => $s, 'scores' => $this->profile->outcomeScores($section->course_offering_id, $s->id)]);

        return ApiResponse::data([
            'class' => ['id' => $section->ulid, 'course' => $section->offering->course->code.' '.$section->offering->course->title, 'section' => $section->section->name],
            'target' => LearningProfile::TARGET,
            'outcomes' => $this->profile->classOutcomes($section->offering, $students->pluck('id')->all()),
            'needs_help' => $scores->map(fn (array $r) => ['id' => $r['student']->ulid, 'name' => $r['student']->user->name, 'register_no' => $r['student']->register_no, 'weak' => collect($r['scores'])->filter(fn ($s) => $s < LearningProfile::TARGET)->keys()->values()->all(), 'average' => $r['scores'] === [] ? null : round(array_sum($r['scores']) / count($r['scores']), 1)])
                ->filter(fn (array $r) => $r['weak'] !== [])->sortBy('average')->values()->take(15)->all(),
        ]);
    }

    // ----- helpers ----------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    private function quizzes(Student $student): array
    {
        return QuizAttempt::query()->with('course')->where('student_id', $student->id)->whereNotNull('completed_at')->latest('id')->limit(10)->get()
            ->map(fn (QuizAttempt $a) => ['id' => $a->ulid, 'course' => $a->course->code, 'co_code' => $a->co_code, 'score' => $a->score, 'total' => $a->total, 'completed_at' => $a->completed_at?->toIso8601String()])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentQuiz(QuizAttempt $attempt): array
    {
        $done = $attempt->completed_at !== null;

        return [
            'id' => $attempt->ulid,
            'course' => ['code' => $attempt->course->code, 'title' => $attempt->course->title],
            'co_code' => $attempt->co_code,
            'total' => $attempt->total,
            'score' => $attempt->score,
            'completed' => $done,
            'questions' => collect($attempt->questions)->map(fn (array $q, int $i) => [
                'text' => $q['text'], 'options' => $q['options'],
                ...($done ? ['answer' => $q['answer'], 'chosen' => $attempt->answers[$i] ?? null, 'correct' => ($attempt->answers[$i] ?? null) === $q['answer'], 'hint' => $q['hint']] : []),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function myCourse(Student $student, string $courseId): array
    {
        return collect($this->profile->for($student)['courses'])->firstWhere('id', $courseId)
            ?? throw new BusinessRuleException('This course is not in your current semester.', 'NOT_MY_COURSE', 422);
    }

    private function me(Request $request): Student
    {
        Gate::authorize(P::PathwayUse);

        return Student::query()->where('user_id', $this->user($request)->id)->first()
            ?? throw new BusinessRuleException('The learning pathway is for students.', 'NOT_A_STUDENT', 404);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
