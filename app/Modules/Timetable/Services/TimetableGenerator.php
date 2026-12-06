<?php

namespace App\Modules\Timetable\Services;

use App\Models\User;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Academics\Services\SemesterPlan;
use App\Modules\Academics\Services\WorkloadService;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Enums\RoomType;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\TimeSlot;
use App\Modules\Timetable\Models\Timetable;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Modules\Timetable\Models\TimetableGeneration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds clash-free draft timetables for the sections of a term (optionally one programme and semester) from faculty
 * allocations, lab batches, rooms, the period template and teacher availability. A constraint algorithm, not AI:
 * hard rules always hold, soft rules choose between valid periods, and whatever cannot be placed is reported with
 * the reason.
 *
 * Hard: no section / teacher / room double booking (across every timetable of the term); teacher available and within
 * their daily and weekly limits; rooms of the right type and size; labs in two consecutive periods without a break;
 * every lab batch of a section in its lab at the same time, each with its own teacher and laboratory; no two sections
 * of the same programme and semester in labs at the same time; locked periods kept.
 * Soft: one theory period of a course per day, few gaps in a section's or teacher's day, no long runs of teaching,
 * balanced daily load, labs after lunch, a fixed room per section.
 */
class TimetableGenerator
{
    /** Labs start at or after this time when possible. */
    private const AFTERNOON = '12:00:00';

    /** @var array<string, true> "t:{emp}:{day}:{slot}", "r:{room}:{day}:{slot}", "s:{section}:{day}:{slot}", "L:{group}:{day}:{slot}" */
    private array $busy = [];

    /** @var array<string, int> "t:{emp}:{day}" / "s:{section}:{day}" / "c:{class}:{day}" => periods that day, "w:{emp}" => periods that week */
    private array $load = [];

    /** @var array<string, list<int>> "s:{section}:{day}" / "t:{emp}:{day}" => booked teaching positions; "p:{emp}:{day}" => positions in the day */
    private array $booked = [];

    /** @var array<string, bool> "{emp}:{day}:{slot}" teacher unavailable */
    private array $unavailable = [];

    /** @var array<int, array{daily: int, weekly: int}> per teacher (0 = no limit) */
    private array $limits = [];

    /** @var array<int, int> time slot id => order among teaching periods (breaks skipped) */
    private array $teachingIndex = [];

    /** @var array<int, int> time slot id => position in the day (breaks counted) */
    private array $position = [];

    /** @var array<int, string> section id => "{programme}:{semester}" */
    private array $groups = [];

    public function __construct(private WorkloadService $workload, private TermPlanner $planner, private SemesterPlan $plans) {}

    /**
     * Sections taught in the term, optionally of one department, programme and semester. A programme's semester comes
     * from the students' registrations for the term (SemesterPlan); otherwise a section's semester is the one most of
     * its active students are in.
     *
     * @return Collection<int, Section>
     */
    public function sections(Term $term, ?int $departmentId, ?int $programmeId = null, ?int $semester = null): Collection
    {
        if ($programmeId !== null && $semester !== null) {
            return $this->plans->sections($term, Programme::query()->findOrFail($programmeId), $semester)
                ->filter(fn (Section $s): bool => $departmentId === null || $s->batch->programme->department_id === $departmentId)->values();
        }

        $sections = Section::query()->with('batch.programme')
            ->when($departmentId !== null, fn ($q) => $q->whereHas('batch.programme', fn ($p) => $p->where('department_id', $departmentId)))
            ->when($programmeId !== null, fn ($q) => $q->whereHas('batch', fn ($b) => $b->where('programme_id', $programmeId)))
            ->whereIn('id', OfferingSection::query()->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->select('section_id'))
            ->orderBy('id')->get();

        if ($semester === null) {
            return $sections;
        }

        $semesters = $this->semesters($sections->pluck('id')->all());

        return $sections->filter(fn (Section $s): bool => ($semesters[$s->id] ?? null) === $semester)->values();
    }

    /**
     * @param  list<int>  $sectionIds
     * @return array<int, int> section id => semester
     */
    public function semesters(array $sectionIds): array
    {
        return Student::query()->whereIn('section_id', $sectionIds)->where('status', StudentStatus::Active)
            ->selectRaw('section_id, current_term_number, count(*) as total')->groupBy('section_id', 'current_term_number')->get()
            ->groupBy('section_id')
            ->map(fn (Collection $rows): int => (int) $rows->sortByDesc('total')->first()->current_term_number)
            ->all();
    }

