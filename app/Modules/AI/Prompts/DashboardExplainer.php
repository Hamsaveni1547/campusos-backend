<?php

namespace App\Modules\AI\Prompts;

use App\Modules\AI\Contracts\LanguageModel;
use App\Modules\AI\Support\ModelReply;

/**
 * Explains a person's home-page figures in plain words, with one suggestion.
 */
class DashboardExplainer
{
    /**
     * @param  list<array<string, mixed>>  $cards
     * @param  list<string>  $roles
     */
    public function explain(LanguageModel $model, array $cards, array $roles, string $language): ModelReply
    {
        $figures = collect($cards)->map(fn (array $c): string => '- '.$c['label'].': '.($c['value'] ?? '—').($c['format'] === 'percent' ? '%' : '').($c['format'] === 'money' ? ' rupees' : '')
            .($c['tone'] !== 'neutral' ? ' ['.$c['tone'].']' : '').(filled($c['hint'] ?? null) ? ' ('.$c['hint'].')' : ''))->implode("\n");

        return $model->chat([
            ['role' => 'system', 'content' => 'You explain a college management dashboard to the person looking at it. Use only the figures given; never invent numbers. Mention what needs attention first (tags [warning] and [danger]). Be warm and brief.'
                .($language === 'kn' ? ' Write in simple Kannada.' : ' Write in simple English.')],
            ['role' => 'user', 'content' => 'My roles: '.(implode(', ', $roles) ?: 'member')."\nToday: ".now()->format('l j F Y')."\nMy figures:\n{$figures}"],
        ], 'fast', [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => '3 or 4 sentences'],
                'suggestion' => ['type' => 'string', 'description' => 'One concrete thing to do next'],
                'focus' => ['type' => 'string', 'description' => 'Label of the one figure that matters most right now'],
            ],
            'required' => ['summary', 'suggestion', 'focus'],
        ]);
    }
}
