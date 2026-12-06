<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Models\User;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Models\Student;
use App\Modules\Timetable\Authorization\TimetablePermissions as P;
use App\Modules\Timetable\Models\TimeSlot;
use App\Modules\Timetable\Models\Timetable;
use App\Modules\Timetable\Models\TimetableEntry;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Documents\DocumentPdf;
use App\Shared\Exceptions\BusinessRuleException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Printable timetables (A4 landscape PDF), from published timetables only.
 *
 * @tags Timetable
 */
class TimetablePdfController extends Controller
{
    private const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * Timetable PDF. `by`: semester (`programme_id`, `semester`: every section, one page each), section (`section_id`),
     * faculty (`employee_id`) or lab_batch (`lab_batch_id`: the section's classes plus that batch's labs);
     * `term_id?` (default: current term), `inline?`. HODs print their own department's; teachers their own.
     */
    public function pdf(Request $request, DocumentPdf $pdf): Response
    {
        $v = $request->validate([
            'by' => ['required', 'in:semester,section,faculty,lab_batch'],
            'programme_id' => ['required_if:by,semester', 'nullable', 'string', 'size:26'],
            'semester' => ['required_if:by,semester', 'nullable', 'integer', 'min:1', 'max:12'],
            'section_id' => ['required_if:by,section', 'nullable', 'string', 'size:26'],
            'employee_id' => ['required_if:by,faculty', 'nullable', 'string', 'size:26'],
            'lab_batch_id' => ['required_if:by,lab_batch', 'nullable', 'string', 'size:26'],
            'term_id' => ['nullable', 'string', 'size:26'],
            'inline' => ['boolean'],
        ]);
        $user = $this->user($request);
        $term = isset($v['term_id']) ? Term::query()->with('academicYear')->where('ulid', $v['term_id'])->firstOrFail()
            : Term::query()->with('academicYear')->where('is_current', true)->firstOrFail();
        $published = Timetable::query()->with(['section.batch.programme.department', 'template.slots'])->where('term_id', $term->id)->where('status', 'published');

        switch ($v['by']) {
            case 'semester':
                $programme = Programme::query()->with('department')->where('ulid', $v['programme_id'])->firstOrFail();
                $this->authorize($user, $programme->department_id);
                $semester = (int) $v['semester'];
                $sections = Section::query()->whereHas('batch', fn ($q) => $q->where('programme_id', $programme->id))
                    ->get()->filter(fn (Section $s) => $this->semesterOf($s) === $semester)->pluck('id');
                $timetables = $published->whereIn('section_id', $sections)->get()->sortBy('section.name')->values();
                $pages = $timetables->map(fn (Timetable $t) => $this->sectionPage($t, null))->all();
                $reference = 'm:'.$programme->ulid.':'.$semester;
                $issuedTo = $programme->name.' · Semester '.$semester;
                break;
            case 'section':
                $section = Section::query()->where('ulid', $v['section_id'])->firstOrFail();
                $timetable = $published->where('section_id', $section->id)->first();
                $this->authorize($user, $timetable?->section->batch->programme->department_id ?? $section->batch->programme->department_id);
                $pages = $timetable === null ? [] : [$this->sectionPage($timetable, null)];
                $reference = 's:'.$section->ulid;
                $issuedTo = $section->batch->programme->name.' · Section '.$section->name;
                break;
            case 'lab_batch':
                $batch = LabBatch::query()->with('section.batch.programme')->where('ulid', $v['lab_batch_id'])->firstOrFail();
                $timetable = $published->where('section_id', $batch->section_id)->first();
                $this->authorize($user, $batch->section->batch->programme->department_id);
                $pages = $timetable === null ? [] : [$this->sectionPage($timetable, $batch)];
                $reference = 'b:'.$batch->ulid;
                $issuedTo = $batch->section->batch->programme->name.' · Section '.$batch->section->name.' · Batch '.$batch->name;
                break;
            default:
                $employee = Employee::query()->with(['user', 'department'])->where('ulid', $v['employee_id'])->firstOrFail();

                if ($employee->user_id !== $user->id) {
                    $this->authorize($user, $employee->department_id);
                }

                $pages = [$this->facultyPage($employee, $published->pluck('id'), $term)];
                $reference = 'f:'.$employee->ulid;
                $issuedTo = $employee->user->name;
        }

        if ($pages === [] || collect($pages)->every(fn (array $p) => $p['empty'])) {
            throw new BusinessRuleException('There is no published timetable for this yet.', 'NOT_PUBLISHED', 404);
        }

        return $pdf->download('timetable', $reference.':'.$term->ulid, $v['by'] === 'faculty' ? 'Faculty timetable' : ($v['by'] === 'lab_batch' ? 'Lab batch timetable' : 'Class timetable'), $issuedTo, 'pdf.timetable',
            ['pages' => $pages, 'term' => $term],
            ['Timetable' => $issuedTo, 'Term' => $term->name], 'timetable-'.str_replace(':', '-', $reference), inline: (bool) ($v['inline'] ?? false), orientation: 'landscape');
    }

    /**
     * One section's week; with a lab batch, only the periods that batch attends.
     *
     * @return array<string, mixed>
     */
    private function sectionPage(Timetable $timetable, ?LabBatch $batch): array
    {
        $section = $timetable->section;
        $programme = $section->batch->programme;
        $entries = $timetable->entries()->with(['class.offering.course', 'employee.user', 'room', 'labBatch'])
            ->when($batch !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('lab_batch_id')->orWhere('lab_batch_id', $batch->id)))->get();