    /**
     * @param  array{overwrite?: bool, max_per_day?: int, seed?: int|null, programme_id?: int|null, semester?: int|null}  $options
     */
    public function generate(Term $term, SlotTemplate $template, ?int $departmentId, array $options, User $user): TimetableGeneration
    {
        $started = hrtime(true);
        $seed = (int) ($options['seed'] ?? random_int(1, 999999));
        $maxPerDay = (int) ($options['max_per_day'] ?? 5);
        $overwrite = (bool) ($options['overwrite'] ?? true);
        mt_srand($seed);

        $slots = TimeSlot::query()->where('slot_template_id', $template->id)->orderBy('position')->get();
        $teaching = $slots->where('is_break', false)->values();
        $this->position = $slots->values()->mapWithKeys(fn (TimeSlot $s, int $i) => [$s->id => $i])->all();
        $this->teachingIndex = $teaching->mapWithKeys(fn (TimeSlot $s, int $i) => [$s->id => $i])->all();
        $pairs = $this->consecutivePairs($slots);
        $days = $template->working_days;
        $sections = $this->sections($term, $departmentId, $options['programme_id'] ?? null, $options['semester'] ?? null);

        return DB::transaction(function () use ($term, $template, $departmentId, $user, $seed, $maxPerDay, $overwrite, $teaching, $pairs, $days, $sections, $started, $options): TimetableGeneration {
            $generation = TimetableGeneration::query()->create([
                'institution_id' => $term->institution_id, 'term_id' => $term->id, 'department_id' => $departmentId, 'slot_template_id' => $template->id,
                'options' => array_filter(['overwrite' => $overwrite, 'max_per_day' => $maxPerDay, 'programme_id' => $options['programme_id'] ?? null, 'semester' => $options['semester'] ?? null], fn ($v) => $v !== null),
                'seed' => $seed, 'report' => [], 'created_by' => $user->id,
            ]);

            $timetables = [];
            $skipped = [];

            foreach ($sections as $section) {
                $timetable = Timetable::query()->firstOrCreate(['term_id' => $term->id, 'section_id' => $section->id], ['slot_template_id' => $template->id]);

                if ($timetable->isPublished() || $timetable->slot_template_id !== $template->id) {
                    $skipped[] = ['section' => $this->sectionName($section), 'reason' => $timetable->isPublished() ? 'Already published: unpublish it to regenerate.' : 'Uses a different period template.'];

                    continue;
                }

                if ($overwrite) {
                    $timetable->entries()->where('is_locked', false)->delete();
                }

                $timetables[$section->id] = $timetable;
            }

            $this->loadBusy($term, $days, $sections);
            $rooms = Room::query()->where('status', 'active')->whereIn('type', [RoomType::Classroom->value, RoomType::Laboratory->value])->orderBy('capacity')->get();
            $report = [];
            $roomShortages = [];

            foreach ($sections->whereIn('id', array_keys($timetables)) as $section) {
                $timetable = $timetables[$section->id];
                $strength = Student::query()->where('section_id', $section->id)->where('status', StudentStatus::Active)->count();
                $deptId = $section->batch->programme->department_id;
                $batches = LabBatch::query()->withCount('members')->where('section_id', $section->id)->where('term_id', $term->id)->orderBy('name')->get();
                $items = $this->demand($section, $term, $timetable, $batches);
                $this->loadLimits($items, $maxPerDay);
                $labRooms = $rooms->where('type', RoomType::Laboratory)->count();

                if ($batches->count() > 1 && $labRooms > 0 && $labRooms < $batches->count() && collect($items)->contains('kind', 'session')) {
                    $roomShortages[] = "{$this->sectionName($section)} has {$batches->count()} lab batches but there are only {$labRooms} laboratories.";
                }

                $placed = 0;
                $unplaced = [];

                foreach ($items as $item) {
                    $cells = $item['size'] === 2 ? $pairs : $teaching->map(fn (TimeSlot $s) => [$s])->all();
                    $best = null;
                    $blocked = ['section' => 0, 'teacher' => 0, 'limit' => 0, 'weekly' => 0, 'lab_time' => 0, 'batch_teacher' => 0, 'room' => 0];

                    foreach ($days as $day) {
                        foreach ($cells as $cell) {
                            $check = $this->check($item, $section->id, $day, $cell, $rooms, $strength, $deptId);

                            if (is_string($check)) {
                                $blocked[$check]++;

                                continue;
                            }

                            $score = $this->score($item, $section->id, $day, $cell) + mt_rand(0, 2);

                            if ($best === null || $score < $best['score']) {
                                $best = ['score' => $score, 'day' => $day, 'cell' => $cell, 'rooms' => $check];
                            }
                        }
                    }

                    if ($best === null) {
                        $unplaced[] = ['course' => $item['course'], 'component' => $item['component'], 'teacher' => $item['teacher'], 'periods' => $item['size'], 'reason' => $this->reason($blocked, $item)];

                        continue;
                    }

                    foreach ($best['cell'] as $slot) {
                        foreach ($this->parts($item) as $i => $part) {
                            TimetableEntry::query()->create([
                                'timetable_id' => $timetable->id, 'day_of_week' => $best['day'], 'time_slot_id' => $slot->id, 'offering_section_id' => $part['class_id'],
                                'employee_id' => $part['employee_id'], 'room_id' => $best['rooms'][$i] ?? null, 'component' => $item['component'],
                                'lab_batch_id' => $part['batch_id'], 'generation_id' => $generation->id,
                            ]);
                        }
                    }

                    $this->book($item, $section->id, $best['day'], $best['cell'], $best['rooms']);
                    $placed += $item['size'];
                }

                $required = $placed + array_sum(array_column($unplaced, 'periods'));
                $report[] = [
                    'section' => $this->sectionName($section), 'timetable_id' => $timetable->ulid, 'placed' => $placed, 'required' => $required,
                    'lab_batches' => $batches->pluck('name')->all(), 'unplaced' => $unplaced,
                    // Should stay empty: a check of the result against every other timetable of the term.
                    'conflicts' => app(TimetableService::class)->clashes($timetable),
                ];
            }

            $placedTotal = array_sum(array_column($report, 'placed'));
            $requiredTotal = array_sum(array_column($report, 'required'));
            $generation->forceFill(['report' => [
                'sections' => $report,
                'skipped' => $skipped,
                'placed' => $placedTotal,
                'required' => $requiredTotal,
                'quality' => $requiredTotal === 0 ? 100 : (int) round($placedTotal * 100 / $requiredTotal),
                'warnings' => [...$this->warnings($term, $template, $sections->whereIn('id', array_keys($timetables))), 'rooms' => $roomShortages],
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ]])->save();

            return $generation;
        });
    }

