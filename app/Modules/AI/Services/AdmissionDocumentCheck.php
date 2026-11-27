<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Modules\Admissions\Support\Qualifications;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Reads an admission document with a vision model in two steps. First it decides what the document is (SSLC marks
 * card, Aadhaar, transfer certificate...) and checks that against the document asked for; a wrong document stops there
 * with a clear message instead of misleading name or board mismatches. Only for the right document does it compare
 * the fields that kind of document carries with what the applicant typed. The verifier still decides.
 */
class AdmissionDocumentCheck
{
    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** What the AI can recognise, with a label for messages. */
    public const KINDS = [
        'sslc_marks_card' => 'SSLC / 10th marks card', 'puc_marks_card' => 'PUC / 12th marks card', 'degree_marks_card' => 'degree or semester marks card',
        'diploma_marks_card' => 'diploma marks card', 'transfer_certificate' => 'transfer certificate', 'migration_certificate' => 'migration certificate',
        'aadhaar' => 'Aadhaar card', 'pan_card' => 'PAN card', 'passport' => 'passport', 'photo' => 'photograph', 'caste_certificate' => 'caste certificate',
        'income_certificate' => 'income certificate', 'domicile_certificate' => 'domicile certificate', 'other' => 'another document',
    ];

    /** Fields worth comparing for each kind (the rest of the form does not appear on it). */
    private const FIELDS = [
        'marks_card' => ['name', 'date_of_birth', 'board', 'year_of_passing', 'percentage', 'register_number'],
        'identity' => ['name', 'date_of_birth'],
        'certificate' => ['name'],
    ];

