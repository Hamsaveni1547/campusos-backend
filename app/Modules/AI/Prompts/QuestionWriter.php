<?php

namespace App\Modules\AI\Prompts;

use App\Modules\AI\Contracts\LanguageModel;
use App\Modules\AI\Support\ModelReply;

/**
 * Drafts exam questions from a course's syllabus and outcomes, and suggests tags for a question a teacher wrote.
 * Drafts are never saved here; the teacher accepts each one into the bank.
 */
class QuestionWriter
{
    private const TYPES = ['mcq', 'short', 'long', 'numerical'];

    private const BLOOM = ['remember', 'understand', 'apply', 'analyse', 'evaluate', 'create'];

    private const DIFFICULTY = ['easy', 'medium', 'hard'];

    /**
     * @param  array{code: string, title: string, unit: array{number: int, title: string, topics: list<string>}|null, outcome: array{code: string, description: string}|null, type: string, marks: float, bloom_level: string, difficulty: string, count: int, focus: string|null}  $brief
     */
    public function generate(LanguageModel $model, array $brief): ModelReply
    {
        $unit = $brief['unit'] === null ? 'Any unit of the syllabus' : "Unit {$brief['unit']['number']}: {$brief['unit']['title']}".($brief['unit']['topics'] ? ' (topics: '.implode('; ', $brief['unit']['topics']).')' : '');
        $outcome = $brief['outcome'] === null ? 'Not specified' : "{$brief['outcome']['code']}: {$brief['outcome']['description']}";
        $kind = match ($brief['type']) {
            'mcq' => 'multiple-choice questions with exactly 4 options and the correct option as the answer',
            'numerical' => 'numerical problems with given values and a worked answer',
            'long' => 'long-answer questions with key points expected in the answer',
            default => 'short-answer questions with a brief model answer',
        };

        return $model->chat([
            ['role' => 'system', 'content' => 'You set university exam questions for an Indian engineering/degree college (VTU style). Questions must be clear, self-contained, original, at the requested Bloom level and answerable within the marks. Use English.'],
            ['role' => 'user', 'content' => "Course: {$brief['code']} {$brief['title']}\nSyllabus: {$unit}\nCourse outcome: {$outcome}\nWrite {$brief['count']} {$kind}.\nMarks each: {$brief['marks']}\nBloom level: {$brief['bloom_level']}\nDifficulty: {$brief['difficulty']}".($brief['focus'] ? "\nTeacher's note: {$brief['focus']}" : '')],
        ], 'smart', [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only for multiple choice: 4 options'],
                            'answer' => ['type' => 'string', 'description' => 'Expected answer or key points'],
                        ],
                        'required' => ['text', 'answer'],
                    ],
                ],
            ],
            'required' => ['questions'],
        ]);
    }

    /**
     * @param  list<array{number: int, title: string}>  $units
     * @param  list<array{code: string, description: string}>  $outcomes
     */
    public function tag(LanguageModel $model, string $course, string $text, array $units, array $outcomes): ModelReply
    {
        $unitCodes = array_map(fn (array $u): int => $u['number'], $units);
        $coCodes = array_map(fn (array $o): string => $o['code'], $outcomes);

        return $model->chat([
            ['role' => 'system', 'content' => 'You tag exam questions for a college question bank. Pick the best matching unit and course outcome from the lists (or null if none fit), the Bloom level, the difficulty and a sensible type and marks.'],
            ['role' => 'user', 'content' => "Course: {$course}\nUnits:\n".(collect($units)->map(fn (array $u): string => "{$u['number']}. {$u['title']}")->implode("\n") ?: '(none)')
                ."\nCourse outcomes:\n".(collect($outcomes)->map(fn (array $o): string => "{$o['code']}: {$o['description']}")->implode("\n") ?: '(none)')
                ."\n\nQuestion: {$text}"],
        ], 'fast', [
            'type' => 'object',
            'properties' => [
                'unit' => ['type' => 'integer', 'nullable' => true, 'description' => 'Unit number: '.(implode(', ', $unitCodes) ?: 'none')],
                'co_code' => $coCodes ? ['type' => 'string', 'enum' => $coCodes, 'nullable' => true] : ['type' => 'string', 'nullable' => true],
                'bloom_level' => ['type' => 'string', 'enum' => self::BLOOM],
                'difficulty' => ['type' => 'string', 'enum' => self::DIFFICULTY],
                'type' => ['type' => 'string', 'enum' => self::TYPES],
                'marks' => ['type' => 'number'],
                'reason' => ['type' => 'string', 'description' => 'One short sentence'],
            ],
            'required' => ['bloom_level', 'difficulty', 'type', 'marks', 'reason'],
        ]);
    }
}
