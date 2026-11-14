<?php

namespace Tests\Unit\QuestionBank;

use App\Modules\QuestionBank\Support\PaperComposer;
use App\Modules\QuestionBank\Support\PaperPattern;
use PHPUnit\Framework\TestCase;

class PaperComposerTest extends TestCase
{
    /**
     * Q1 OR Q2, each with parts a (8 marks) and b (6 marks), any unit.
     *
     * @return list<array<string, mixed>>
     */
    private function leaves(): array
    {
        $part = fn (string $label, int $marks) => ['label' => $label, 'marks' => $marks];

        return PaperPattern::fromArray(['sections' => [[
            'title' => 'Module 1', 'rule' => ['type' => 'either_or'],
            'slots' => [
                ['number' => 1, 'marks' => 14, 'group' => 'a', 'parts' => [$part('a', 8), $part('b', 6)]],
                ['number' => 2, 'marks' => 14, 'group' => 'a', 'parts' => [$part('a', 8), $part('b', 6)]],
            ],
        ]]])->leaves();
    }

    /**
     * @return array<string, mixed>
     */
    private function q(int $id, int $marks, int $unit, string $co): array
    {
        return ['id' => $id, 'marks' => (float) $marks, 'type' => 'long', 'unit' => $unit, 'co' => $co, 'bloom' => null, 'difficulty' => 'medium', 'weightage' => null];
    }

    public function test_either_or_partners_test_the_same_unit_and_co(): void
    {
        $questions = [$this->q(1, 8, 1, 'CO1'), $this->q(2, 8, 2, 'CO2'), $this->q(3, 8, 1, 'CO1'), $this->q(4, 6, 2, 'CO2'), $this->q(5, 6, 3, 'CO3'), $this->q(6, 6, 2, 'CO2'), $this->q(7, 8, 2, 'CO2')];

        foreach (range(1, 20) as $seed) {
            $placed = PaperComposer::fill($this->leaves(), $questions, seed: $seed)['placed'];
            $unit = fn (string $key) => collect($questions)->firstWhere('id', $placed[$key])['unit'];

            $this->assertSame(['1.a', '1.b', '2.a', '2.b'], array_keys($placed));
            $this->assertSame($unit('1.a'), $unit('2.a'), "seed {$seed}: Q1(a) and Q2(a) are equivalent choices");
            $this->assertCount(4, array_unique($placed));
        }
    }

    public function test_fixed_places_stay_and_targets_steer_a_sample(): void
    {
        $questions = [$this->q(1, 8, 1, 'CO1'), $this->q(2, 8, 2, 'CO2'), $this->q(3, 8, 1, 'CO1'), $this->q(4, 6, 2, 'CO2'), $this->q(5, 6, 3, 'CO3'), $this->q(6, 6, 2, 'CO2')];

        $result = PaperComposer::fill($this->leaves(), $questions, fixed: ['1.b' => 5], exclude: [1], targets: ['1.a' => ['unit' => 2, 'co' => 'CO2']]);

        $this->assertSame(5, $result['placed']['1.b']);
        $this->assertSame(2, $result['placed']['1.a'], 'the target unit and CO win');
        $this->assertNotContains(1, $result['placed']);
    }

    public function test_reports_places_it_cannot_fill(): void
    {
        $result = PaperComposer::fill($this->leaves(), [$this->q(1, 8, 1, 'CO1'), $this->q(4, 6, 2, 'CO2')]);

        $this->assertSame(['2.a', '2.b'], $result['short']);
        $this->assertSame(['1.a' => 1, '1.b' => 4], $result['placed']);
    }
}
