<?php

namespace Tests\Unit\QuestionBank;

use App\Modules\QuestionBank\Support\PaperLayout;
use App\Modules\QuestionBank\Support\PaperPattern;
use App\Modules\QuestionBank\Support\PatternTemplates;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaperPatternTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: float, 2: int}>
     */
    public static function templates(): array
    {
        return ['VTU SEE' => ['vtu_see_100', 100, 30], 'IA 50' => ['ia_50', 50, 11], 'Autonomous' => ['autonomous_see_100', 100, 26], 'Section choice' => ['two_section_choice_30', 30, 8]];
    }

    #[DataProvider('templates')]
    public function test_templates_are_valid_and_add_up(string $key, float $marks, int $leaves): void
    {
        $pattern = PaperPattern::fromArray(PatternTemplates::all()[$key]['structure']);

        $this->assertSame([], $pattern->issues());
        $this->assertSame($marks, $pattern->answerableMarks());
        $this->assertCount($leaves, $pattern->leaves());
    }

    public function test_vtu_pattern_numbers_questions_letters_parts_and_writes_instructions(): void
    {
        $pattern = PaperPattern::fromArray(PatternTemplates::all()['vtu_see_100']['structure']);
        $leaves = $pattern->leaves();

        $this->assertSame(['1.a', '1.b', '1.c', '2.a'], array_column(array_slice($leaves, 0, 4), 'key'));
        $this->assertSame([1], $leaves[3]['constraints']['units'], 'parts inherit the module unit');
        $this->assertSame('long', $leaves[3]['constraints']['type']);
        $this->assertSame($leaves[0]['group'], $leaves[3]['group'], 'Q1 and Q2 are an OR pair');
        $this->assertSame(200.0, $pattern->printedMarks());
        $this->assertSame([
            'Answer any FIVE full questions, choosing ONE full question from each module.',
            "M: Marks, L: Bloom's level, C: Course outcome.",
        ], $pattern->instructions());
    }

    public function test_mixed_marks_and_section_choice(): void
    {
        $pattern = PaperPattern::fromArray(PatternTemplates::all()['two_section_choice_30']['structure']);

        $this->assertSame(30.0, $pattern->sectionMarks(0));
        $this->assertSame('Answer any ONE section completely.', $pattern->instructions()[0]);
        $this->assertSame([5.0, 10.0, 5.0, 10.0], array_column(array_slice($pattern->leaves(), 0, 4), 'marks'));
    }

    public function test_problems_are_reported_with_where_they_are(): void
    {
        $pattern = PaperPattern::fromArray(['max_marks' => 40, 'sections' => [
            ['title' => 'Part A', 'rule' => ['type' => 'any', 'count' => 3], 'slots' => [['marks' => 2], ['marks' => 5], ['marks' => 2]]],
            ['title' => 'Part B', 'rule' => ['type' => 'either_or'], 'slots' => [['marks' => 10, 'group' => 'x'], ['marks' => 8, 'group' => 'x'], ['marks' => 10, 'group' => 'y']]],
            ['title' => 'Part C', 'slots' => [['marks' => 10, 'parts' => [['marks' => 6], ['marks' => 6]]]]],
        ]]);

        $messages = array_column($pattern->issues(), 'message', 'path');
        $this->assertContains('"Part A": "answer any N" must be fewer than its 3 questions.', array_column($pattern->issues(), 'message'));
        $this->assertStringContainsString('every question must carry the same marks', $messages['sections.0.rule']);
        $this->assertStringContainsString('parts add up to 12, not 10', $messages['sections.2.slots.0']);
        $this->assertStringContainsString('but the maximum is 40', $messages['max_marks']);
        $this->assertContains('"Part B": Q6 has no OR partner.', array_column($pattern->issues(), 'message'));
        $this->assertContains('"Part B": either/or questions Q4 / Q5 must carry equal marks.', array_column($pattern->issues(), 'message'));
    }

    public function test_old_blueprints_convert_and_new_patterns_give_old_style_sections(): void
    {
        $old = PaperPattern::fromLegacy([
            ['name' => 'Part A', 'type' => 'short', 'marks' => 2, 'count' => 10, 'attempt' => null, 'units' => null, 'bloom_levels' => null, 'difficulty' => null],
            ['name' => 'Part B', 'type' => 'long', 'marks' => 10, 'count' => 6, 'attempt' => 4, 'units' => [1, 2], 'bloom_levels' => null, 'difficulty' => null],
        ]);
        $this->assertSame([], $old->issues());
        $this->assertSame(60.0, $old->answerableMarks());
        $this->assertSame('Part B: answer any FOUR questions.', $old->instructions()[1]);

        $legacy = PaperPattern::fromArray(PatternTemplates::all()['ia_50']['structure'])->legacySections();
        $this->assertSame([['Part A · 2 marks', 5], ['Part B · 10 marks', 6]], array_map(fn ($s) => [$s['name'], $s['count']], $legacy));
    }

    public function test_answer_one_complete_set_needs_equal_sets_and_prints_set_1_or_set_2(): void
    {
        $slot = fn (int $set, int $marks) => ['set' => $set, 'marks' => $marks, 'constraints' => ['type' => 'long']];
        $pattern = PaperPattern::fromArray(['max_marks' => 10, 'columns' => ['marks'], 'sections' => [[
            'title' => 'Section 1', 'rule' => ['type' => 'either_set'],
            'slots' => [$slot(1, 6), $slot(1, 4), $slot(2, 5), $slot(2, 5)],
        ]]]);

        $this->assertSame([], $pattern->issues());
        $this->assertSame(10.0, $pattern->sectionMarks(0), 'students answer one set');
        $this->assertSame('Section 1: answer either SET 1 or SET 2 completely (not questions from both).', $pattern->instructions()[0]);

        // Set 1's n-th question is paired with Set 2's n-th, so the composer keeps them equivalent.
        $this->assertSame(['0:set-q1', '0:set-q2', '0:set-q1', '0:set-q2'], array_column($pattern->leaves(), 'group'));

        $rows = PaperLayout::make($pattern, [], [], false)['sections'][0]['rows'];
        $this->assertSame(['SET 1', null, 'SET 2', null], array_column($rows, 'set_before'));
        $this->assertSame([false, false, true, false], array_column($rows, 'or_before'));

        $uneven = PaperPattern::fromArray(['max_marks' => 10, 'sections' => [['title' => 'Section 1', 'rule' => ['type' => 'either_set'], 'slots' => [$slot(1, 6), $slot(2, 5), ['marks' => 5]]]]]);
        $this->assertSame([
            '"Section 1": put every question in Set 1 or Set 2 (Q3).',
            '"Section 1": Set 1 carries 6 marks and Set 2 carries 5; both sets must carry equal marks.',
        ], array_column(array_filter($uneven->issues(), fn ($i) => $i['path'] === 'sections.0.rule'), 'message'));
    }
}
