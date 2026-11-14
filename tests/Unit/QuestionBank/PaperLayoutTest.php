<?php

namespace Tests\Unit\QuestionBank;

use App\Modules\QuestionBank\Support\PaperLayout;
use App\Modules\QuestionBank\Support\PaperPattern;
use PHPUnit\Framework\TestCase;

class PaperLayoutTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function q(string $slot, string $text, string $bloom = 'apply'): array
    {
        return ['number' => 1, 'text' => $text, 'options' => null, 'answer' => 'Scheme for '.$text, 'marks' => 8.0, 'co_code' => 'CO2', 'bloom_level' => $bloom, 'slot' => $slot, 'setter' => 'Dr. Asha', 'weightage' => 5];
    }

    public function test_either_or_pairs_with_parts_print_in_paper_order_with_or_between(): void
    {
        $part = fn (int $marks) => ['marks' => $marks];
        $pattern = PaperPattern::fromArray(['max_marks' => 14, 'sections' => [[
            'title' => 'Module 1', 'rule' => ['type' => 'either_or'],
            'slots' => [['group' => 'a', 'parts' => [$part(8), $part(6)]], ['group' => 'a', 'parts' => [$part(8), $part(6)]]],
        ]]]);
        $content = [['questions' => [$this->q('1.a', 'Explain joins.', 'understand'), $this->q('1.b', 'Write SQL.'), $this->q('2.a', 'Explain views.'), $this->q('2.b', 'Normalise.', 'analyse')]]];

        $layout = PaperLayout::make($pattern, $content, ['set_code' => 'A'], answers: false);
        $rows = $layout['sections'][0]['rows'];

        $this->assertSame(['1', '', '2', ''], array_column($rows, 'number'));
        $this->assertSame(['a', 'b', 'a', 'b'], array_column($rows, 'part'));
        $this->assertSame([false, false, true, false], array_column($rows, 'or_before'));
        $this->assertSame(['L2', 'L3', 'L3', 'L4'], array_column($rows, 'level'));
        $this->assertSame([null, null, null, null], array_column($rows, 'answer'), 'no answers on the student paper');
        $this->assertSame('Answer one full question from each pair', $layout['sections'][0]['rule']);
        $this->assertSame(14.0, $layout['header']['max_marks']);
        $this->assertStringNotContainsString('Dr. Asha', (string) json_encode($layout), 'setter names never reach the paper');
        $this->assertStringNotContainsString('weightage', (string) json_encode($layout));

        $key = PaperLayout::make($pattern, $content, [], answers: true);
        $this->assertSame('Scheme for Explain joins.', $key['sections'][0]['rows'][0]['answer']);
    }

    public function test_papers_without_places_are_matched_in_order(): void
    {
        $pattern = PaperPattern::fromLegacy([['name' => 'Part A', 'type' => 'short', 'marks' => 2, 'count' => 2], ['name' => 'Part B', 'type' => 'long', 'marks' => 10, 'count' => 1]]);
        $content = [['questions' => [[...$this->q('', 'Define a key.'), 'slot' => null], [...$this->q('', 'Define a view.'), 'slot' => null]]], ['questions' => [[...$this->q('', 'Design a schema.'), 'slot' => null]]]];

        $layout = PaperLayout::make($pattern, $content, [], answers: false);

        $this->assertSame(['Define a key.', 'Define a view.'], array_column($layout['sections'][0]['rows'], 'text'));
        $this->assertSame(['3'], array_column($layout['sections'][1]['rows'], 'number'));
        $this->assertSame('Design a schema.', $layout['sections'][1]['rows'][0]['text']);
    }
}
