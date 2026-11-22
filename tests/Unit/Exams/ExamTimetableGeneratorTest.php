<?php

namespace Tests\Unit\Exams;

use App\Modules\Exams\Support\ExamTimetableGenerator;
use PHPUnit\Framework\TestCase;

class ExamTimetableGeneratorTest extends TestCase
{
    private const DAYS = ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-07'];

    private const SESSIONS = [['starts_at' => '10:00', 'ends_at' => '13:00'], ['starts_at' => '14:00', 'ends_at' => '17:00']];

    public function test_shared_students_get_a_free_day_between_exams_and_other_batches_share_sessions(): void
    {
        // Courses 1–3: batch A (students 1–3). Courses 4–5: batch B (students 4–6).
        $students = [1 => [1, 2, 3], 2 => [1, 2, 3], 3 => [1, 2, 3], 4 => [4, 5, 6], 5 => [4, 5, 6]];

        $result = ExamTimetableGenerator::generate($students, self::DAYS, self::SESSIONS, 1);

        $this->assertSame([], $result['unplaced']);
        $this->assertSame([], ExamTimetableGenerator::conflicts($students, $result['placed'], 1));
        $this->assertSame(['2026-12-01', '2026-12-03', '2026-12-05'], [$result['placed'][1]['date'], $result['placed'][2]['date'], $result['placed'][3]['date']]);
        $this->assertSame('2026-12-01', $result['placed'][4]['date'], 'batch B can sit on the same day as batch A');
    }

    public function test_kept_exams_stay_and_courses_that_do_not_fit_are_reported(): void
    {
        $students = [1 => [1], 2 => [1], 3 => [1], 4 => [1]];

        $result = ExamTimetableGenerator::generate($students, ['2026-12-01', '2026-12-02', '2026-12-03'], self::SESSIONS, 1, [2 => ['date' => '2026-12-01', 'session' => 1]]);

        $this->assertSame(['date' => '2026-12-01', 'session' => 1], $result['placed'][2]);
        $this->assertCount(2, $result['placed']);
        $this->assertCount(2, $result['unplaced'], 'only two exam days fit one student with a free day between');
    }

    public function test_a_hand_edit_that_clashes_is_reported(): void
    {
        $students = [1 => [1, 2], 2 => [2, 3], 3 => [9]];
        $placed = [1 => ['date' => '2026-12-01', 'session' => 0], 2 => ['date' => '2026-12-01', 'session' => 0], 3 => ['date' => '2026-12-01', 'session' => 0]];

        $this->assertSame([1 => ['same_session' => 1, 'too_close' => 0], 2 => ['same_session' => 1, 'too_close' => 0]], ExamTimetableGenerator::conflicts($students, $placed, 1));
    }
}
