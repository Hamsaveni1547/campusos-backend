<?php

namespace App\Modules\Timetable\Services;

use App\Models\User;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Institution\Enums\RoomType;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Models\Student;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Modules\Timetable\Models\TimeSlot;
use App\Modules\Timetable\Models\Timetable;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Modules\Timetable\Models\TimetableGeneration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds clash-free draft timetables for every section of a department (or the college) from faculty allocations,
 * rooms, the slot template and teacher availability. A constraint algorithm, not AI: hard rules always hold,
 * soft rules decide between valid cells, and whatever cannot be placed is reported with the reason.
 *
 * Hard: no teacher / room / section double booking (across all timetables of the term), teacher available,
 * room of the right type and size, lab blocks in consecutive periods without a break, teacher's daily limit.
 * Soft: one theory period of a course per day, balanced daily load, labs after lunch, a fixed room per section.
 */
class TimetableGenerator
{
    /** Labs start at or after this time when possible. */
    private const AFTERNOON = '12:00:00';

    /** @var array<string, true> "t:{emp}:{day}:{slot}", "r:{room}:{day}:{slot}", "s:{section}:{day}:{slot}" */
    private array $busy = [];

    /** @var array<string, int> "t:{emp}:{day}" / "s:{section}:{day}" / "c:{class}:{day}" => periods */
    private array $load = [];

    /** @var array<string, true> "{emp}:{day}:{slot}" teacher unavailable */
    private array $unavailable = [];

