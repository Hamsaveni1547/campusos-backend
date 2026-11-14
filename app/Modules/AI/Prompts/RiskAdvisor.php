<?php

namespace App\Modules\AI\Prompts;

use App\Modules\AI\Contracts\LanguageModel;
use App\Modules\AI\Support\ModelReply;

/**
 * At-risk support: explain the pattern in a department's at-risk list, and draft an action plan for one mentee.
 * No names are sent: only counts, percentages and reasons.
 */
class RiskAdvisor
{
    /**
     * @param  array{high: int, medium: int, low: int, total: int}  $counts
     * @param  array<string, int>  $reasonCounts  reason kind => students
     * @param  list<array{section: string, high: int, medium: int}>  $sections
     */
    public function explain(LanguageModel $model, array $counts, array $reasonCounts, array $sections, string $language): ModelReply
    {
        $reasons = collect($reasonCounts)->map(fn (int $n, string $r) => "- {$r}: {$n} students")->implode("\n");
        $bySection = collect($sections)->map(fn (array $s) => "- {$s['section']}: {$s['high']} high, {$s['medium']} medium")->implode("\n");

        return $model->chat([
            ['role' => 'system', 'content' => 'You advise a Head of Department at an Indian college on students at academic risk. Be practical and kind; suggest actions a department can take this month (remedial classes, mentor meetings, parent calls, fee help). Use only the numbers given. '.($language === 'kn' ? 'Write in simple Kannada.' : 'Write in simple English.')],
            ['role' => 'user', 'content' => "Students scored: {$counts['total']}. High risk: {$counts['high']}, medium: {$counts['medium']}, low: {$counts['low']}.\nMain reasons:\n{$reasons}\nBy section:\n{$bySection}"],
        ], 'smart', [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => '3 sentences on the pattern'],
                'actions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3–4 department actions'],
            ],
            'required' => ['summary', 'actions'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $risk  score, level, reasons
     * @param  list<string>  $weakOutcomes
     * @param  list<string>  $concernCategories
     */
    public function actionPlan(LanguageModel $model, array $risk, array $weakOutcomes, array $concernCategories, string $language): ModelReply
    {
        return $model->chat([
            ['role' => 'system', 'content' => 'You help a faculty mentor at an Indian college plan support for one student. Be specific, realistic for 4 weeks, respectful and non-judgemental. Include what to discuss in the next meeting and when to involve parents or the HOD. '.($language === 'kn' ? 'Write in simple Kannada.' : 'Write in simple English.')],
            ['role' => 'user', 'content' => "Risk score {$risk['score']}/100 ({$risk['level']}).\nReasons:\n- ".implode("\n- ", $risk['reasons'] ?: ['none'])."\nWeak course outcomes: ".(implode('; ', $weakOutcomes) ?: 'none')."\nOpen concern types: ".(implode(', ', $concernCategories) ?: 'none')],
        ], 'smart', [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Two sentences'],
                'goals' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '2–3 measurable goals for 4 weeks'],
                'weekly' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'One line per week, 4 weeks'],
                'talking_points' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For the next mentor meeting'],
                'involve' => ['type' => 'string', 'description' => 'Who else to involve and when, or "No one yet"'],
            ],
            'required' => ['summary', 'goals', 'weekly', 'talking_points', 'involve'],
        ]);
    }
}
