<?php

namespace App\Modules\QuestionBank\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Fills the places of a paper pattern from a set of questions.
 *
 * For each place, in paper order, it takes an unused question that fits the place's marks and constraints, preferring:
 * the target unit and CO (an equivalent sample of another paper), or for the second slot of an either/or pair the unit
 * and CO of the partner already placed, so both choices test the same thing; then units used least so far; then
 * higher setter weightage. Fixed (locked or hand-placed) places are kept. Seeded, so a seed rebuilds the same paper.
 */
final class PaperComposer
{
    /**
     * @param  list<array{key: string, section: int, slot: int, part: string|null, marks: float, group: string|null, constraints: array<string, mixed>}>  $leaves
     * @param  list<array{id: int, marks: float, type: string, unit: int|null, co: string|null, bloom: string|null, difficulty: string, weightage: int|null}>  $questions
     * @param  array<string, int>  $fixed  place key => question id
     * @param  list<int>  $exclude  question ids not to use (other candidates, the base paper of a sample)
     * @param  array<string, array{unit: int|null, co: string|null}>  $targets  place key => unit and CO to match
     * @return array{placed: array<string, int>, short: list<string>}
     */
    public static function fill(array $leaves, array $questions, array $fixed = [], array $exclude = [], array $targets = [], int $seed = 1): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $questions = $random->shuffleArray($questions);
        $byId = array_column($questions, null, 'id');
        $placed = $fixed;
        $used = array_fill_keys([...array_values($fixed), ...$exclude], true);
        $unitUse = [];

        foreach ($fixed as $id) {
            $unit = $byId[$id]['unit'] ?? null;
            $unitUse[$unit] = ($unitUse[$unit] ?? 0) + 1;
        }

        $short = [];

        foreach ($leaves as $leaf) {
            if (isset($placed[$leaf['key']])) {
                continue;
            }

            $target = $targets[$leaf['key']] ?? self::partner($leaf, $leaves, $placed, $byId);
            $best = null;
            $bestScore = -INF;

            foreach ($questions as $i => $q) {
                if (isset($used[$q['id']]) || ! self::fits($q, $leaf['marks'], $leaf['constraints'])) {
                    continue;
                }

                $score = ($target !== null ? ($q['unit'] === $target['unit'] ? 4 : 0) + ($q['co'] !== null && $q['co'] === $target['co'] ? 2 : 0) : 0)
                    - ($unitUse[$q['unit']] ?? 0) + 0.3 * ($q['weightage'] ?? 0) - $i / 10_000;

                if ($score > $bestScore) {
                    [$best, $bestScore] = [$q, $score];
                }
            }

            if ($best === null) {
                $short[] = $leaf['key'];

                continue;
            }

            $placed[$leaf['key']] = $best['id'];
            $used[$best['id']] = true;
            $unitUse[$best['unit']] = ($unitUse[$best['unit']] ?? 0) + 1;
        }

        $order = array_flip(array_column($leaves, 'key'));
        uksort($placed, fn ($a, $b) => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));

        return ['placed' => $placed, 'short' => $short];
    }

    /**
     * @param  array{marks: float, type: string, unit: int|null, co: string|null, bloom: string|null, difficulty: string}  $q
     * @param  array<string, mixed>  $c  constraints: units, cos, bloom, difficulty, type
     */
    public static function fits(array $q, float $marks, array $c): bool
    {
        return abs($q['marks'] - $marks) < 0.001
            && (empty($c['type']) || $q['type'] === $c['type'])
            && (empty($c['units']) || in_array($q['unit'], $c['units'], true))
            && (empty($c['cos']) || in_array($q['co'], $c['cos'], true))
            && (empty($c['bloom']) || in_array($q['bloom'], $c['bloom'], true))
            && (empty($c['difficulty']) || $q['difficulty'] === $c['difficulty']);
    }

    /**
     * Unit and CO of the either/or partner already placed (same part label, earlier slot in the group).
     *
     * @param  array<string, mixed>  $leaf
     * @param  list<array<string, mixed>>  $leaves
     * @param  array<string, int>  $placed
     * @param  array<int, array<string, mixed>>  $byId
     * @return array{unit: int|null, co: string|null}|null
     */
    private static function partner(array $leaf, array $leaves, array $placed, array $byId): ?array
    {
        if ($leaf['group'] === null) {
            return null;
        }

        foreach ($leaves as $other) {
            if ($other['group'] === $leaf['group'] && $other['slot'] !== $leaf['slot'] && $other['part'] === $leaf['part'] && isset($placed[$other['key']])) {
                $q = $byId[$placed[$other['key']]] ?? null;

                return $q === null ? null : ['unit' => $q['unit'], 'co' => $q['co']];
            }
        }

        return null;
    }
}
