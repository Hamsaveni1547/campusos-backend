<?php

namespace Tests\Feature\QuestionBank;

use App\Modules\QuestionBank\Models\PaperBlueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaperPatternApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_patterns_from_templates_custom_mixed_marks_checks_and_old_blueprints(): void
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $student = $this->member($institution, ['student'], ['email' => 'stu@example.edu']);
        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data.id');
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $department, 'code' => '21CS51', 'title' => 'DBMS', 'type' => 'theory', 'credits' => 4])->json('data.id');

        $templates = $this->api('GET', 'qbank/pattern-templates', $admin)->assertOk()->json('data');
        $this->assertSame(['vtu_see_100', 'ia_50', 'autonomous_see_100', 'two_section_choice_30'], array_column($templates, 'key'));
        $this->assertSame(100.0, (float) $templates[0]['summary']['answerable_marks']);
        $this->api('GET', 'qbank/pattern-templates', $student)->assertForbidden();

        // From a template.
        $see = $this->api('POST', 'courses/'.$course.'/paper-patterns', $admin, ['name' => 'DBMS SEE', 'template' => 'vtu_see_100'])->assertCreated()
            ->assertJsonPath('data.duration_minutes', 180)->assertJsonPath('data.questions', 10)->assertJsonPath('data.places', 30)
            ->assertJsonPath('data.structure.sections.0.slots.1.number', 2)->assertJsonPath('data.structure.sections.0.slots.1.parts.2.label', 'c')
            ->json('data');
        $this->assertSame('semester_end', PaperBlueprint::query()->where('ulid', $see['id'])->value('exam_kind'));

        // Live check while building: mixed marks in one section, problems reported, nothing saved.
        $mixed = ['max_marks' => 15, 'sections' => [['title' => 'Section A', 'slots' => [['marks' => 2], ['marks' => 5], ['marks' => 3], ['marks' => 5]]]]];
        $this->api('POST', 'paper-patterns/check', $admin, ['structure' => $mixed])->assertOk()
            ->assertJsonPath('data.answerable_marks', 15)->assertJsonPath('data.issues', [])->assertJsonPath('data.instructions.0', 'Section A: answer all questions.');
        $this->api('POST', 'paper-patterns/check', $admin, ['structure' => [...$mixed, 'max_marks' => 20]])->assertOk()
            ->assertJsonPath('data.issues.0.path', 'max_marks');

        $this->api('POST', 'courses/'.$course.'/paper-patterns', $admin, ['name' => 'Bad', 'structure' => [...$mixed, 'max_marks' => 20]])
            ->assertStatus(422)->assertJsonPath('code', 'PATTERN_INVALID')->assertJsonPath('context.issues.0.path', 'max_marks');

        $quiz = $this->api('POST', 'courses/'.$course.'/paper-patterns', $admin, ['name' => 'Quiz', 'duration_minutes' => 45, 'structure' => $mixed])->assertCreated()->json('data.id');
        $this->api('PUT', 'paper-patterns/'.$quiz, $admin, ['name' => 'Quiz 1', 'structure' => [...$mixed, 'notes' => ['Draw neat diagrams.']]])->assertOk()
            ->assertJsonPath('data.name', 'Quiz 1')->assertJsonPath('data.instructions.2', 'Draw neat diagrams.');

        // The old flat list keeps working: it lists the new pattern with its true total.
        $this->api('GET', 'courses/'.$course.'/paper-blueprints', $admin)->assertOk()->assertJsonFragment(['name' => 'DBMS SEE', 'total_marks' => 100]);

        // An old flat blueprint opens as a converted pattern.
        $old = $this->api('POST', 'courses/'.$course.'/paper-blueprints', $admin, ['name' => 'Old', 'duration_minutes' => 180, 'avoid_recent_papers' => 0, 'sections' => [
            ['name' => 'Part A', 'type' => 'short', 'marks' => 2, 'count' => 5], ['name' => 'Part B', 'type' => 'long', 'marks' => 10, 'count' => 3, 'attempt' => 2],
        ]])->assertCreated()->json('data.id');
        $this->api('GET', 'paper-patterns/'.$old, $admin)->assertOk()->assertJsonPath('data.converted', true)->assertJsonPath('data.answerable_marks', 30)
            ->assertJsonPath('data.structure.sections.1.rule', ['type' => 'any', 'count' => 2]);
    }
}
