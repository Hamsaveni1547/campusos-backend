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

    public function test_batches_semesters_electives_and_another_cycle_never_give_a_student_two_exams_at_once(): void
    {
        // Sem 1 batch: students 1–8, courses 11–13. Sem 3 batch: students 21–28, courses 31–33.
        // Elective 40 mixes both batches; course 41 is a backlog paper taken by students 1, 2 and 21.
        $sem1 = range(1, 8);
        $sem3 = range(21, 28);
        $students = [11 => $sem1, 12 => $sem1, 13 => $sem1, 31 => $sem3, 32 => $sem3, 33 => $sem3, 40 => [3, 4, 22, 23], 41 => [1, 2, 21]];
        $days = [...self::DAYS, '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-14'];
        // Another cycle (internal assessment) already has the sem 1 batch on the first day, morning.
        $blocked = [['date' => '2026-12-01', 'session' => 0, 'students' => $sem1]];

        $result = ExamTimetableGenerator::generate($students, $days, self::SESSIONS, 1, [], $blocked);

        $this->assertSame([], $result['unplaced'], 'every subject is scheduled');
        $this->assertSame([], ExamTimetableGenerator::conflicts($students, $result['placed'], 1), 'no clash and a free day for every student');

        // Student by student: never two exams in one session, never one on the other cycle's busy session or within its free day.
        $byStudent = [];
        foreach ($result['placed'] as $course => $slot) {
            foreach ($students[$course] as $student) {
                $key = $slot['date'].'|'.$slot['session'];
                $this->assertArrayNotHasKey($key, $byStudent[$student] ?? [], "student {$student} has two exams at {$key}");
                $byStudent[$student][$key] = $course;
            }
        }
        foreach ($sem1 as $student) {
            foreach (array_keys($byStudent[$student]) as $key) {
                $this->assertGreaterThan('2026-12-02', explode('|', $key)[0], 'sem 1 keeps a free day after the other cycle\'s exam');
            }
        }
    }

    public function test_when_the_first_order_leaves_a_subject_out_another_order_is_tried(): void
    {
        // Found by search: placing the biggest courses first leaves one out, but three single-session days are enough.
        $students = [1 => [4, 6], 2 => [5, 2], 3 => [5, 1], 4 => [6, 2], 5 => [4, 1], 6 => [5, 4]];

        $result = ExamTimetableGenerator::generate($students, ['2026-12-01', '2026-12-02', '2026-12-03'], [self::SESSIONS[0]], 0);

        $this->assertSame([], $result['unplaced']);
        $this->assertSame([], ExamTimetableGenerator::conflicts($students, $result['placed'], 0));
        $this->assertSame($result, ExamTimetableGenerator::generate($students, ['2026-12-01', '2026-12-02', '2026-12-03'], [self::SESSIONS[0]], 0), 'same input, same timetable');
    }

    public function test_a_hand_edit_that_clashes_is_reported(): void
    {
        $students = [1 => [1, 2], 2 => [2, 3], 3 => [9]];
        $placed = [1 => ['date' => '2026-12-01', 'session' => 0], 2 => ['date' => '2026-12-01', 'session' => 0], 3 => ['date' => '2026-12-01', 'session' => 0]];

        $this->assertSame([1 => ['same_session' => 1, 'too_close' => 0], 2 => ['same_session' => 1, 'too_close' => 0]], ExamTimetableGenerator::conflicts($students, $placed, 1));
    }
}
