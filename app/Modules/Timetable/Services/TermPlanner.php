<?php

namespace App\Modules\Timetable\Services;

use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Institution\Models\CalendarEvent;
use App\Modules\Institution\Models\Term;
use App\Modules\Timetable\Models\SlotTemplate;
use Illuminate\Support\Collection;

/**
 * Whether the weekly hours allocated to a class are enough to finish its syllabus in the term: teaching weeks are the
 * term's working days (from the period template) minus holidays in the academic calendar, divided by days per week.
 */
class TermPlanner
{
    /**
     * @return array{working_days: int, holidays: int, weeks: float}
     */
    public function weeks(Term $term, SlotTemplate $template): array
    {
        $days = array_map('intval', (array) $template->working_days);
        $holidays = CalendarEvent::query()->where('is_holiday', true)
            ->whereDate('starts_on', '<=', $term->ends_on)->whereDate('ends_on', '>=', $term->starts_on)->get(['starts_on', 'ends_on']);
        $working = 0;
        $off = 0;

        for ($date = $term->starts_on->copy(); $date->lte($term->ends_on); $date->addDay()) {
            if (! in_array($date->dayOfWeekIso, $days, true)) {
                continue;
            }

            if ($holidays->contains(fn (CalendarEvent $h): bool => $date->between($h->starts_on, $h->ends_on))) {
                $off++;

                continue;
            }

            $working++;
        }

        return ['working_days' => $working, 'holidays' => $off, 'weeks' => $days === [] ? 0.0 : round($working / count($days), 1)];
    }

    /**
     * Classes whose allocated theory/tutorial hours cannot cover their syllabus hours in the term.
     *
     * @param  Collection<int, OfferingSection>  $classes  with offering.course.units, allocations, section.batch
     * @return list<array{class: string, course: string, syllabus_hours: int, needed_per_week: int, allocated_per_week: int, message: string}>
     */
    public function syllabusShortfalls(Collection $classes, float $weeks): array
    {
        if ($weeks <= 0) {
            return [];
        }

        $short = [];

        foreach ($classes as $class) {
            $course = $class->offering->course;
            $hours = (int) $course->units->sum('hours');

            if ($hours === 0) {
                continue;
            }

            $allocated = (int) $class->allocations->filter(fn ($a) => $a->component !== TeachingComponent::Lab)->sum('weekly_hours');
            $needed = (int) ceil($hours / $weeks);

            if ($allocated < $needed) {
                $name = $course->code.' '.$class->section->batch->name.' '.$class->section->name;
                $short[] = [
                    'class' => $class->ulid,
                    'course' => $name,
                    'syllabus_hours' => $hours,
                    'needed_per_week' => $needed,
                    'allocated_per_week' => $allocated,
                    'message' => "{$name}: the syllabus needs {$hours} h, about {$needed} a week over {$weeks} teaching weeks, but {$allocated} a week are allocated (".(int) floor($allocated * $weeks).' h).',
                ];
            }
        }

        return $short;
    }
}
