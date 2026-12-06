<?php

namespace App\Modules\Academics\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\LabBatchStudent;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Academics\Services\SectionPlanService;
use App\Modules\Institution\Models\Batch;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * Sections and lab batches for a term: the HOD sees the batch's students and their registration, splits them into
 * sections of a maximum strength, splits each section into 1–4 lab batches, and moves students by hand.
 *
 * @tags Academics: sections & lab batches
 */
class SectionPlanController extends Controller
{
    public function __construct(private SectionPlanService $plans) {}

    /**
     * Sections of a batch with their students for a term (`term_id`, default current), registration status and lab batch.
     */
    public function show(Request $request, string $batch): JsonResponse
    {
        $batch = $this->batch($request, $batch);
        $term = $this->term($request);
        $students = $this->plans->students($batch);
        $registrations = TermRegistration::query()->where('term_id', $term->id)->whereIn('student_id', $students->pluck('id'))->pluck('status', 'student_id');
        $labBatches = LabBatchStudent::query()->with('labBatch')->where('term_id', $term->id)->whereIn('student_id', $students->pluck('id'))->get()->keyBy('student_id');
        $sections = $batch->sections()->orderBy('name')->get();

        return ApiResponse::data([
            'batch' => ['id' => $batch->ulid, 'name' => $batch->name, 'programme' => $batch->programme->code],
            'term' => ['id' => $term->ulid, 'name' => $term->name],
            'sections' => $sections->map(fn (Section $s): array => [
                'id' => $s->ulid,
                'name' => $s->name,
                'capacity' => $s->capacity,
                'students' => $students->where('section_id', $s->id)->count(),
                'lab_batches' => LabBatch::query()->where('section_id', $s->id)->where('term_id', $term->id)->count(),
            ])->values(),
            'unassigned' => $students->whereNull('section_id')->count(),
            'students' => $students->map(fn (Student $s): array => [
                'id' => $s->ulid,
                'register_no' => $s->register_no,
                'name' => $s->user->name,
                'section' => $sections->firstWhere('id', $s->section_id)?->name,
                'registration' => ($registrations[$s->id] ?? null)?->value,
                'lab_batch' => $labBatches[$s->id]?->labBatch->name ?? null,
            ])->values(),
        ]);
    }

    /**
     * Split the batch into sections of at most `max_strength` students (register-number order, near-equal sizes).
     */
    public function distribute(Request $request, string $batch): JsonResponse
    {
        $batch = $this->batch($request, $batch, manage: true);
        $v = $request->validate(['max_strength' => ['required', 'integer', 'min:1', 'max:500']]);
        $result = $this->plans->distribute($batch, $this->term($request), (int) $v['max_strength']);
        $this->log('sections_distributed', $batch->name, $result);

        return ApiResponse::data([...$result, 'message' => "{$result['students']} students split into {$result['sections']} section(s)."]);
    }

    /**
     * Move students into this section: `student_ids[]` (same batch), `term_id` (default current).
     */
    public function move(Request $request, string $section): JsonResponse
    {
        $section = $this->section($request, $section, manage: true);
        $v = $request->validate(['student_ids' => ['required', 'array', 'min:1', 'max:500'], 'student_ids.*' => ['string', 'size:26']]);
        $moved = $this->plans->move($section, $this->term($request), $v['student_ids']);
        $this->log('students_moved', $section->batch->name.' '.$section->name, ['students' => $moved]);

        return ApiResponse::data(['moved' => $moved, 'message' => "{$moved} student(s) moved to section {$section->name}."]);
    }

