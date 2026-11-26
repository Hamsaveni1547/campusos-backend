<?php

namespace App\Modules\Academics\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Authorization\AcademicsPermissions;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\SyllabusDocument;
use App\Modules\Academics\Services\SyllabusImporter;
use App\Modules\Institution\Models\Programme;
use App\Modules\Students\Models\Student;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Files\StoredFile;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * Official syllabus PDFs: upload, parse (background), review, save. Department staff see their department's;
 * students see their programme's (me/syllabus).
 */
class SyllabusDocumentController extends Controller
{
    public function __construct(private SyllabusImporter $importer) {}

    /**
     * Syllabi of the departments the user may see: `filter[programme]`, `filter[semester]`.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::View);
        $departments = DepartmentScope::for($this->user($request), AcademicsPermissions::View);

        $documents = SyllabusDocument::query()->with(['programme', 'department', 'file'])
            ->when($departments !== null, fn ($q) => $q->whereIn('department_id', $departments))
            ->when($request->input('filter.programme'), fn ($q, $id) => $q->whereHas('programme', fn ($q) => $q->where('ulid', $id)))
            ->when($request->input('filter.semester'), fn ($q, $s) => $q->where('semester', (int) $s))
            ->latest('id')->limit(100)->get();

        return ApiResponse::list($documents, fn (SyllabusDocument $d) => $this->summary($d));
    }

    /**
     * Upload: `programme_id`, `regulation` (scheme), `semester`, `file_id` (POST /files, purpose document, a PDF).
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        $v = $request->validate(['programme_id' => ['required', 'string', 'size:26'], 'regulation' => ['required', 'string', 'max:50'], 'semester' => ['required', 'integer', 'min:1', 'max:12'], 'file_id' => ['required', 'string', 'size:26']]);
        $programme = Programme::query()->where('ulid', $v['programme_id'])->firstOrFail();
        abort_unless(DepartmentScope::allows($this->user($request), AcademicsPermissions::CoursesManage, $programme->department_id), 403, 'You can upload syllabi of your own department only.');
        $file = StoredFile::query()->where('ulid', $v['file_id'])->where('uploaded_by', $this->user($request)->id)->whereNull('attachable_id')->firstOrFail();

        return ApiResponse::data($this->present($this->importer->upload($programme, trim($v['regulation']), (int) $v['semester'], $file)), 201);
    }

    public function show(Request $request, SyllabusDocument $syllabusDocument): JsonResponse
    {
        Gate::authorize('view', $syllabusDocument);

        return ApiResponse::data($this->present($syllabusDocument));
    }

    /**
     * Keep the HOD's corrections: `courses[]` in the parser's shape.
     */
    public function update(Request $request, SyllabusDocument $syllabusDocument): JsonResponse
    {
        $this->authorizeManage($request, $syllabusDocument);
        $v = $request->validate(['courses' => ['required', 'array', 'max:40'], 'courses.*.code' => ['nullable', 'string', 'max:20'], 'courses.*.title' => ['required', 'string', 'max:200'], 'courses.*.credits' => ['nullable', 'numeric', 'min:0', 'max:30']]);

        return ApiResponse::data($this->present($this->importer->review($syllabusDocument, $request->input('courses'))));
    }

    /**
     * Save the reviewed subjects into courses and the curriculum.
     */
    public function save(Request $request, SyllabusDocument $syllabusDocument): JsonResponse
    {
        $this->authorizeManage($request, $syllabusDocument);
        $summary = $this->importer->save($syllabusDocument);

        return ApiResponse::data([...$this->present($syllabusDocument->refresh()), 'summary' => $summary]);
    }

    /**
     * The student's programme syllabi (current scheme), newest per semester.
     */
    public function mine(Request $request): JsonResponse
    {
        $student = Student::query()->where('user_id', $this->user($request)->id)->firstOrFail();
        $documents = SyllabusDocument::query()->with(['programme', 'department', 'file'])->where('programme_id', $student->programme_id)->where('status', 'saved')
            ->latest('id')->get()->unique('semester')->sortBy('semester')->values();

        return ApiResponse::list($documents, fn (SyllabusDocument $d) => $this->present($d));
    }

    private function authorizeManage(Request $request, SyllabusDocument $document): void
    {
        Gate::authorize(AcademicsPermissions::CoursesManage);
        abort_unless(DepartmentScope::allows($this->user($request), AcademicsPermissions::CoursesManage, $document->department_id), 403);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SyllabusDocument $d): array
    {
        return [
            'id' => $d->ulid, 'status' => $d->status, 'error' => $d->error, 'semester' => $d->semester, 'regulation' => $d->regulation,
            'programme' => ['id' => $d->programme->ulid, 'name' => $d->programme->name, 'code' => $d->programme->code],
            'department' => ['id' => $d->department->ulid, 'name' => $d->department->name],
            'file' => ['id' => $d->file->ulid, 'name' => $d->file->original_name],
            'subjects' => count((array) ($d->parsed['courses'] ?? [])), 'saved_at' => $d->saved_at?->toIso8601String(), 'created_at' => $d->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SyllabusDocument $d): array
    {
        $d->loadMissing(['programme', 'department', 'file', 'curriculum']);
        $courses = (array) ($d->parsed['courses'] ?? []);
        $existing = Course::query()->whereIn('code', array_filter(array_column($courses, 'code')))->get()->keyBy('code');

        return [
            ...$this->summary($d),
            'curriculum' => $d->curriculum === null ? null : ['id' => $d->curriculum->ulid, 'version' => $d->curriculum->version, 'status' => $d->curriculum->status->value],
            // Each subject with the course it will update (if the code exists), so the review shows what changes.
            'courses' => array_map(fn (array $c) => [...$c, 'existing' => isset($existing[$c['code'] ?? '']) ? [
                'id' => $existing[$c['code']]->ulid, 'title' => $existing[$c['code']]->title, 'credits' => (float) $existing[$c['code']]->credits,
            ] : null], $courses),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
