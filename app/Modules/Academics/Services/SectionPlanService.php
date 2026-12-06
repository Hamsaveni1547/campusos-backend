<?php

namespace App\Modules\Academics\Services;

use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\LabBatchStudent;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Institution\Models\Batch;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Splits a batch's students into sections, and a section into 1–4 lab batches, in register-number order with
 * near-equal groups that never exceed the chosen maximum. Students can then be moved one by one.
 */
class SectionPlanService
{
    public const MAX_LAB_BATCHES = 4;

    public function __construct(private AcademicsService $academics) {}

    /**
     * Active students of the batch, in register-number order.
     *
     * @return Collection<int, Student>
     */
    public function students(Batch $batch): Collection
    {
        return Student::query()->with('user')->where('batch_id', $batch->id)->where('status', StudentStatus::Active)->orderBy('register_no')->get();
    }

    /**
     * Split the batch into as many sections as needed for `$maxStrength` students each. Missing sections are created
     * (A, B, C…) and offered the same courses as the batch's other sections. Refused once attendance is being taken.
     *
     * @return array{sections: int, students: int, created: list<string>}
     */
    public function distribute(Batch $batch, Term $term, int $maxStrength): array
    {
        $students = $this->students($batch);

        if ($students->isEmpty()) {
            throw new BusinessRuleException('This batch has no active students yet.', 'NO_STUDENTS', 422);
        }

        $existing = $batch->sections()->orderBy('name')->get();

        if (AttendanceSession::query()->whereDate('date', '>=', $term->starts_on)->whereHas('class', fn ($q) => $q->whereIn('section_id', $existing->pluck('id')))->exists()) {
            throw new BusinessRuleException('Attendance has already been taken for this batch this term. Move students one by one instead.', 'SECTIONS_IN_USE', 409);
        }

        $count = (int) ceil($students->count() / $maxStrength);

        return DB::transaction(function () use ($batch, $term, $students, $existing, $count, $maxStrength): array {
            $sections = $existing->take($count)->values();
            $created = [];
            $name = 'A';

            while ($sections->count() < $count) {
                while ($existing->contains('name', $name) || $sections->contains('name', $name)) {
                    $name++;
                }

                $section = $batch->sections()->create(['name' => $name, 'capacity' => $maxStrength]);
                $sections->push($section);
                $created[] = $name;
            }

            foreach ($sections as $section) {
                if ($section->capacity === null || $section->capacity < $maxStrength) {
                    $section->forceFill(['capacity' => $maxStrength])->save();
                }
            }

            $this->offerToNewSections($batch, $term, $sections->whereIn('name', $created)->pluck('id')->all());

            foreach ($this->chunks($students, $count) as $index => $group) {
                $this->place($group, $sections[$index], $term);
            }

            return ['sections' => $count, 'students' => $students->count(), 'created' => $created];
        });
    }

    /**
     * Move students (public ids) into a section of the same batch.
     *
     * @param  list<string>  $studentIds
     */
    public function move(Section $section, Term $term, array $studentIds): int
    {
        $students = Student::query()->whereIn('ulid', $studentIds)->get();

        if ($students->count() !== count(array_unique($studentIds)) || $students->contains(fn (Student $s): bool => $s->batch_id !== $section->batch_id)) {
            throw new BusinessRuleException('Students can only move between sections of their own batch.', 'STUDENT_NOT_IN_BATCH', 422);
        }

        $after = Student::query()->where('section_id', $section->id)->where('status', StudentStatus::Active)->whereNotIn('id', $students->pluck('id'))->count() + $students->count();

        if ($section->capacity !== null && $after > $section->capacity) {
            throw new BusinessRuleException("Section {$section->name} would have {$after} students; its maximum is {$section->capacity}.", 'SECTION_FULL', 422);
        }

        DB::transaction(fn () => $this->place($students, $section, $term));

        return $students->count();
    }

    // ----- lab batches -----------------------------------------------------

