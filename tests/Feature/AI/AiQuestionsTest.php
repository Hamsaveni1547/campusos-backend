<?php

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private const GROQ = 'https://api.groq.com/openai/v1/chat/completions';

    public function test_drafts_questions_from_syllabus_and_suggests_tags(): void
    {
        config(['ai.provider' => 'groq', 'ai.fallback' => 'none', 'ai.providers.groq.key' => 'k']);
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $student = $this->member($institution, ['student'], ['email' => 'stu@example.edu']);
        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data.id');
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $department, 'code' => '21CS51', 'title' => 'DBMS', 'type' => 'theory', 'credits' => 4])->json('data.id');
        $this->api('PUT', 'courses/'.$course.'/syllabus', $admin, ['units' => [['title' => 'Relational model', 'topics' => [['title' => 'Keys']]], ['title' => 'Normalisation']]])->assertOk();
        $this->api('POST', 'courses/'.$course.'/outcomes', $admin, ['code' => 'CO2', 'description' => 'Normalise a schema to 3NF'])->assertCreated();

        $reply = fn (array $json) => Http::response(['choices' => [['message' => ['content' => json_encode($json)]]]]);
        Http::fake([self::GROQ => Http::sequence([
            $reply(['questions' => [
                ['text' => 'Which normal form removes partial dependency?', 'options' => ['1NF', '2NF', '3NF', 'BCNF'], 'answer' => '2NF'],
                ['text' => '', 'answer' => 'skipped'],
                ['text' => 'What is a transitive dependency?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'B'],
            ]]),
            $reply(['unit' => 2, 'co_code' => 'CO9', 'bloom_level' => 'apply', 'difficulty' => 'medium', 'type' => 'long', 'marks' => 10, 'reason' => 'Asks to normalise.']),
        ])]);

        $drafts = $this->api('POST', 'ai/courses/'.$course.'/questions/generate', $admin, ['unit' => 2, 'co_code' => 'CO2', 'type' => 'mcq', 'marks' => 1, 'bloom_level' => 'understand', 'difficulty' => 'easy', 'count' => 3])
            ->assertOk()->assertJsonCount(2, 'data.questions')
            ->assertJsonPath('data.questions.0.options.1', '2NF')->assertJsonPath('data.questions.0.unit', 2)->assertJsonPath('data.questions.0.co_code', 'CO2');
        Http::assertSent(fn (Request $r) => str_contains((string) json_encode($r['messages']), 'Unit 2: Normalisation') && str_contains((string) json_encode($r['messages']), 'CO2: Normalise a schema'));

        // Accepting a draft is the normal "add question" call.
        $this->api('POST', 'courses/'.$course.'/questions', $admin, $drafts->json('data.questions.0'))->assertCreated();

        // The form offers the course's units and outcomes, and only those are accepted.
        $this->api('GET', 'courses/'.$course.'/question-form', $admin)->assertOk()
            ->assertJsonPath('data.units.1.title', 'Normalisation')->assertJsonPath('data.units.0.topics.0', 'Keys')->assertJsonPath('data.outcomes.0.code', 'CO2');
        $this->api('POST', 'courses/'.$course.'/questions', $admin, [...$drafts->json('data.questions.1'), 'unit' => 9])->assertStatus(422)->assertJsonPath('code', 'UNIT_INVALID');
        $this->api('POST', 'courses/'.$course.'/questions', $admin, [...$drafts->json('data.questions.1'), 'co_code' => 'CO7'])->assertStatus(422)->assertJsonPath('code', 'OUTCOME_INVALID');

        $this->api('POST', 'ai/courses/'.$course.'/questions/suggest-tags', $admin, ['text' => 'Normalise the given relation up to 3NF.'])
            ->assertOk()->assertJsonPath('data.unit', 2)->assertJsonPath('data.co_code', null)->assertJsonPath('data.bloom_level', 'apply')->assertJsonPath('data.marks', 10);

        $this->api('POST', 'ai/courses/'.$course.'/questions/suggest-tags', $student, ['text' => 'Normalise the given relation up to 3NF.'])->assertForbidden();
    }
}
