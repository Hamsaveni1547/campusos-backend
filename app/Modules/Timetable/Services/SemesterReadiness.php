<?php

namespace App\Modules\Timetable\Services;

use App\Modules\Academics\Services\SemesterPlan;
use App\Modules\Academics\Services\WorkloadService;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Enums\RoomType;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\Timetable;

/**
 * Whether a programme's semester in a term has everything a timetable needs. Each check lists what is missing:
 * errors block generation, warnings do not.
 */
class SemesterReadiness
{
    public function __construct(private SemesterPlan $plans, private WorkloadService $workload) {}

    /**
     * @return array{ready: bool, errors: int, warnings: int, checks: list<array{key: string, title: string, ok: bool, items: list<array{level: string, message: string}>}>}
     */
    public function check(Term $term, Programme $programme, int $semester, ?SlotTemplate $template): array
    {
        $plan = $this->plans->plan($term, $programme, $semester);
        $sections = collect($plan['sections']);
        $scheduled = collect($plan['subjects'])->where('scheduled', true);
        $labSubjects = $scheduled->where('type', 'lab');
        $error = fn (string $m) => ['level' => 'error', 'message' => $m];
        $warning = fn (string $m) => ['level' => 'warning', 'message' => $m];

        // A. Students.
        $students = [];

        if ($plan['registered'] === 0) {
            $students[] = $error("No students are registered for semester {$semester} of {$programme->name} in {$term->name}.");
        }

        if ($plan['without_section'] > 0) {
            $students[] = $error("{$plan['without_section']} registered students are not assigned to sections.");
        }

        if ($sections->isEmpty() && $plan['registered'] > 0) {
            $students[] = $error('Students are not assigned to sections.');
        }

        foreach ($sections as $section) {
            if ($labSubjects->isNotEmpty() && $section['lab_batches'] === []) {
                $students[] = $warning("Lab batches have not been configured for Section {$section['name']}; its labs will run with the whole section.");
            } elseif ($section['lab_batches'] !== [] && $section['without_lab_batch'] > 0) {
                $students[] = $warning("{$section['without_lab_batch']} students of Section {$section['name']} are not in a lab batch.");
            }
        }

        if (in_array($term->type->value, ['odd', 'even'], true) && ($semester % 2 === 1) !== ($term->type->value === 'odd')) {
            $students[] = $warning("Semester {$semester} usually runs in ".($semester % 2 === 1 ? 'odd' : 'even')." terms; {$term->name} is an {$term->type->value} term.");
        }

        // B. Subjects.
        $subjects = [];

        if ($scheduled->isEmpty()) {
            $subjects[] = $error('No subjects are configured (offered) for this semester.');
        }

        foreach ($plan['not_offered'] as $course) {
            $subjects[] = $warning("{$course['code']} {$course['title']} is in the curriculum for this semester but not offered in {$term->name}.");
        }

        foreach ($scheduled as $subject) {
            if ($subject['weekly_hours'] < 1) {
                $subjects[] = $error("{$subject['title']} has no weekly ".($subject['type'] === 'lab' ? 'practical' : 'lecture').' hours set.');
            }
        }

        foreach (collect($plan['subjects'])->where('scheduled', false) as $subject) {
            $subjects[] = $warning("{$subject['code']} {$subject['title']} ({$subject['type']}) is not timetabled.");
        }

        // C. Faculty allocation.
        $faculty = [];
        $teacherIds = [];

        foreach ($scheduled as $subject) {
            foreach ($subject['classes'] as $class) {
                $where = "{$subject['title']} – Section {$class['section']['name']}";

                if ($subject['type'] !== 'lab') {
                    if ($class['teachers'] === []) {
                        $faculty[] = $error("Faculty allocation is missing for {$where}.");
                    } elseif (count($class['teachers']) > 1) {
                        $faculty[] = $error("{$where} has more than one teacher (".implode(', ', array_column(array_column($class['teachers'], 'employee'), 'name')).'). Keep one.');
                    }

                    array_push($teacherIds, ...array_column(array_column($class['teachers'], 'employee'), 'id'));

                    continue;
                }

                foreach ($class['lab_batches'] as $batch) {
                    if ($batch['teacher'] === null) {
                        $faculty[] = $error("Faculty allocation is missing for {$subject['title']} – Section {$class['section']['name']}".($batch['name'] !== null ? " – Batch {$batch['name']}" : '').'.');
                    } else {
                        $teacherIds[] = $batch['teacher']['employee']['id'];
                    }
                }
            }
        }

        foreach (Employee::query()->with('user')->whereIn('ulid', array_unique($teacherIds))->get() as $teacher) {
            $load = $this->workload->check($teacher, $term->id, 0);

            if ($load['over']) {
                $faculty[] = $warning(implode(' ', $load['warnings']));
            }
        }

        // D. Academic configuration.
        $config = [];
        $periods = $template === null ? 0 : $template->slots()->where('is_break', false)->count() * count((array) $template->working_days);

        if ($periods === 0) {
            $config[] = $error('Working days and periods are not configured.');
        }

        $rooms = Room::query()->where('status', 'active');

        if ((clone $rooms)->where('type', RoomType::Classroom->value)->doesntExist()) {
            $config[] = $error('No classrooms are available.');
        }

        $labsNeeded = $labSubjects->isEmpty() ? 0 : max(1, (int) $sections->max(fn (array $s) => count($s['lab_batches'])));
        $labs = (clone $rooms)->where('type', RoomType::Laboratory->value)->count();

        if ($labs < $labsNeeded) {
            $config[] = $error("Lab batches of a section have their labs together and need {$labsNeeded} laboratories; {$labs} are available.");
        }

        $needed = (int) $scheduled->sum('weekly_hours');

        if ($periods > 0 && $needed > $periods) {
            $config[] = $error("The subjects need {$needed} periods a week but only {$periods} are configured.");
        }

        foreach (Timetable::query()->with('section')->where('term_id', $term->id)->where('status', 'published')->whereIn('section_id', Section::query()->whereIn('ulid', $sections->pluck('id'))->select('id'))->get() as $timetable) {
            $config[] = $warning("Section {$timetable->section->name} already has a published timetable; take it back to draft to regenerate it.");
        }

        $checks = [
            ['key' => 'students', 'title' => 'Students, sections and lab batches', 'items' => $students],
            ['key' => 'subjects', 'title' => 'Subjects', 'items' => $subjects],
            ['key' => 'faculty', 'title' => 'Faculty allocation', 'items' => $faculty],
            ['key' => 'configuration', 'title' => 'Periods, rooms and hours', 'items' => $config],
        ];
        $all = collect($checks)->flatMap(fn (array $c) => $c['items']);

        return [
            'ready' => $all->where('level', 'error')->isEmpty(),
            'errors' => $all->where('level', 'error')->count(),
            'warnings' => $all->where('level', 'warning')->count(),
            'checks' => array_map(fn (array $c) => [...$c, 'ok' => collect($c['items'])->where('level', 'error')->isEmpty()], $checks),
        ];
    }
}