    /**
     * Replace the section's lab batches with `$count` near-equal batches (or as many as `$maxPerBatch` needs).
     *
     * @return Collection<int, LabBatch>
     */
    public function distributeLabBatches(Section $section, Term $term, ?int $count, ?int $maxPerBatch): Collection
    {
        $students = Student::query()->where('section_id', $section->id)->where('status', StudentStatus::Active)->orderBy('register_no')->get();

        if ($students->isEmpty()) {
            throw new BusinessRuleException('This section has no active students.', 'NO_STUDENTS', 422);
        }

        $count ??= (int) ceil($students->count() / max(1, (int) $maxPerBatch));

        if ($count < 1 || $count > self::MAX_LAB_BATCHES) {
            throw new BusinessRuleException('A section can have 1 to '.self::MAX_LAB_BATCHES." lab batches; this needs {$count}. Raise the students per batch.", 'TOO_MANY_BATCHES', 422);
        }

        $capacity = $maxPerBatch ?? (int) ceil($students->count() / $count);
        $old = LabBatch::query()->where('section_id', $section->id)->where('term_id', $term->id)->pluck('id');
        $periods = TimetableEntry::query()->whereIn('lab_batch_id', $old);

        if ((clone $periods)->whereHas('timetable', fn ($q) => $q->where('status', 'published'))->exists()) {
            throw new BusinessRuleException('These lab batches are in a published timetable. Take it back to draft first.', 'TIMETABLE_PUBLISHED', 409);
        }

        return DB::transaction(function () use ($section, $term, $students, $count, $capacity, $old, $periods): Collection {
            // The old batches' lab periods go with them; generate the timetable again to place the new batches.
            $periods->delete();
            LabBatch::query()->whereIn('id', $old)->delete();
            $batches = collect();

            foreach ($this->chunks($students, $count) as $index => $group) {
                $batch = LabBatch::query()->create(['term_id' => $term->id, 'section_id' => $section->id, 'name' => 'B'.($index + 1), 'capacity' => $capacity]);
                $this->assign($batch, $group);
                $batches->push($batch);
            }

            return $batches;
        });
    }

    /**
     * Move students (public ids) of the batch's section into it.
     *
     * @param  list<string>  $studentIds
     */
    public function moveToLabBatch(LabBatch $batch, array $studentIds): int
    {
        $students = Student::query()->whereIn('ulid', $studentIds)->get();

        if ($students->count() !== count(array_unique($studentIds)) || $students->contains(fn (Student $s): bool => $s->section_id !== $batch->section_id)) {
            throw new BusinessRuleException('Students can only move between lab batches of their own section.', 'STUDENT_NOT_IN_SECTION', 422);
        }

        $after = $batch->members()->whereNotIn('student_id', $students->pluck('id'))->count() + $students->count();

        if ($batch->capacity !== null && $after > $batch->capacity) {
            throw new BusinessRuleException("Batch {$batch->name} would have {$after} students; its maximum is {$batch->capacity}.", 'BATCH_FULL', 422);
        }

        DB::transaction(fn () => $this->assign($batch, $students));

        return $students->count();
    }

    // ----- internals -------------------------------------------------------

    /**
     * Split into `$count` consecutive groups whose sizes differ by at most one.
     *
     * @template T
     *
     * @param  Collection<int, T>  $items
     * @return list<Collection<int, T>>
     */
    public function chunks(Collection $items, int $count): array
    {
        $size = intdiv($items->count(), $count);
        $extra = $items->count() % $count;
        $groups = [];
        $offset = 0;

        for ($i = 0; $i < $count; $i++) {
            $take = $size + ($i < $extra ? 1 : 0);
            $groups[] = $items->slice($offset, $take)->values();
            $offset += $take;
        }

        return $groups;
    }

    /**
     * @param  Collection<int, Student>  $students
     */
    private function place(Collection $students, Section $section, Term $term): void
    {
        $moving = $students->filter(fn (Student $s): bool => $s->section_id !== $section->id);

        if ($moving->isEmpty()) {
            return;
        }

        $ids = $moving->pluck('id');

        // Roll numbers belong to a section, so they are cleared when a student changes section.
        Student::query()->whereIn('id', $ids)->update(['section_id' => $section->id, 'roll_no' => null, 'updated_at' => now()]);
        TermRegistration::query()->whereIn('student_id', $ids)->where('term_id', $term->id)->update(['section_id' => $section->id]);
        LabBatchStudent::query()->whereIn('student_id', $ids)->where('term_id', $term->id)->delete();
    }

    /**
     * @param  Collection<int, Student>  $students
     */
    private function assign(LabBatch $batch, Collection $students): void
    {
        foreach ($students as $student) {
            LabBatchStudent::query()->updateOrCreate(
                ['term_id' => $batch->term_id, 'student_id' => $student->id],
                ['lab_batch_id' => $batch->id, 'institution_id' => $batch->institution_id],
            );
        }
    }

    /**
     * New sections take the same courses this term as the batch's existing sections.
     *
     * @param  list<int>  $sectionIds
     */
    private function offerToNewSections(Batch $batch, Term $term, array $sectionIds): void
    {
        if ($sectionIds === []) {
            return;
        }

        CourseOffering::query()->where('term_id', $term->id)
            ->whereHas('sections', fn ($q) => $q->whereIn('section_id', $batch->sections()->select('id')))
            ->get()
            ->each(fn (CourseOffering $offering) => $this->academics->syncSections($offering, [...$offering->sections()->pluck('section_id')->all(), ...$sectionIds]));
    }
}
