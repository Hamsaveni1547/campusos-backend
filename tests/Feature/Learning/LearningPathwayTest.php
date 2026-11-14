<?php

namespace Tests\Feature\Learning;

use App\Models\User;
use App\Modules\Identity\Enums\UserStatus;
use Database\Factories\UserFactory;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LearningPathwayTest extends TestCase
{
    use RefreshDatabase;

    private function activate(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->forceFill(['password' => Hash::make(UserFactory::PASSWORD), 'status' => UserStatus::Active, 'email_verified_at' => now(), 'must_change_password' => false])->save();

        return $user;
    }

    private static function groq(array $json): PromiseInterface
    {
        return Http::response(['choices' => [['message' => ['content' => json_encode($json)]]]]);
    }

    public function test_pathway_quiz_plan_career_and_teacher_views(): void
    {
        config(['ai.provider' => 'groq', 'ai.fallback' => 'none', 'ai.providers.groq.key' => 'k']);
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);

        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $programme = $this->api('POST', 'programmes', $admin, ['department_id' => $department['id'], 'code' => 'BE-CSE', 'name' => 'B.E. CSE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $batch = $this->api('POST', 'batches', $admin, ['programme_id' => $programme['id'], 'admission_year' => 2026, 'sections' => ['A']])->json('data');
        $section = $batch['sections'][0]['id'];
        $year = $this->api('POST', 'academic-years', $admin, ['name' => '2026-27', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()])->json('data');
        $term = $this->api('POST', 'terms', $admin, ['academic_year_id' => $year['id'], 'type' => 'odd', 'name' => 'Odd 2026', 'starts_on' => now()->subWeeks(3)->toDateString(), 'ends_on' => now()->addMonths(4)->toDateString()])->json('data');
        $this->api('POST', 'terms/'.$term['id'].'/make-current', $admin);
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $department['id'], 'code' => '21CS51', 'title' => 'Database Management Systems', 'type' => 'theory', 'credits' => 4, 'textbooks' => ['Fundamentals of Database Systems, Elmasri and Navathe']])->json('data');
        $this->api('PUT', 'courses/'.$course['id'].'/syllabus', $admin, ['units' => [['title' => 'ER model'], ['title' => 'Normalisation']], 'textbooks' => ['Fundamentals of Database Systems, Elmasri and Navathe']])->assertOk();
        $offering = $this->api('POST', 'course-offerings', $admin, ['course_id' => $course['id'], 'term_id' => $term['id'], 'section_ids' => [$section]])->json('data');
        $class = $offering['sections'][0]['id'];
        $kavya = $this->api('POST', 'employees', $admin, ['name' => 'Dr. Kavya', 'email' => 'kavya@example.edu', 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'send_invite' => false])->json('data');
        $this->api('POST', 'offering-sections/'.$class.'/allocations', $admin, ['employee_id' => $kavya['id'], 'component' => 'theory', 'weekly_hours' => 4]);

        $ids = [];
        foreach (['asha', 'bala'] as $name) {
            $ids[$name] = $this->api('POST', 'students', $admin, ['name' => ucfirst($name), 'email' => "{$name}@example.edu", 'programme_id' => $programme['id'], 'admission_type' => 'cet', 'admitted_on' => now()->subWeeks(3)->toDateString(), 'batch_id' => $batch['id'], 'section_id' => $section, 'send_invite' => false])->assertCreated()->json('data.id');
            $this->api('POST', 'me/term-registration', $this->activate("{$name}@example.edu"), ['elective_offering_ids' => []])->assertOk();
        }
        $kavya = $this->activate('kavya@example.edu');
        [$asha, $bala] = [User::query()->where('email', 'asha@example.edu')->first(), User::query()->where('email', 'bala@example.edu')->first()];

        foreach ([['CO1', 'Draw ER diagrams', 'apply'], ['CO2', 'Normalise relations to 3NF', 'analyse']] as [$code, $text, $bloom]) {
            $this->api('POST', 'courses/'.$course['id'].'/outcomes', $admin, ['code' => $code, 'description' => $text, 'bloom_level' => $bloom])->assertCreated();
        }
        $group = $this->api('POST', 'offerings/'.$offering['id'].'/assessment-groups', $kavya, ['name' => 'IA tests', 'weight' => 30])->json('data.id');
        foreach ([['IA1', ['CO1'], 36, 24], ['IA2', ['CO2'], 32, 12]] as [$name, $codes, $ashaMarks, $balaMarks]) {
            $test = $this->api('POST', 'assessment-groups/'.$group.'/assessments', $kavya, ['name' => $name, 'kind' => 'test', 'max_marks' => 40, 'outcome_codes' => $codes])->json('data.id');
            $this->api('PUT', 'assessments/'.$test.'/marks', $kavya, ['class' => $class, 'marks' => [$ids['asha'] => ['marks' => $ashaMarks, 'status' => 'present'], $ids['bala'] => ['marks' => $balaMarks, 'status' => 'present']]])->assertOk();
        }

        // Profile: Bala is on track for CO1 (60%) and needs work on CO2 (30%); class average for CO2 is 55%.
        $me = $this->api('GET', 'me/learning', $bala)->assertOk()->assertJsonPath('data.courses.0.code', '21CS51')->json('data');
        $this->assertSame(['on_track', 'needs_work'], array_column($me['courses'][0]['outcomes'], 'level'));
        $this->assertSame(55.0, (float) $me['courses'][0]['outcomes'][1]['class_average']);
        $this->assertSame(['CO2'], array_column($me['weak_outcomes'], 'code'));
        $this->assertSame('software_developer', $me['tracks'][0]['key'], 'database results count most for software development');
        $this->assertSame(['Normalisation'], [$me['courses'][0]['units'][1]['title']]);

        $this->api('PUT', 'me/learning/goal', $bala, ['track' => 'astronaut'])->assertStatus(422);
        $this->api('PUT', 'me/learning/goal', $bala, ['track' => 'software_developer'])->assertOk();

        $quizQuestions = collect(range(1, 5))->map(fn (int $n) => ['text' => "Which normal form removes dependency {$n}?", 'options' => ['1NF', '2NF', '3NF', 'BCNF'], 'answer' => 2, 'hint' => 'Think about transitive dependencies.'])->all();
        Http::fake(['https://api.groq.com/*' => Http::sequence([
            self::groq(['questions' => $quizQuestions]),
            self::groq(['summary' => 'Focus on normalisation.', 'weeks' => [['title' => 'Week 1', 'tasks' => ['Read Elmasri chapter 14']], ['title' => 'Week 2', 'tasks' => ['Solve 10 problems']]], 'tip' => 'Study daily.']),
            self::groq(['summary' => 'Good start.', 'strengths' => ['Databases'], 'learn_next' => [['skill' => 'Git', 'why' => 'Every team uses it', 'resource' => 'git-scm.com book']], 'project' => 'A library app with SQL.']),
        ])]);

        $quiz = $this->api('POST', 'me/learning/quizzes', $bala, ['course_id' => $course['id'], 'co_code' => 'CO2'])->assertCreated()->assertJsonCount(5, 'data.questions')->json('data');
        $this->assertArrayNotHasKey('answer', $quiz['questions'][0], 'answers stay on the server until submitted');
        Http::assertSent(fn (Request $r) => str_contains((string) json_encode($r['messages']), 'Normalise relations to 3NF') && ! str_contains((string) json_encode($r['messages']), 'Bala'));

        $this->api('POST', 'me/learning/quizzes/'.$quiz['id'].'/submit', $asha, ['answers' => [2, 2, 2, 2, 2]])->assertNotFound();
        $this->api('POST', 'me/learning/quizzes/'.$quiz['id'].'/submit', $bala, ['answers' => [2, 2, 1, null, 2]])->assertOk()
            ->assertJsonPath('data.score', 3)->assertJsonPath('data.questions.2.correct', false)->assertJsonPath('data.questions.2.answer', 2);
        $this->api('POST', 'me/learning/quizzes/'.$quiz['id'].'/submit', $bala, ['answers' => [2, 2, 2, 2, 2]])->assertStatus(422)->assertJsonPath('code', 'QUIZ_DONE');

        $this->api('POST', 'me/learning/plan', $bala, ['course_id' => $course['id']])->assertOk()->assertJsonPath('data.weeks.0.tasks.0', 'Read Elmasri chapter 14');
        Http::assertSent(fn (Request $r) => str_contains((string) json_encode($r['messages']), 'Elmasri') && str_contains((string) json_encode($r['messages']), 'Unit 2: Normalisation'));
        $this->api('POST', 'me/learning/career-advice', $bala)->assertOk()->assertJsonPath('data.track.key', 'software_developer')->assertJsonPath('data.learn_next.0.skill', 'Git');

        $this->api('GET', 'me/learning', $bala)->assertOk()->assertJsonPath('data.goal', 'software_developer')->assertJsonPath('data.quizzes.0.score', 3);

        // Teacher: weak outcomes of the class and one student's pathway.
        $this->api('GET', 'classes/'.$class.'/learning', $kavya)->assertOk()
            ->assertJsonPath('data.outcomes.1.code', 'CO2')->assertJsonPath('data.outcomes.1.below_target', 1)
            ->assertJsonPath('data.needs_help.0.name', 'Bala')->assertJsonPath('data.needs_help.0.weak', ['CO2']);
        $this->api('GET', 'students/'.$ids['bala'].'/learning', $kavya)->assertOk()->assertJsonPath('data.student.name', 'Bala');
        $this->api('GET', 'students/'.$ids['bala'].'/learning', $asha)->assertForbidden();
        $this->api('GET', 'me/learning', $kavya)->assertForbidden();
    }
}
