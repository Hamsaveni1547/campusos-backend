<?php

namespace App\Modules\Academics\Support;

/**
 * Reads a typed syllabus PDF (VTU / autonomous college layout) into subjects: code, type, title, L:P:SDA, CIE/SEE,
 * credits, exam hours, modules with topics, experiments, textbooks, course outcomes with Bloom levels and the
 * CO–PO table. Pure: works on each page's text and positioned text items (x, y, text), so it is tested without PDFs.
 *
 * The HOD reviews everything before it is saved; the parser marks what it could not find.
 */
final class SyllabusParser
{
    /** Lines repeated on every page (letterhead and footer). */
    private const BOILERPLATE = '/^(BANGALORE INSTITUTE|Autonomous Institute|K\.?R\.? Road|Phone:|E-?mail:|Accredited by|[^\x00-\x7F]{3,})/iu';

    /** Course type printed in brackets → CampusOS course type, and whether it is an elective. */
    public const TYPES = [
        'PCC' => ['theory', false], 'IPCC' => ['theory_lab', false], 'PCCL' => ['lab', false], 'PEC' => ['theory', true],
        'OEC' => ['theory', true], 'PROJ' => ['project', false], 'PROJECT' => ['project', false], 'AEC' => ['audit', false], 'NCMC' => ['audit', false],
        'BSC' => ['theory', false], 'MCC' => ['theory', false], 'INT' => ['internship', false],
    ];

    private const BLOOM = ['L1' => 'remember', 'L2' => 'understand', 'L3' => 'apply', 'L4' => 'analyse', 'L5' => 'evaluate', 'L6' => 'create'];

    /**
     * @param  list<array{text: string, items: list<array{0: float, 1: float, 2: string}>}>  $pages
     * @return array{semester: int|null, department: string|null, courses: list<array<string, mixed>>}
     */
    public static function parse(array $pages): array
    {
        $courses = [];
        $starts = [];   // [page index, offset within that page] where each course starts
        $text = '';
        $offsets = [];  // character offset where each page starts in $text

        foreach ($pages as $p => $page) {
            $offsets[$p] = strlen($text);
            $text .= self::clean($page['text'])."\n";
        }

        $first = $pages[0]['text'] ?? '';
        $semester = preg_match('/\b([IVX]{1,4})\s+Semester\b/i', $first, $m) ? self::roman($m[1]) : null;
        $department = preg_match('/Department of:?\s*([^\n]+)/i', $first, $m) ? trim($m[1]) : null;

        // Each course section starts at a "Semester - II" heading followed by its title and "Course Code".
        preg_match_all('/Semester\s*-\s*[IVX]+\s*\n(.*?)Course\s+Code/is', $text, $heads, PREG_OFFSET_CAPTURE);

        foreach ($heads[0] as $i => [$match, $offset]) {
            $end = $heads[0][$i + 1][1] ?? strlen($text);
            $block = substr($text, $offset, $end - $offset);
            $course = self::course(trim(preg_replace('/\s+/', ' ', $heads[1][$i][0]) ?? ''), $block);
            $course['semester'] = $semester;
            $courses[] = $course;
            $page = self::pageAt($offsets, $offset);
            $starts[] = [$page, $offset - $offsets[$page]];
        }

        // CO–PO tables come from positions: each value sits under its PO column.
        foreach ($pages as $p => $page) {
            if (stripos($page['text'], 'Mapping of CO') === false) {
                continue;
            }

            // The table belongs to the last course whose heading comes before it (on an earlier page, or above it).
            $tableAt = (int) stripos(self::clean($page['text']), 'Mapping of CO');
            $owner = null;

            foreach ($starts as $c => [$startPage, $startOffset]) {
                if ($startPage < $p || ($startPage === $p && $startOffset < $tableAt)) {
                    $owner = $c;
                }
            }

            if ($owner !== null && ($courses[$owner]['co_po'] ?? []) === []) {
                [$poCodes, $table] = self::coPo($page['items']);
                $courses[$owner]['po_codes'] = $poCodes;
                $courses[$owner]['co_po'] = $table;
            }
        }

        foreach ($courses as &$course) {
            $course['co_po'] ??= [];
            $course['po_codes'] ??= [];
            $course['issues'] = self::issues($course);
        }

        return ['semester' => $semester, 'department' => $department, 'courses' => $courses];
    }

