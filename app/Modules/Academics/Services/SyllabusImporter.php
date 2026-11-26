<?php

namespace App\Modules\Academics\Services;

use App\Modules\Academics\Enums\CourseType;
use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Jobs\ParseSyllabus;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Academics\Models\SyllabusDocument;
use App\Modules\Academics\Support\PdfText;
use App\Modules\Academics\Support\SyllabusParser;
use App\Modules\Assessment\Models\CoPoMapping;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Assessment\Models\ProgrammeOutcome;
use App\Modules\Institution\Models\Programme;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Files\FileStorage;
use App\Shared\Files\StoredFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Official syllabus PDFs: upload, parse in the background, review, then save the subjects into courses (scheme,
 * evaluation, units and topics, outcomes, CO–PO mapping, textbooks) and into the programme's curriculum for that
 * semester. An approved curriculum is not changed: a new draft version is made for the HOD to submit.
 */
class SyllabusImporter
{
    public function __construct(private FileStorage $files, private AcademicsService $academics) {}

    public function upload(Programme $programme, string $regulation, int $semester, StoredFile $file): SyllabusDocument
    {
        if ($file->mime_type !== 'application/pdf') {
            throw new BusinessRuleException('Upload the syllabus as a PDF.', 'NOT_A_PDF', 422);
        }

        if ($semester < 1 || $semester > $programme->total_terms) {
            throw new BusinessRuleException("The programme has {$programme->total_terms} semesters.", 'TERM_OUT_OF_RANGE', 422);
        }

        $document = new SyllabusDocument(['department_id' => $programme->department_id, 'programme_id' => $programme->id, 'regulation' => $regulation, 'semester' => $semester, 'file_id' => $file->id]);
        $document->forceFill(['status' => 'parsing'])->save();
        // The PDF belongs to the syllabus: whoever may see the syllabus may open it.
        $file->forceFill(['attachable_type' => $document->getMorphClass(), 'attachable_id' => $document->id])->save();
        ParseSyllabus::dispatchAfterResponse($document->id);

        return $document;
    }

    /**
     * Read the PDF (after the response). Never throws: the outcome is stored on the document.
     */
    public function parse(int $documentId): void
    {
        @set_time_limit(120);
        // Runs after the response, when the request's institution context may be gone: find the record by id.
        $document = SyllabusDocument::query()->withoutGlobalScopes()->with('file')->find($documentId);

        if ($document === null) {
            return;
        }

        if ($document->status !== 'parsing') {
            return;
        }

        try {
            $parsed = SyllabusParser::parse(PdfText::pages($this->files->contents($document->file)));

            if ($parsed['courses'] === []) {
                throw new BusinessRuleException('No subjects were found. Is this a typed (not scanned) syllabus PDF?', 'NOTHING_FOUND', 422);
            }

            $document->forceFill(['status' => 'review', 'parsed' => $parsed, 'error' => null])->save();
        } catch (BusinessRuleException $e) {
            $document->forceFill(['status' => 'failed', 'error' => $e->getMessage()])->save();
        } catch (Throwable $e) {
            report($e);
            $document->forceFill(['status' => 'failed', 'error' => 'The PDF could not be read. Check it opens and is not password-protected.'])->save();
        }
    }

    /**
     * Keep the HOD's corrections (same shape as the parser output).
     *
     * @param  list<array<string, mixed>>  $courses
     */
    public function review(SyllabusDocument $document, array $courses): SyllabusDocument
    {
        if (! in_array($document->status, ['review', 'saved'], true)) {
            throw new BusinessRuleException('This syllabus is not ready for review.', 'INVALID_STATUS', 409);
        }

        $document->forceFill(['parsed' => [...(array) $document->parsed, 'courses' => array_values($courses)]])->save();

        return $document;
    }

