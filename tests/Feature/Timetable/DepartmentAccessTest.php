<?php

namespace Tests\Feature\Timetable;

use App\Models\User;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Institution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An HOD works only on their own department's subjects, curriculum, allocations, period templates and timetables;
 * the institution admin works on every department.
 */
class DepartmentAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Two departments (CSE, ECE), each with a programme, a section, a course offered this term and a teacher.
     *
     * @return array<string, mixed>
     */
    private function campus(): array
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $api = fn (string $method, string $uri, array $data = []) => $this->api($method, $uri, $admin, $data);

        $year = $api('POST', 'academic-years', ['name' => '2026-27', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()])->json('data');
        $term = $api('POST', 'terms', ['academic_year_id' => $year['id'], 'type' => 'odd', 'name' => 'Odd 2026', 'starts_on' => now()->startOfWeek()->toDateString(), 'ends_on' => now()->startOfWeek()->addWeeks(10)->toDateString()])->json('data');
        $api('POST', 'terms/'.$term['id'].'/make-current')->assertOk();
        $template = $api('POST', 'slot-templates', ['name' => 'College day', 'working_days' => [1, 2, 3, 4, 5], 'is_default' => true, 'slots' => [
            ['label' => 'P1', 'starts_at' => '09:00', 'ends_at' => '10:00'], ['label' => 'P2', 'starts_at' => '10:00', 'ends_at' => '11:00'],
        ]])->assertCreated()->json('data');

        $departments = [];

        foreach (['CSE', 'ECE'] as $code) {
            $department = $api('POST', 'departments', ['code' => $code, 'name' => $code.' department'])->json('data');
            $programme = $api('POST', 'programmes', ['department_id' => $department['id'], 'code' => 'BE-'.$code, 'name' => 'B.E. '.$code, 'level' => 'ug', 'duration_years' => 4])->json('data');
            $batch = $api('POST', 'batches', ['programme_id' => $programme['id'], 'admission_year' => 2026, 'sections' => ['A']])->json('data');
            $course = $api('POST', 'courses', ['department_id' => $department['id'], 'code' => '21'.$code.'51', 'title' => $code.' Theory', 'type' => 'theory', 'credits' => 3])->json('data');
            $offering = $api('POST', 'course-offerings', ['course_id' => $course['id'], 'term_id' => $term['id'], 'section_ids' => [$batch['sections'][0]['id']]])->json('data');
            $teacher = $api('POST', 'employees', ['name' => 'Teacher '.$code, 'email' => strtolower($code).'.teacher@example.edu', 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'department_id' => $department['id'], 'send_invite' => false])->json('data');
            $curriculum = $api('POST', 'curricula', ['programme_id' => $programme['id'], 'regulation' => '2022 Scheme'])->assertCreated()->json('data');
            $timetable = $api('POST', 'timetables', ['term_id' => $term['id'], 'section_id' => $batch['sections'][0]['id'], 'slot_template_id' => $template['id']])->assertCreated()->json('data');

            $departments[$code] = compact('department', 'programme', 'course', 'offering', 'teacher', 'curriculum', 'timetable') + ['batch' => $batch['id'], 'section' => $batch['sections'][0]['id'], 'class' => $offering['sections'][0]['id']];
        }

        return compact('institution', 'admin', 'term', 'template', 'departments');
    }

    private function hod(Institution $institution, string $code): User
    {
        $hod = $this->member($institution, [], ['email' => 'hod.'.strtolower($code).'@example.edu']);
        $this->grantRole($hod, $institution, 'hod', Department::query()->where('code', $code)->value('id'));

        return $hod;
    }

    public function test_hod_is_refused_another_departments_records(): void
    {
        ['institution' => $institution, 'term' => $term, 'departments' => ['CSE' => $cse, 'ECE' => $ece]] = $this->campus();
        $hod = $this->hod($institution, 'CSE');
        $refused = fn (string $method, string $uri, array $data = []) => $this->api($method, $uri, $hod, $data)->assertForbidden();

        // Subjects.
        $refused('POST', 'courses', ['department_id' => $ece['department']['id'], 'code' => 'X1', 'title' => 'Not mine', 'type' => 'theory', 'credits' => 3])->assertJsonPath('code', 'OUTSIDE_DEPARTMENT');
        $refused('PATCH', 'courses/'.$ece['course']['id'], ['title' => 'Renamed']);
        $refused('DELETE', 'courses/'.$ece['course']['id']);

        // Curriculum.
        $refused('GET', 'curricula/'.$ece['curriculum']['id']);
        $refused('PUT', 'curricula/'.$ece['curriculum']['id'].'/entries', ['entries' => []]);

        // Teacher allocation: another department's class, and another department's teacher for my class.
        $refused('POST', 'offering-sections/'.$ece['class'].'/allocations', ['employee_id' => $ece['teacher']['id'], 'component' => 'theory', 'weekly_hours' => 3]);
        $refused('POST', 'offering-sections/'.$cse['class'].'/allocations', ['employee_id' => $ece['teacher']['id'], 'component' => 'theory', 'weekly_hours' => 3]);

        // Timetables and generation.
        $refused('GET', 'timetables/'.$ece['timetable']['id']);
        $refused('POST', 'timetables/'.$ece['timetable']['id'].'/publish');
        $refused('DELETE', 'timetables/'.$ece['timetable']['id']);
        $refused('POST', 'timetable-generations', ['term_id' => $term['id'], 'programme_id' => $ece['programme']['id'], 'semester' => 1]);
        $this->assertSame([$cse['timetable']['id']], array_column($this->api('GET', 'timetables?term_id='.$term['id'], $hod)->assertOk()->json('data'), 'id'));

        // Their own department works.
        $this->api('PATCH', 'courses/'.$cse['course']['id'], $hod, ['title' => 'CSE Theory (revised)'])->assertOk();
        $this->api('POST', 'offering-sections/'.$cse['class'].'/allocations', $hod, ['employee_id' => $cse['teacher']['id'], 'component' => 'theory', 'weekly_hours' => 3])->assertCreated();
        $this->api('GET', 'timetables/'.$cse['timetable']['id'], $hod)->assertOk();
    }

    public function test_student_lists_and_published_timetables_print_as_pdf_for_the_own_department_only(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'term' => $term, 'template' => $template, 'departments' => ['CSE' => $cse, 'ECE' => $ece]] = $this->campus();
        $hod = $this->hod($institution, 'CSE');

        foreach (range(1, 4) as $i) {
            $this->api('POST', 'students', $admin, [
                'name' => "Student {$i}", 'email' => "s{$i}@example.edu", 'programme_id' => $cse['programme']['id'], 'admission_type' => 'cet', 'admitted_on' => '2026-08-01',
                'batch_id' => $cse['batch'], 'section_id' => $cse['section'], 'send_invite' => false,
            ]);
        }

        $labBatch = $this->api('POST', 'sections/'.$cse['section'].'/lab-batches/distribute', $hod, ['batch_count' => 2])->assertOk()->json('data.batches.0');
        $pdf = fn (User $user, array $query) => $this->api('GET', 'students/list-pdf?'.http_build_query($query), $user);

        $pdf($hod, ['by' => 'section', 'section_id' => $cse['section']])->assertOk()->assertHeader('content-type', 'application/pdf');
        $pdf($hod, ['by' => 'lab_batch', 'lab_batch_id' => $labBatch['id']])->assertOk()->assertHeader('content-type', 'application/pdf');
        $pdf($hod, ['by' => 'semester', 'programme_id' => $cse['programme']['id'], 'semester' => 1])->assertOk();
        $pdf($hod, ['by' => 'department', 'department_id' => $ece['department']['id']])->assertForbidden()->assertJsonPath('code', 'OUTSIDE_DEPARTMENT');
        $pdf($admin, ['by' => 'department', 'department_id' => $ece['department']['id']])->assertOk();

        // Timetables: only published ones print.
        $timetablePdf = fn (User $user, array $query) => $this->api('GET', 'timetables/pdf?'.http_build_query(['term_id' => $term['id'], ...$query]), $user);
        $this->api('POST', 'offering-sections/'.$cse['class'].'/allocations', $hod, ['employee_id' => $cse['teacher']['id'], 'component' => 'theory', 'weekly_hours' => 3])->assertCreated();
        $this->api('POST', 'timetables/'.$cse['timetable']['id'].'/entries', $hod, ['day_of_week' => 1, 'time_slot_id' => $template['slots'][0]['id'], 'offering_section_id' => $cse['class'], 'employee_id' => $cse['teacher']['id']])->assertSuccessful();
        $timetablePdf($hod, ['by' => 'section', 'section_id' => $cse['section']])->assertNotFound()->assertJsonPath('code', 'NOT_PUBLISHED');

        $this->api('POST', 'timetables/'.$cse['timetable']['id'].'/publish', $hod)->assertOk();
        $timetablePdf($hod, ['by' => 'section', 'section_id' => $cse['section']])->assertOk()->assertHeader('content-type', 'application/pdf');
        $timetablePdf($hod, ['by' => 'semester', 'programme_id' => $cse['programme']['id'], 'semester' => 1])->assertOk();
        $timetablePdf($hod, ['by' => 'lab_batch', 'lab_batch_id' => $labBatch['id']])->assertOk();
        $timetablePdf($hod, ['by' => 'faculty', 'employee_id' => $cse['teacher']['id']])->assertOk();
        $timetablePdf($hod, ['by' => 'faculty', 'employee_id' => $ece['teacher']['id']])->assertForbidden();
        $timetablePdf($hod, ['by' => 'section', 'section_id' => $ece['section']])->assertForbidden();
    }

    public function test_hod_keeps_department_periods_and_cannot_change_the_college_template(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'template' => $college] = $this->campus();
        $cseHod = $this->hod($institution, 'CSE');
        $eceHod = $this->hod($institution, 'ECE');
        $slots = [['label' => 'P1', 'starts_at' => '08:30', 'ends_at' => '09:30'], ['label' => 'P2', 'starts_at' => '09:30', 'ends_at' => '10:30']];

        $this->api('PATCH', 'slot-templates/'.$college['id'], $cseHod, ['name' => 'Mine now'])->assertForbidden()->assertJsonPath('code', 'OUTSIDE_DEPARTMENT');

        $own = $this->api('POST', 'slot-templates', $cseHod, ['name' => 'CSE day', 'working_days' => [1, 2, 3, 4, 5, 6], 'is_default' => true, 'slots' => $slots])
            ->assertCreated()->assertJsonPath('data.department.name', 'CSE department')->json('data');

        // The college default stays the default for everyone else.
        $this->assertTrue(collect($this->api('GET', 'slot-templates', $admin)->json('data'))->firstWhere('id', $college['id'])['is_default']);
        $this->assertSame([$college['id']], array_column($this->api('GET', 'slot-templates', $eceHod)->assertOk()->json('data'), 'id'));
        $this->api('DELETE', 'slot-templates/'.$own['id'], $eceHod)->assertForbidden();
        $this->api('PATCH', 'slot-templates/'.$own['id'], $admin, ['name' => 'CSE regular day'])->assertOk();
    }
}
