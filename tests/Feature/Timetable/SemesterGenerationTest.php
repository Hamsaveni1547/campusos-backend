<?php

namespace Tests\Feature\Timetable;

use App\Models\User;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Institution\Models\Department;
use App\Modules\Timetable\Models\TimetableEntry;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SemesterGenerationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * BE-CSE 2026 (semester 1) with sections A (4 students, lab batches B1 and B2) and B (2 students, no batches);
     * a BE-ECE section of semester 1 that must not be touched; theory DBMS (Kavya) for A and B, theory AI (Ravi) for
     * A; DBMS lab for A and B (Kavya) and AI lab for A (Ravi); one classroom, two laboratories; P1, P2, break, P3,
     * Monday to Saturday.
     *
     * @return array<string, mixed>
     */
    private function campus(): array
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $api = fn (string $method, string $uri, array $data = []) => $this->api($method, $uri, $admin, $data);

        $cse = $api('POST', 'departments', ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $ece = $api('POST', 'departments', ['code' => 'ECE', 'name' => 'Electronics'])->json('data');
        $programme = $api('POST', 'programmes', ['department_id' => $cse['id'], 'code' => 'BE-CSE', 'name' => 'B.E. CSE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $eceProgramme = $api('POST', 'programmes', ['department_id' => $ece['id'], 'code' => 'BE-ECE', 'name' => 'B.E. ECE', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $batch = $api('POST', 'batches', ['programme_id' => $programme['id'], 'admission_year' => 2026, 'sections' => ['A', 'B']])->json('data');
        $eceBatch = $api('POST', 'batches', ['programme_id' => $eceProgramme['id'], 'admission_year' => 2026, 'sections' => ['A']])->json('data');
        [$sectionA, $sectionB] = array_column($batch['sections'], 'id');
        $eceSection = $eceBatch['sections'][0]['id'];

        $year = $api('POST', 'academic-years', ['name' => '2026-27', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()])->json('data');
        $term = $api('POST', 'terms', ['academic_year_id' => $year['id'], 'type' => 'odd', 'name' => 'Odd 2026', 'starts_on' => now()->startOfWeek()->toDateString(), 'ends_on' => now()->startOfWeek()->addWeeks(10)->subDay()->toDateString()])->json('data');
        $api('POST', 'terms/'.$term['id'].'/make-current')->assertOk();

        $api('POST', 'rooms', ['code' => 'B-101', 'type' => 'classroom', 'capacity' => 60]);
        $api('POST', 'rooms', ['code' => 'L-201', 'type' => 'laboratory', 'capacity' => 30]);
        $api('POST', 'rooms', ['code' => 'L-202', 'type' => 'laboratory', 'capacity' => 30]);

        $course = fn (string $code, string $title, string $type, string $department = 'cse') => $api('POST', 'courses', ['department_id' => $department === 'cse' ? $cse['id'] : $ece['id'], 'code' => $code, 'title' => $title, 'type' => $type, 'credits' => 2])->json('data');
        $offer = fn (array $c, array $sections) => $api('POST', 'course-offerings', ['course_id' => $c['id'], 'term_id' => $term['id'], 'section_ids' => $sections])->json('data');
        $classOf = fn (array $offering, string $section) => collect($offering['sections'])->firstWhere('section.id', $section)['id'];

        $dbms = $offer($course('21CS51', 'DBMS', 'theory'), [$sectionA, $sectionB]);
        $ai = $offer($course('21CS52', 'AI', 'theory'), [$sectionA]);
        $dbmsLab = $offer($course('21CSL55', 'DBMS Lab', 'lab'), [$sectionA, $sectionB]);
        $aiLab = $offer($course('21CSL56', 'AI Lab', 'lab'), [$sectionA]);
        $eceTheory = $offer($course('21EC51', 'Signals', 'theory', 'ece'), [$eceSection]);

        $teacher = fn (string $name, string $email, string $department) => $api('POST', 'employees', ['name' => $name, 'email' => $email, 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'department_id' => $department, 'send_invite' => false])->json('data');
        $kavya = $teacher('Dr. Kavya', 'kavya@example.edu', $cse['id']);
        $ravi = $teacher('Dr. Ravi', 'ravi@example.edu', $cse['id']);
        $meena = $teacher('Dr. Meena', 'meena@example.edu', $ece['id']);

        $allocate = fn (string $class, array $who, string $component, int $hours) => $api('POST', 'offering-sections/'.$class.'/allocations', ['employee_id' => $who['id'], 'component' => $component, 'weekly_hours' => $hours])->assertCreated();
        $allocate($classOf($dbms, $sectionA), $kavya, 'theory', 3);
        $allocate($classOf($dbms, $sectionB), $kavya, 'theory', 3);
        $allocate($classOf($ai, $sectionA), $ravi, 'theory', 2);
        $allocate($classOf($dbmsLab, $sectionA), $kavya, 'lab', 2);
        $allocate($classOf($dbmsLab, $sectionB), $kavya, 'lab', 2);
        $allocate($classOf($aiLab, $sectionA), $ravi, 'lab', 2);
        $allocate($classOf($eceTheory, $eceSection), $meena, 'theory', 2);

        foreach ([[$sectionA, 4, $batch], [$sectionB, 2, $batch], [$eceSection, 2, $eceBatch]] as $n => [$section, $count, $sectionBatch]) {
            for ($i = 1; $i <= $count; $i++) {
                $api('POST', 'students', [
                    'name' => "Student {$n}-{$i}", 'email' => "s{$n}{$i}@example.edu", 'programme_id' => $sectionBatch === $batch ? $programme['id'] : $eceProgramme['id'],
                    'admission_type' => 'cet', 'admitted_on' => '2026-08-01', 'batch_id' => $sectionBatch['id'], 'section_id' => $section, 'send_invite' => false,
                ])->assertCreated();
            }
        }

        $api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', ['batch_count' => 2])->assertOk()->assertJsonCount(2, 'data.batches');

        $api('POST', 'slot-templates', ['name' => 'Regular day', 'working_days' => [1, 2, 3, 4, 5, 6], 'is_default' => true, 'slots' => [
            ['label' => 'P1', 'starts_at' => '09:00', 'ends_at' => '10:00'],
            ['label' => 'P2', 'starts_at' => '10:00', 'ends_at' => '11:00'],
            ['label' => 'Break', 'starts_at' => '11:00', 'ends_at' => '11:15', 'is_break' => true],
            ['label' => 'P3', 'starts_at' => '11:15', 'ends_at' => '12:15'],
        ]])->assertCreated();

        $this->registerForTerm($term['id'], [$sectionA, $sectionB, $eceSection], 1);

        return compact('institution', 'admin', 'programme', 'term', 'sectionA', 'sectionB', 'eceSection', 'kavya', 'ravi', 'aiLab', 'dbms', 'dbmsLab', 'cse', 'classOf');
    }

    /**
     * @return Collection<int, TimetableEntry>
     */
    private function entries(string $sectionUlid): Collection
    {
        return TimetableEntry::query()->with(['slot', 'class.offering.course', 'labBatch', 'room'])->whereHas('timetable.section', fn ($q) => $q->where('ulid', $sectionUlid))->get();
    }

    public function test_semester_generation_runs_lab_batches_in_parallel_and_keeps_sections_labs_apart(): void
    {
        ['admin' => $admin, 'programme' => $programme, 'term' => $term, 'sectionA' => $sectionA, 'sectionB' => $sectionB, 'eceSection' => $eceSection] = $this->campus();
        $scope = ['term_id' => $term['id'], 'programme_id' => $programme['id'], 'semester' => 1];

        // Preview: the semester's sections with lab batches, classes and teachers, rooms and teaching weeks.
        $preview = $this->api('GET', 'timetable-generations/preview?'.http_build_query($scope), $admin)->assertOk()
            ->assertJsonCount(2, 'data.sections')->assertJsonPath('data.rooms.laboratories', 2)->assertJsonPath('data.periods_per_week', 18)
            ->assertJsonPath('data.term.weeks', 10)->json('data');
        $this->assertSame(['B1', 'B2'], array_column($preview['sections'][0]['lab_batches'], 'name'));
        $this->assertSame([], $preview['sections'][1]['lab_batches']);
        $this->api('GET', 'timetable-generations/preview?'.http_build_query(['term_id' => $term['id'], 'semester' => 1]), $admin)->assertStatus(422)->assertJsonValidationErrors('programme_id');

        $report = $this->api('POST', 'timetable-generations', $admin, [...$scope, 'seed' => 7])->assertCreated()->json('data.report');
        // A: DBMS 3 + AI 2 + two lab sessions of 2 = 9; B: DBMS 3 + DBMS lab 2 = 5.
        $this->assertSame(14, $report['required']);
        $this->assertSame(100, $report['quality'], json_encode($report['sections']));
        $this->assertSame(['B1', 'B2'], $report['sections'][0]['lab_batches']);
        $this->assertCount(0, $this->entries($eceSection), 'other programmes are not generated');

        $a = $this->entries($sectionA);
        $batchEntries = $a->whereNotNull('lab_batch_id');
        $this->assertCount(8, $batchEntries, 'two sessions × two periods × two batches');

        // In every lab period of A both batches are in a lab, with different teachers and different laboratories.
        foreach ($batchEntries->groupBy(fn (TimetableEntry $e) => $e->day_of_week.':'.$e->time_slot_id) as $period) {
            $this->assertCount(2, $period);
            $this->assertSame(['B1', 'B2'], $period->pluck('labBatch.name')->sort()->values()->all());
            $this->assertCount(2, $period->pluck('employee_id')->unique());
            $this->assertCount(2, $period->pluck('room_id')->unique());
            $this->assertTrue($period->every(fn (TimetableEntry $e) => str_starts_with((string) $e->room?->code, 'L-')));
            $this->assertCount(0, $a->whereNull('lab_batch_id')->where('day_of_week', $period->first()->day_of_week)->where('time_slot_id', $period->first()->time_slot_id), 'no class for the whole section in a lab period');
        }

        // Each batch does each lab course once (2 hours), rotating.
        foreach ($batchEntries->groupBy('lab_batch_id') as $entries) {
            $this->assertSame(['21CSL55' => 2, '21CSL56' => 2], $entries->countBy(fn (TimetableEntry $e) => $e->class->offering->course->code)->sortKeys()->all());
        }

        // Labs of sections of the same semester never overlap.
        $b = $this->entries($sectionB);
        $labTimes = fn (Collection $entries) => $entries->where('component', 'lab')->map(fn (TimetableEntry $e) => $e->day_of_week.':'.$e->time_slot_id)->unique()->values()->all();
        $this->assertCount(2, $labTimes($b));
        $this->assertSame([], array_intersect($labTimes($a), $labTimes($b)));

        // Labs are two consecutive periods.
        foreach ($a->where('component', 'lab')->concat($b->where('component', 'lab'))->groupBy(fn (TimetableEntry $e) => $e->timetable_id.':'.$e->day_of_week.':'.($e->lab_batch_id ?? 0).':'.$e->offering_section_id) as $block) {
            $this->assertSame(['P1', 'P2'], $block->pluck('slot.label')->sort()->values()->all());
        }

        // Nobody is double booked: one class per teacher and per room in a period.
        $all = TimetableEntry::query()->get();
        foreach (['employee_id', 'room_id'] as $column) {
            $this->assertSame($all->whereNotNull($column)->count(), $all->whereNotNull($column)->unique(fn ($e) => $e->{$column}.':'.$e->day_of_week.':'.$e->time_slot_id)->count(), "no {$column} double booking");
        }
    }

    public function test_one_teacher_for_two_parallel_batches_and_short_syllabus_hours_are_reported(): void
    {
        ['admin' => $admin, 'programme' => $programme, 'term' => $term, 'sectionA' => $sectionA, 'kavya' => $kavya, 'aiLab' => $aiLab, 'dbms' => $dbms, 'classOf' => $classOf] = $this->campus();

        // The AI lab goes to Kavya too: both batches would need her in every lab session of A.
        $aiLabA = $classOf($aiLab, $sectionA);
        $allocation = OfferingSection::query()->where('ulid', $aiLabA)->firstOrFail()->allocations()->firstOrFail();
        $this->api('DELETE', 'faculty-allocations/'.$allocation->ulid, $admin)->assertOk();
        // With lab batches, a lab teacher is allocated per batch: Kavya takes both.
        $this->api('POST', 'offering-sections/'.$aiLabA.'/allocations', $admin, ['employee_id' => $kavya['id'], 'component' => 'lab', 'weekly_hours' => 2])->assertStatus(422)->assertJsonPath('code', 'LAB_BATCH_REQUIRED');

        foreach (LabBatch::query()->whereHas('section', fn ($q) => $q->where('ulid', $sectionA))->pluck('ulid') as $batch) {
            $this->api('POST', 'offering-sections/'.$aiLabA.'/allocations', $admin, ['employee_id' => $kavya['id'], 'component' => 'lab', 'weekly_hours' => 2, 'lab_batch_id' => $batch])->assertCreated();
        }

        // DBMS has 60 syllabus hours: 6 a week over 10 weeks, but 3 a week are allocated.
        $course = OfferingSection::query()->where('ulid', $classOf($dbms, $sectionA))->firstOrFail()->offering->course;
        $this->api('PUT', 'courses/'.$course->ulid.'/syllabus', $admin, ['units' => [['title' => 'All of it', 'hours' => 60, 'topics' => [['title' => 'Everything']]]]])->assertOk();

        $report = $this->api('POST', 'timetable-generations', $admin, ['term_id' => $term['id'], 'programme_id' => $programme['id'], 'semester' => 1, 'seed' => 3])->assertCreated()->json('data.report');

        $unplaced = collect($report['sections'])->firstWhere('section', 'BE-CSE 2026 A')['unplaced'];
        $this->assertCount(2, $unplaced);
        $this->assertStringContainsString('same teacher at the same time', $unplaced[0]['reason']);
        $this->assertSame(0, TimetableEntry::query()->whereNotNull('lab_batch_id')->count());
        $this->assertLessThan(100, $report['quality']);

        $syllabus = collect($report['warnings']['syllabus'])->pluck('message')->all();
        $this->assertContains('21CS51 BE-CSE 2026 A: the syllabus needs 60 h, about 6 a week over 10 teaching weeks, but 3 a week are allocated (30 h).', $syllabus);
        $this->assertCount(2, $syllabus, 'section B takes the same course');
    }

    public function test_other_departments_hod_is_refused_and_new_lab_batches_clear_old_lab_periods(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'term' => $term, 'programme' => $programme, 'sectionA' => $sectionA] = $this->campus();
        $scope = ['term_id' => $term['id'], 'programme_id' => $programme['id'], 'semester' => 1];
        $eceHod = $this->member($institution, [], ['email' => 'hod.ece@example.edu']);
        $this->grantRole($eceHod, $institution, 'hod', Department::query()->where('code', 'ECE')->value('id'));

        $this->api('GET', 'timetable-generations/preview?'.http_build_query($scope), $eceHod)->assertForbidden()->assertJsonPath('code', 'DEPARTMENT_REQUIRED');
        $this->api('POST', 'timetable-generations', $eceHod, $scope)->assertForbidden()->assertJsonPath('code', 'DEPARTMENT_REQUIRED');

        $this->api('POST', 'timetable-generations', $admin, [...$scope, 'seed' => 7])->assertCreated();
        $this->assertSame(8, TimetableEntry::query()->whereNotNull('lab_batch_id')->count());

        // Published: the batches cannot be replaced. Back to draft: replacing them removes their lab periods.
        $timetable = $this->api('GET', 'timetables', $admin)->json('data.0.id');
        $this->api('POST', 'timetables/'.$timetable.'/publish', $admin)->assertOk();
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $admin, ['batch_count' => 1])->assertStatus(409)->assertJsonPath('code', 'TIMETABLE_PUBLISHED');
        $this->api('POST', 'timetables/'.$timetable.'/unpublish', $admin)->assertOk();
        $this->api('POST', 'sections/'.$sectionA.'/lab-batches/distribute', $admin, ['batch_count' => 1])->assertOk();
        $this->assertSame(0, TimetableEntry::query()->whereNotNull('lab_batch_id')->count());
        $this->assertSame(1, LabBatch::query()->count());

        // With one batch the section does its labs together again.
        $report = $this->api('POST', 'timetable-generations', $admin, [...$scope, 'seed' => 7])->assertCreated()->json('data.report');
        $this->assertSame(100, $report['quality']);
        $this->assertSame(4, $this->entries($sectionA)->where('component', 'lab')->whereNull('lab_batch_id')->count());
        $this->assertSame([], collect($report['sections'])->flatMap(fn (array $s) => $s['conflicts'])->all(), 'the generation report checks for conflicts');
    }

    public function test_hod_edits_lab_batch_periods_with_validation_and_views_show_each_batch(): void
    {
        ['admin' => $admin, 'term' => $term, 'sectionA' => $sectionA, 'sectionB' => $sectionB, 'kavya' => $kavya, 'ravi' => $ravi,
            'dbms' => $dbms, 'dbmsLab' => $dbmsLab, 'aiLab' => $aiLab, 'cse' => $cse, 'classOf' => $classOf] = $this->campus();
        $api = fn (string $method, string $uri, array $data = []) => $this->api($method, $uri, $admin, $data);
        $template = $api('GET', 'slot-templates')->json('data.0');
        $slots = collect($template['slots'])->pluck('id', 'label');
        $rooms = collect($api('GET', 'rooms')->json('data'))->pluck('id', 'code');
        $small = $api('POST', 'rooms', ['code' => 'S-1', 'type' => 'classroom', 'capacity' => 2])->json('data.id');
        $ttA = $api('POST', 'timetables', ['term_id' => $term['id'], 'section_id' => $sectionA, 'slot_template_id' => $template['id']])->assertCreated()->json('data');
        $ttB = $api('POST', 'timetables', ['term_id' => $term['id'], 'section_id' => $sectionB, 'slot_template_id' => $template['id']])->json('data');
        [$b1, $b2] = array_column($ttA['lab_batches'], 'id');
        $this->assertSame(['B1', 'B2'], array_column($ttA['lab_batches'], 'name'));
        $add = fn (string $timetable, array $data) => $api('POST', 'timetables/'.$timetable.'/entries', [...$data, 'day_of_week' => $data['day_of_week'] ?? 2, 'time_slot_id' => $data['time_slot_id'] ?? $slots['P1']]);
        $labA = fn (string $batch, string $course, array $teacher, ?string $room) => array_filter(['offering_section_id' => $classOf($course === 'dbms' ? $dbmsLab : $aiLab, $sectionA), 'component' => 'lab', 'lab_batch_id' => $batch, 'employee_id' => $teacher['id'], 'room_id' => $room]);

        // Whole-section class on Monday P1; a batch lab cannot share it, and rooms must seat the section.
        $add($ttA['id'], ['day_of_week' => 1, 'offering_section_id' => $classOf($dbms, $sectionA), 'room_id' => $small])->assertStatus(422)->assertJsonPath('code', 'ROOM_TOO_SMALL');
        $add($ttA['id'], ['day_of_week' => 1, 'offering_section_id' => $classOf($dbms, $sectionA), 'room_id' => $rooms['B-101']])->assertOk();
        $add($ttA['id'], [...$labA($b1, 'dbms', $kavya, $rooms['L-201']), 'day_of_week' => 1])->assertStatus(409)->assertJsonPath('code', 'SECTION_BUSY');

        // Tuesday P1: B1 and B2 in their labs at the same time, each with its own teacher and laboratory.
        $add($ttA['id'], $labA($b1, 'dbms', $kavya, $rooms['B-101']))->assertStatus(422)->assertJsonPath('code', 'ROOM_TYPE');
        $add($ttA['id'], $labA($b1, 'dbms', $kavya, $rooms['L-201']))->assertOk();
        $add($ttA['id'], $labA($b2, 'ai', $ravi, $rooms['L-201']))->assertStatus(409)->assertJsonPath('code', 'ROOM_BUSY');
        $add($ttA['id'], $labA($b1, 'ai', $ravi, $rooms['L-202']))->assertStatus(409)->assertJsonPath('code', 'BATCH_BUSY');
        $add($ttA['id'], $labA($b2, 'ai', $kavya, $rooms['L-202']))->assertStatus(422)->assertJsonPath('code', 'TEACHER_NOT_ALLOCATED');
        $both = $add($ttA['id'], $labA($b2, 'ai', $ravi, $rooms['L-202']))->assertOk()->assertJsonPath('data.clashes', [])->json('data.entries');
        $this->assertSame(['B1', 'B2'], collect($both)->where('day_of_week', 2)->pluck('lab_batch.name')->sort()->values()->all());
        $add($ttA['id'], ['offering_section_id' => $classOf($dbms, $sectionA)])->assertStatus(409)->assertJsonPath('code', 'SECTION_BUSY');
        $add($ttA['id'], ['offering_section_id' => $classOf($dbms, $sectionA), 'lab_batch_id' => $b1, 'time_slot_id' => $slots['P3']])->assertStatus(422)->assertJsonPath('code', 'BATCH_LAB_ONLY');
        $add($ttB['id'], ['offering_section_id' => $classOf($dbmsLab, $sectionB), 'component' => 'lab', 'lab_batch_id' => $b1, 'time_slot_id' => $slots['P3']])->assertStatus(422)->assertJsonPath('code', 'BATCH_INVALID');

        // Section B (same semester) cannot have a lab while A is in its labs.
        $asha = $api('POST', 'employees', ['name' => 'Dr. Asha', 'email' => 'asha.t@example.edu', 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'department_id' => $cse['id'], 'send_invite' => false])->json('data');
        // B has no lab batches: one lab teacher for the section, so Asha replaces Kavya.
        $api('POST', 'offering-sections/'.$classOf($dbmsLab, $sectionB).'/allocations', ['employee_id' => $asha['id'], 'component' => 'lab', 'weekly_hours' => 2])->assertStatus(409)->assertJsonPath('code', 'ALREADY_ALLOCATED');
        $kavyaB = OfferingSection::query()->where('ulid', $classOf($dbmsLab, $sectionB))->firstOrFail()->allocations()->firstOrFail();
        $api('PUT', 'faculty-allocations/'.$kavyaB->ulid, ['employee_id' => $asha['id']])->assertOk()->assertJsonPath('data.name', 'Dr. Asha');
        $add($ttB['id'], ['offering_section_id' => $classOf($dbmsLab, $sectionB), 'component' => 'lab', 'employee_id' => $asha['id']])->assertStatus(409)->assertJsonPath('code', 'LAB_TIME_TAKEN');
        $add($ttB['id'], ['offering_section_id' => $classOf($dbmsLab, $sectionB), 'component' => 'lab', 'employee_id' => $asha['id'], 'day_of_week' => 3])->assertOk();

        // Move B1's lab to Wednesday P2 (B's lab is at P1): allowed; then a warning when Kavya goes over her daily limit.
        $show = $api('GET', 'timetables/'.$ttA['id'])->json('data');
        $b1Entry = collect($show['entries'])->first(fn ($e) => ($e['lab_batch']['name'] ?? null) === 'B1')['id'];
        $api('PATCH', 'timetable-entries/'.$b1Entry, [...$labA($b1, 'dbms', $kavya, $rooms['L-201']), 'day_of_week' => 3, 'time_slot_id' => $slots['P2']])->assertOk();
        $this->assertSame(3, TimetableEntry::query()->where('ulid', $b1Entry)->value('day_of_week'));
        $api('PUT', 'employees/'.$kavya['id'].'/workload-limits', ['max_weekly_hours' => null, 'max_daily_hours' => 1])->assertOk();
        $add($ttA['id'], ['day_of_week' => 3, 'time_slot_id' => $slots['P3'], 'offering_section_id' => $classOf($dbms, $sectionA)])->assertOk()
            ->assertJsonPath('data.warnings.0', 'Dr. Kavya now has 2 periods that day; the limit is 1.');

        // Views: a lab batch sees the section's classes and only its own labs; a B1 student sees the same.
        $api('POST', 'timetables/'.$ttA['id'].'/publish')->assertOk();
        $targets = $api('GET', 'timetable-view/targets')->assertOk()->json('data');
        $this->assertSame(['BE-CSE 2026 · A · B1', 'BE-CSE 2026 · A · B2'], array_column($targets['lab_batch'], 'label'));
        $codes = fn (array $entries) => collect($entries)->map(fn ($e) => $e['course']['code'].($e['lab_batch'] ? ':'.$e['lab_batch']['name'] : ''))->sort()->values()->all();
        $this->assertSame(['21CS51', '21CS51', '21CSL56:B2'], $codes($api('GET', 'timetable-view/week?filter[lab_batch]='.$b2)->assertOk()->json('data.entries')));
        $this->assertSame(['21CS51', '21CS51', '21CSL55:B1', '21CSL56:B2'], $codes($api('GET', 'timetable-view/week?filter[section]='.$sectionA)->json('data.entries')));
        // Each laboratory's own view.
        $this->assertSame(['21CSL55:B1'], $codes($api('GET', 'timetable-view/week?filter[room]='.$rooms['L-201'])->json('data.entries')));
        $this->assertSame(['21CSL56:B2'], $codes($api('GET', 'timetable-view/week?filter[room]='.$rooms['L-202'])->json('data.entries')));

        $student = $this->student('s01@example.edu');
        $mine = $this->api('GET', 'me/timetable', $student)->assertOk()->assertJsonPath('data.lab_batch', 'B1')->json('data.week.entries');
        $this->assertSame(['21CS51', '21CS51', '21CSL55:B1'], $codes($mine));

        // Workload report: allocated hours and periods actually in timetables, with the daily limit.
        $row = collect($api('GET', 'faculty-workload')->assertOk()->json('data.faculty'))->firstWhere('name', 'Dr. Kavya');
        $this->assertSame(['timetabled' => 3, 'busiest_day' => 2, 'daily_limit' => 1, 'over_daily' => true], array_intersect_key($row, array_flip(['timetabled', 'busiest_day', 'daily_limit', 'over_daily'])));
    }

    private function student(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->forceFill(['password' => Hash::make(UserFactory::PASSWORD), 'status' => UserStatus::Active, 'email_verified_at' => now(), 'must_change_password' => false])->save();

        return $user;
    }
}
