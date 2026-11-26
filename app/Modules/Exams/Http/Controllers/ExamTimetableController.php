<?php

namespace App\Modules\Exams\Http\Controllers;

use App\Modules\Academics\Models\Course;
use App\Modules\Exams\Authorization\ExamPermissions;
use App\Modules\Exams\Models\ExamCycle;
use App\Modules\Exams\Services\ExamTimetableService;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Programme;
use App\Shared\Documents\DocumentPdf;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generate, check and save an exam cycle's timetable.
 */
class ExamTimetableController extends Controller
{
    private const EDITABLE = ['pending_approval', 'rejected', 'draft', 'registration_open', 'registration_closed'];

    public function __construct(private ExamTimetableService $timetable) {}

    /**
     * What the generator page starts from: the remembered settings of this cycle (or defaults) and the departments.
     */
    public function setup(ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $saved = (array) ($cycle->timetable_settings ?? []);
        $departments = Department::query()->orderBy('name')->get(['id', 'ulid', 'name', 'code']);
        $ulid = $departments->pluck('ulid', 'id');
        $programmes = Programme::query()->where('status', 'active')->orderBy('name')->get(['id', 'ulid', 'name', 'code', 'total_terms']);

        return ApiResponse::data([
            'settings' => $saved === [] ? null : [
                ...$saved,
                'departments' => array_values(array_filter(array_map(fn ($id) => $ulid[$id] ?? null, $saved['departments'] ?? []))),
                'excluded' => Course::query()->whereIn('id', $saved['excluded'] ?? [])->pluck('ulid')->all(),
                'programme_id' => $programmes->firstWhere('id', $saved['programme'] ?? null)?->ulid,
            ],
            'programmes' => $programmes->map(fn (Programme $p) => ['id' => $p->ulid, 'name' => $p->name, 'code' => $p->code, 'semesters' => (int) $p->total_terms])->values(),
            'departments' => $departments->map(fn (Department $d) => ['id' => $d->ulid, 'name' => $d->name, 'code' => $d->code])->values(),
        ]);
    }

    /**
     * A draft (not saved): `from`, `to`, `sessions[] {starts_at, ends_at}`, `gap_days` 0–3, `sundays?`, `keep_existing?`,
     * `departments[]?` (empty = all), `excluded[]?` course ids left out. Remembered for the cycle.
     */
    public function generate(Request $request, ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $v = $request->validate([
            'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'gap_days' => ['required', 'integer', 'min:0', 'max:3'], 'sundays' => ['boolean'], 'keep_existing' => ['boolean'],
            ...$this->sessionRules(), ...$this->scopeRules(),
        ]);

        return ApiResponse::data($this->timetable->draft($cycle, [
            'from' => Carbon::parse($v['from'])->toDateString(), 'to' => Carbon::parse($v['to'])->toDateString(), 'sessions' => $this->sessions($v),
            'gap_days' => (int) $v['gap_days'], 'sundays' => (bool) ($v['sundays'] ?? false), 'keep_existing' => (bool) ($v['keep_existing'] ?? false),
            ...$this->scope($v),
        ]));
    }

    /**
     * Clashes, coverage and capacity of a timetable edited by hand: `rows[] {course_id, date, session}`, `sessions[]`,
     * `gap_days`, `departments[]?`, `excluded[]?`.
     */
    public function check(Request $request, ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $v = $request->validate([...$this->rowRules(), ...$this->sessionRules(), ...$this->scopeRules(), 'gap_days' => ['required', 'integer', 'min:0', 'max:3']]);

        return ApiResponse::data($this->timetable->check($cycle, $this->rows($v), ['sessions' => $this->sessions($v), 'gap_days' => (int) $v['gap_days'], ...$this->scope($v)]));
    }

    /**
     * Save the reviewed timetable as the cycle's exam schedule. `max_marks` for courses not scheduled before.
     */
    public function apply(Request $request, ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);

        if (! in_array($cycle->status, self::EDITABLE, true)) {
            throw new BusinessRuleException('Evaluation has started; change single exams instead.', 'INVALID_STATUS', 409);
        }

