<?php

namespace Tests\Feature\AI;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TextInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_comments_and_complaints_are_tagged_once_and_summarised(): void
    {
        config(['ai.provider' => 'groq', 'ai.fallback' => 'none', 'ai.providers.groq.key' => 'k']);
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $student = $this->member($institution, ['student'], ['email' => 'stu@example.edu']);

        $survey = DB::table('surveys')->insertGetId(['ulid' => Str::ulid(), 'institution_id' => $institution->id, 'title' => 'Mid-sem feedback', 'kind' => 'course', 'opens_on' => now()->subWeek(), 'closes_on' => now(), 'status' => 'closed', 'created_at' => now(), 'updated_at' => now()]);
        $question = DB::table('survey_questions')->insertGetId(['ulid' => Str::ulid(), 'survey_id' => $survey, 'position' => 1, 'text' => 'Comments', 'type' => 'text']);
        foreach (['Explains with good examples.', 'ಪಾಠ ತುಂಬಾ ವೇಗವಾಗಿದೆ.', '   ', 'Lab PCs are very slow.'] as $text) {
            $response = DB::table('survey_responses')->insertGetId(['survey_id' => $survey, 'submitted_on' => now()->toDateString()]);
            DB::table('survey_answers')->insert(['survey_response_id' => $response, 'survey_question_id' => $question, 'text' => $text]);
        }
        $category = $this->api('POST', 'complaint-categories', $admin, ['name' => 'Infrastructure', 'sla_hours' => 48, 'is_restricted' => false])->json('data.id');
        DB::table('complaints')->insert(['ulid' => Str::ulid(), 'institution_id' => $institution->id, 'complaint_category_id' => DB::table('complaint_categories')->where('ulid', $category)->value('id'), 'subject' => 'Leaking roof', 'description' => 'Water leaks in lab 2.', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);

        $this->api('GET', 'ai/insights/text', $admin)->assertOk()->assertJsonPath('data.pending', 4)->assertJsonPath('data.totals.total', 0);

        Http::fake(['https://api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['items' => [
            ['id' => 1, 'sentiment' => 'positive', 'language' => 'en', 'topics' => ['Teaching examples']],
            ['id' => 2, 'sentiment' => 'negative', 'language' => 'kn', 'topics' => ['teaching pace']],
            ['id' => 3, 'sentiment' => 'negative', 'language' => 'en', 'topics' => ['lab equipment']],
            ['id' => 4, 'sentiment' => 'negative', 'language' => 'en', 'topics' => ['lab equipment', 'building repair']],
        ]])]]]])]);

        $this->api('POST', 'ai/insights/text/analyse', $admin)->assertOk()->assertJsonPath('data.tagged', 4)->assertJsonPath('data.pending', 0);
        Http::assertSent(fn (Request $r) => str_contains((string) json_encode($r['messages'], JSON_UNESCAPED_UNICODE), '[4] Leaking roof. Water leaks in lab 2.'));

        $this->api('POST', 'ai/insights/text/analyse', $admin)->assertOk()->assertJsonPath('data.tagged', 0);
        Http::assertSentCount(1);

        $summary = $this->api('GET', 'ai/insights/text?months=3', $admin)->assertOk()
            ->assertJsonPath('data.totals.negative', 3)->assertJsonPath('data.totals.positive', 1)
            ->assertJsonPath('data.languages.kn', 1)
            ->assertJsonPath('data.topics.0.topic', 'lab equipment')->assertJsonPath('data.topics.0.mentions', 2)
            ->assertJsonPath('data.complaints.0.category', 'Infrastructure')->assertJsonPath('data.complaints.0.negative', 1)
            ->assertJsonCount(3, 'data.trend')->json('data');
        $this->assertSame(4, $summary['trend'][2]['total']);
        $this->assertContains('teaching examples', array_column($summary['topics'], 'topic'));

        $this->api('GET', 'ai/insights/text', $student)->assertForbidden();
    }
}