    /**
     * What a generation would work with, without changing anything: sections, classes and teachers, lab batches,
     * rooms, teaching weeks and warnings.
     *
     * @return array<string, mixed>
     */
    public function preview(Term $term, SlotTemplate $template, ?int $departmentId, ?int $programmeId, ?int $semester): array
    {
        $sections = $this->sections($term, $departmentId, $programmeId, $semester);
        $classes = OfferingSection::query()->with(['offering.course', 'section.batch', 'allocations.employee.user'])
            ->whereIn('section_id', $sections->pluck('id'))->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->get();
        $batches = LabBatch::query()->withCount('members')->whereIn('section_id', $sections->pluck('id'))->where('term_id', $term->id)->orderBy('name')->get()->groupBy('section_id');
        $rooms = Room::query()->where('status', 'active')->whereIn('type', [RoomType::Classroom->value, RoomType::Laboratory->value])->get();
        $slots = TimeSlot::query()->where('slot_template_id', $template->id)->where('is_break', false)->count();
        $published = Timetable::query()->where('term_id', $term->id)->whereIn('section_id', $sections->pluck('id'))->where('status', 'published')->pluck('section_id')->all();

        return [
            'sections' => $sections->map(fn (Section $s): array => [
                'id' => $s->ulid,
                'name' => $this->sectionName($s),
                'students' => Student::query()->where('section_id', $s->id)->where('status', StudentStatus::Active)->count(),
                'lab_batches' => ($batches[$s->id] ?? collect())->map(fn (LabBatch $b): array => ['name' => $b->name, 'students' => $b->members_count])->values()->all(),
                'published' => in_array($s->id, $published, true),
                'classes' => $classes->where('section_id', $s->id)->sortBy(fn (OfferingSection $c) => $c->offering->course->code)->map(fn (OfferingSection $c): array => [
                    'course' => $c->offering->course->code.' '.$c->offering->course->title,
                    'teachers' => $c->allocations->map(fn (FacultyAllocation $a): array => ['name' => $a->employee->user->name, 'component' => $a->component->value, 'weekly_hours' => $a->weekly_hours])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'rooms' => ['classrooms' => $rooms->where('type', RoomType::Classroom)->count(), 'laboratories' => $rooms->where('type', RoomType::Laboratory)->count()],
            'periods_per_week' => $slots * count((array) $template->working_days),
            'working_days' => (array) $template->working_days,
            'term' => $this->planner->weeks($term, $template),
            'warnings' => $this->warnings($term, $template, $sections),
        ];
    }

    /**
     * Teachers over their limits and classes whose hours cannot finish the syllabus in the term.
     *
     * @param  Collection<int, Section>  $sections
     * @return array{workload: list<string>, syllabus: list<array<string, mixed>>}
     */
    private function warnings(Term $term, SlotTemplate $template, Collection $sections): array
    {
        $classes = OfferingSection::query()->with(['offering.course.units', 'section.batch', 'allocations'])
            ->whereIn('section_id', $sections->pluck('id'))->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->get();
        $teachers = Employee::query()->with('user')->whereIn('id', $classes->flatMap(fn (OfferingSection $c) => $c->allocations->pluck('employee_id'))->unique())->get();
        $workload = $teachers->map(fn (Employee $e) => $this->workload->check($e, $term->id, 0))->filter(fn (array $c) => $c['over'])->flatMap(fn (array $c) => $c['warnings'])->values()->all();

        return ['workload' => $workload, 'syllabus' => $this->planner->syllabusShortfalls($classes, $this->planner->weeks($term, $template)['weeks'])];
    }

    /**
     * Periods still to place for a section: theory/tutorial as single periods; labs as 2-period blocks for the whole
     * section, or, when the section has two or more lab batches, 2-period lab sessions in which every batch does a
     * lab at the same time (rotating through the section's lab courses). Locked periods count as already placed.
     * Lab sessions first, then other labs, then the busiest teachers.
     *
     * @param  Collection<int, LabBatch>  $batches
     * @return list<array<string, mixed>>
     */
    private function demand(Section $section, Term $term, Timetable $timetable, Collection $batches): array
    {
        $allocations = FacultyAllocation::query()->with(['employee.user', 'offeringSection.offering.course'])
            ->whereHas('offeringSection', fn ($q) => $q->where('section_id', $section->id)->whereHas('offering', fn ($o) => $o->where('term_id', $term->id)))
            ->orderBy('id')->get();
        $existing = $timetable->entries()->whereNull('lab_batch_id')->selectRaw('offering_section_id, employee_id, component, count(*) as total')->groupBy('offering_section_id', 'employee_id', 'component')->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->offering_section_id.':'.$r->employee_id.':'.$r->component => (int) $r->total]);
        $existingBatch = $timetable->entries()->whereNotNull('lab_batch_id')->selectRaw('offering_section_id, lab_batch_id, count(*) as total')->groupBy('offering_section_id', 'lab_batch_id')->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->offering_section_id.':'.$r->lab_batch_id => (int) $r->total]);
        $parallel = $batches->count() >= 2;
        $items = [];
        $labByClass = [];

        foreach ($allocations as $allocation) {
            $class = $allocation->offeringSection;
            $component = $allocation->component->value;
            $base = ['kind' => 'class', 'class_id' => $class->id, 'employee_id' => $allocation->employee_id, 'component' => $component, 'course' => $class->offering->course->code.' '.$class->offering->course->title, 'teacher' => $allocation->employee->user->name];

            if ($allocation->component === TeachingComponent::Lab && $parallel) {
                $labByClass[$class->id][] = $allocation;

                continue;
            }

            $hours = max(0, $allocation->weekly_hours - (int) ($existing[$class->id.':'.$allocation->employee_id.':'.$component] ?? 0));

            if ($allocation->component === TeachingComponent::Lab) {
                for ($i = 0; $i < intdiv($hours, 2); $i++) {
                    $items[] = [...$base, 'size' => 2];
                }
                $hours %= 2;
            }

            for ($i = 0; $i < $hours; $i++) {
                $items[] = [...$base, 'size' => 1];
            }
        }

        array_push($items, ...$this->labSessions($labByClass, $batches, $existingBatch->all()));

        $teacherLoad = collect($items)->groupBy(fn (array $i) => $i['employee_id'] ?? 0)->map->count();
        shuffle($items);

        return collect($items)->sortBy([
            fn ($a, $b) => ($b['kind'] === 'session') <=> ($a['kind'] === 'session'),
            fn ($a, $b) => $b['size'] <=> $a['size'],
            fn ($a, $b) => ($teacherLoad[$b['employee_id'] ?? 0] ?? 0) <=> ($teacherLoad[$a['employee_id'] ?? 0] ?? 0),
        ])->values()->all();
    }

