<?php

namespace App\Modules\AI\Prompts;

use App\Modules\AI\Contracts\LanguageModel;
use App\Modules\AI\Support\ModelReply;

/**
 * Learning pathway helpers: a two-week study plan for weak course outcomes, quick-quiz questions on one outcome,
 * and additional learning for a career track. Only course data and scores are sent, never the student's name.
 */
class LearningCoach
{
    /**
     * @param  array<string, mixed>  $course  code, title, overall, attendance, outcomes[], units[], textbooks[]
     */
    public function plan(LanguageModel $model, array $course, string $language): ModelReply
    {
        $outcomes = collect($course['outcomes'])->map(fn (array $o) => "- {$o['code']} ({$o['bloom_level']}): {$o['description']}. Score ".($o['score'] ?? 'not assessed').'%, class '.($o['class_average'] ?? '—').'%')->implode("\n");
        $units = collect($course['units'])->map(fn (array $u) => "Unit {$u['number']}: {$u['title']}")->implode('; ');

        return $model->chat([
            ['role' => 'system', 'content' => 'You are a friendly study coach at an Indian engineering college. Plan realistic study for a student with about 1 hour a day besides classes. Focus on the weakest course outcomes first, use the listed textbooks and units, and include short self-tests. '.($language === 'kn' ? 'Write in simple Kannada.' : 'Write in simple English.')],
            ['role' => 'user', 'content' => "Course: {$course['code']} {$course['title']}\nAttendance: ".($course['attendance'] ?? '—')."%\nOutcomes:\n{$outcomes}\nUnits: {$units}\nTextbooks: ".implode('; ', $course['textbooks'])],
        ], 'smart', [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Two sentences: where the student stands and the focus'],
                'weeks' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'tasks' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '4–6 concrete tasks naming unit, topic and textbook chapter where possible'],
                        ],
                        'required' => ['title', 'tasks'],
                    ],
                ],
                'tip' => ['type' => 'string', 'description' => 'One habit tip'],
            ],
            'required' => ['summary', 'weeks', 'tip'],
        ]);
    }

    /**
     * @param  array{code: string, description: string, bloom_level: string|null}  $outcome
     */
    public function quiz(LanguageModel $model, string $course, array $outcome, int $count): ModelReply
    {
        return $model->chat([
            ['role' => 'system', 'content' => 'You write practice multiple-choice questions for engineering students. Each has exactly 4 options and one correct answer, at the given Bloom level. Give a one-line hint that teaches, without giving the answer away.'],
            ['role' => 'user', 'content' => "Course: {$course}\nOutcome {$outcome['code']}: {$outcome['description']}\nBloom level: ".($outcome['bloom_level'] ?? 'understand')."\nWrite {$count} questions."],
        ], 'fast', [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'answer' => ['type' => 'integer', 'description' => 'Index 0–3 of the correct option'],
                            'hint' => ['type' => 'string'],
                        ],
                        'required' => ['text', 'options', 'answer', 'hint'],
                    ],
                ],
            ],
            'required' => ['questions'],
        ]);
    }

    /**
     * @param  array{label: string, summary: string, skills: list<string>}  $track
     * @param  list<array{title: string, score: float}>  $related
     * @param  list<string>  $weak
     */
    public function careerAdvice(LanguageModel $model, array $track, ?int $fit, array $related, array $weak, string $language): ModelReply
    {
        $courses = collect($related)->map(fn (array $c) => "{$c['title']}: {$c['score']}%")->implode('; ');

        return $model->chat([
            ['role' => 'system', 'content' => 'You are a placement mentor at an Indian college. Suggest free or low-cost learning (official docs, NPTEL, freeCodeCamp, Kaggle, YouTube channels, open-source practice) and small portfolio projects. Be specific and encouraging; no paid course promotion. '.($language === 'kn' ? 'Write in simple Kannada.' : 'Write in simple English.')],
            ['role' => 'user', 'content' => "Target role: {$track['label']} ({$track['summary']})\nFit score: ".($fit ?? 'not enough data')."/100\nRelated course results: ".($courses ?: 'none yet')."\nWeak course outcomes now: ".(implode('; ', $weak) ?: 'none')."\nSkills employers expect: ".implode(', ', $track['skills'])],
        ], 'smart', [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Two sentences on readiness'],
                'strengths' => ['type' => 'array', 'items' => ['type' => 'string']],
                'learn_next' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['skill' => ['type' => 'string'], 'why' => ['type' => 'string'], 'resource' => ['type' => 'string']],
                        'required' => ['skill', 'why', 'resource'],
                    ],
                ],
                'project' => ['type' => 'string', 'description' => 'One small portfolio project to build this semester'],
            ],
            'required' => ['summary', 'strengths', 'learn_next', 'project'],
        ]);
    }
}
