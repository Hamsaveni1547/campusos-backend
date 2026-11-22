<?php

namespace App\Modules\QuestionBank\Support;

use App\Modules\QuestionBank\Models\Question;

/**
 * A question-paper pattern as a tree: sections → numbered questions (slots) → optional sub-parts (a, b, c).
 *
 * Choice rules, as in Indian university papers:
 *   paper    section_rule: all sections | answer any K sections completely ("Section A or Section B")
 *   section  rule:         all | any N of the questions | either/or groups (Q1 OR Q2: slots sharing a "group")
 *   slot     optional:     an extra question a student may skip (counted only via the section rule)
 * Each slot or part carries the marks and what question fits it: unit(s), CO(s), Bloom level(s), difficulty, type.
 * "Leaves" are the places a bank question goes: a slot without parts, or each part of a slot.
 *
 * Shape (version 2):
 * {version, exam_kind, max_marks, columns[], notes[], section_rule{type, count?},
 *  sections[{title, note?, rule{type, count?}, slots[{marks, group?, optional?, constraints{}, parts[{marks, constraints{}}]}]}]}
 */
final class PaperPattern
{
    public const EXAM_KINDS = ['ia_test', 'assignment_test', 'semester_end', 'supplementary'];

    public const COLUMNS = ['marks', 'bloom', 'co'];

    /**
     * @param  array<string, mixed>  $data  normalised tree (see toArray)
     */
    private function __construct(private array $data) {}

