<?php

namespace App\Modules\Admissions\Support;

/**
 * Previous qualifications an admission cycle can ask for (SSLC, PUC, degree): their fields, the marks card each needs
 * and how an applicant's entry is checked. A cycle stores [{level, required, fields[]}]; the applicant's entries live
 * in the application's `academic.education.{level}`.
 */
final class Qualifications
{
    /** @var array<string, array{label: string, document: string, document_label: string}> in order of study */
    public const LEVELS = [
        'sslc' => ['label' => 'SSLC / 10th', 'document' => 'sslc_marks_card', 'document_label' => 'SSLC marks card'],
        'puc' => ['label' => 'PUC / 12th', 'document' => 'puc_marks_card', 'document_label' => 'PUC marks card'],
        'degree' => ['label' => 'Degree / graduation', 'document' => 'degree_marks_card', 'document_label' => 'Degree marks cards or consolidated marks card'],
    ];

    /** @var array<string, string> what the applicant enters for each qualification */
    public const FIELDS = [
        'board' => 'Board / university',
        'institution' => 'School / college',
        'register_number' => 'Register number',
        'year_of_passing' => 'Year of passing',
        'score' => 'Marks (percentage, CGPA or grade)',
    ];

    public const SCORE_TYPES = ['percentage', 'cgpa', 'grade'];

    /**
     * A cycle's setting made safe: known levels only, in study order, with labels and the marks card each needs.
     *
     * @param  mixed  $stored  [{level, required, fields[]}] as saved on the cycle
     * @return list<array{level: string, label: string, required: bool, fields: list<string>, document: string, document_label: string}>
     */
    public static function resolve(mixed $stored): array
    {
        $byLevel = collect(is_array($stored) ? $stored : [])
            ->filter(fn ($q) => is_array($q) && isset(self::LEVELS[$q['level'] ?? '']))
            ->keyBy('level');

        return collect(self::LEVELS)
            ->filter(fn (array $meta, string $level) => $byLevel->has($level))
            ->map(fn (array $meta, string $level) => [
                'level' => $level,
                'label' => $meta['label'],
                'required' => (bool) ($byLevel[$level]['required'] ?? true),
                'fields' => array_values(array_intersect(array_keys(self::FIELDS), (array) ($byLevel[$level]['fields'] ?? []))),
                'document' => $meta['document'],
                'document_label' => $meta['document_label'],
            ])
            ->values()->all();
    }

    /**
     * Marks cards the required qualifications need.
     *
     * @param  list<array{level: string, required: bool, document: string}>  $qualifications
     * @return list<string>
     */
    public static function documents(array $qualifications): array
    {
        return array_values(array_map(fn (array $q) => $q['document'], array_filter($qualifications, fn (array $q) => $q['required'])));
    }

    /**
     * What is still missing, as readable lines ("PUC / 12th: board / university, register number").
     *
     * @param  list<array{level: string, label: string, required: bool, fields: list<string>}>  $qualifications
     * @param  array<string, mixed>  $education  level => entered fields
     * @return list<string>
     */
    public static function missing(array $qualifications, array $education): array
    {
        $lines = [];

        foreach ($qualifications as $q) {
            $entry = (array) ($education[$q['level']] ?? []);

            if (! $q['required'] && array_filter($entry, 'filled') === []) {
                continue;
            }

            $empty = array_values(array_filter($q['fields'], fn (string $field) => blank($entry[$field] ?? null)));

            if ($empty !== []) {
                $lines[] = $q['label'].': '.implode(', ', array_map(fn (string $f) => mb_strtolower(self::FIELDS[$f]), $empty));
            }
        }

        return $lines;
    }

    /**
     * The qualification a marks card belongs to ("puc_marks_card" → "puc").
     */
    public static function levelForKind(string $kind): ?string
    {
        foreach (self::LEVELS as $level => $meta) {
            if ($meta['document'] === $kind) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The qualifying percentage from the highest qualification entered as a percentage, if any.
     *
     * @param  array<string, mixed>  $education
     */
    public static function qualifyingPercentage(array $education): ?float
    {
        foreach (array_reverse(array_keys(self::LEVELS)) as $level) {
            $entry = (array) ($education[$level] ?? []);

            if (($entry['score_type'] ?? 'percentage') === 'percentage' && is_numeric($entry['score'] ?? null)) {
                return round((float) $entry['score'], 2);
            }
        }

        return null;
    }
}
