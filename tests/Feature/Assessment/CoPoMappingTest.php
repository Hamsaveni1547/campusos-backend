<?php

namespace Tests\Feature\Assessment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CoPoMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_programme_outcomes_from_nba_defaults_and_a_course_co_po_matrix(): void
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $cse = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $programme = $this->api('POST', 'programmes', $admin, ['department_id' => $cse['id'], 'code' => 'BE-CSE', 'name' => 'B.E. Computer Science', 'level' => 'ug', 'duration_years' => 4, 'regulation' => '2022 Scheme'])->json('data.id');
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $cse['id'], 'code' => '21CS51', 'title' => 'DBMS', 'type' => 'theory', 'credits' => 4])->json('data.id');
        $co1 = $this->api('POST', 'courses/'.$course.'/outcomes', $admin, ['code' => 'CO1', 'description' => 'Design ER models'])->json('data.id');
        $co2 = $this->api('POST', 'courses/'.$course.'/outcomes', $admin, ['code' => 'CO2', 'description' => 'Normalise relations'])->json('data.id');

        // NBA PO1–PO12 and two PSOs to rename.
        $pos = $this->api('POST', 'programmes/'.$programme.'/outcomes/defaults', $admin)->assertOk()->assertJsonCount(14, 'data')
            ->assertJsonPath('data.0.code', 'PO1')->assertJsonPath('data.13.code', 'PSO2')->assertJsonPath('data.13.is_specific', true)->json('data');
        $edited = [...array_map(fn ($p) => ['code' => $p['code'], 'title' => $p['title']], array_slice($pos, 0, 12)), ['code' => 'PSO1', 'title' => 'Design data-centric applications']];
        $this->api('PUT', 'programmes/'.$programme.'/outcomes', $admin, ['outcomes' => $edited])->assertOk()->assertJsonCount(13, 'data')->assertJsonPath('data.12.title', 'Design data-centric applications');
        $po = fn (string $code) => collect($this->api('GET', 'programmes/'.$programme.'/outcomes', $admin)->json('data'))->firstWhere('code', $code)['id'];

        // CO1 → PO1 3, PO3 2; CO2 → PO1 1. Average for PO1 = 2.
        $this->api('PUT', 'courses/'.$course.'/co-po', $admin, ['programme_id' => $programme, 'cells' => [
            ['co' => $co1, 'po' => $po('PO1'), 'level' => 3], ['co' => $co1, 'po' => $po('PO3'), 'level' => 2], ['co' => $co2, 'po' => $po('PO1'), 'level' => 1], ['co' => $co2, 'po' => $po('PO2'), 'level' => 0],
        ]])->assertOk()->assertJsonCount(3, 'data.cells')->assertJsonPath('data.averages.'.$po('PO1'), 2)->assertJsonPath('data.averages.'.$po('PO2'), null);

        $this->api('GET', 'courses/'.$course.'/co-po', $admin)->assertOk()->assertJsonPath('data.programme.id', $programme)->assertJsonCount(2, 'data.cos')->assertJsonCount(13, 'data.pos');

        $faculty = $this->member($institution, ['student'], ['email' => 's@example.edu']);
        $this->api('PUT', 'courses/'.$course.'/co-po', $faculty, ['programme_id' => $programme, 'cells' => []])->assertForbidden();
    }
}