    /**
     * Lab batches of a section in a term, with their students.
     */
    public function labBatches(Request $request, string $section): JsonResponse
    {
        $section = $this->section($request, $section);
        $term = $this->term($request);
        $batches = LabBatch::query()->with('members.student.user')->where('section_id', $section->id)->where('term_id', $term->id)->orderBy('name')->get();
        $assigned = $batches->flatMap(fn (LabBatch $b) => $b->members->pluck('student_id'));

        return ApiResponse::data([
            'section' => ['id' => $section->ulid, 'name' => $section->batch->name.' '.$section->name],
            'term' => ['id' => $term->ulid, 'name' => $term->name],
            'batches' => $batches->map(fn (LabBatch $b): array => [
                'id' => $b->ulid,
                'name' => $b->name,
                'capacity' => $b->capacity,
                'students' => $b->members->sortBy(fn (LabBatchStudent $m) => $m->student->register_no)->map(fn (LabBatchStudent $m): array => [
                    'id' => $m->student->ulid, 'register_no' => $m->student->register_no, 'name' => $m->student->user->name,
                ])->values(),
            ])->values(),
            'unassigned' => Student::query()->with('user')->where('section_id', $section->id)->where('status', StudentStatus::Active)->whereNotIn('id', $assigned)->orderBy('register_no')->get()
                ->map(fn (Student $s): array => ['id' => $s->ulid, 'register_no' => $s->register_no, 'name' => $s->user->name])->values(),
        ]);
    }

    /**
     * Replace the section's lab batches: `batch_count` (1–4) or `max_per_batch`.
     */
    public function distributeLabBatches(Request $request, string $section): JsonResponse
    {
        $section = $this->section($request, $section, manage: true);
        $v = $request->validate([
            'batch_count' => ['required_without:max_per_batch', 'nullable', 'integer', 'min:1', 'max:'.SectionPlanService::MAX_LAB_BATCHES],
            'max_per_batch' => ['required_without:batch_count', 'nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $batches = $this->plans->distributeLabBatches($section, $this->term($request), $v['batch_count'] ?? null, $v['max_per_batch'] ?? null);
        $this->log('lab_batches_distributed', $section->batch->name.' '.$section->name, ['batches' => $batches->count()]);

        return $this->labBatches($request, $section->ulid);
    }

    /**
     * Move students of the section into this lab batch: `student_ids[]`.
     */
    public function moveToLabBatch(Request $request, string $labBatch): JsonResponse
    {
        $batch = LabBatch::query()->with('section.batch.programme')->where('ulid', $labBatch)->firstOrFail();
        $this->section($request, $batch->section->ulid, manage: true);
        $v = $request->validate(['student_ids' => ['required', 'array', 'min:1', 'max:200'], 'student_ids.*' => ['string', 'size:26']]);
        $moved = $this->plans->moveToLabBatch($batch, $v['student_ids']);
        $this->log('lab_batch_students_moved', $batch->section->batch->name.' '.$batch->section->name.' '.$batch->name, ['students' => $moved]);

        return ApiResponse::data(['moved' => $moved, 'message' => "{$moved} student(s) moved to batch {$batch->name}."]);
    }

    // ----- helpers ----------------------------------------------------------

    private function batch(Request $request, string $ulid, bool $manage = false): Batch
    {
        $batch = Batch::query()->with('programme')->where('ulid', $ulid)->firstOrFail();
        $this->authorizeDepartment($request, $batch->programme->department_id, $manage);

        return $batch;
    }

    private function section(Request $request, string $ulid, bool $manage = false): Section
    {
        $section = Section::query()->with('batch.programme')->where('ulid', $ulid)->firstOrFail();
        $this->authorizeDepartment($request, $section->batch->programme->department_id, $manage);

        return $section;
    }

    /**
     * Viewing needs the catalogue permission; changing needs allocation rights in the batch's department.
     */
    private function authorizeDepartment(Request $request, int $departmentId, bool $manage): void
    {
        $permission = $manage ? AcademicsPermissions::AllocationsManage : AcademicsPermissions::View;
        Gate::authorize($permission);
        /** @var User $user */
        $user = $request->user();
        abort_unless(DepartmentScope::allows($user, $permission, $departmentId), 403);
    }

    private function term(Request $request): Term
    {
        $ulid = $request->input('term_id');

        return ($ulid ? Term::query()->where('ulid', $ulid)->first() : Term::query()->where('is_current', true)->first())
            ?? throw new BusinessRuleException('Choose a term (no current term is set).', 'NO_TERM', 422);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function log(string $event, string $subject, array $properties): void
    {
        activity('academics')->event($event)->withProperties($properties)->log("{$event}: {$subject}");
    }
}