        return [
            'info' => array_filter([
                'Department' => $programme->department->name, 'Course' => $programme->name, 'Semester' => $this->semesterOf($section),
                'Section' => $section->name, 'Lab batch' => $batch?->name, 'Version' => 'v'.$timetable->version.($timetable->published_at ? ', published '.$timetable->published_at->format('d M Y') : ''),
            ], fn ($value) => $value !== null),
            ...$this->grid($entries, collect([$timetable->template]), fn (TimetableEntry $e) => [
                'code' => $e->class->offering->course->code.($e->labBatch ? ' ('.$e->labBatch->name.')' : ''),
                'lines' => [$e->employee?->user->name, $e->room?->code],
                'lab' => $e->component === 'lab',
            ]),
            'subjects' => $this->subjects($entries),
        ];
    }

    /**
     * A teacher's week across all published timetables of the term.
     *
     * @param  Collection<int, int>  $timetableIds
     * @return array<string, mixed>
     */
    private function facultyPage(Employee $employee, Collection $timetableIds, Term $term): array
    {
        $entries = TimetableEntry::query()->with(['class.offering.course', 'room', 'labBatch', 'timetable.section.batch.programme', 'timetable.template.slots'])
            ->whereIn('timetable_id', $timetableIds)->where('employee_id', $employee->id)->get();

        return [
            'info' => ['Faculty' => $employee->user->name, 'Department' => $employee->department_id === null ? '—' : $employee->department->name, 'Periods a week' => $entries->count()],
            ...$this->grid($entries, $entries->pluck('timetable.template')->unique('id')->values(), fn (TimetableEntry $e) => [
                'code' => $e->class->offering->course->code,
                'lines' => [$e->timetable->section->batch->programme->code.' '.$this->semesterOf($e->timetable->section).$e->timetable->section->name.($e->labBatch ? ' · '.$e->labBatch->name : ''), $e->room?->code],
                'lab' => $e->component === 'lab',
            ]),
            'subjects' => $this->subjects($entries, withTeacher: false),
        ];
    }

    /**
     * Days down, periods across (breaks included); columns are matched by time, so timetables on different period
     * templates line up.
     *
     * @param  Collection<int, TimetableEntry>  $entries
     * @param  Collection<int, mixed>  $templates
     * @param  callable(TimetableEntry): array{code: string, lines: list<string|null>, lab: bool}  $cell
     * @return array{days: array<int, string>, columns: list<array{key: string, label: string, time: string, is_break: bool}>, cells: array<int, array<string, list<array<string, mixed>>>>, empty: bool}
     */
    private function grid(Collection $entries, Collection $templates, callable $cell): array
    {
        $templates = $templates->filter();
        $slots = $templates->flatMap(fn ($t) => $t->slots);
        $key = fn (TimeSlot $s): string => substr($s->starts_at, 0, 5).'-'.substr($s->ends_at, 0, 5);
        $columns = $slots->unique(fn (TimeSlot $s) => $key($s))->sortBy('starts_at')->values()
            ->map(fn (TimeSlot $s) => ['key' => $key($s), 'label' => $s->label, 'time' => substr($s->starts_at, 0, 5).' – '.substr($s->ends_at, 0, 5), 'is_break' => $s->is_break])->all();
        $slotKey = $slots->mapWithKeys(fn (TimeSlot $s) => [$s->id => $key($s)]);
        $days = $templates->flatMap(fn ($t) => (array) $t->working_days)->merge($entries->pluck('day_of_week'))->unique()->sort()->values();
        $cells = [];

        foreach ($entries->sortBy(fn (TimetableEntry $e) => $e->labBatch?->name) as $entry) {
            $cells[$entry->day_of_week][$slotKey[$entry->time_slot_id] ?? ''][] = $cell($entry);
        }

        return ['days' => $days->mapWithKeys(fn (int $d) => [$d => self::DAYS[$d] ?? (string) $d])->all(), 'columns' => $columns, 'cells' => $cells, 'empty' => $entries->isEmpty()];
    }

    /**
     * @param  Collection<int, TimetableEntry>  $entries
     * @return list<array{code: string, title: string, type: string, periods: int, teachers: string}>
     */
    private function subjects(Collection $entries, bool $withTeacher = true): array
    {
        return $entries->groupBy(fn (TimetableEntry $e) => $e->class->offering->course->code)->map(fn (Collection $group, string $code) => [
            'code' => $code, 'title' => $group->first()->class->offering->course->title, 'type' => ucfirst(str_replace('_', ' + ', $group->first()->class->offering->course->type->value)),
            'periods' => $group->whereNull('lab_batch_id')->count() + $group->whereNotNull('lab_batch_id')->groupBy(fn ($e) => $e->day_of_week.':'.$e->time_slot_id)->count(),
            'teachers' => $withTeacher ? $group->map(fn (TimetableEntry $e) => $e->employee?->user->name)->filter()->unique()->implode(', ') : '',
        ])->sortKeys()->values()->all();
    }

    /**
     * The semester most of the section's active students are in.
     */
    private function semesterOf(Section $section): ?int
    {
        static $cache = [];

        return $cache[$section->id] ??= Student::query()->where('section_id', $section->id)->where('status', 'active')
            ->selectRaw('current_term_number, count(*) as total')->groupBy('current_term_number')->orderByDesc('total')->value('current_term_number');
    }

    private function authorize(User $user, ?int $departmentId): void
    {
        if (! $user->can(P::View) && ! $user->can(P::Manage)) {
            abort(403);
        }

        DepartmentScope::authorize($user, [P::View, P::Manage], $departmentId);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
