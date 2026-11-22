<?php

namespace App\Modules\Reports\Services;

use App\Models\User;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Admissions\Models\Application;
use App\Modules\Assessment\Models\InternalMarkSheet;
use App\Modules\Attendance\Services\AttendanceService;
use App\Modules\Feedback\Models\Complaint;
use App\Modules\Finance\Services\FinanceService;
use App\Modules\HR\Models\Employee;
use App\Modules\Institution\Models\Term;
use App\Modules\Leave\Models\LeaveApplication;
use App\Modules\Library\Models\LibraryLoan;
use App\Modules\Mentoring\Models\MentorAssignment;
use App\Modules\Mentoring\Models\MentoringMeeting;
use App\Modules\Mentoring\Models\StudentRisk;
use App\Modules\QuestionBank\Models\PaperRequestSetter;
use App\Modules\QuestionBank\Models\QuestionPaper;
use App\Modules\Students\Models\ProfileChangeRequest;
use App\Modules\Students\Models\Student;
use App\Shared\Authorization\DepartmentScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Needs your attention": things waiting on this person right now, from their own records and permissions.
 * Only non-zero items are returned, most urgent first. Also used for the sidebar count badges.
 */
class AttentionList
{
    /** @var list<array{key: string, label: string, count: int, urgent: bool, hint: string|null, link: string}> */
    private array $items = [];

    public function __construct(private AttendanceService $attendance, private FinanceService $finance) {}

    /**
     * @return list<array{key: string, label: string, count: int, urgent: bool, hint: string|null, link: string}>
     */
    public function for(User $user): array
    {
        $this->items = [];
        $this->personal($user);
        $this->approvals($user);

        usort($this->items, fn (array $a, array $b): int => [$b['urgent'], $b['count']] <=> [$a['urgent'], $a['count']]);

        return $this->items;
    }

    private function personal(User $user): void
    {
        $student = Student::query()->where('user_id', $user->id)->first();

        if ($student !== null) {
            $termId = Term::query()->where('is_current', true)->value('id');
            $short = $termId ? collect($this->attendance->studentSummary($student, (int) $termId))->where('standing', 'shortage')->count() : 0;
            $this->add('attendance-shortage', 'Courses short of attendance', $short, true, 'Attend every class to get above 75%', 'my-attendance');

            $overdue = $this->finance->totals($student)['overdue'];
            $this->add('fees-overdue', 'Fees overdue', $overdue > 0 ? 1 : 0, true, '₹'.number_format($overdue, 0).' past the due date', 'my-fees');
        }

        $employee = Employee::query()->where('user_id', $user->id)->first();

        if ($employee !== null && $employee->staff_type->value === 'teaching') {
            $this->add('classes-to-mark', 'Classes to mark attendance', count($this->attendance->pending($employee)), false, 'Last 7 days', 'attendance');

            $mentees = MentorAssignment::query()->current()->where('employee_id', $employee->id)->pluck('student_id');
            $this->add('mentees-at-risk', 'Mentees at high risk', StudentRisk::query()->whereIn('student_id', $mentees)->where('level', 'high')->count(), true, 'Open a mentee for an action plan', 'my-mentees');
            $this->add('meeting-requests', 'Meeting requests from mentees', MentoringMeeting::query()->where('employee_id', $employee->id)->where('status', 'requested')->count(), false, null, 'my-mentees');
        }

        $setting = PaperRequestSetter::query()->with('request')->where('user_id', $user->id)->where('status', '!=', 'submitted')
            ->whereHas('request', fn ($q) => $q->where('status', 'open'))->get();
        $soonest = $setting->min(fn (PaperRequestSetter $s) => $s->request->deadline);
        $this->add('paper-setting', 'Papers to set', $setting->count(), $soonest !== null && $soonest->lte(today()->addDays(2)), $soonest ? 'Next deadline '.$soonest->format('d M') : null, 'paper-setting');

        $this->add('library-overdue', 'Library books overdue', LibraryLoan::query()->where('user_id', $user->id)->whereNull('returned_on')->whereDate('due_on', '<', today())->count(), true, 'Return them to stop fines', 'my-library');
    }

    private function approvals(User $user): void
    {
        if ($user->can('assessment.marks.verify')) {
            $this->add('marks-to-verify', 'Internal marks to verify', $this->scoped(InternalMarkSheet::query()->where('status', 'submitted'), $user, 'assessment.marks.verify', 'class.offering.course')->count(), false, null, 'marks-approvals');
        }

        if ($user->can('leave.approve')) {
            $this->add('leave-to-approve', 'Leave to approve', $this->scoped(LeaveApplication::query()->where('status', 'pending'), $user, 'leave.approve', 'employee')->count(), false, null, 'leave-approvals');
        }

        if ($user->can('academics.registrations.approve')) {
            $this->add('registrations', 'Term registrations to approve', $this->scoped(TermRegistration::query()->where('status', 'submitted'), $user, 'academics.registrations.approve', 'student.programme')->count(), false, null, 'term-registrations');
        }

        if ($user->can('students.changes.approve')) {
            $this->add('student-corrections', 'Student correction requests', $this->scoped(ProfileChangeRequest::query()->where('status', 'pending'), $user, 'students.changes.approve', 'student.programme')->count(), false, null, 'student-corrections');
        }

        if ($user->can('feedback.complaints.handle')) {
            $open = Complaint::query()->whereIn('status', ['open', 'in_progress'])->get();
            $late = $open->filter(fn (Complaint $c) => $c->isOverdue())->count();
            $this->add('complaints', 'Open complaints', $open->count(), $late > 0, $late > 0 ? "{$late} past the deadline" : null, 'complaints');
        }

        if ($user->can('admissions.applications.verify')) {
            $this->add('applications', 'Applications to verify', Application::query()->where('status', 'submitted')->count(), false, null, 'applications');
        }

        if ($user->can('qbank.papers.review')) {
            $this->add('papers-to-review', 'Question papers to review', $this->scoped(QuestionPaper::query()->where('status', 'submitted'), $user, 'qbank.papers.review', 'course')->count(), false, null, 'question-papers');
        }

        if ($user->can('mentoring.reports.view')) {
            $this->add('students-at-risk', 'Students at high risk', $this->scoped(StudentRisk::query()->where('level', 'high'), $user, 'mentoring.reports.view', 'student.programme')->count(), false, 'See the at-risk list', 'at-risk');
        }
    }

    /**
     * Limit a count to the departments the user acts for with this permission (an HOD sees their own department).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $path  relation path to a model with department_id
     * @return Builder<TModel>
     */
    private function scoped(Builder $query, User $user, string $permission, string $path): Builder
    {
        $departments = DepartmentScope::for($user, $permission);

        return $departments === null ? $query : $query->whereHas($path, fn (Builder $q) => $q->whereIn('department_id', $departments));
    }

    private function add(string $key, string $label, int $count, bool $urgent, ?string $hint, string $link): void
    {
        if ($count > 0) {
            $this->items[] = compact('key', 'label', 'count', 'urgent', 'hint', 'link');
        }
    }
}