    /**
     * Each batch needs every lab course of the section (hours ÷ 2 blocks a week). Batch n starts its list n places
     * later, so in one session the batches do different courses where there are enough; each batch gets the course's
     * n-th allocated teacher (round robin), so one lab course with two batches needs two teachers.
     *
     * @param  array<int, list<FacultyAllocation>>  $labByClass
     * @param  Collection<int, LabBatch>  $batches
     * @param  array<string, int>  $existingBatch  "{class}:{batch}" => locked periods
     * @return list<array<string, mixed>>
     */
    private function labSessions(array $labByClass, Collection $batches, array $existingBatch): array
    {
        if ($labByClass === []) {
            return [];
        }

        ksort($labByClass);
        $lists = [];

        foreach ($batches->values() as $n => $batch) {
            $list = [];

            foreach ($labByClass as $classId => $allocations) {
                $blocks = intdiv((int) max(array_map(fn (FacultyAllocation $a) => $a->weekly_hours, $allocations)) + 1, 2) - intdiv($existingBatch[$classId.':'.$batch->id] ?? 0, 2);

                for ($i = 0; $i < $blocks; $i++) {
                    $list[] = $classId;
                }
            }

            $shift = $list === [] ? 0 : $n % count($list);
            $lists[$n] = [...array_slice($list, $shift), ...array_slice($list, 0, $shift)];
        }

        $sessions = [];
        $count = max(array_map('count', $lists));

        for ($s = 0; $s < $count; $s++) {
            $parts = [];

            foreach ($batches->values() as $n => $batch) {
                $classId = $lists[$n][$s] ?? null;

                if ($classId === null) {
                    continue;
                }

                $allocations = $labByClass[$classId];
                // The teacher allocated to this lab batch; older allocations without a batch are shared round robin.
                $unbatched = array_values(array_filter($allocations, fn (FacultyAllocation $a) => $a->lab_batch_id === null));
                $allocation = collect($allocations)->first(fn (FacultyAllocation $a) => $a->lab_batch_id === $batch->id)
                    ?? ($unbatched !== [] ? $unbatched[$n % count($unbatched)] : null);

                if ($allocation === null) {
                    continue; // no teacher for this batch: the readiness check reports it
                }
                $parts[] = [
                    'batch_id' => $batch->id, 'batch' => $batch->name, 'size' => (int) $batch->members_count, 'class_id' => $classId, 'employee_id' => $allocation->employee_id,
                    'course' => $allocation->offeringSection->offering->course->code, 'teacher' => $allocation->employee->user->name,
                ];
            }

            if ($parts === []) {
                continue;
            }

            $sessions[] = [
                'kind' => 'session', 'size' => 2, 'component' => TeachingComponent::Lab->value, 'class_id' => $parts[0]['class_id'], 'employee_id' => null, 'parts' => $parts,
                'course' => 'Lab session ('.collect($parts)->map(fn ($p) => $p['batch'].': '.$p['course'])->implode(', ').')',
                'teacher' => collect($parts)->pluck('teacher')->unique()->implode(', '),
            ];
        }

        return $sessions;
    }

