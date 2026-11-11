<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Reads an admission document (marks card, ID, certificate) with a vision model and compares what it says
 * with what the applicant typed. The verifier still decides; this only flags mismatches.
 */
class AdmissionDocumentCheck
{
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** Gemini inline uploads are limited; keep well under. */
    private const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private AiGateway $ai) {}

    /**
     * @return array{document_type: string, kind: string, legible: bool, notes: string, fields: list<array{field: string, label: string, typed: string|null, read: string|null, match: bool|null}>, mismatches: int}
     */
    public function check(Application $application, ApplicationDocument $document, User $user): array
    {
        $file = $document->file;

        if (! in_array($file->mime_type, self::MIME_TYPES, true)) {
            throw new BusinessRuleException('AI can read photos (JPG, PNG, WebP) and PDFs only.', 'DOCUMENT_TYPE_UNSUPPORTED', 422);
        }

        if ($file->size_bytes > self::MAX_BYTES) {
            throw new BusinessRuleException('This file is too large for AI reading (8 MB at most).', 'DOCUMENT_TOO_LARGE', 422);
        }

        $read = Cache::get($key = 'ai-doc:'.$document->id.':'.$file->checksum_sha256) ?? tap(
            $this->read($file->mime_type, (string) Storage::disk($file->disk)->get($file->path), $user),
            fn (array $r) => Cache::put($key, $r, now()->addDays(7)),
        );

        $fields = $this->compare($application, $read);

        return [
            'document_type' => $document->document_type,
            'kind' => (string) ($read['kind'] ?? 'other'),
            'legible' => (bool) ($read['legible'] ?? false),
            'notes' => (string) ($read['notes'] ?? ''),
            'fields' => $fields,
            'mismatches' => count(array_filter($fields, fn (array $f): bool => $f['match'] === false)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $mime, string $contents, User $user): array
    {
        $instruction = 'This is a document uploaded with a college admission application in India (usually a 10th/12th/PUC marks card, a degree marks card, a transfer certificate or an ID). '
            .'Read it exactly as printed. Use null for anything not present. Do not guess. Percentage: as printed, or total obtained ÷ maximum × 100 if both totals are printed. Dates as YYYY-MM-DD.';

        return (array) $this->ai->run('documents', $user, fn ($m) => $m->readDocument($instruction, $mime, $contents, [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['marks_card', 'transfer_certificate', 'id_card', 'certificate', 'other']],
                'legible' => ['type' => 'boolean'],
                'name' => ['type' => 'string', 'nullable' => true],
                'date_of_birth' => ['type' => 'string', 'nullable' => true],
                'board' => ['type' => 'string', 'nullable' => true, 'description' => 'Board or university'],
                'year_of_passing' => ['type' => 'integer', 'nullable' => true],
                'percentage' => ['type' => 'number', 'nullable' => true],
                'register_number' => ['type' => 'string', 'nullable' => true],
                'notes' => ['type' => 'string', 'description' => 'One sentence: anything a verifier should notice (blur, cut-off, signs of editing)'],
            ],
            'required' => ['kind', 'legible', 'notes'],
        ]))->json;
    }

    /**
     * @param  array<string, mixed>  $read
     * @return list<array{field: string, label: string, typed: string|null, read: string|null, match: bool|null}>
     */
    private function compare(Application $application, array $read): array
    {
        $personal = (array) $application->personal;
        $academic = (array) $application->academic;
        $typedPercentage = $academic['percentage'] ?? $application->qualifying_percentage;

        $rows = [
            ['name', 'Name', $personal['full_name'] ?? null, $read['name'] ?? null, fn ($a, $b) => $this->sameName($a, $b)],
            ['date_of_birth', 'Date of birth', $personal['date_of_birth'] ?? null, $read['date_of_birth'] ?? null, fn ($a, $b) => substr($a, 0, 10) === substr($b, 0, 10)],
            ['board', 'Board / university', $academic['board'] ?? null, $read['board'] ?? null, fn ($a, $b) => $this->sameBoard($a, $b)],
            ['year_of_passing', 'Year of passing', $academic['year_of_passing'] ?? null, $read['year_of_passing'] ?? null, fn ($a, $b) => (int) $a === (int) $b],
            ['percentage', 'Percentage', $typedPercentage, $read['percentage'] ?? null, fn ($a, $b) => abs((float) $a - (float) $b) <= 0.5],
            ['register_number', 'Register number', null, $read['register_number'] ?? null, null],
        ];

        return array_values(array_map(function (array $row): array {
            [$field, $label, $typed, $read, $same] = $row;
            $typed = filled($typed) ? (string) $typed : null;
            $read = filled($read) ? (string) $read : null;

            return ['field' => $field, 'label' => $label, 'typed' => $typed, 'read' => $read, 'match' => $same === null || $typed === null || $read === null ? null : $same($typed, $read)];
        }, $rows));
    }

    private function sameName(string $a, string $b): bool
    {
        $words = fn (string $s): array => collect(preg_split('/[^a-z]+/', mb_strtolower($s)) ?: [])->filter(fn (string $w): bool => strlen($w) > 1)->sort()->values()->all();

        // Indian marks cards often print initials or swap given name and surname, so compare full words only.
        $x = $words($a);
        $y = $words($b);

        return $x !== [] && (array_diff($x, $y) === [] || array_diff($y, $x) === []);
    }

    private function sameBoard(string $a, string $b): bool
    {
        // "Karnataka PUC" and "Department of Pre-University Education, Karnataka" are the same board: compare the distinctive words.
        $common = ['board', 'of', 'the', 'and', 'department', 'education', 'state', 'secondary', 'higher', 'school', 'examination', 'council', 'university', 'pre', 'puc', 'sslc', 'cbse', 'icse'];
        $words = fn (string $s): array => array_diff(preg_split('/[^a-z]+/', mb_strtolower($s)) ?: [], ['', ...$common]);
        $acronyms = fn (string $s): array => array_intersect(preg_split('/[^a-z]+/', mb_strtolower($s)) ?: [], ['cbse', 'icse']);

        if ($acronyms($a) !== $acronyms($b)) {
            return false;
        }

        return array_intersect($words($a), $words($b)) !== [] || ($words($a) === [] && $words($b) === []);
    }
}
