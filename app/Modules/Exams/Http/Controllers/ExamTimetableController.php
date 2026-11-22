<?php

namespace App\Modules\Exams\Http\Controllers;

use App\Modules\Academics\Models\Course;
use App\Modules\Exams\Authorization\ExamPermissions;
use App\Modules\Exams\Models\ExamCycle;
use App\Modules\Exams\Services\ExamTimetableService;
use App\Shared\Exceptions\BusinessRuleException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Generate, check and save an exam cycle's timetable.
 */
class ExamTimetableController extends Controller
{
    private const EDITABLE = ['pending_approval', 'rejected', 'draft', 'registration_open', 'registration_closed'];

    public function __construct(private ExamTimetableService $timetable) {}

    /**
     * A draft (not saved): `from`, `to`, `sessions[] {starts_at, ends_at}`, `gap_days` 0–3, `sundays?`, `keep_existing?`.
     */
    public function generate(Request $request, ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $v = $request->validate([
            'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'gap_days' => ['required', 'integer', 'min:0', 'max:3'], 'sundays' => ['boolean'], 'keep_existing' => ['boolean'],
            ...$this->sessionRules(),
        ]);

        return ApiResponse::data($this->timetable->draft($cycle, Carbon::parse($v['from']), Carbon::parse($v['to']), $this->sessions($v), (int) $v['gap_days'], (bool) ($v['sundays'] ?? false), (bool) ($v['keep_existing'] ?? false)));
    }

    /**
     * Clashes in a timetable edited by hand: `rows[] {course_id, date, session}`, `sessions[]`, `gap_days`.
     */
    public function check(Request $request, ExamCycle $cycle): JsonResponse
    {
        Gate::authorize(ExamPermissions::CyclesManage);
        $v = $request->validate([...$this->rowRules(), ...$this->sessionRules(), 'gap_days' => ['required', 'integer', 'min:0', 'max:3']]);

        return ApiResponse::data($this->timetable->check($cycle, $this->rows($v), $this->sessions($v), (int) $v['gap_days']));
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

        $v = $request->validate([...$this->rowRules(), ...$this->sessionRules(), 'gap_days' => ['required', 'integer', 'min:0', 'max:3'], 'max_marks' => ['nullable', 'numeric', 'min:1', 'max:1000']]);
        $saved = $this->timetable->apply($cycle, $this->rows($v), $this->sessions($v), (int) $v['gap_days'], (float) ($v['max_marks'] ?? 100));

        return ApiResponse::data(['saved' => $saved]);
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