    /**
     * Normalise input: numbers slots across the paper (1, 2, 3 …), letters parts (a, b, c), fills defaults.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromArray(array $input): self
    {
        $number = 0;
        $sections = [];

        foreach (array_values((array) ($input['sections'] ?? [])) as $s => $section) {
            $slots = [];

            foreach (array_values((array) ($section['slots'] ?? [])) as $slot) {
                $number++;
                $parts = [];

                foreach (array_values((array) ($slot['parts'] ?? [])) as $p => $part) {
                    $parts[] = ['label' => chr(97 + $p), 'marks' => (float) ($part['marks'] ?? 0), 'constraints' => self::constraints((array) ($part['constraints'] ?? []))];
                }

                $slots[] = [
                    'number' => $number,
                    'marks' => $parts !== [] ? (float) array_sum(array_column($parts, 'marks')) : (float) ($slot['marks'] ?? 0),
                    'declared_marks' => isset($slot['marks']) ? (float) $slot['marks'] : null,
                    'group' => filled($slot['group'] ?? null) ? (string) $slot['group'] : null,
                    'optional' => (bool) ($slot['optional'] ?? false),
                    'set' => in_array((int) ($slot['set'] ?? 0), [1, 2], true) ? (int) $slot['set'] : null,
                    'constraints' => self::constraints((array) ($slot['constraints'] ?? [])),
                    'parts' => $parts,
                ];
            }

            $sections[] = [
                'title' => trim((string) ($section['title'] ?? '')) ?: 'Section '.chr(65 + $s),
                'note' => filled($section['note'] ?? null) ? (string) $section['note'] : null,
                'rule' => self::rule((array) ($section['rule'] ?? [])),
                'slots' => $slots,
            ];
        }

        return new self([
            'version' => 2,
            'exam_kind' => in_array($input['exam_kind'] ?? null, self::EXAM_KINDS, true) ? $input['exam_kind'] : 'ia_test',
            'max_marks' => (float) ($input['max_marks'] ?? 0),
            'columns' => array_values(array_intersect(self::COLUMNS, (array) ($input['columns'] ?? self::COLUMNS))),
            'notes' => array_values(array_filter(array_map(fn ($n) => trim((string) $n), (array) ($input['notes'] ?? [])))),
            'section_rule' => self::rule((array) ($input['section_rule'] ?? [])),
            'sections' => $sections,
        ]);
    }

    /**
     * Old blueprint sections (N questions of one type and mark, "attempt" = any N) as a pattern.
     *
     * @param  list<array<string, mixed>>  $sections
     */
    public static function fromLegacy(array $sections): self
    {
        $total = 0.0;
        $converted = [];

        foreach ($sections as $s) {
            $count = (int) $s['count'];
            $attempt = isset($s['attempt']) && (int) $s['attempt'] < $count ? (int) $s['attempt'] : null;
            $total += (float) $s['marks'] * ($attempt ?? $count);
            $converted[] = [
                'title' => $s['name'],
                'rule' => $attempt === null ? ['type' => 'all'] : ['type' => 'any', 'count' => $attempt],
                'slots' => array_fill(0, $count, ['marks' => (float) $s['marks'], 'constraints' => ['type' => $s['type'], 'units' => $s['units'] ?? [], 'bloom' => $s['bloom_levels'] ?? [], 'difficulty' => $s['difficulty'] ?? null]]),
            ];
        }

        return self::fromArray(['max_marks' => $total, 'sections' => $converted]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->data;

        foreach ($data['sections'] as &$section) {
            foreach ($section['slots'] as &$slot) {
                unset($slot['declared_marks']);
            }
        }

        return $data;
    }

    // ----- marks ------------------------------------------------------------

    /**
     * Marks a student answers in one section once its choice rule is applied.
     */
    public function sectionMarks(int $index): float
    {
        $section = $this->data['sections'][$index];
        $slots = collect($section['slots']);

        return match ($section['rule']['type']) {
            'any' => (float) $slots->sortByDesc('marks')->take($section['rule']['count'] ?? 0)->sum('marks'),
            'either_or' => (float) $slots->whereNull('group')->where('optional', false)->sum('marks')
                + (float) $slots->whereNotNull('group')->groupBy('group')->sum(fn ($group) => $group->max('marks')),
            // Students answer one complete set; both sets carry the same marks.
            'either_set' => (float) max($slots->where('set', 1)->sum('marks'), $slots->where('set', 2)->sum('marks')),
            default => (float) $slots->where('optional', false)->sum('marks'),
        };
    }

    /**
     * Marks a student answers in the whole paper (what the max marks must equal).
     */
    public function answerableMarks(): float
    {
        $marks = collect(array_keys($this->data['sections']))->map(fn (int $i) => $this->sectionMarks($i));

        return $this->data['section_rule']['type'] === 'any'
            ? (float) $marks->sortDesc()->take($this->data['section_rule']['count'] ?? 0)->sum()
            : (float) $marks->sum();
    }

    /**
     * Total marks of every question printed (for "marks written" checks).
     */
    public function printedMarks(): float
    {
        return (float) collect($this->data['sections'])->flatMap(fn ($s) => $s['slots'])->sum('marks');
    }

    // ----- checks -----------------------------------------------------------

    /**
     * Problems that stop the pattern being used, each with a path the builder can highlight.
     *
     * @return list<array{path: string, message: string}>
     */
    public function issues(): array
    {
        $issues = [];
        $add = function (string $path, string $message) use (&$issues): void {
            $issues[] = ['path' => $path, 'message' => $message];
        };

        if ($this->data['sections'] === []) {
            $add('sections', 'Add at least one section.');
        }

        if ($this->data['max_marks'] <= 0) {
            $add('max_marks', 'Set the maximum marks.');
        }

        foreach ($this->data['sections'] as $s => $section) {
            $path = "sections.{$s}";
            $slots = collect($section['slots']);

            if ($slots->isEmpty()) {
                $add($path, "\"{$section['title']}\" has no questions.");

                continue;
            }

            foreach ($section['slots'] as $q => $slot) {
                if ($slot['marks'] <= 0) {
                    $add("{$path}.slots.{$q}", "Q{$slot['number']} needs marks.");
                }

                if ($slot['parts'] !== [] && $slot['declared_marks'] !== null && abs($slot['declared_marks'] - $slot['marks']) > 0.001) {
                    $add("{$path}.slots.{$q}", "Q{$slot['number']}: parts add up to {$this->fmt($slot['marks'])}, not {$this->fmt($slot['declared_marks'])}.");
                }

                foreach ($slot['parts'] as $p => $part) {
                    if ($part['marks'] <= 0) {
                        $add("{$path}.slots.{$q}.parts.{$p}", "Q{$slot['number']}({$part['label']}) needs marks.");
                    }
                }
            }

            if ($section['rule']['type'] === 'any') {
                $count = $section['rule']['count'] ?? 0;

                if ($count < 1 || $count >= $slots->count()) {
                    $add("{$path}.rule", "\"{$section['title']}\": \"answer any N\" must be fewer than its {$slots->count()} questions.");
                }

                if ($slots->pluck('marks')->unique()->count() > 1) {
                    $add("{$path}.rule", "\"{$section['title']}\": for \"answer any N\" every question must carry the same marks.");
                }
            }

            if ($section['rule']['type'] === 'either_set') {
                $one = $slots->where('set', 1);
                $two = $slots->where('set', 2);

                if ($slots->whereNull('set')->isNotEmpty()) {
                    $add("{$path}.rule", "\"{$section['title']}\": put every question in Set 1 or Set 2 (Q".$slots->whereNull('set')->pluck('number')->implode(', Q').').');
                }

                if ($one->isEmpty() || $two->isEmpty()) {
                    $add("{$path}.rule", "\"{$section['title']}\": add questions to both Set 1 and Set 2.");
                } elseif (abs($one->sum('marks') - $two->sum('marks')) > 0.001) {
                    $add("{$path}.rule", "\"{$section['title']}\": Set 1 carries {$this->fmt($one->sum('marks'))} marks and Set 2 carries {$this->fmt($two->sum('marks'))}; both sets must carry equal marks.");
                }
            }

            if ($section['rule']['type'] === 'either_or') {
                $groups = $slots->whereNotNull('group')->groupBy('group');

                if ($groups->isEmpty()) {
                    $add("{$path}.rule", "\"{$section['title']}\": pair questions as either/or (give them the same group).");
                }

                foreach ($groups as $name => $group) {
                    if ($group->count() < 2) {
                        $add("{$path}.rule", "\"{$section['title']}\": Q{$group->first()['number']} has no OR partner.");
                    } elseif ($group->pluck('marks')->unique()->count() > 1) {
                        $add("{$path}.rule", "\"{$section['title']}\": either/or questions ".$group->pluck('number')->map(fn ($n) => "Q{$n}")->implode(' / ').' must carry equal marks.');
                    }
                }
            }
        }

        if ($this->data['section_rule']['type'] === 'any') {
            $count = $this->data['section_rule']['count'] ?? 0;
            $marks = collect(array_keys($this->data['sections']))->map(fn (int $i) => $this->sectionMarks($i));

            if ($count < 1 || $count >= count($this->data['sections'])) {
                $add('section_rule', 'Choosing between sections needs more sections than the number to answer.');
            } elseif ($marks->unique()->count() > 1) {
                $add('section_rule', 'When students choose whole sections, every section must be worth the same marks.');
            }
        }

        if ($this->data['max_marks'] > 0 && abs($this->answerableMarks() - $this->data['max_marks']) > 0.001) {
            $add('max_marks', "Students answer {$this->fmt($this->answerableMarks())} marks, but the maximum is {$this->fmt($this->data['max_marks'])}.");
        }

        return $issues;
    }

    // ----- places to fill ---------------------------------------------------

    /**
     * Every place a bank question goes, in paper order: key (e.g. "3" or "3.b"), section, slot number, part label,
     * marks, constraints (part constraints fall back to the slot's), and the either/or group.
     *
     * @return list<array{key: string, section: int, slot: int, part: string|null, marks: float, group: string|null, constraints: array<string, mixed>}>
     */
    public function leaves(): array
    {
        $leaves = [];

        foreach ($this->data['sections'] as $s => $section) {
            $position = [1 => 0, 2 => 0];

            foreach ($section['slots'] as $slot) {
                $group = $slot['group'] === null ? null : $s.':'.$slot['group'];

                if ($section['rule']['type'] === 'either_set' && $slot['set'] !== null) {
                    $group = $s.':set-q'.(++$position[$slot['set']]);
                }

                if ($slot['parts'] === []) {
                    $leaves[] = ['key' => (string) $slot['number'], 'section' => $s, 'slot' => $slot['number'], 'part' => null, 'marks' => $slot['marks'], 'group' => $group, 'constraints' => $slot['constraints']];

                    continue;
                }

                foreach ($slot['parts'] as $part) {
                    $leaves[] = [
                        'key' => $slot['number'].'.'.$part['label'], 'section' => $s, 'slot' => $slot['number'], 'part' => $part['label'], 'marks' => $part['marks'], 'group' => $group,
                        'constraints' => array_merge($slot['constraints'], array_filter($part['constraints'], fn ($v) => $v !== [] && $v !== null)),
                    ];
                }
            }
        }

        return $leaves;
    }

    // ----- printed instructions --------------------------------------------

    /**
     * Instructions printed on the paper, written from the choice rules and the columns shown, then the extra notes.
     *
     * @return list<string>
     */
    public function instructions(): array
    {
        $lines = [];
        $words = [1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR', 5 => 'FIVE', 6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE', 10 => 'TEN'];
        $word = fn (int $n) => $words[$n] ?? (string) $n;
        $sections = $this->data['sections'];
        $allEither = $sections !== [] && collect($sections)->every(fn ($s) => $s['rule']['type'] === 'either_or' && collect($s['slots'])->whereNull('group')->isEmpty());

        if ($this->data['section_rule']['type'] === 'any') {
            $lines[] = 'Answer any '.$word($this->data['section_rule']['count']).' section'.($this->data['section_rule']['count'] > 1 ? 's' : '').' completely.';
        } elseif ($allEither) {
            $full = collect($sections)->sum(fn ($s) => collect($s['slots'])->groupBy('group')->count());
            $lines[] = 'Answer any '.$word($full).' full questions, choosing ONE full question from each '.(count($sections) > 1 ? strtolower(rtrim(preg_replace('/\s*\d+$/', '', $sections[0]['title']) ?? 'section')) : 'section').'.';
        } else {
            foreach ($sections as $section) {
                $rule = match ($section['rule']['type']) {
                    'any' => 'answer any '.$word($section['rule']['count']).' questions',
                    'either_or' => 'answer one question from each OR pair'.(collect($section['slots'])->whereNull('group')->isNotEmpty() ? ' and all other questions' : ''),
                    'either_set' => 'answer either SET 1 or SET 2 completely (not questions from both)',
                    default => 'answer all questions',
                };
                $lines[] = $section['title'].': '.$rule.'.';
            }
        }

        $legend = array_filter(['marks' => 'M: Marks', 'bloom' => "L: Bloom's level", 'co' => 'C: Course outcome'], fn ($k) => in_array($k, $this->data['columns'], true), ARRAY_FILTER_USE_KEY);

        if ($legend !== []) {
            $lines[] = implode(', ', $legend).'.';
        }

        return [...$lines, ...$this->data['notes']];
    }

    /**
     * Old-style sections (one type and mark per group) so the current generator and paper views keep working:
     * leaves are grouped per section by type and marks, in order.
     *
     * @return list<array{name: string, type: string, marks: float, count: int, attempt: int|null, units: list<int>|null, bloom_levels: list<string>|null, difficulty: string|null}>
     */
    public function legacySections(): array
    {
        $groups = [];

        foreach ($this->leaves() as $leaf) {
            $type = (string) ($leaf['constraints']['type'] ?? '') ?: ($leaf['marks'] <= 2 ? 'short' : 'long');
            $key = $leaf['section'].'|'.$type.'|'.$leaf['marks'];
            $groups[$key] ??= [
                'name' => $this->data['sections'][$leaf['section']]['title'].' · '.$this->fmt($leaf['marks']).' marks',
                'type' => $type, 'marks' => $leaf['marks'], 'count' => 0, 'attempt' => null,
                'units' => [], 'bloom_levels' => [], 'difficulty' => $leaf['constraints']['difficulty'] ?? null,
            ];
            $groups[$key]['count']++;
            $groups[$key]['units'] = array_values(array_unique([...$groups[$key]['units'], ...($leaf['constraints']['units'] ?? [])]));
            $groups[$key]['bloom_levels'] = array_values(array_unique([...$groups[$key]['bloom_levels'], ...($leaf['constraints']['bloom'] ?? [])]));
        }

        return array_values(array_map(fn ($g) => [...$g, 'units' => $g['units'] ?: null, 'bloom_levels' => $g['bloom_levels'] ?: null], $groups));
    }

    /**
     * Which of legacySections() each place belongs to, so composed papers still render in the flat views.
     *
     * @return array<string, int> place key => legacy section index
     */
    public function legacyIndex(): array
    {
        $groups = [];
        $index = [];

        foreach ($this->leaves() as $leaf) {
            $type = (string) ($leaf['constraints']['type'] ?? '') ?: ($leaf['marks'] <= 2 ? 'short' : 'long');
            $groups[$leaf['section'].'|'.$type.'|'.$leaf['marks']] ??= count($groups);
            $index[$leaf['key']] = $groups[$leaf['section'].'|'.$type.'|'.$leaf['marks']];
        }

        return $index;
    }

    // ----- internals --------------------------------------------------------

    /**
     * @param  array<string, mixed>  $c
     * @return array{units: list<int>, cos: list<string>, bloom: list<string>, difficulty: string|null, type: string|null}
     */
    private static function constraints(array $c): array
    {
        return [
            'units' => array_values(array_unique(array_map('intval', array_filter((array) ($c['units'] ?? []), fn ($u) => (int) $u > 0)))),
            'cos' => array_values(array_unique(array_filter(array_map('strval', (array) ($c['cos'] ?? []))))),
            'bloom' => array_values(array_intersect(Question::BLOOM_LEVELS, (array) ($c['bloom'] ?? []))),
            'difficulty' => in_array($c['difficulty'] ?? null, Question::DIFFICULTIES, true) ? $c['difficulty'] : null,
            'type' => in_array($c['type'] ?? null, Question::TYPES, true) ? $c['type'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array{type: string, count?: int}
     */
    private static function rule(array $rule): array
    {
        $type = in_array($rule['type'] ?? null, ['all', 'any', 'either_or', 'either_set'], true) ? $rule['type'] : 'all';

        return $type === 'any' ? ['type' => 'any', 'count' => (int) ($rule['count'] ?? 1)] : ['type' => $type];
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
