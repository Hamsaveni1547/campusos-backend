<?php

namespace App\Modules\Mentoring\Console;

use App\Modules\Institution\Models\Institution;
use App\Modules\Mentoring\Services\RiskScorer;
use App\Modules\Students\Models\Student;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Console\Command;

/**
 * Nightly: recompute the at-risk score of every active student.
 */
class ScoreStudentRisk extends Command
{
    protected $signature = 'mentoring:score-risk';

    protected $description = 'Recompute at-risk scores for all active students';

    public function handle(CurrentInstitution $current, RiskScorer $scorer): int
    {
        $total = 0;

        Institution::query()->each(function (Institution $institution) use ($current, $scorer, &$total): void {
            $current->runAs($institution, function () use ($scorer, &$total): void {
                Student::query()->where('status', 'active')->orderBy('id')->chunk(200, function ($students) use ($scorer, &$total): void {
                    $total += $scorer->refresh($students);
                });
            });
        });

        $this->info("Scored {$total} student(s).");

        return self::SUCCESS;
    }
}
