<?php

namespace Tests\Feature\Academics;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseEvaluationTest extends TestCase
{
    use RefreshDatabase;

    public function test_courses_start_with_cie_50_see_50_and_take_their_own_scheme_with_components(): void
    {
        $admin = $this->member($this->institution(), ['institution_admin']);
        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data.id');
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $department, 'code' => '21CSL57', 'title' => 'DBMS lab', 'type' => 'theory_lab', 'credits' => 2])
            ->assertCreated()->assertJsonPath('data.evaluation', ['cie' => 50, 'see' => 50, 'see_paper_marks' => 100, 'see_hours' => 3, 'components' => [], 'is_default' => true])->json('data.id');

        $scheme = ['cie' => 50, 'see' => 50, 'see_paper_marks' => 100, 'see_hours' => 3, 'components' => [['kind' => 'theory', 'cie' => 30, 'see' => 30], ['kind' => 'lab', 'cie' => 20, 'see' => 20]]];
        $this->api('PATCH', 'courses/'.$course, $admin, ['evaluation' => $scheme])->assertOk()
            ->assertJsonPath('data.evaluation.is_default', false)->assertJsonPath('data.evaluation.components.1', ['kind' => 'lab', 'cie' => 20, 'see' => 20]);

        $this->api('PATCH', 'courses/'.$course, $admin, ['evaluation' => [...$scheme, 'components' => [['kind' => 'theory', 'cie' => 30, 'see' => 30]]]])
            ->assertStatus(422)->assertJsonPath('code', 'EVALUATION_INVALID');
        $this->api('PATCH', 'courses/'.$course, $admin, ['evaluation' => [...$scheme, 'cie' => 0, 'see' => 0, 'components' => []]])->assertStatus(422);

        // A project course with no exam: SEE 0 needs no paper.
        $this->api('PATCH', 'courses/'.$course, $admin, ['evaluation' => ['cie' => 100, 'see' => 0, 'see_paper_marks' => 0, 'see_hours' => 0]])->assertOk()->assertJsonPath('data.evaluation.see', 0);
    }
}
