<?php

namespace Tests\Feature\Academics;

use App\Models\User;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Institution;
use App\Modules\Students\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SectionPlanTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CSE and ECE; a 2026 CSE batch with section A; a current term; DBMS offered to A; seven CSE students
     * (in A when `$inSection`, otherwise without a section) and one ECE student.
     *
     * @return array<string, mixed>
     */
    private function campus(bool $inSection): array
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);

        $cse = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $ece = $this->api('POST', 'departments', $admin, ['code' => 'ECE', 'name' => 'Electronics'])->json('data');
        $programme = $this->api('POST', 'programmes', $admin, ['department_id' => $cse['id'], 'code' => 'BE-CSE', 'name' => 'B.E. CSE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $eceProgramme = $this->api('POST', 'programmes', $admin, ['department_id' => $ece['id'], 'code' => 'BE-ECE', 'name' => 'B.E. ECE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $batch = $this->api('POST', 'batches', $admin, ['programme_id' => $programme['id'], 'admission_year' => 2026, 'sections' => ['A']])->json('data');
        $eceBatch = $this->api('POST', 'batches', $admin, ['programme_id' => $eceProgramme['id'], 'admission_year' => 2026, 'sections' => ['A']])->json('data');
        $sectionA = $batch['sections'][0]['id'];

        $year = $this->api('POST', 'academic-years', $admin, ['name' => '2026-27', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()])->json('data');
        $term = $this->api('POST', 'terms', $admin, ['academic_year_id' => $year['id'], 'type' => 'odd', 'name' => 'Odd 2026', 'starts_on' => now()->subWeeks(2)->toDateString(), 'ends_on' => now()->addMonths(4)->toDateString()])->json('data');
        $this->api('POST', 'terms/'.$term['id'].'/make-current', $admin)->assertOk();

        $dbms = $this->api('POST', 'courses', $admin, ['department_id' => $cse['id'], 'code' => '21CS51', 'title' => 'DBMS', 'type' => 'theory', 'credits' => 4])->json('data');
        $this->api('POST', 'course-offerings', $admin, ['course_id' => $dbms['id'], 'term_id' => $term['id'], 'section_ids' => [$sectionA]])->assertCreated();

        $students = [];

        foreach (range(1, 7) as $n) {
            $students[] = $this->api('POST', 'students', $admin, array_filter([
                'name' => "Student {$n}", 'email' => "s{$n}@example.edu", 'programme_id' => $programme['id'], 'admission_type' => 'cet', 'admitted_on' => '2026-08-01',
                'batch_id' => $batch['id'], 'section_id' => $inSection ? $sectionA : null, 'send_invite' => false,
            ], fn ($v) => $v !== null))->assertCreated()->json('data');
        }

        $outsider = $this->api('POST', 'students', $admin, [
            'name' => 'ECE Student', 'email' => 'e1@example.edu', 'programme_id' => $eceProgramme['id'], 'admission_type' => 'cet', 'admitted_on' => '2026-08-01',
            'batch_id' => $eceBatch['id'], 'section_id' => $eceBatch['sections'][0]['id'], 'send_invite' => false,
        ])->assertCreated()->json('data');

        return compact('institution', 'admin', 'batch', 'sectionA', 'term', 'students', 'outsider', 'eceBatch');
    }

    private function hod(Institution $institution, string $departmentCode, string $email): User
    {
        $hod = $this->member($institution, [], ['email' => $email]);
        $this->grantRole($hod, $institution, 'hod', Department::query()->where('code', $departmentCode)->value('id'));

        return $hod;
    }

    public function test_hod_splits_registered_students_into_sections_and_moves_them(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'batch' => $batch, 'term' => $term, 'students' => $students, 'outsider' => $outsider] = $this->campus(inSection: false);
        $hod = $this->hod($institution, 'CSE', 'hod.cse@example.edu');
        $eceHod = $this->hod($institution, 'ECE', 'hod.ece@example.edu');
        $faculty = $this->member($institution, ['faculty'], ['email' => 'f@example.edu']);

        $this->api('GET', 'batches/'.$batch['id'].'/section-plan', $hod)->assertOk()
            ->assertJsonCount(7, 'data.students')->assertJsonPath('data.unassigned', 7)->assertJsonPath('data.sections.0.name', 'A')->assertJsonPath('data.term.name', 'Odd 2026');

        // Only the batch's own HOD (or staff with allocation rights everywhere) can split it.
        $this->api('POST', 'batches/'.$batch['id'].'/section-plan/distribute', $eceHod, ['max_strength' => 3])->assertForbidden();
        $this->api('POST', 'batches/'.$batch['id'].'/section-plan/distribute', $faculty, ['max_strength' => 3])->assertForbidden();
        $this->api('POST', 'batches/'.$batch['id'].'/section-plan/distribute', $hod, ['max_strength' => 0])->assertStatus(422)->assertJsonValidationErrors('max_strength');

        // 7 students, at most 3 per section → 3 sections of 3, 2, 2 in register-number order; B and C are created.
        $this->api('POST', 'batches/'.$batch['id'].'/section-plan/distribute', $hod, ['max_strength' => 3])->assertOk()
            ->assertJsonPath('data.sections', 3)->assertJsonPath('data.students', 7)->assertJsonPath('data.created', ['B', 'C']);

        $plan = $this->api('GET', 'batches/'.$batch['id'].'/section-plan', $hod)->assertJsonPath('data.unassigned', 0)->json('data');
        $this->assertSame(['A' => 3, 'B' => 2, 'C' => 2], array_column($plan['sections'], 'students', 'name'));
        $this->assertSame([3, 3, 3], array_column($plan['sections'], 'capacity'));
        $byRegister = collect($plan['students'])->sortBy('register_no')->pluck('section')->all();
        $this->assertSame(['A', 'A', 'A', 'B', 'B', 'C', 'C'], $byRegister);

        // New sections take the batch's courses, so faculty can be allocated to them.
        $this->api('GET', 'course-offerings', $admin)->assertJsonCount(3, 'data.0.sections');

        // Manual moves: full section refused, wrong batch refused, a valid move updates the student and their registration.
        $sections = collect($plan['sections'])->pluck('id', 'name');
        $inC = collect($plan['students'])->where('section', 'C')->pluck('id')->values();
        $this->api('POST', 'sections/'.$sections['A'].'/students', $hod, ['student_ids' => [$inC[0]]])->assertStatus(422)->assertJsonPath('code', 'SECTION_FULL');
        $this->api('POST', 'sections/'.$sections['B'].'/students', $hod, ['student_ids' => [$outsider['id']]])->assertStatus(422)->assertJsonPath('code', 'STUDENT_NOT_IN_BATCH');
        $this->api('POST', 'sections/'.$sections['B'].'/students', $hod, ['student_ids' => [$inC[0]]])->assertOk()->assertJsonPath('data.moved', 1);
        $this->assertSame('B', Student::query()->where('ulid', $inC[0])->firstOrFail()->section?->name);
        $this->assertDatabaseHas('activity_log', ['event' => 'students_moved']);

        // Once attendance is being taken, re-splitting the whole batch is refused (moves are still possible).
        DB::table('attendance_sessions')->insert([
            'ulid' => (string) Str::ulid(), 'institution_id' => $institution->id, 'date' => now()->toDateString(), 'component' => 'theory',
            'offering_section_id' => DB::table('offering_sections')->value('id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->api('POST', 'batches/'.$batch['id'].'/section-plan/distribute', $hod, ['max_strength' => 4])->assertStatus(409)->assertJsonPath('code', 'SECTIONS_IN_USE');
    }

    public function test_section_is_split_into_lab_batches_and_students_moved_between_them(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'batch' => $batch, 'sectionA' => $sectionA, 'students' => $students, 'outsider' => $outsider] = $this->campus(inSection: true);
        $hod = $this->hod($institution, 'CSE', 'hod.cse@example.edu');

        // 7 students at most 1 per batch would need 7 batches; a section has 1 to 4.
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $hod, ['max_per_batch' => 1])->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_BATCHES');
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $hod, ['batch_count' => 5])->assertStatus(422)->assertJsonValidationErrors('batch_count');
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $hod, [])->assertStatus(422)->assertJsonValidationErrors(['batch_count', 'max_per_batch']);

        // At most 3 per batch → B1, B2, B3 with 3, 2, 2 students in register-number order.
        $result = $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $hod, ['max_per_batch' => 3])->assertOk()
            ->assertJsonCount(3, 'data.batches')->assertJsonCount(0, 'data.unassigned')->json('data');
        $this->assertSame(['B1' => 3, 'B2' => 2, 'B3' => 2], collect($result['batches'])->mapWithKeys(fn ($b) => [$b['name'] => count($b['students'])])->all());
        $this->assertSame($students[0]['id'], $result['batches'][0]['students'][0]['id']);

        // Moves respect the batch maximum and the section.
        [$b1, $b2] = [$result['batches'][0], $result['batches'][1]];
        $this->api('POST', 'lab-batches/'.$b1['id'].'/students', $hod, ['student_ids' => [$b2['students'][0]['id']]])->assertStatus(422)->assertJsonPath('code', 'BATCH_FULL');
        $this->api('POST', 'lab-batches/'.$b2['id'].'/students', $hod, ['student_ids' => [$outsider['id']]])->assertStatus(422)->assertJsonPath('code', 'STUDENT_NOT_IN_SECTION');
        $this->api('POST', 'lab-batches/'.$b2['id'].'/students', $hod, ['student_ids' => [$b1['students'][0]['id']]])->assertOk();
        $after = $this->api('GET', 'sections/'.$sectionA.'/lab-batches', $hod)->assertOk()->json('data.batches');
        $this->assertSame([2, 3, 2], array_map(fn ($b) => count($b['students']), $after));

        // Redistributing with a batch count replaces the old batches; a student in another section has no batch here.
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $hod, ['batch_count' => 2])->assertOk()->assertJsonCount(2, 'data.batches')
            ->assertJsonPath('data.batches.0.capacity', 4);
        $this->assertSame(7, DB::table('lab_batch_students')->count());

        // Moving a student to another section removes their lab batch there.
        $sectionB = $this->api('POST', 'batches/'.$batch['id'].'/sections', $admin, ['name' => 'B'])->assertCreated()->json('data.id');
        $this->api('POST', 'sections/'.$sectionB.'/students', $hod, ['student_ids' => [$students[0]['id']]])->assertOk();
        $this->api('GET', 'sections/'.$sectionA.'/lab-batches', $hod)->assertJsonCount(0, 'data.unassigned');
        $this->assertSame(6, DB::table('lab_batch_students')->count());
        $this->api('GET', 'batches/'.$batch['id'].'/section-plan', $hod)->assertJsonPath('data.sections.0.lab_batches', 2);
    }
}
