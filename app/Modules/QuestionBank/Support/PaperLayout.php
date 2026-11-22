<?php

namespace App\Modules\QuestionBank\Support;

/**
 * Turns a paper's pattern and its questions into the printed layout shared by the on-screen A4 preview and the PDF:
 * header, instructions, then sections with their rule and rows (Q.No, part, question, M, L, C) and OR between
 * either/or questions. Nothing about setters, weightage, difficulty or internal ids reaches the layout.
 */
final class PaperLayout
{
    private const LEVELS = ['remember' => 'L1', 'understand' => 'L2', 'apply' => 'L3', 'analyse' => 'L4', 'analyze' => 'L4', 'evaluate' => 'L5', 'create' => 'L6'];

    private const WORDS = [1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR', 5 => 'FIVE', 6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE', 10 => 'TEN'];

    /**
     * @param  list<array<string, mixed>>  $sections  paper content (QuestionBankService::build): questions with text, options, answer, marks, co_code, bloom_level and slot
     * @param  array<string, mixed>  $header  institution, affiliation, exam, course, date, time, duration_minutes, set_code
     * @return array<string, mixed>
     */
    public static function make(PaperPattern $pattern, array $sections, array $header, bool $answers): array
    {
        $data = $pattern->toArray();
        $questions = self::byPlace($pattern, $sections);
        $columns = $data['columns'];
        $out = [];

        foreach ($data['sections'] as $s => $section) {
            $rows = [];
            $previousGroup = null;
            $previousSlot = null;
            $previousSet = null;
            $sets = $section['rule']['type'] === 'either_set';

            foreach ($section['slots'] as $slot) {
                $or = $slot['group'] !== null && $slot['group'] === $previousGroup && $previousSlot !== null;
                // "Answer one complete set": a SET heading where a set starts, and OR between the two sets.
                $setStart = $sets && $slot['set'] !== null && $slot['set'] !== $previousSet ? 'SET '.$slot['set'] : null;
                $or = $sets ? ($setStart !== null && $previousSet !== null) : $or;
                $parts = $slot['parts'] === [] ? [['label' => null, 'marks' => $slot['marks']]] : $slot['parts'];

                foreach ($parts as $i => $part) {
                    $key = $part['label'] === null ? (string) $slot['number'] : $slot['number'].'.'.$part['label'];
                    $q = $questions[$key] ?? null;
                    $rows[] = [
                        'number' => $i === 0 ? (string) $slot['number'] : '',
                        'part' => $part['label'],
                        'or_before' => $or && $i === 0,
                        'set_before' => $i === 0 ? $setStart : null,
                        'text' => $q['text'] ?? null,
                        'options' => $q['options'] ?? null,
                        'answer' => $answers ? ($q['answer'] ?? null) : null,
                        'marks' => (float) $part['marks'],
                        'level' => in_array('bloom', $columns, true) ? (self::LEVELS[strtolower((string) ($q['bloom_level'] ?? ''))] ?? '') : null,
                        'co' => in_array('co', $columns, true) ? ($q['co_code'] ?? '') : null,
                    ];
                }

                [$previousGroup, $previousSlot, $previousSet] = [$slot['group'], $slot['number'], $slot['set'] ?? $previousSet];
            }

            $out[] = ['title' => $section['title'], 'rule' => self::rule($section), 'note' => $section['note'] ?? null, 'marks' => $pattern->sectionMarks($s), 'rows' => $rows];
        }

        return [
            'header' => [...$header, 'max_marks' => $pattern->answerableMarks()],
            'answers' => $answers,
            'instructions' => $pattern->instructions(),
            'columns' => ['marks' => in_array('marks', $columns, true), 'level' => in_array('bloom', $columns, true), 'co' => in_array('co', $columns, true)],
            'sections' => $out,
        ];
    }

    /**
     * Questions keyed by pattern place. Papers composed on the pattern carry their place; older papers are matched
     * in order within each flat section.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<string, array<string, mixed>>
     */
    private static function byPlace(PaperPattern $pattern, array $sections): array
    {
        $placed = [];
        $loose = [];

        foreach ($sections as $i => $section) {
            foreach ($section['questions'] as $q) {
                if (filled($q['slot'] ?? null)) {
                    $placed[(string) $q['slot']] = $q;
                } else {
                    $loose[$i][] = $q;
                }
            }
        }

        foreach ($pattern->legacyIndex() as $key => $index) {
            if (! isset($placed[$key]) && ($loose[$index] ?? []) !== []) {
                $placed[$key] = array_shift($loose[$index]);
            }
        }

        return $placed;
    }

    /**
     * @param  array<string, mixed>  $section
     */
    private static function rule(array $section): string
    {
        return match ($section['rule']['type']) {
            'any' => 'Answer any '.(self::WORDS[$section['rule']['count']] ?? $section['rule']['count']).' questions',
            'either_or' => collect($section['slots'])->whereNull('group')->isEmpty() ? 'Answer one full question from each pair' : 'Answer one question from each OR pair and all others',
            'either_set' => 'Answer either SET 1 or SET 2 completely',
            default => 'Answer all questions',
        };
    }
}
