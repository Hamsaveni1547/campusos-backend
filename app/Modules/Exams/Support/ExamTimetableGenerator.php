<?php

namespace App\Modules\Exams\Support;

/**
 * Places a cycle's exams into dated sessions so that no student has two exams in the same session, and each student
 * has at least `gap` free days between exams. Courses with the most students (and the most clashes) go first, each
 * into the earliest session that works. Pure: works on ids, dates and student lists.
 */
final class ExamTimetableGenerator
{
    /** Extra orders tried when a course does not fit. */
    private const RETRIES = 30;

    /**
     * @param  array<int, list<int>>  $students  course id => student ids
     * @param  list<string>  $days  exam dates (Y-m-d) in order, holidays and Sundays already removed
     * @param  list<array{starts_at: string, ends_at: string}>  $sessions
     * @param  array<int, array{date: string, session: int}>  $fixed  course id => kept placement
     * @param  list<array{date: string, session: int|null, students: list<int>}>  $blocked  exams of other cycles: their
     *                                                                                      students are busy then (session null = outside every session, still counts for the free days)
     * @return array{placed: array<int, array{date: string, session: int}>, unplaced: list<int>}
     */
    public static function generate(array $students, array $days, array $sessions, int $gap, array $fixed = [], array $blocked = []): array
    {
        $dayIndex = array_flip($days);
        $taken = [];   // student => list of day indexes with an exam
        $busy = [];    // "day|session" => student => true
        $placed = [];

        foreach ($blocked as $exam) {
            if (! isset($dayIndex[$exam['date']])) {
                continue;
            }

            foreach ($exam['students'] as $student) {
                $taken[$student][] = $dayIndex[$exam['date']];

                if ($exam['session'] !== null) {
                    $busy[$dayIndex[$exam['date']].'|'.$exam['session']][$student] = true;
                }
            }
        }

        $book = function (int $course, int $day, int $session) use (&$taken, &$busy, &$placed, $students, $days): void {
            $placed[$course] = ['date' => $days[$day], 'session' => $session];

            foreach ($students[$course] ?? [] as $student) {
                $taken[$student][] = $day;
                $busy[$day.'|'.$session][$student] = true;
            }
        };

        foreach ($fixed as $course => $slot) {
            if (isset($dayIndex[$slot['date']])) {
                $book($course, $dayIndex[$slot['date']], $slot['session']);
            }
        }

        // Hardest first: most students, then most other courses sharing them.
        $clashes = self::clashCounts($students);
        $order = array_keys($students);
        usort($order, fn (int $a, int $b) => [count($students[$b]), $clashes[$b] ?? 0, $a] <=> [count($students[$a]), $clashes[$a] ?? 0, $b]);

        // One try in a given order, on copies of what is already booked (kept exams and other cycles).
        $attempt = function (array $order) use ($taken, $busy, $placed, $students, $days, $sessions, $gap): array {
            $unplaced = [];

            foreach ($order as $course) {
                if (isset($placed[$course])) {
                    continue;
                }

                $slot = self::firstFree($students[$course], count($days), count($sessions), $gap, $taken, $busy);

                if ($slot === null) {
                    $unplaced[] = $course;

                    continue;
                }

                $placed[$course] = ['date' => $days[$slot[0]], 'session' => $slot[1]];

                foreach ($students[$course] ?? [] as $student) {
                    $taken[$student][] = $slot[0];
                    $busy[$slot[0].'|'.$slot[1]][$student] = true;
                }
            }

            return ['placed' => $placed, 'unplaced' => $unplaced];
        };

        // Greedy can miss a timetable that exists. When a course does not fit, try again with the unplaced courses
        // first, then with shuffled orders (seeded, so the same input gives the same timetable); keep the best try.
        $best = $attempt($order);

        for ($try = 0; $best['unplaced'] !== [] && $try < self::RETRIES; $try++) {
            if ($try === 0) {
                $next = [...$best['unplaced'], ...array_diff($order, $best['unplaced'])];
            } else {
                mt_srand($try);
                $next = $order;
                shuffle($next);
            }

            $result = $attempt($next);

            if (count($result['unplaced']) < count($best['unplaced'])) {
                $best = $result;
            }
        }

        mt_srand();

        return $best;
    }

    /**
     * Problems in a timetable (generated or edited by hand): for each course, how many of its students have another
     * exam in the same session, or within the gap.
     *
     * @param  array<int, list<int>>  $students
     * @param  array<int, array{date: string, session: int}>  $placed
     * @return array<int, array{same_session: int, too_close: int}>
     */
    public static function conflicts(array $students, array $placed, int $gap): array
    {
        $out = [];

        foreach ($placed as $course => $slot) {
            $mine = array_flip($students[$course] ?? []);
            $same = [];
            $close = [];

            foreach ($placed as $other => $o) {
                if ($other === $course) {
                    continue;
                }

                $days = abs((int) ((strtotime($o['date']) - strtotime($slot['date'])) / 86400));
                $shared = array_keys(array_intersect_key($mine, array_flip($students[$other] ?? [])));

                if ($shared === []) {
                    continue;
                }

                if ($days === 0 && $o['session'] === $slot['session']) {
                    $same += array_flip($shared);
                } elseif ($gap > 0 && $days <= $gap) {
                    $close += array_flip($shared);
                }
            }

            if ($same !== [] || $close !== []) {
                $out[$course] = ['same_session' => count($same), 'too_close' => count($close)];
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $students
     * @param  array<int, list<int>>  $taken
     * @param  array<string, array<int, true>>  $busy
     * @return array{0: int, 1: int}|null
     */
    private static function firstFree(array $students, int $dayCount, int $sessionCount, int $gap, array $taken, array $busy): ?array
    {
        for ($day = 0; $day < $dayCount; $day++) {
            for ($session = 0; $session < $sessionCount; $session++) {
                $ok = true;

                foreach ($students as $student) {
                    if (isset($busy[$day.'|'.$session][$student])) {
                        $ok = false;
                        break;
                    }

                    foreach ($taken[$student] ?? [] as $other) {
                        if ($gap > 0 ? abs($other - $day) <= $gap : false) {
                            $ok = false;
                            break 2;
                        }
                    }
                }

                if ($ok) {
                    return [$day, $session];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, list<int>>  $students
     * @return array<int, int>
     */
    private static function clashCounts(array $students): array
    {
        $byStudent = [];

        foreach ($students as $course => $list) {
            foreach ($list as $student) {
                $byStudent[$student][] = $course;
            }
        }

        $counts = [];

        foreach ($byStudent as $courses) {
            foreach ($courses as $course) {
                $counts[$course] = ($counts[$course] ?? 0) + count($courses) - 1;
            }
        }

        return $counts;
    }
}