    /**
     * What gets an entry per period: the item itself, or one part per lab batch.
     *
     * @param  array<string, mixed>  $item
     * @return list<array{class_id: int, employee_id: int|null, batch_id: int|null}>
     */
    private function parts(array $item): array
    {
        return $item['kind'] === 'session'
            ? array_map(fn (array $p) => ['class_id' => $p['class_id'], 'employee_id' => $p['employee_id'], 'batch_id' => $p['batch_id']], $item['parts'])
            : [['class_id' => $item['class_id'], 'employee_id' => $item['employee_id'], 'batch_id' => null]];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<int>
     */
    private function teachers(array $item): array
    {
        return array_values(array_filter(array_column($this->parts($item), 'employee_id')));
    }

    /**
     * Rooms to use (one per part), or the name of the rule that blocks the cell.
     *
     * @param  array<string, mixed>  $item
     * @param  list<TimeSlot>  $cell
     * @param  Collection<int, Room>  $rooms
     * @return list<int|null>|string
     */
    private function check(array $item, int $sectionId, int $day, array $cell, Collection $rooms, int $strength, int $deptId): array|string
    {
        $teachers = $this->teachers($item);
        $group = $this->groups[$sectionId] ?? null;
        $lab = $item['component'] === TeachingComponent::Lab->value;

        foreach ($cell as $slot) {
            if (isset($this->busy["s:{$sectionId}:{$day}:{$slot->id}"])) {
                return 'section';
            }

            foreach ($teachers as $teacher) {
                if (isset($this->busy["t:{$teacher}:{$day}:{$slot->id}"]) || isset($this->unavailable["{$teacher}:{$day}:{$slot->id}"])) {
                    return 'teacher';
                }
            }

            if ($lab && $group !== null && isset($this->busy["L:{$group}:{$day}:{$slot->id}"])) {
                return 'lab_time';
            }
        }

        if (count($teachers) !== count(array_unique($teachers))) {
            return 'batch_teacher';
        }

        foreach ($teachers as $teacher) {
            $limit = $this->limits[$teacher] ?? ['daily' => 0, 'weekly' => 0];

            if ($limit['daily'] > 0 && ($this->load["t:{$teacher}:{$day}"] ?? 0) + count($cell) > $limit['daily']) {
                return 'limit';
            }

            if ($limit['weekly'] > 0 && ($this->load["w:{$teacher}"] ?? 0) + count($cell) > $limit['weekly']) {
                return 'weekly';
            }
        }

        $type = $lab ? RoomType::Laboratory : RoomType::Classroom;
        $sizes = $item['kind'] === 'session' ? array_map(fn (array $p) => max(1, $p['size']), $item['parts']) : [min($strength, $lab ? 40 : $strength)];
        $assigned = [];

        foreach ($sizes as $size) {
            $candidates = $rooms->filter(fn (Room $r) => $r->type === $type && $r->capacity >= $size && ! in_array($r->id, $assigned, true));

            if ($rooms->where('type', $type)->isEmpty()) {
                $assigned[] = null; // no rooms of this type recorded: place without a room

                continue;
            }

            $free = $candidates->first(fn (Room $r) => $r->department_id === $deptId && $this->roomFree($r->id, $day, $cell))
                ?? $candidates->first(fn (Room $r) => $this->roomFree($r->id, $day, $cell));

            if ($free === null) {
                return 'room';
            }

            $assigned[] = $free->id;
        }

        return $assigned;
    }

    /**
     * Lower is better.
     *
     * @param  array<string, mixed>  $item
     * @param  list<TimeSlot>  $cell
     */
    private function score(array $item, int $sectionId, int $day, array $cell): int
    {
        $teachers = $this->teachers($item);
        $score = ($this->load["s:{$sectionId}:{$day}"] ?? 0) * 3;

        foreach ($teachers as $teacher) {
            $score += ($this->load["t:{$teacher}:{$day}"] ?? 0) * 2 + $this->gap("t:{$teacher}:{$day}", $cell) * 2 + $this->run($teacher, $day, $cell);
        }

        // Keep the section's day compact: no long idle gaps between its classes.
        $score += $this->gap("s:{$sectionId}:{$day}", $cell) * 4;

        if ($item['size'] === 1 && ($this->load["c:{$item['class_id']}:{$day}"] ?? 0) > 0) {
            $score += 50; // spread a course across the week
        }

        if ($item['size'] === 2 && $cell[0]->starts_at < self::AFTERNOON) {
            $score += 6; // labs after lunch where possible
        }

        return $score;
    }

    /**
     * Idle teaching periods between the new periods and the nearest already booked that day.
     *
     * @param  list<TimeSlot>  $cell
     */
    private function gap(string $key, array $cell): int
    {
        $booked = $this->booked[$key] ?? [];

        if ($booked === []) {
            return 0;
        }

        $distance = PHP_INT_MAX;

        foreach ($cell as $slot) {
            foreach ($booked as $index) {
                $distance = min($distance, abs($this->teachingIndex[$slot->id] - $index));
            }
        }

        return max(0, $distance - 1);
    }

    /**
     * Penalty for a long run of back-to-back teaching (breaks interrupt a run).
     *
     * @param  list<TimeSlot>  $cell
     */
    private function run(int $teacher, int $day, array $cell): int
    {
        $positions = $this->booked["p:{$teacher}:{$day}"] ?? [];

        foreach ($cell as $slot) {
            $positions[] = $this->position[$slot->id];
        }

        sort($positions);
        $longest = 1;
        $current = 1;

        for ($i = 1; $i < count($positions); $i++) {
            $current = $positions[$i] === $positions[$i - 1] + 1 ? $current + 1 : 1;
            $longest = max($longest, $current);
        }

        return $longest >= 4 ? 12 : ($longest === 3 ? 3 : 0);
    }

    /**
     * @param  array<string, int>  $blocked
     * @param  array<string, mixed>  $item
     */
    private function reason(array $blocked, array $item): string
    {
        arsort($blocked);
        $main = array_key_first($blocked);
        $lab = $item['component'] === TeachingComponent::Lab->value;

        return match ($main) {
            'teacher' => "{$item['teacher']} has no free period that matches the section's free periods (busy elsewhere or marked unavailable).",
            'limit' => "{$item['teacher']} would exceed the daily limit of periods.",
            'weekly' => "{$item['teacher']} would exceed the weekly teaching limit.",
            'lab_time' => 'Another section of this semester has a lab at every free time of this section.',
            'batch_teacher' => 'Two lab batches would need the same teacher at the same time: allocate one lab teacher per batch for this course.',
            'room' => $lab ? 'No free laboratory big enough at the free times'.($item['kind'] === 'session' ? ' (one is needed for each lab batch).' : '.') : 'No free classroom big enough at the free times.',
            default => $item['size'] === 2 ? 'The section has no two consecutive free periods left on any day.' : 'The section has no free period left in the week.',
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<TimeSlot>  $cell
     * @param  list<int|null>  $rooms
     */
    private function book(array $item, int $sectionId, int $day, array $cell, array $rooms): void
    {
        $teachers = $this->teachers($item);
        $group = $this->groups[$sectionId] ?? null;

        foreach ($cell as $slot) {
            $this->mark($sectionId, $teachers, array_filter($rooms), $day, $slot->id, $item['component'] === TeachingComponent::Lab->value ? $group : null);
        }

        if ($item['kind'] === 'class') {
            $this->load["c:{$item['class_id']}:{$day}"] = ($this->load["c:{$item['class_id']}:{$day}"] ?? 0) + count($cell);
        }
    }

    /**
     * @param  list<int>  $teachers
     * @param  array<int|null>  $rooms
     */
    private function mark(int $sectionId, array $teachers, array $rooms, int $day, int $slotId, ?string $labGroup): void
    {
        $index = $this->teachingIndex[$slotId] ?? null;
        $sectionKey = "s:{$sectionId}:{$day}:{$slotId}";

        if (! isset($this->busy[$sectionKey])) {
            $this->busy[$sectionKey] = true;
            $this->load["s:{$sectionId}:{$day}"] = ($this->load["s:{$sectionId}:{$day}"] ?? 0) + 1;

            if ($index !== null) {
                $this->booked["s:{$sectionId}:{$day}"][] = $index;
            }
        }

        foreach (array_unique($teachers) as $teacher) {
            $this->busy["t:{$teacher}:{$day}:{$slotId}"] = true;
            $this->load["t:{$teacher}:{$day}"] = ($this->load["t:{$teacher}:{$day}"] ?? 0) + 1;
            $this->load["w:{$teacher}"] = ($this->load["w:{$teacher}"] ?? 0) + 1;

            if ($index !== null) {
                $this->booked["t:{$teacher}:{$day}"][] = $index;
            }

            if (isset($this->position[$slotId])) {
                $this->booked["p:{$teacher}:{$day}"][] = $this->position[$slotId];
            }
        }

        foreach ($rooms as $room) {
            $this->busy["r:{$room}:{$day}:{$slotId}"] = true;
        }

        if ($labGroup !== null) {
            $this->busy["L:{$labGroup}:{$day}:{$slotId}"] = true;
        }
    }

    /**
     * @param  list<TimeSlot>  $cell
     */
    private function roomFree(int $roomId, int $day, array $cell): bool
    {
        foreach ($cell as $slot) {
            if (isset($this->busy["r:{$roomId}:{$day}:{$slot->id}"])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Everything already in the term's timetables (other departments, published ones, locked entries) counts as busy.
     *
     * @param  list<int>  $days
     * @param  Collection<int, Section>  $sections
     */
    private function loadBusy(Term $term, array $days, Collection $sections): void
    {
        $this->busy = [];
        $this->load = [];
        $this->booked = [];

        $entries = TimetableEntry::query()->with('timetable:id,section_id')->whereHas('timetable', fn ($q) => $q->where('term_id', $term->id))->get();
        $sectionIds = $entries->pluck('timetable.section_id')->concat($sections->pluck('id'))->unique()->values()->all();
        $programmes = Section::query()->with('batch:id,programme_id')->whereIn('id', $sectionIds)->get()->mapWithKeys(fn (Section $s) => [$s->id => $s->batch->programme_id]);
        $semesters = $this->semesters($sectionIds);
        $this->groups = collect($sectionIds)->mapWithKeys(fn (int $id) => [$id => isset($semesters[$id]) ? $programmes[$id].':'.$semesters[$id] : null])->filter()->all();

        // Entries of the same period (lab batches) count once for the section and for each teacher.
        foreach ($entries->groupBy(fn (TimetableEntry $e) => $e->timetable->section_id.':'.$e->day_of_week.':'.$e->time_slot_id) as $period) {
            $first = $period->first();
            $lab = $period->contains('component', TeachingComponent::Lab->value);
            $this->mark($first->timetable->section_id, $period->pluck('employee_id')->filter()->values()->all(), $period->pluck('room_id')->filter()->all(), $first->day_of_week, $first->time_slot_id, $lab ? ($this->groups[$first->timetable->section_id] ?? null) : null);
            $this->load["c:{$first->offering_section_id}:{$first->day_of_week}"] = ($this->load["c:{$first->offering_section_id}:{$first->day_of_week}"] ?? 0) + 1;
        }

        $this->unavailable = DB::table('teacher_unavailability')->whereIn('day_of_week', $days)->get(['employee_id', 'day_of_week', 'time_slot_id'])
            ->mapWithKeys(fn ($u) => ["{$u->employee_id}:{$u->day_of_week}:{$u->time_slot_id}" => true])->all();
    }

    /**
     * Daily limit: the smaller of the run's "periods per day" and the teacher's own; weekly limit: the teacher's.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function loadLimits(array $items, int $maxPerDay): void
    {
        $ids = collect($items)->flatMap(fn (array $item) => $this->teachers($item))->unique()->reject(fn (int $id) => isset($this->limits[$id]))->values();

        foreach (Employee::query()->whereIn('id', $ids)->get() as $employee) {
            $limits = $this->workload->limits($employee);
            $daily = array_filter([$maxPerDay, $limits['daily']], fn (int $v) => $v > 0);
            $this->limits[$employee->id] = ['daily' => $daily === [] ? 0 : min($daily), 'weekly' => $limits['weekly']];
        }
    }

    /**
     * Two teaching periods next to each other with no break between them.
     *
     * @param  Collection<int, TimeSlot>  $slots
     * @return list<list<TimeSlot>>
     */
    private function consecutivePairs(Collection $slots): array
    {
        $pairs = [];
        $ordered = $slots->values();

        for ($i = 0; $i < $ordered->count() - 1; $i++) {
            if (! $ordered[$i]->is_break && ! $ordered[$i + 1]->is_break) {
                $pairs[] = [$ordered[$i], $ordered[$i + 1]];
            }
        }

        return $pairs;
    }

    private function sectionName(Section $section): string
    {
        return $section->batch->name.' '.$section->name;
    }
}
