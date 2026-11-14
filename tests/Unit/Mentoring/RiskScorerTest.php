<?php

namespace Tests\Unit\Mentoring;

use App\Modules\Mentoring\Services\RiskScorer;
use PHPUnit\Framework\TestCase;

class RiskScorerTest extends TestCase
{
    public function test_points_reasons_and_levels(): void
    {
        $scorer = (new \ReflectionClass(RiskScorer::class))->newInstanceWithoutConstructor();
        $base = ['attendance' => 95.0, 'short_courses' => 0, 'internal' => 80.0, 'backlogs' => 0, 'cgpa' => 8.1, 'fees_overdue' => 0.0, 'concerns' => 0];

        $this->assertSame(0, $scorer->score($base)[0]);
        $this->assertSame('none', $scorer->level(0));

        [$score, $reasons] = $scorer->score([...$base, 'attendance' => 62.5, 'short_courses' => 2, 'internal' => 35.0, 'backlogs' => 3, 'cgpa' => 4.8, 'fees_overdue' => 12000.0, 'concerns' => 3]);
        $this->assertSame(100, $score, 'capped at 100');
        $this->assertSame('Attendance 62.5%, short in 2 course(s) (+30)', $reasons[0]);
        $this->assertSame('3 backlog(s) to clear (+25)', $reasons[2]);
        $this->assertSame('Fees overdue: ₹12,000 (+5)', $reasons[4]);

        $this->assertSame(26, $scorer->score([...$base, 'attendance' => 72.0, 'internal' => 55.0])[0]);
        $this->assertSame('medium', $scorer->level(26));
        $this->assertSame('high', $scorer->level(50));
        $this->assertSame('low', $scorer->level(5));
    }
}