    /** Gemini inline uploads are limited; keep well under. */
    private const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private AiGateway $ai) {}

    /**
     * @return array<string, mixed>
     */
    public function check(Application $application, ApplicationDocument $document, User $user, ?int $budget = null): array
    {
        $file = $document->file;

        if (! in_array($file->mime_type, self::MIME_TYPES, true)) {
            throw new BusinessRuleException('AI can read photos (JPG, PNG, WebP) and PDFs only.', 'DOCUMENT_TYPE_UNSUPPORTED', 422);
        }

        if ($file->size_bytes > self::MAX_BYTES) {
            throw new BusinessRuleException('This file is too large for AI reading (8 MB at most).', 'DOCUMENT_TOO_LARGE', 422);
        }

        $read = Cache::get($key = self::cacheKey($document)) ?? tap(
            $this->read($file->mime_type, (string) Storage::disk($file->disk)->get($file->path), $user, $budget),
            fn (array $r) => Cache::put($key, $r, now()->addDays(7)),
        );

        return [...$this->verdict($application, $document->document_type, $read), 'read' => $read];
    }

    /**
     * A finished reading compared again with the form as it is now, so details entered or corrected after the reading
     * are matched without reading the document again. Null when what the AI read is no longer kept.
     *
     * @param  array<string, mixed>|null  $stored  the saved result (holds what was read)
     * @return array<string, mixed>|null
     */
    public function recompare(Application $application, ApplicationDocument $document, ?array $stored): ?array
    {
        $read = $stored['read'] ?? Cache::get(self::cacheKey($document));

        return is_array($read) ? $this->verdict($application, $document->document_type, $read) : null;
    }

    private static function cacheKey(ApplicationDocument $document): string
    {
        return 'ai-doc:'.$document->id.':'.$document->file->checksum_sha256;
    }

    /**
     * Decide from what was read: wrong document, unreadable, or checked field by field.
     *
     * @param  array<string, mixed>  $read
     * @return array{document_type: string, expected_kind: string|null, kind: string, kind_label: string, qualification: string|null, confidence: float, status: string, message: string|null, legible: bool, notes: string, fields: list<array{field: string, label: string, typed: string|null, read: string|null, match: bool|null}>, mismatches: int}
     */
    public function verdict(Application $application, string $documentType, array $read): array
    {
        $kind = array_key_exists((string) ($read['kind'] ?? ''), self::KINDS) ? (string) $read['kind'] : 'other';
        $expected = self::expectedKind($documentType);
        $legible = (bool) ($read['legible'] ?? false);
        $wrong = $expected !== null && $legible && ! ($expected === 'marks_card' ? str_ends_with($kind, '_marks_card') : $kind === $expected);
        $asked = $expected === null ? null : ($expected === 'marks_card' ? 'marks card' : self::KINDS[$expected]);
        $fields = $wrong || ! $legible ? [] : $this->compare($application, $read, self::group($kind), $kind);

        return [
            'document_type' => $documentType,
            'expected_kind' => $expected,
            'kind' => $kind,
            'kind_label' => self::KINDS[$kind],
            'qualification' => ($level = Qualifications::levelForKind($kind)) !== null && isset(((array) ($application->academic['education'] ?? []))[$level]) ? Qualifications::LEVELS[$level]['label'] : null,
            'confidence' => round((float) ($read['confidence'] ?? 0), 2),
            'status' => $wrong ? 'wrong_document' : ($legible ? 'checked' : 'unreadable'),
            'message' => $wrong
                ? 'This looks like '.($kind === 'other' ? 'a different document' : 'the '.self::KINDS[$kind]).', not the '.$asked.'. Please upload the '.$asked.'.'
                : ($legible ? null : 'The document could not be read clearly. Please upload a sharper photo or scan.'),
            'legible' => $legible,
            'notes' => (string) ($read['notes'] ?? ''),
            'fields' => $fields,
            'mismatches' => count(array_filter($fields, fn (array $f): bool => $f['match'] === false)),
        ];
    }

    /**
     * The kind a requested document code means ("sslc_marks_card", "10th_marks", "tc", "aadhar"...), or null when unknown.
     */
    public static function expectedKind(string $documentType): ?string
    {
        $t = strtolower($documentType);

        return match (true) {
            (bool) preg_match('/sslc|10th|tenth|class_?10|matric/', $t) => 'sslc_marks_card',
            (bool) preg_match('/puc|12th|twelfth|class_?12|hsc|intermediate/', $t) => 'puc_marks_card',
            (bool) preg_match('/diploma/', $t) => 'diploma_marks_card',
            (bool) preg_match('/degree|semester|ug_|graduat/', $t) => 'degree_marks_card',
            (bool) preg_match('/marks|grade_card|transcript/', $t) => 'marks_card',
            (bool) preg_match('/transfer|(^|_)tc($|_)|leaving/', $t) => 'transfer_certificate',
            (bool) preg_match('/migration/', $t) => 'migration_certificate',
            (bool) preg_match('/aadh?aa?r/', $t) => 'aadhaar',
            (bool) preg_match('/(^|_)pan($|_)/', $t) => 'pan_card',
            (bool) preg_match('/passport/', $t) => 'passport',
            (bool) preg_match('/photo/', $t) => 'photo',
            (bool) preg_match('/caste|community/', $t) => 'caste_certificate',
            (bool) preg_match('/income/', $t) => 'income_certificate',
            (bool) preg_match('/domicile|residen/', $t) => 'domicile_certificate',
            default => null,
        };
    }

    private static function group(string $kind): string
    {
        return match (true) {
            str_ends_with($kind, '_marks_card') => 'marks_card',
            in_array($kind, ['aadhaar', 'pan_card', 'passport'], true) => 'identity',
            default => 'certificate',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $mime, string $contents, User $user, ?int $budget = null): array
    {
        $instruction = 'This is a document uploaded with a college admission application in India. First decide what kind of document it is from its title, issuer and layout '
            .'(sslc_marks_card = 10th / SSLC / Class X marks card; puc_marks_card = 12th / PUC / Class XII marks card; degree_marks_card = university semester or degree marks card; '
            .'aadhaar = UIDAI Aadhaar card; photo = only a photograph of a person; other = anything else, such as a letter, bill, receipt or resume). '
            .'Give your confidence in the kind from 0 to 1. Then read the fields exactly as printed. Use null for anything not present. Do not guess. '
            .'Percentage: as printed, or total obtained ÷ maximum × 100 if both totals are printed. Also read the school or college name, the CGPA and the overall grade or class when printed. Dates as YYYY-MM-DD.';

        return (array) $this->ai->run('documents', $user, fn ($m) => $m->readDocument($instruction, $mime, $contents, [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => array_keys(self::KINDS)],
                'confidence' => ['type' => 'number', 'description' => 'How sure the kind is, 0 to 1'],
                'legible' => ['type' => 'boolean'],
                'name' => ['type' => 'string', 'nullable' => true],
                'date_of_birth' => ['type' => 'string', 'nullable' => true],
                'board' => ['type' => 'string', 'nullable' => true, 'description' => 'Board or university'],
                'year_of_passing' => ['type' => 'integer', 'nullable' => true],
                'percentage' => ['type' => 'number', 'nullable' => true],
                'register_number' => ['type' => 'string', 'nullable' => true],
                'institution' => ['type' => 'string', 'nullable' => true, 'description' => 'School or college name'],
                'cgpa' => ['type' => 'number', 'nullable' => true, 'description' => 'CGPA or SGPA if printed'],
                'grade' => ['type' => 'string', 'nullable' => true, 'description' => 'Overall grade or class if printed, e.g. A+, Distinction, First Class'],
                'notes' => ['type' => 'string', 'description' => 'One sentence: anything a verifier should notice (blur, cut-off, signs of editing)'],
            ],
            'required' => ['kind', 'confidence', 'legible', 'notes'],
        ]), $budget)->json;
    }

    /**
     * @param  array<string, mixed>  $read
     * @return list<array{field: string, label: string, typed: string|null, read: string|null, match: bool|null}>
     */
    private function compare(Application $application, array $read, string $group, string $kind = 'other'): array
    {
        $personal = (array) $application->personal;
        $academic = (array) $application->academic;
        $level = Qualifications::levelForKind($kind);
        $entry = $level !== null ? (((array) ($academic['education'] ?? []))[$level] ?? null) : null;

        // A marks card of a qualification the applicant entered: compare with that qualification's own details.
        if ($group === 'marks_card' && is_array($entry)) {
            return $this->rows([
                ['name', 'Name', $personal['full_name'] ?? null, $read['name'] ?? null, fn ($a, $b) => $this->sameName($a, $b)],
                ['date_of_birth', 'Date of birth', $personal['date_of_birth'] ?? null, $read['date_of_birth'] ?? null, fn ($a, $b) => substr($a, 0, 10) === substr($b, 0, 10)],
                ['board', 'Board / university', $entry['board'] ?? null, $read['board'] ?? null, fn ($a, $b) => $this->sameBoard($a, $b)],
                ['institution', 'School / college', $entry['institution'] ?? null, $read['institution'] ?? null, fn ($a, $b) => $this->sameName($a, $b)],
                ['register_number', 'Register number', $entry['register_number'] ?? null, $read['register_number'] ?? null, fn ($a, $b) => $this->sameCode($a, $b)],
                ['year_of_passing', 'Year of passing', $entry['year_of_passing'] ?? null, $read['year_of_passing'] ?? null, fn ($a, $b) => (int) $a === (int) $b],
                $this->scoreRow((string) ($entry['score_type'] ?? 'percentage'), $entry['score'] ?? null, $read),
            ]);
        }
        $typedPercentage = $academic['percentage'] ?? $application->qualifying_percentage;

        $rows = [
            ['name', 'Name', $personal['full_name'] ?? null, $read['name'] ?? null, fn ($a, $b) => $this->sameName($a, $b)],
            ['date_of_birth', 'Date of birth', $personal['date_of_birth'] ?? null, $read['date_of_birth'] ?? null, fn ($a, $b) => substr($a, 0, 10) === substr($b, 0, 10)],
            ['board', 'Board / university', $academic['board'] ?? null, $read['board'] ?? null, fn ($a, $b) => $this->sameBoard($a, $b)],
            ['year_of_passing', 'Year of passing', $academic['year_of_passing'] ?? null, $read['year_of_passing'] ?? null, fn ($a, $b) => (int) $a === (int) $b],
            ['percentage', 'Percentage', $typedPercentage, $read['percentage'] ?? null, fn ($a, $b) => abs((float) $a - (float) $b) <= 0.5],
            ['register_number', 'Register number', null, $read['register_number'] ?? null, null],
        ];

        return $this->rows(array_filter($rows, fn (array $row): bool => in_array($row[0], self::FIELDS[$group], true)));
    }

    /**
     * The marks row in the way the applicant entered them: percentage, CGPA or grade.
     *
     * @param  array<string, mixed>  $read
     * @return array{0: string, 1: string, 2: mixed, 3: mixed, 4: callable}
     */
    private function scoreRow(string $type, mixed $typed, array $read): array
    {
        return match ($type) {
            'cgpa' => ['score', 'CGPA', $typed, $read['cgpa'] ?? null, fn ($a, $b) => abs((float) $a - (float) $b) <= 0.05],
            'grade' => ['score', 'Grade', $typed, $read['grade'] ?? null, fn ($a, $b) => $this->sameCode($a, $b)],
            default => ['score', 'Percentage', $typed, $read['percentage'] ?? null, fn ($a, $b) => abs((float) $a - (float) $b) <= 0.5],
        };
    }

    /**
     * Register numbers and grades: the same letters and digits, ignoring spaces, dashes and case.
     */
    private function sameCode(string $a, string $b): bool
    {
        $clean = fn (string $s): string => (string) preg_replace('/[^a-z0-9+]/', '', mb_strtolower($s));

        return $clean($a) !== '' && $clean($a) === $clean($b);
    }

    /**
     * @param  iterable<array{0: string, 1: string, 2: mixed, 3: mixed, 4: callable|null}>  $rows
     * @return list<array{field: string, label: string, typed: string|null, read: string|null, match: bool|null}>
     */
    private function rows(iterable $rows): array
    {
        return array_values(array_map(function (array $row): array {
            [$field, $label, $typed, $read, $same] = $row;
            $typed = filled($typed) ? (string) $typed : null;
            $read = filled($read) ? (string) $read : null;

            return ['field' => $field, 'label' => $label, 'typed' => $typed, 'read' => $read, 'match' => $same === null || $typed === null || $read === null ? null : $same($typed, $read)];
        }, is_array($rows) ? $rows : iterator_to_array($rows)));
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
