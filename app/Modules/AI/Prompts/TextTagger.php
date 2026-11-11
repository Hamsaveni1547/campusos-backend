<?php

namespace App\Modules\AI\Prompts;

use App\Modules\AI\Contracts\LanguageModel;
use App\Modules\AI\Models\TextInsight;
use App\Modules\AI\Support\ModelReply;

/**
 * Tags a batch of short texts (feedback comments, complaints) with sentiment, language and 1–3 topics.
 * No names or other personal details are sent.
 */
class TextTagger
{
    public const BATCH = 25;

    /**
     * @param  array<int, string>  $texts  key = our id
     */
    public function tag(LanguageModel $model, array $texts): ModelReply
    {
        $list = collect($texts)->map(fn (string $t, int $id): string => "[{$id}] ".str_replace("\n", ' ', mb_substr($t, 0, 500)))->implode("\n");

        return $model->chat([
            ['role' => 'system', 'content' => 'You tag student and staff comments at an Indian college. Comments may be English, Kannada or mixed. For each one give its sentiment, its language (en, kn, mixed, other) and 1–3 short topic labels in English, 1–3 words each, lowercase, reusing the same label for the same idea (e.g. "teaching pace", "lab equipment", "canteen food", "hostel water", "exam schedule").'],
            ['role' => 'user', 'content' => "Comments:\n{$list}"],
        ], 'fast', [
            'type' => 'object',
            'properties' => [
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'sentiment' => ['type' => 'string', 'enum' => TextInsight::SENTIMENTS],
                            'language' => ['type' => 'string', 'enum' => TextInsight::LANGUAGES],
                            'topics' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                        'required' => ['id', 'sentiment', 'language', 'topics'],
                    ],
                ],
            ],
            'required' => ['items'],
        ]);
    }
}