    /**
     * @return array<string, mixed>
     */
    private static function course(string $title, string $block): array
    {
        $after = substr($block, (int) stripos($block, 'Course Code'));
        $code = preg_match('/\b([A-Z]{2,6}L?\d{3,5}[A-Z]?)\b/', $after, $m) ? $m[1] : null;
        $type = preg_match('/\(\s*(IPCC|PCCL|PCC|PEC|OEC|PROJ(?:ECT)?|AEC|NCMC|BSC|MCC|INT)\s*\)/i', $after, $m) ? strtoupper($m[1]) : (str_contains(strtoupper($title), 'LABORATORY') ? 'PCCL' : null);
        $number = fn (string $label): ?float => preg_match('/'.$label.'\s*[:\-]?\s*(\d+(?:\.\d+)?)/i', $after, $m) ? (float) $m[1] : null;
        $ltp = preg_match('/\b(\d)\s*:\s*(\d)\s*:\s*(\d)\b/', $after, $m) ? ['l' => (int) $m[1], 'p' => (int) $m[2], 'sda' => (int) $m[3]] : null;
        [$cosType, $elective] = self::TYPES[$type ?? ''] ?? ['theory', false];

        return [
            'include' => true,
            'code' => $code,
            'source_type' => $type,
            'type' => $cosType,
            'is_elective' => $elective,
            'elective_group' => $elective && $code !== null ? substr($code, 0, -1) : null,
            'title' => self::title($title),
            'ltp' => $ltp,
            'cie' => $number('CIE\s+Marks'),
            'see' => $number('SEE\s+Marks'),
            'total' => $number('Total\s+Marks'),
            'credits' => $number('Credits'),
            'exam_hours' => $number('Exam\s+Hours'),
            'hours' => $number('Total\s+Hours\s+of\s+Pedagogy'),
            'objectives' => self::numbered(self::between($block, 'Course (Learning )?Objectives?:?', 'Module\s*-?\s*1|Experiments|Sl\.?\s')),
            'units' => self::modules($block),
            'experiments' => self::experiments($block),
            'textbooks' => self::books(self::between($block, 'Text\s*Books?:?', 'Reference|Web\s*links|Course\s+outcome')),
            'references' => self::books(self::between($block, 'Reference\s*(Text\s*)?Books?:?', 'Web\s*links|Course\s+outcome')),
            'outcomes' => self::outcomes(self::between($block, 'Course\s+outcome', 'Mapping of CO|$')),
        ];
    }

    /**
     * @return list<array{number: int, title: string, topics: list<string>}>
     */
    private static function modules(string $block): array
    {
        preg_match_all('/Module\s*-\s*(\d)\s*\n(.*?)(?=Module\s*-\s*\d\s*\n|Experiments|Suggested Learning|Text\s*Books|Reference|Course\s+outcome|$)/is', $block, $m, PREG_SET_ORDER);
        $units = [];

        foreach ($m as [$all, $number, $body]) {
            $body = preg_replace('/(Pedagogy|Industry Applications?|Technical Talk)\s*[:\-]?[^\n]*/i', '', $body) ?? $body;
            $flat = trim(preg_replace('/\s+/', ' ', $body) ?? '');
            // "Heading: topic, topic. Heading: topic" — headings become topics, each sentence a topic.
            $topics = array_values(array_filter(array_map(fn ($t) => trim($t, " .;–-\t"), preg_split('/(?<=[.;])\s+(?=[A-Z])/', $flat) ?: []), fn ($t) => strlen($t) > 3));
            $heading = preg_match('/^([^:.]{3,70}):/', $flat, $h) ? trim($h[1]) : (isset($topics[0]) ? mb_strimwidth($topics[0], 0, 60, '…') : 'Module '.$number);
            $units[] = ['number' => (int) $number, 'title' => $heading, 'topics' => array_map(fn ($t) => mb_strimwidth($t, 0, 250, '…'), $topics)];
        }

        return array_values(array_reduce($units, fn ($carry, $u) => $carry + [$u['number'] => $u], []));
    }

