<?php

namespace App\Modules\QuestionBank\Support;

/**
 * Ready-made paper patterns a HOD can start from and then adjust for a course.
 */
final class PatternTemplates
{
    /**
     * @return array<string, array{name: string, description: string, duration_minutes: int, structure: array<string, mixed>}>
     */
    public static function all(): array
    {
        return [
            'vtu_see_100' => [
                'name' => 'Semester end exam · 100 marks (VTU style)',
                'description' => '5 modules; each module has two full questions (Q1 OR Q2) of 20 marks with parts a, b, c. Answer one full question from each module.',
                'duration_minutes' => 180,
                'structure' => [
                    'exam_kind' => 'semester_end', 'max_marks' => 100, 'section_rule' => ['type' => 'all'],
                    'sections' => array_map(fn (int $m) => [
                        'title' => "Module {$m}",
                        'rule' => ['type' => 'either_or'],
                        'slots' => array_map(fn () => [
                            'marks' => 20, 'group' => 'm'.$m, 'constraints' => ['units' => [$m]],
                            'parts' => [['marks' => 8, 'constraints' => ['type' => 'long']], ['marks' => 6, 'constraints' => ['type' => 'long']], ['marks' => 6, 'constraints' => ['type' => 'long']]],
                        ], [1, 2]),
                    ], range(1, 5)),
                ],
            ],
            'ia_50' => [
                'name' => 'Internal assessment test · 50 marks',
                'description' => 'Part A: 5 compulsory short questions (2 marks). Part B: 4 questions in two OR pairs of 10 marks, plus one compulsory 20-mark question.',
                'duration_minutes' => 90,
                'structure' => [
                    'exam_kind' => 'ia_test', 'max_marks' => 50,
                    'sections' => [
                        ['title' => 'Part A', 'rule' => ['type' => 'all'], 'slots' => array_fill(0, 5, ['marks' => 2, 'constraints' => ['type' => 'short', 'bloom' => ['remember', 'understand']]])],
                        ['title' => 'Part B', 'rule' => ['type' => 'either_or'], 'slots' => [
                            ['marks' => 10, 'group' => 'p1', 'constraints' => ['type' => 'long', 'bloom' => ['apply']]],
                            ['marks' => 10, 'group' => 'p1', 'constraints' => ['type' => 'long', 'bloom' => ['apply']]],
                            ['marks' => 10, 'group' => 'p2', 'constraints' => ['type' => 'long', 'bloom' => ['analyse']]],
                            ['marks' => 10, 'group' => 'p2', 'constraints' => ['type' => 'long', 'bloom' => ['analyse']]],
                            ['marks' => 20, 'constraints' => ['type' => 'long'], 'parts' => [['marks' => 10], ['marks' => 10]]],
                        ]],
                    ],
                ],
            ],
            'autonomous_see_100' => [
                'name' => 'Semester end exam · 100 marks (autonomous style)',
                'description' => 'Part A: 10 compulsory questions of 2 marks. Part B: answer any 5 of 8 questions of 16 marks.',
                'duration_minutes' => 180,
                'structure' => [
                    'exam_kind' => 'semester_end', 'max_marks' => 100,
                    'sections' => [
                        ['title' => 'Part A', 'rule' => ['type' => 'all'], 'slots' => array_fill(0, 10, ['marks' => 2, 'constraints' => ['type' => 'short']])],
                        ['title' => 'Part B', 'rule' => ['type' => 'any', 'count' => 5], 'slots' => array_fill(0, 8, ['marks' => 16, 'constraints' => ['type' => 'long'], 'parts' => [['marks' => 8], ['marks' => 8]]])],
                    ],
                ],
            ],
            'two_section_choice_30' => [
                'name' => 'Test with a choice of sections · 30 marks',
                'description' => 'Section A and Section B each have mixed-mark questions (5, 10, 5, 10 marks). Answer either section completely.',
                'duration_minutes' => 60,
                'structure' => [
                    'exam_kind' => 'ia_test', 'max_marks' => 30, 'section_rule' => ['type' => 'any', 'count' => 1],
                    'sections' => array_map(fn (string $s) => [
                        'title' => "Section {$s}", 'rule' => ['type' => 'all'],
                        'slots' => [['marks' => 5], ['marks' => 10, 'constraints' => ['type' => 'long']], ['marks' => 5], ['marks' => 10, 'constraints' => ['type' => 'long']]],
                    ], ['A', 'B']),
                ],
            ],
        ];
    }
}