        $v = $request->validate([...$this->rowRules(), ...$this->sessionRules(), ...$this->scopeRules(), 'gap_days' => ['required', 'integer', 'min:0', 'max:3'], 'max_marks' => ['nullable', 'numeric', 'min:1', 'max:1000']]);
        $saved = $this->timetable->apply($cycle, $this->rows($v), ['sessions' => $this->sessions($v), 'gap_days' => (int) $v['gap_days'], ...$this->scope($v)], (float) ($v['max_marks'] ?? 100));

        return ApiResponse::data(['saved' => $saved]);
    }

    /**
     * The official timetable of one programme and semester as a PDF: `programme_id`, `semester`, `inline?` (to print).
     */
    public function pdf(Request $request, ExamCycle $cycle, DocumentPdf $pdf): Response
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $v = $request->validate(['programme_id' => ['required', 'string', 'size:26'], 'semester' => ['required', 'integer', 'min:1', 'max:12'], 'inline' => ['boolean']]);
        $programme = Programme::query()->where('ulid', $v['programme_id'])->firstOrFail();
        $t = $this->timetable->official($cycle, $programme, (int) $v['semester']);
        $title = 'Examination timetable';

        return $pdf->download('exam_timetable', $cycle->ulid.':'.$programme->ulid.':'.$v['semester'], $title, $programme->name.' · Semester '.$v['semester'], 'pdf.exam-timetable', ['t' => $t],
            ['Examination' => $cycle->name, 'Programme' => $programme->name, 'Semester' => (int) $v['semester'], 'Subjects' => count($t['rows'])],
            'exam-timetable-'.$programme->code.'-sem-'.$v['semester'], inline: (bool) ($v['inline'] ?? false));
    }

    /**
     * @return array<string, list<string>>
     */
    private function scopeRules(): array
    {
        return [
            'departments' => ['nullable', 'array'], 'departments.*' => ['string', 'size:26'], 'excluded' => ['nullable', 'array'], 'excluded.*' => ['string', 'size:26'],
            'programme_id' => ['nullable', 'string', 'size:26'], 'semester' => ['nullable', 'required_with:programme_id', 'integer', 'min:1', 'max:12'],
        ];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return array{departments: list<int>, excluded: list<int>, programme: int|null, semester: int|null}
     */
    private function scope(array $v): array
    {
        $programme = isset($v['programme_id']) ? (int) Programme::query()->where('ulid', $v['programme_id'])->firstOrFail()->id : null;

        return [
            'programme' => $programme,
            'semester' => $programme === null ? null : (int) $v['semester'],
            'departments' => Department::query()->whereIn('ulid', $v['departments'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'excluded' => Course::query()->whereIn('ulid', $v['excluded'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function sessionRules(): array
    {
        return ['sessions' => ['required', 'array', 'min:1', 'max:4'], 'sessions.*.starts_at' => ['required', 'date_format:H:i'], 'sessions.*.ends_at' => ['required', 'date_format:H:i']];
    }

    /**
     * @return array<string, list<string>>
     */
    private function rowRules(): array
    {
        return ['rows' => ['required', 'array', 'min:1'], 'rows.*.course_id' => ['required', 'string', 'size:26'], 'rows.*.date' => ['required', 'date'], 'rows.*.session' => ['required', 'integer', 'min:0', 'max:3']];
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<array{starts_at: string, ends_at: string}>
     */
    private function sessions(array $v): array
    {
        foreach ($v['sessions'] as $s) {
            if ($s['ends_at'] <= $s['starts_at']) {
                throw new BusinessRuleException('Each session must end after it starts.', 'TIME_INVALID', 422);
            }
        }

        return array_values(array_map(fn (array $s) => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $v['sessions']));
    }

    /**
     * @param  array<string, mixed>  $v
     * @return list<array{course_id: int, date: string, session: int}>
     */
    private function rows(array $v): array
    {
        $ids = Course::query()->whereIn('ulid', array_column($v['rows'], 'course_id'))->pluck('id', 'ulid');

        return array_values(array_map(fn (array $r) => ['course_id' => (int) ($ids[$r['course_id']] ?? 0), 'date' => Carbon::parse($r['date'])->toDateString(), 'session' => (int) $r['session']], $v['rows']));
    }
}