    /**
     * @return list<string>
     */
    private static function experiments(string $block): array
    {
        $section = self::between($block, 'Experiments(\s*Part\s*\(?A\)?)?', 'Demonstration Experiments|Course\s+outcomes?|Reference|Text\s*Books|Web\s*links');

        return self::numbered($section);
    }

    /**
     * @return list<array{code: string, description: string, bloom_level: string|null}>
     */
    private static function outcomes(string $section): array
    {
        preg_match_all('/\bCO\s*(\d{1,2})\b\s*(.+?)(?:\s+(L[1-6])\b|(?=\bCO\s*\d{1,2}\b)|$)/is', $section, $m, PREG_SET_ORDER);
        $out = [];

        foreach ($m as $row) {
            $code = 'CO'.(int) $row[1];
            $description = trim(preg_replace('/\s+/', ' ', $row[2]) ?? '', ' .:');

            if ($description !== '' && ! isset($out[$code])) {
                $out[$code] = ['code' => $code, 'description' => mb_strimwidth($description, 0, 480, '…'), 'bloom_level' => self::BLOOM[strtoupper($row[3] ?? '')] ?? null];
            }
        }

        return array_values($out);
    }

    /**
     * CO–PO matrix from positioned text: header "PO1 … PSO2" gives column x; each "COn" row's numbers go to the nearest column.
     *
     * @param  list<array{0: float, 1: float, 2: string}>  $items
     * @return array{0: list<string>, 1: array<string, array<string, int>>}
     */
    public static function coPo(array $items): array
    {
        $columns = [];
        $rows = [];

        foreach ($items as [$x, $y, $s]) {
            $s = strtoupper(trim($s));

            if (preg_match('/^P(S)?O\s*\d{1,2}$/', $s)) {
                $columns[str_replace(' ', '', $s)] = $x;
            }
        }

        if ($columns === []) {
            return [[], []];
        }

        foreach ($items as [$x, $y, $s]) {
            if (preg_match('/^CO\s*(\d{1,2})$/i', trim($s), $m)) {
                $rows['CO'.(int) $m[1]] = $y;
            }
        }

        $table = [];

        foreach ($items as [$x, $y, $s]) {
            if (! preg_match('/^[123]$/', trim($s))) {
                continue;
            }

            $row = self::nearest($rows, $y, 4);
            $column = self::nearest($columns, $x, 30);

            if ($row !== null && $column !== null) {
                $table[$row][$column] = (int) trim($s);
            }
        }

        $codes = array_keys($columns);
        usort($codes, fn ($a, $b) => [str_starts_with($a, 'PSO'), (int) preg_replace('/\D/', '', $a)] <=> [str_starts_with($b, 'PSO'), (int) preg_replace('/\D/', '', $b)]);
        ksort($table, SORT_NATURAL);

        return [$codes, $table];
    }

