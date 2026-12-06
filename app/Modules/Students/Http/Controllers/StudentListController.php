<?php

namespace App\Modules\Students\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Authorization\StudentsPermissions;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Support\StudentScope;
use App\Shared\Documents\DocumentPdf;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Printable class lists (A4 PDF) of active students.
 *
 * @tags Students
 */
class StudentListController extends Controller
{
    /**
     * Student list PDF. `by`: department (`department_id`), semester (`programme_id`, `semester`), section (`section_id`)
     * or lab_batch (`lab_batch_id`); `term_id?` (default: current term), `inline?` to open in the browser.
     * HODs can only print their own department's lists.
     */
    public function pdf(Request $request, DocumentPdf $pdf): Response
    {
        Gate::authorize(StudentsPermissions::RecordsView);
        $v = $request->validate([
            'by' => ['required', 'in:department,semester,section,lab_batch'],
            'department_id' => ['required_if:by,department', 'nullable', 'string', 'size:26'],
            'programme_id' => ['required_if:by,semester', 'nullable', 'string', 'size:26'],
            'semester' => ['required_if:by,semester', 'nullable', 'integer', 'min:1', 'max:12'],
            'section_id' => ['required_if:by,section', 'nullable', 'string', 'size:26'],
            'lab_batch_id' => ['required_if:by,lab_batch', 'nullable', 'string', 'size:26'],
            'term_id' => ['nullable', 'string', 'size:26'],
            'inline' => ['boolean'],
        ]);
        $term = isset($v['term_id']) ? Term::query()->with('academicYear')->where('ulid', $v['term_id'])->firstOrFail()
            : Term::query()->with('academicYear')->where('is_current', true)->first();

        $query = Student::query()->with(['user', 'programme.department', 'section', 'batch'])->where('status', StudentStatus::Active);
        $batch = null;

        switch ($v['by']) {
            case 'department':
                $department = Department::query()->where('ulid', $v['department_id'])->firstOrFail();
                $query->whereHas('programme', fn (Builder $q) => $q->where('department_id', $department->id));
                $heading = ['Department' => $department->name];
                $reference = 'd:'.$department->ulid;
                break;
            case 'semester':
                $programme = Programme::query()->with('department')->where('ulid', $v['programme_id'])->firstOrFail();
                $department = $programme->department;
                $query->where('programme_id', $programme->id)->where('current_term_number', (int) $v['semester']);
                $heading = ['Department' => $department->name, 'Course' => $programme->name, 'Semester' => (int) $v['semester']];
                $reference = 'm:'.$programme->ulid.':'.$v['semester'];
                break;
            case 'section':
                $section = Section::query()->with('batch.programme.department')->where('ulid', $v['section_id'])->firstOrFail();
                $department = $section->batch->programme->department;
                $query->where('section_id', $section->id);
                $heading = ['Department' => $department->name, 'Course' => $section->batch->programme->name, 'Semester' => null, 'Section' => $section->name];
                $reference = 's:'.$section->ulid;
                break;
            default:
                $batch = LabBatch::query()->with(['section.batch.programme.department', 'members'])->where('ulid', $v['lab_batch_id'])->firstOrFail();
                $department = $batch->section->batch->programme->department;
                $query->whereIn('id', $batch->members->pluck('student_id'));
                $heading = ['Department' => $department->name, 'Course' => $batch->section->batch->programme->name, 'Semester' => null, 'Section' => $batch->section->name, 'Lab batch' => $batch->name];
                $reference = 'b:'.$batch->ulid;
        }

        $this->authorizeDepartment($request, $department->id);
        $students = StudentScope::apply($query, $this->user($request), app(CurrentInstitution::class)->id())->get()
            ->sortBy([fn (Student $a, Student $b) => [$a->programme->code, $a->current_term_number, $a->section?->name, $a->register_no] <=> [$b->programme->code, $b->current_term_number, $b->section?->name, $b->register_no]])->values();

        if (array_key_exists('Semester', $heading) && $heading['Semester'] === null) {
            $heading['Semester'] = $students->countBy('current_term_number')->sortDesc()->keys()->first();
        }

        // Department lists are grouped by course, semester and section, each with its own count.
        $groups = $students->groupBy(fn (Student $s) => $s->programme->name.' · Semester '.$s->current_term_number.' · Section '.($s->section_id === null ? '—' : $s->section->name));
        $title = $v['by'] === 'lab_batch' ? 'Lab batch student list' : 'Student list';
        $issuedTo = collect($heading)->except('Department')->filter()->map(fn ($value, $key) => $key.' '.$value)->implode(' · ') ?: $department->name;

        return $pdf->download('student_list', $reference.($term !== null ? ':'.$term->ulid : ''), $title, $issuedTo, 'pdf.student-list', [
            'heading' => $heading, 'term' => $term, 'groups' => $groups, 'total' => $students->count(), 'grouped' => $v['by'] === 'department' || $groups->count() > 1,
            'showBatch' => $v['by'] === 'department',
        ], [...$heading, 'Students' => $students->count()], 'students-'.str_replace(':', '-', $reference), inline: (bool) ($v['inline'] ?? false));
    }

    private function authorizeDepartment(Request $request, int $departmentId): void
    {
        $departments = StudentScope::departmentsFor($this->user($request), app(CurrentInstitution::class)->id());

        if ($departments !== null && ! StudentScope::teachesOnly($this->user($request), app(CurrentInstitution::class)->id()) && ! in_array($departmentId, $departments, true)) {
            throw new BusinessRuleException('This belongs to another department.', 'OUTSIDE_DEPARTMENT', 403);
        }
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