    /**
     * Save the reviewed subjects.
     *
     * @return array{created: int, updated: int, kept_syllabus: list<string>, curriculum: array{id: int, version: int, status: string, new_version: bool}}
     */
    public function save(SyllabusDocument $document): array
    {
        if ($document->status !== 'review') {
            throw new BusinessRuleException('Only a syllabus in review can be saved.', 'INVALID_STATUS', 409);
        }

        $courses = array_values(array_filter((array) ($document->parsed['courses'] ?? []), fn (array $c) => ($c['include'] ?? true) && filled($c['code'] ?? null)));

        if ($courses === []) {
            throw new BusinessRuleException('Choose at least one subject to save.', 'NOTHING_TO_SAVE', 422);
        }

        return DB::transaction(function () use ($document, $courses): array {
            $created = $updated = 0;
            $kept = [];
            $entries = [];

            foreach ($courses as $c) {
                $course = Course::query()->where('code', strtoupper((string) $c['code']))->first();
                $course === null ? $created++ : $updated++;
                $course = $this->saveCourse($course, $c, $document);

                try {
                    $this->academics->replaceSyllabus($course, $this->units($c));
                } catch (BusinessRuleException) {
                    $kept[] = $course->code;  // topics already taught: keep the current syllabus
                }

                $this->saveOutcomes($course, $c, $document->programme);
                $entries[] = ['course_id' => $course->id, 'term_number' => $document->semester, 'category' => strtolower((string) ($c['source_type'] ?? 'core')), 'is_elective' => (bool) ($c['is_elective'] ?? false)];
            }

            [$curriculum, $isNew] = $this->draftCurriculum($document);
            $others = $curriculum->entries()->where('term_number', '!=', $document->semester)->get()
                ->map(fn ($e) => ['course_id' => $e->course_id, 'term_number' => $e->term_number, 'category' => $e->category, 'is_elective' => $e->is_elective])->all();
            $this->academics->replaceEntries($curriculum, [...$others, ...$entries]);

            $document->forceFill(['status' => 'saved', 'curriculum_id' => $curriculum->id, 'saved_at' => now()])->save();

            return ['created' => $created, 'updated' => $updated, 'kept_syllabus' => $kept, 'curriculum' => ['id' => $curriculum->id, 'version' => $curriculum->version, 'status' => $curriculum->status->value, 'new_version' => $isNew]];
        });
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function saveCourse(?Course $course, array $c, SyllabusDocument $document): Course
    {
        $course ??= new Course(['department_id' => $document->department_id, 'code' => strtoupper((string) $c['code'])]);
        $current = $course->exists ? $course->evaluation() : Course::EVALUATION;
        $ltp = (array) ($c['ltp'] ?? []);

        $course->fill([
            'title' => mb_substr((string) $c['title'], 0, 200),
            'type' => CourseType::tryFrom((string) ($c['type'] ?? 'theory')) ?? CourseType::Theory,
            'credits' => (float) ($c['credits'] ?? 0),
            'lecture_hours' => (int) ($ltp['l'] ?? 0), 'practical_hours' => (int) ($ltp['p'] ?? 0), 'tutorial_hours' => (int) ($ltp['sda'] ?? 0),
            'regulation' => $document->regulation,
            'description' => ($c['objectives'] ?? []) === [] ? $course->description : 'Course objectives: '.implode(' ', array_map(fn ($o, $i) => ($i + 1).'. '.$o, $c['objectives'], array_keys($c['objectives']))),
            'textbooks' => array_values(array_slice([...($c['textbooks'] ?? []), ...($c['references'] ?? [])], 0, 15)),
            'evaluation' => [
                'cie' => (float) ($c['cie'] ?? $current['cie']), 'see' => (float) ($c['see'] ?? $current['see']),
                'see_paper_marks' => (float) $current['see_paper_marks'], 'see_hours' => (float) ($c['exam_hours'] ?? $current['see_hours']),
                'components' => $current['components'],
            ],
        ])->save();

        return $course;
    }

    /**
     * Modules (with topics) and, for labs and integrated courses, an "Experiments" unit.
     *
     * @param  array<string, mixed>  $c
     * @return list<array{title: string, hours: int, topics: list<array{title: string}>}>
     */
    private function units(array $c): array
    {
        $hours = (int) round(((float) ($c['hours'] ?? 0)) / max(1, count($c['units'] ?? [])));
        $units = array_map(fn (array $u) => ['title' => mb_substr('Module '.$u['number'].': '.$u['title'], 0, 200), 'hours' => $hours, 'topics' => array_map(fn ($t) => ['title' => mb_substr((string) $t, 0, 250)], $u['topics'] ?? [])], $c['units'] ?? []);

        if (($c['experiments'] ?? []) !== []) {
            $units[] = ['title' => 'Experiments', 'hours' => 0, 'topics' => array_map(fn ($t) => ['title' => mb_substr((string) $t, 0, 250)], $c['experiments'])];
        }

        return $units;
    }

    /**
     * Course outcomes (replaced by code) and their CO–PO mapping to the programme's outcomes.
     *
     * @param  array<string, mixed>  $c
     */
    private function saveOutcomes(Course $course, array $c, Programme $programme): void
    {
        $outcomes = (array) ($c['outcomes'] ?? []);

        if ($outcomes === []) {
            return;
        }

        CourseOutcome::query()->where('course_id', $course->id)->whereNotIn('code', array_column($outcomes, 'code'))->delete();

        foreach ($outcomes as $o) {
            CourseOutcome::query()->updateOrCreate(['course_id' => $course->id, 'code' => $o['code']], ['description' => mb_substr((string) $o['description'], 0, 500), 'bloom_level' => $o['bloom_level'] ?? null]);
        }

        $table = (array) ($c['co_po'] ?? []);

        if ($table === []) {
            return;
        }

        // Programme outcomes as printed (PO1…PO8, PSOs); new ones get a plain title the HOD can rename.
        $codes = array_values(array_unique([...(array) ($c['po_codes'] ?? []), ...array_merge(...array_map('array_keys', array_values($table)))]));
        $position = (int) ProgrammeOutcome::query()->where('programme_id', $programme->id)->max('position');

        foreach ($codes as $code) {
            ProgrammeOutcome::query()->firstOrCreate(['programme_id' => $programme->id, 'code' => $code], [
                'title' => (str_starts_with($code, 'PSO') ? 'Programme-specific outcome ' : 'Programme outcome ').preg_replace('/\D/', '', $code),
                'is_specific' => str_starts_with($code, 'PSO'), 'position' => ++$position,
            ]);
        }

        $cos = CourseOutcome::query()->where('course_id', $course->id)->pluck('id', 'code');
        $pos = ProgrammeOutcome::query()->where('programme_id', $programme->id)->pluck('id', 'code');
        CoPoMapping::query()->whereIn('course_outcome_id', $cos->values())->whereIn('programme_outcome_id', $pos->values())->delete();

        foreach ($table as $co => $row) {
            foreach ((array) $row as $po => $level) {
                if (isset($cos[$co], $pos[$po]) && (int) $level > 0) {
                    CoPoMapping::query()->create(['course_outcome_id' => $cos[$co], 'programme_outcome_id' => $pos[$po], 'level' => min(3, (int) $level)]);
                }
            }
        }
    }

    /**
     * The draft curriculum of this programme and scheme to change: the open draft, else a new version copied from
     * the approved one (an approved curriculum is never changed directly), else a new curriculum.
     *
     * @return array{0: Curriculum, 1: bool}
     */
    private function draftCurriculum(SyllabusDocument $document): array
    {
        $versions = Curriculum::query()->where('programme_id', $document->programme_id)->where('regulation', $document->regulation)->orderByDesc('version')->get();
        $draft = $versions->first(fn (Curriculum $c) => $c->status === CurriculumStatus::Draft);

        if ($draft !== null) {
            return [$draft, false];
        }

        $approved = $versions->first(fn (Curriculum $c) => $c->status === CurriculumStatus::Approved);

        return [$this->academics->createCurriculum($document->programme_id, $document->regulation, $approved), true];
    }
}