    /**
     * @param  array{overwrite?: bool, max_per_day?: int, seed?: int|null}  $options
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
        $pairs = $this->consecutivePairs($slots);
        $days = array_values($template->working_days);

        $sections = Section::query()->with('batch.programme')
            ->when($departmentId !== null, fn ($q) => $q->whereHas('batch.programme', fn ($p) => $p->where('department_id', $departmentId)))
            ->whereIn('id', OfferingSection::query()->whereHas('offering', fn ($q) => $q->where('term_id', $term->id))->select('section_id'))
            ->orderBy('id')->get();

        return DB::transaction(function () use ($term, $template, $departmentId, $user, $seed, $maxPerDay, $overwrite, $teaching, $pairs, $days, $sections, $started): TimetableGeneration {
            $generation = TimetableGeneration::query()->create([
                'institution_id' => $term->institution_id, 'term_id' => $term->id, 'department_id' => $departmentId, 'slot_template_id' => $template->id,
                'options' => ['overwrite' => $overwrite, 'max_per_day' => $maxPerDay], 'seed' => $seed, 'report' => [], 'created_by' => $user->id,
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

            $this->loadBusy($term, $days);
            $rooms = Room::query()->where('status', 'active')->whereIn('type', [RoomType::Classroom->value, RoomType::Laboratory->value])->orderBy('capacity')->get();
            $report = [];

            foreach ($sections->whereIn('id', array_keys($timetables)) as $section) {
                $timetable = $timetables[$section->id];
                $strength = Student::query()->where('section_id', $section->id)->where('status', 'active')->count();
                $deptId = $section->batch->programme->department_id;
                $items = $this->demand($section, $term, $timetable);
                $placed = 0;
                $unplaced = [];

                foreach ($items as $item) {
                    $cells = $item['size'] === 2 ? $pairs : $teaching->map(fn (TimeSlot $s) => [$s])->all();
                    $best = null;
                    $blocked = ['section' => 0, 'teacher' => 0, 'room' => 0, 'limit' => 0];

                    foreach ($days as $day) {
                        foreach ($cells as $cell) {
                            $check = $this->check($item, $section->id, $day, $cell, $maxPerDay, $rooms, $strength, $deptId);

                            if (is_string($check)) {
                                $blocked[$check]++;

                                continue;
                            }

                            $score = $this->score($item, $section->id, $day, $cell) + mt_rand(0, 2);

                            if ($best === null || $score < $best['score']) {
                                $best = ['score' => $score, 'day' => $day, 'cell' => $cell, 'room' => $check];
                            }
                        }
                    }

                    if ($best === null) {
                        $unplaced[] = ['course' => $item['course'], 'component' => $item['component'], 'teacher' => $item['teacher'], 'periods' => $item['size'], 'reason' => $this->reason($blocked, $item)];

                        continue;
                    }

                    foreach ($best['cell'] as $slot) {
                        TimetableEntry::query()->create([
                            'timetable_id' => $timetable->id, 'day_of_week' => $best['day'], 'time_slot_id' => $slot->id, 'offering_section_id' => $item['class_id'],
                            'employee_id' => $item['employee_id'], 'room_id' => $best['room'], 'component' => $item['component'], 'generation_id' => $generation->id,
                        ]);
                        $this->book($item, $section->id, $best['day'], $slot->id, $best['room']);
                    }
                    $placed += $item['size'];
                }

                $required = $placed + array_sum(array_column($unplaced, 'periods'));
                $report[] = ['section' => $this->sectionName($section), 'timetable_id' => $timetable->ulid, 'placed' => $placed, 'required' => $required, 'unplaced' => $unplaced];
            }

            $placedTotal = array_sum(array_column($report, 'placed'));
            $requiredTotal = array_sum(array_column($report, 'required'));
            $generation->forceFill(['report' => [
                'sections' => $report,
                'skipped' => $skipped,
                'placed' => $placedTotal,
                'required' => $requiredTotal,
                'quality' => $requiredTotal === 0 ? 100 : (int) round($placedTotal * 100 / $requiredTotal),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ]])->save();

            return $generation;
        });
    }

    /**
     * Periods still to place for a section: theory/tutorial as single periods, labs as 2-period blocks,
     * minus what locked entries already cover. Labs first, then the busiest teachers.
     *
     * @return list<array{class_id: int, employee_id: int, component: string, size: int, course: string, teacher: string}>
     */
    private function demand(Section $section, Term $term, Timetable $timetable): array
    {
        $allocations = FacultyAllocation::query()->with(['employee.user', 'offeringSection.offering.course'])
            ->whereHas('offeringSection', fn ($q) => $q->where('section_id', $section->id)->whereHas('offering', fn ($o) => $o->where('term_id', $term->id)))
            ->get();
        $existing = $timetable->entries()->selectRaw('offering_section_id, employee_id, component, count(*) as total')->groupBy('offering_section_id', 'employee_id', 'component')->get()
            ->mapWithKeys(fn ($r) => [$r->offering_section_id.':'.$r->employee_id.':'.$r->component => (int) $r->total]);
        $items = [];

        foreach ($allocations as $allocation) {
            /** @var OfferingSection $class */
            $class = $allocation->offeringSection;
            $component = $allocation->component->value;
            $hours = max(0, $allocation->weekly_hours - (int) ($existing[$class->id.':'.$allocation->employee_id.':'.$component] ?? 0));
            $base = ['class_id' => $class->id, 'employee_id' => $allocation->employee_id, 'component' => $component, 'course' => $class->offering->course->code.' '.$class->offering->course->title, 'teacher' => $allocation->employee->user->name];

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

        $teacherLoad = collect($items)->groupBy('employee_id')->map->count();
        shuffle($items);

        return collect($items)->sortBy([fn ($a, $b) => $b['size'] <=> $a['size'], fn ($a, $b) => $teacherLoad[$b['employee_id']] <=> $teacherLoad[$a['employee_id']]])->values()->all();
    }

    /**
     * The room to use, or the name of the rule that blocks the cell.
     *
     * @param  array<string, mixed>  $item
     * @param  list<TimeSlot>  $cell
     * @param  Collection<int, Room>  $rooms
     */
    private function check(array $item, int $sectionId, int $day, array $cell, int $maxPerDay, Collection $rooms, int $strength, int $deptId): int|string|null
    {
        foreach ($cell as $slot) {
            if (isset($this->busy["s:{$sectionId}:{$day}:{$slot->id}"])) {
                return 'section';
            }

            if (isset($this->busy["t:{$item['employee_id']}:{$day}:{$slot->id}"]) || isset($this->unavailable["{$item['employee_id']}:{$day}:{$slot->id}"])) {
                return 'teacher';
            }
        }

        if (($this->load["t:{$item['employee_id']}:{$day}"] ?? 0) + count($cell) > $maxPerDay) {
            return 'limit';
        }

        $type = $item['component'] === TeachingComponent::Lab->value ? RoomType::Laboratory : RoomType::Classroom;
        $candidates = $rooms->filter(fn (Room $r) => $r->type === $type && $r->capacity >= min($strength, $type === RoomType::Laboratory ? 40 : $strength));

        if ($candidates->isEmpty()) {
            return null; // no rooms of this type recorded: place without a room
        }

        $free = $candidates->first(fn (Room $r) => $r->department_id === $deptId && $this->roomFree($r->id, $day, $cell))
            ?? $candidates->first(fn (Room $r) => $this->roomFree($r->id, $day, $cell));

        return $free === null ? 'room' : $free->id;
    }

    /**
     * Lower is better.
     *
     * @param  array<string, mixed>  $item
     * @param  list<TimeSlot>  $cell
     */
    private function score(array $item, int $sectionId, int $day, array $cell): int
    {
        $score = ($this->load["s:{$sectionId}:{$day}"] ?? 0) * 3 + ($this->load["t:{$item['employee_id']}:{$day}"] ?? 0) * 2;

        if ($item['size'] === 1 && ($this->load["c:{$item['class_id']}:{$day}"] ?? 0) > 0) {
            $score += 50; // spread a course across the week
        }

        if ($item['size'] === 2 && $cell[0]->starts_at < self::AFTERNOON) {
            $score += 6; // labs after lunch where possible
        }

        return $score;
    }

    /**
     * @param  array<string, int>  $blocked
     * @param  array<string, mixed>  $item
     */
    private function reason(array $blocked, array $item): string
    {
        arsort($blocked);
        $main = array_key_first($blocked);

        return match ($main) {
            'teacher' => "{$item['teacher']} has no free period that matches the section's free periods (busy elsewhere or marked unavailable).",
            'limit' => "{$item['teacher']} would exceed the daily limit of periods.",
            'room' => $item['component'] === TeachingComponent::Lab->value ? 'No free laboratory big enough at the free times.' : 'No free classroom big enough at the free times.',
            default => $item['size'] === 2 ? 'The section has no two consecutive free periods left on any day.' : 'The section has no free period left in the week.',
        };
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function book(array $item, int $sectionId, int $day, int $slotId, ?int $roomId): void
    {
        $this->busy["s:{$sectionId}:{$day}:{$slotId}"] = true;
        $this->busy["t:{$item['employee_id']}:{$day}:{$slotId}"] = true;

        if ($roomId !== null) {
            $this->busy["r:{$roomId}:{$day}:{$slotId}"] = true;
        }

        foreach (["s:{$sectionId}:{$day}", "t:{$item['employee_id']}:{$day}", "c:{$item['class_id']}:{$day}"] as $key) {
            $this->load[$key] = ($this->load[$key] ?? 0) + 1;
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
     */
    private function loadBusy(Term $term, array $days): void
    {
        $this->busy = [];
        $this->load = [];

        TimetableEntry::query()->with('timetable:id,section_id')->whereHas('timetable', fn ($q) => $q->where('term_id', $term->id))
            ->each(function (TimetableEntry $e): void {
                $this->book(['employee_id' => $e->employee_id ?? 0, 'class_id' => $e->offering_section_id], $e->timetable->section_id, $e->day_of_week, $e->time_slot_id, $e->room_id);
            });

        $this->unavailable = DB::table('teacher_unavailability')->whereIn('day_of_week', $days)->get(['employee_id', 'day_of_week', 'time_slot_id'])
            ->mapWithKeys(fn ($u) => ["{$u->employee_id}:{$u->day_of_week}:{$u->time_slot_id}" => true])->all();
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