    /**
     * @param  array<string, float>  $positions
     */
    private static function nearest(array $positions, float $at, float $tolerance): ?string
    {
        $best = null;
        $distance = $tolerance;

        foreach ($positions as $key => $position) {
            if (abs($position - $at) <= $distance) {
                [$best, $distance] = [$key, abs($position - $at)];
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $course
     * @return list<string>
     */
    private static function issues(array $course): array
    {
        return array_values(array_filter([
            $course['code'] === null ? 'No course code found.' : null,
            $course['credits'] === null ? 'No credits found.' : null,
            $course['cie'] === null || $course['see'] === null ? 'CIE / SEE marks not found.' : null,
            $course['total'] !== null && $course['cie'] !== null && $course['see'] !== null && abs($course['cie'] + $course['see'] - $course['total']) > 0.01 ? 'CIE + SEE does not match the total marks.' : null,
            $course['units'] === [] && $course['experiments'] === [] ? 'No modules or experiments found.' : null,
            $course['outcomes'] === [] ? 'No course outcomes found.' : null,
            $course['co_po'] === [] ? 'No CO–PO table found.' : null,
        ]));
    }

    private static function clean(string $text): string
    {
        $lines = array_filter(array_map('rtrim', preg_split('/\R/u', $text) ?: []), fn (string $l) => trim($l) !== '' && preg_match(self::BOILERPLATE, trim($l)) !== 1);

        return implode("\n", array_map(fn ($l) => trim(str_replace("\t", ' ', $l)), $lines));
    }

    private static function between(string $text, string $from, string $to): string
    {
        return preg_match('/(?:'.$from.')(?<body>.*?)(?='.$to.')/is', $text, $m) ? $m['body'] : '';
    }

    /**
     * Numbered items ("1. Write…", "1 Write…", or "1" on its own line), wrapped lines joined. Only the next number in
     * sequence starts an item, so a stray number inside the text (a superscript "3" of "3rd") does not split it.
     *
     * @return list<string>
     */
    private static function numbered(string $section): array
    {
        preg_match_all('/(?:^|\n)[ \t]*(\d{1,2})[ \t]*[.)]?[ \t]*(?=\S|\n)/', "\n".$section, $m, PREG_OFFSET_CAPTURE);
        $text = "\n".$section;
        $starts = [];
        $expected = 1;

        foreach ($m[1] as $i => [$number, $offset]) {
            if ((int) $number === $expected) {
                $starts[] = [$m[0][$i][1] + strlen($m[0][$i][0]), $m[0][$i][1]];
                $expected++;
            }
        }

        $items = [];

        foreach ($starts as $k => [$from]) {
            $to = $starts[$k + 1][1] ?? strlen($text);
            $items[] = mb_strimwidth(trim(preg_replace('/\s+/', ' ', substr($text, $from, $to - $from)) ?? ''), 0, 400, '…');
        }

        return array_values(array_filter($items, fn ($i) => strlen($i) > 3));
    }

    /**
     * Book entries: one per line, a line starting in lower case or with a digit continues the previous one.
     *
     * @return list<string>
     */
    private static function books(string $section): array
    {
        $out = [];

        foreach (preg_split('/\R/', trim($section)) ?: [] as $line) {
            // Strip a list marker ("1.", "2)", a bullet), not digits that continue a wrapped ISBN or year.
            $line = trim(preg_replace('/^\s*(?:\d{1,2}[.)]\s+|[\x{2022}\x{F0B7}\x{25CF}-]\s*)/u', '', $line) ?? '');

            if (strlen($line) < 3) {
                continue;
            }

            if ($out !== [] && preg_match('/^[a-z0-9(]/', $line)) {
                $out[count($out) - 1] .= ' '.$line;
            } else {
                $out[] = $line;
            }
        }

        return array_slice(array_map(fn ($b) => mb_strimwidth($b, 0, 300, '…'), $out), 0, 12);
    }

    private static function title(string $title): string
    {
        return trim(preg_replace('/\s+/', ' ', $title) ?? '', ' -');
    }

    /**
     * @param  array<int, int>  $offsets
     */
    private static function pageAt(array $offsets, int $offset): int
    {
        $page = 0;

        foreach ($offsets as $p => $start) {
            if ($start <= $offset) {
                $page = $p;
            }
        }

        return $page;
    }

    private static function roman(string $r): ?int
    {
        $map = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10];

        return $map[strtoupper($r)] ?? null;
    }
}
