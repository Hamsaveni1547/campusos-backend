<?php

namespace App\Modules\Academics\Services;

use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\HR\Models\Employee;
use App\Modules\Timetable\Models\SlotTemplate;
use App\Shared\Settings\SettingsRepository;

/**
 * A teacher's weekly teaching hours in a term against their limits. The weekly limit is the teacher's own
 * (employees.max_weekly_hours) or the institution's setting; the daily limit caps how many hours can be timetabled
 * in a week (daily limit × working days of the default period template). A limit of 0 means no limit.
 */
class WorkloadService
{
    public function __construct(private SettingsRepository $settings) {}

    /**
     * @return array{weekly: int, daily: int, working_days: int, weekly_capacity: int|null}
     */
    public function limits(Employee $employee): array
    {
        $weekly = $employee->max_weekly_hours ?? (int) $this->settings->get('academics', 'max_weekly_hours');
        $daily = $employee->max_daily_hours ?? (int) $this->settings->get('academics', 'max_daily_hours');
        $days = count((array) (SlotTemplate::defaultFor($employee->department_id)->working_days ?? []));

        if ($days === 0) {
            $days = 6;
        }

        return ['weekly' => $weekly, 'daily' => $daily, 'working_days' => $days, 'weekly_capacity' => $daily > 0 ? $daily * $days : null];
    }

    public function weeklyLoad(Employee $employee, int $termId): int
    {
        return (int) FacultyAllocation::query()
            ->where('employee_id', $employee->id)
            ->whereHas('offeringSection.offering', fn ($query) => $query->where('term_id', $termId))
            ->sum('weekly_hours');
    }

    /**
     * What the teacher's load would be after adding hours, and the limits it would break.
     *
     * @return array{current: int, adding: int, total: int, limits: array{weekly: int, daily: int, working_days: int, weekly_capacity: int|null}, over: bool, warnings: list<string>}
     */
    public function check(Employee $employee, int $termId, int $adding): array
    {
        $current = $this->weeklyLoad($employee, $termId);
        $total = $current + $adding;
        $limits = $this->limits($employee);
        $name = $employee->user->name;
        $warnings = [];

        if ($limits['weekly'] > 0 && $total > $limits['weekly']) {
            $warnings[] = "{$name} would teach {$total} hours a week; the limit is {$limits['weekly']}.";
        }

        if ($limits['weekly_capacity'] !== null && $total > $limits['weekly_capacity']) {
            $warnings[] = "{$total} hours cannot fit in {$limits['working_days']} days at {$limits['daily']} periods a day for {$name}.";
        }

        return ['current' => $current, 'adding' => $adding, 'total' => $total, 'limits' => $limits, 'over' => $warnings !== [], 'warnings' => $warnings];
    }
}
