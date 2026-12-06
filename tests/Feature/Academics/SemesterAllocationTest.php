<?php

namespace Tests\Feature\Academics;

use App\Modules\Institution\Models\Department;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Semester-wise faculty allocation (one teacher per section and subject, one per lab batch), replacing a teacher,
 * and the readiness check that must pass before a semester's timetable is generated.
 */
class SemesterAllocationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * BE-CSE semester 1 in Odd 2026: sections A and B, A split into lab batches B1 and B2; Mathematics (theory, 3 h)
     * and Programming Lab (lab, 2 h) offered to both; three CSE teachers; an ECE department with its own HOD.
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

        $cse = $api('POST', 'departments', ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $api('POST', 'departments', ['code' => 'ECE', 'name' => 'Electronics']);
        $programme = $api('POST', 'programmes', ['department_id' => $cse['id'], 'code' => 'BE-CSE', 'name' => 'B.E. CSE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $batch = $api('POST', 'batches', ['programme_id' => $programme['id'], 'admission_year' => 2026, 'sections' => ['A', 'B']])->json('data');
        [$sectionA, $sectionB] = array_column($batch['sections'], 'id');

        $course = fn (string $code, string $title, string $type, array $hours) => $api('POST', 'courses', ['department_id' => $cse['id'], 'code' => $code, 'title' => $title, 'type' => $type, 'credits' => 3, ...$hours])->json('data');
        $maths = $api('POST', 'course-offerings', ['course_id' => $course('21MA11', 'Mathematics', 'theory', ['lecture_hours' => 3])['id'], 'term_id' => $term['id'], 'section_ids' => [$sectionA, $sectionB]])->json('data');
        $lab = $api('POST', 'course-offerings', ['course_id' => $course('21CSL17', 'Programming Lab', 'lab', ['practical_hours' => 2])['id'], 'term_id' => $term['id'], 'section_ids' => [$sectionA, $sectionB]])->json('data');
        $classOf = fn (array $offering, string $section) => collect($offering['sections'])->firstWhere('section.id', $section)['id'];

        $teacher = fn (string $name) => $api('POST', 'employees', ['name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.edu', 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'department_id' => $cse['id'], 'send_invite' => false])->json('data');
        $teachers = ['kavya' => $teacher('Kavya'), 'ravi' => $teacher('Ravi'), 'asha' => $teacher('Asha')];

        foreach ([$sectionA, $sectionA, $sectionA, $sectionA, $sectionB, $sectionB] as $i => $section) {
            $api('POST', 'students', ['name' => "Student {$i}", 'email' => "s{$i}@example.edu", 'programme_id' => $programme['id'], 'admission_type' => 'cet', 'admitted_on' => '2026-08-01', 'batch_id' => $batch['id'], 'section_id' => $section, 'send_invite' => false])->assertCreated();
        }

        $batches = $api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', ['batch_count' => 2])->assertOk()->json('data.batches');
        $api('POST', 'rooms', ['code' => 'B-101', 'type' => 'classroom', 'capacity' => 60]);
        $api('POST', 'rooms', ['code' => 'L-201', 'type' => 'laboratory', 'capacity' => 30]);
        $api('POST', 'rooms', ['code' => 'L-202', 'type' => 'laboratory', 'capacity' => 30]);
        $api('POST', 'slot-templates', ['name' => 'Day', 'working_days' => [1, 2, 3, 4, 5], 'is_default' => true, 'slots' => [
            ['label' => 'P1', 'starts_at' => '09:00', 'ends_at' => '10:00'], ['label' => 'P2', 'starts_at' => '10:00', 'ends_at' => '11:00'], ['label' => 'P3', 'starts_at' => '11:00', 'ends_at' => '12:00'],
        ]])->assertCreated();

        $hod = $this->member($institution, [], ['email' => 'hod.cse@example.edu']);
        $this->grantRole($hod, $institution, 'hod', Department::query()->where('code', 'CSE')->value('id'));
        $eceHod = $this->member($institution, [], ['email' => 'hod.ece@example.edu']);
        $this->grantRole($eceHod, $institution, 'hod', Department::query()->where('code', 'ECE')->value('id'));

        return [
            'institution' => $institution, 'term' => $term, 'programme' => $programme, 'sectionA' => $sectionA, 'sectionB' => $sectionB, 'teachers' => $teachers, 'hod' => $hod, 'eceHod' => $eceHod,
            'mathsA' => $classOf($maths, $sectionA), 'mathsB' => $classOf($maths, $sectionB), 'labA' => $classOf($lab, $sectionA), 'labB' => $classOf($lab, $sectionB),
            'b1' => $batches[0]['id'], 'b2' => $batches[1]['id'],
        ];
    }

    public function test_hod_allocates_one_teacher_per_section_subject_and_lab_batch_and_replaces(): void
    {
        $c = $this->campus();
        $hod = $c['hod'];
        ['kavya' => $kavya, 'ravi' => $ravi, 'asha' => $asha] = $c['teachers'];
        $allocate = fn (string $class, array $who, string $component, int $hours, ?string $batch = null) => $this->api('POST', 'offering-sections/'.$class.'/allocations', $hod, array_filter(['employee_id' => $who['id'], 'component' => $component, 'weekly_hours' => $hours, 'lab_batch_id' => $batch]));

        // Theory: one teacher per section; another section may have another teacher; the same teacher may add a tutorial.
        $kavyaA = $allocate($c['mathsA'], $kavya, 'theory', 3)->assertCreated()->json('data');
        $allocate($c['mathsA'], $ravi, 'theory', 3)->assertStatus(409)->assertJsonPath('code', 'ONE_TEACHER_PER_CLASS');
        $allocate($c['mathsA'], $ravi, 'tutorial', 1)->assertStatus(409)->assertJsonPath('code', 'ONE_TEACHER_PER_CLASS');
        $allocate($c['mathsA'], $kavya, 'tutorial', 1)->assertCreated();
        $allocate($c['mathsB'], $ravi, 'theory', 3)->assertCreated();

        // Labs: section A has batches, so each batch gets one teacher; B has none, so one teacher for the section.
        $allocate($c['labA'], $asha, 'lab', 2)->assertStatus(422)->assertJsonPath('code', 'LAB_BATCH_REQUIRED');
        $allocate($c['labA'], $asha, 'lab', 2, $c['b1'])->assertCreated()->assertJsonPath('data.lab_batch.name', 'B1');
        $allocate($c['labA'], $ravi, 'lab', 2, $c['b1'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_ALLOCATED');
        $allocate($c['labA'], $asha, 'lab', 2, $c['b2'])->assertCreated();
        $allocate($c['labB'], $ravi, 'lab', 2, $c['b1'])->assertStatus(422)->assertJsonPath('code', 'LAB_BATCH_INVALID');
        $allocate($c['labB'], $ravi, 'lab', 2)->assertCreated();
        $allocate($c['labB'], $kavya, 'lab', 2)->assertStatus(409)->assertJsonPath('code', 'ALREADY_ALLOCATED');

        // Replacing moves the theory and tutorial hours together; the old teacher no longer has the section.
        $this->api('PUT', 'faculty-allocations/'.$kavyaA['id'], $hod, ['employee_id' => $asha['id']])->assertOk()->assertJsonPath('data.name', 'Asha');

        $plan = $this->api('GET', 'semester-allocations?'.http_build_query(['term_id' => $c['term']['id'], 'programme_id' => $c['programme']['id'], 'semester' => 1]), $hod)
            ->assertOk()->assertJsonPath('data.registered', 0)->assertJsonCount(2, 'data.sections')->json('data');
        $maths = collect($plan['subjects'])->firstWhere('code', '21MA11');
        $this->assertSame(3, $maths['weekly_hours']);
        $this->assertSame([['Asha', 4]], collect($maths['classes'][0]['teachers'])->map(fn ($t) => [$t['employee']['name'], $t['weekly_hours']])->all());
        $lab = collect($plan['subjects'])->firstWhere('code', '21CSL17');
        $this->assertSame(['B1' => 'Asha', 'B2' => 'Asha'], collect($lab['classes'][0]['lab_batches'])->mapWithKeys(fn ($b) => [$b['name'] => $b['teacher']['employee']['name']])->all());
        $this->assertSame('Ravi', $lab['classes'][1]['lab_batches'][0]['teacher']['employee']['name']);

        // Another department's HOD cannot open or change this semester.
        $this->api('GET', 'semester-allocations?'.http_build_query(['term_id' => $c['term']['id'], 'programme_id' => $c['programme']['id'], 'semester' => 1]), $c['eceHod'])->assertForbidden();
        $this->api('PUT', 'faculty-allocations/'.$kavyaA['id'], $c['eceHod'], ['employee_id' => $ravi['id']])->assertForbidden();
    }

    public function test_generation_waits_until_the_semester_is_ready(): void
    {
        $c = $this->campus();
        $hod = $c['hod'];
        ['kavya' => $kavya, 'ravi' => $ravi, 'asha' => $asha] = $c['teachers'];
        $scope = ['term_id' => $c['term']['id'], 'programme_id' => $c['programme']['id'], 'semester' => 1];
        $readiness = fn () => $this->api('GET', 'timetable-generations/readiness?'.http_build_query($scope), $hod)->assertOk()->json('data');
        $messages = fn (array $r) => collect($r['checks'])->flatMap(fn ($check) => collect($check['items'])->where('level', 'error')->pluck('message'))->all();

        $before = $readiness();
        $this->assertFalse($before['ready']);
        $this->assertContains('No students are registered for semester 1 of B.E. CSE in Odd 2026.', $messages($before));
        $this->assertContains('Faculty allocation is missing for Mathematics – Section A.', $messages($before));
        $this->assertContains('Faculty allocation is missing for Programming Lab – Section A – Batch B2.', $messages($before));
        $this->assertContains('Faculty allocation is missing for Programming Lab – Section B.', $messages($before));
        $this->api('POST', 'timetable-generations', $hod, $scope)->assertStatus(422)->assertJsonPath('code', 'NOT_READY');

        $this->registerForTerm($c['term']['id'], [$c['sectionA'], $c['sectionB']], 1);
        $allocate = fn (string $class, array $who, string $component, int $hours, ?string $batch = null) => $this->api('POST', 'offering-sections/'.$class.'/allocations', $hod, array_filter(['employee_id' => $who['id'], 'component' => $component, 'weekly_hours' => $hours, 'lab_batch_id' => $batch]))->assertCreated();
        $allocate($c['mathsA'], $kavya, 'theory', 3);
        $allocate($c['mathsB'], $kavya, 'theory', 3);
        $allocate($c['labA'], $ravi, 'lab', 2, $c['b1']);
        $allocate($c['labA'], $asha, 'lab', 2, $c['b2']);
        $allocate($c['labB'], $ravi, 'lab', 2);

        $after = $readiness();
        $this->assertTrue($after['ready'], json_encode($messages($after)));
        $this->assertSame(0, $after['errors']);
        $this->assertContains('Lab batches have not been configured for Section B; its labs will run with the whole section.', collect($after['checks'])->flatMap(fn ($check) => collect($check['items'])->pluck('message'))->all());

        // Every section and lab batch of the semester is generated; each batch has its own lab teacher.
        $report = $this->api('POST', 'timetable-generations', $hod, [...$scope, 'seed' => 3])->assertCreated()->json('data.report');
        $this->assertSame($report['required'], $report['placed'], json_encode($report['sections']));
        $this->assertSame(['B1', 'B2'], $report['sections'][0]['lab_batches']);
    }

    public function test_other_department_hod_cannot_check_readiness(): void
    {
        $c = $this->campus();
        $this->api('GET', 'timetable-generations/readiness?'.http_build_query(['term_id' => $c['term']['id'], 'programme_id' => $c['programme']['id'], 'semester' => 1]), $c['eceHod'])->assertForbidden();
    }
}
