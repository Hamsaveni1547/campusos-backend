<?php

namespace Database\Seeders\Demo;

use App\Models\User;
use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Enums\TeachingComponent;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\CourseOffering;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Academics\Models\CurriculumCourse;
use App\Modules\Academics\Models\FacultyAllocation;
use App\Modules\Academics\Models\LabBatch;
use App\Modules\Academics\Models\LabBatchStudent;
use App\Modules\Academics\Models\OfferingSection;
use App\Modules\Academics\Models\TermRegistration;
use App\Modules\Academics\Services\AcademicsService;
use App\Modules\Academics\Services\RegistrationService;
use App\Modules\Academics\Services\SectionPlanService;
use App\Modules\Academics\Services\WorkloadService;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Designation;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\EmployeeService;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Institution\Models\Batch;
use App\Modules\Institution\Models\Department;
use App\Modules\Institution\Models\Programme;
use App\Modules\Institution\Models\Room;
use App\Modules\Institution\Models\Section;
use App\Modules\Institution\Models\Term;
use App\Modules\Students\Enums\StudentStatus;
use App\Modules\Students\Models\Student;
use App\Modules\Students\Services\StudentService;
use App\Shared\Exceptions\BusinessRuleException;
use Database\Seeders\Support\CampusSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Fuller data for the department-wise timetable workflow, added on top of the demo data. Safe to run again:
 * it only tops up what is missing and never deletes or changes existing records or published timetables.
 *
 * For every department that runs a programme (read from the database): a HOD, enough teachers, classrooms and
 * laboratories; for every programme semester up to the configured count, the configured number of theory and lab
 * subjects in its approved curriculum; for every semester running in the current term, the configured sections,
 * students, lab batches, offerings and teacher allocations (within workload limits; one over-limit allocation per
 * department is allowed with a reason, so the workload alert shows).
 *
 * Run: php artisan db:seed --class=Database\\Seeders\\Demo\\TimetableDemoSeeder
 */
class TimetableDemoSeeder extends CampusSeeder
{
    /** Semesters with subjects, by programme level (ug = engineering, pg = MCA and other PG). */
    public const SEMESTERS = ['ug' => 6, 'pg' => 4];

    /** Subjects per semester. */
    public const THEORY_PER_SEMESTER = 5;

    public const LABS_PER_SEMESTER = 2;

    public const SECTIONS_PER_BATCH = ['ug' => 2, 'pg' => 2];

    public const STUDENTS_PER_SECTION = ['ug' => 60, 'pg' => 45];

    /** Lab batches per section (1–4). */
    public const LAB_BATCHES = ['ug' => 3, 'pg' => 2];

    public const MIN_TEACHERS_PER_DEPARTMENT = 8;

    public const LABS_PER_DEPARTMENT = 3;

    private const THEORY_TITLES = ['Engineering Mathematics', 'Data Structures', 'Computer Organization', 'Operating Systems', 'Database Management Systems', 'Computer Networks', 'Software Engineering', 'Theory of Computation', 'Design and Analysis of Algorithms', 'Object Oriented Programming', 'Web Technologies', 'Cloud Computing', 'Machine Learning', 'Cyber Security', 'Distributed Systems', 'Compiler Design', 'Artificial Intelligence', 'Big Data Analytics', 'Internet of Things', 'Professional Ethics', 'Management Principles', 'Business Statistics', 'Financial Accounting', 'Marketing Management', 'Research Methodology'];

    private const LAB_TITLES = ['Programming Laboratory', 'Data Structures Laboratory', 'Database Laboratory', 'Networks Laboratory', 'Operating Systems Laboratory', 'Web Technologies Laboratory', 'Machine Learning Laboratory', 'Cloud Computing Laboratory', 'Analytics Laboratory', 'Mini Project Laboratory', 'Business Analytics Laboratory', 'Software Testing Laboratory'];

    private const FIRST = ['Aarav', 'Ananya', 'Vihaan', 'Diya', 'Aditya', 'Ishita', 'Rohan', 'Kavya', 'Arjun', 'Sneha', 'Karthik', 'Meera', 'Nikhil', 'Pooja', 'Rahul', 'Shreya', 'Siddharth', 'Tanvi', 'Varun', 'Yashaswini', 'Abhishek', 'Bhoomika', 'Chirag', 'Deepika', 'Gagan', 'Harini', 'Imran', 'Jahnavi', 'Kiran', 'Lavanya', 'Manoj', 'Nithya', 'Pranav', 'Rakshitha', 'Sachin', 'Spoorthi', 'Tejas', 'Usha', 'Vivek', 'Zoya'];

    private const FEMALE = ['Ananya', 'Diya', 'Ishita', 'Kavya', 'Sneha', 'Meera', 'Pooja', 'Shreya', 'Tanvi', 'Yashaswini', 'Bhoomika', 'Deepika', 'Harini', 'Jahnavi', 'Lavanya', 'Nithya', 'Rakshitha', 'Spoorthi', 'Usha', 'Zoya'];

    private const LAST = ['Sharma', 'Rao', 'Gowda', 'Hegde', 'Iyer', 'Kulkarni', 'Nayak', 'Reddy', 'Shetty', 'Bhat', 'Patil', 'Menon', 'Naidu', 'Joshi', 'Prasad', 'Murthy', 'Khan', 'Pai', 'Desai', 'Kamath'];

    private Term $term;

    private User $admin;

    /** @var array<string, int> what was added, for the summary line */
    private array $added = ['hods' => 0, 'teachers' => 0, 'rooms' => 0, 'subjects' => 0, 'sections' => 0, 'students' => 0, 'lab batches' => 0, 'offerings' => 0, 'allocations' => 0, 'registrations' => 0];

    protected function seed(): void
    {
        $this->term = Term::query()->where('is_current', true)->firstOrFail();
        $this->admin = $this->admin();

        $departments = Department::query()->whereHas('programmes')->with('programmes')->orderBy('code')->get();

        foreach ($departments as $department) {
            $hod = $this->hod($department);

            $this->as($hod, function () use ($department): void {
                foreach ($department->programmes as $programme) {
                    $this->subjects($programme);
                }
            });

            $this->as($this->admin, function () use ($department): void {
                foreach ($department->programmes as $programme) {
                    foreach ($this->runningBatches($programme) as [$batch, $semester]) {
                        $this->sections($batch);
                        $this->students($batch, $semester);
                        $this->offerings($programme, $batch, $semester);
                        $this->labBatches($batch);
                    }
                }

                $this->rooms($department);
                $this->allocations($department);
            });
        }

        $this->registrations();

        $this->command?->info('Timetable demo data: '.collect($this->added)->map(fn (int $n, string $what) => "{$n} {$what}")->implode(', ').' added.');
    }

    // ----- departments: head, teachers, rooms ----------------------------------------------------------------------

    /**
     * The department's head; one is appointed from its senior teacher (or a new one) when it has none.
     */
    private function hod(Department $department): User
    {
        $assignment = RoleAssignment::query()->effective()->where('department_id', $department->id)
            ->whereHas('role', fn ($q) => $q->where('name', 'hod'))->with('user')->first();

        if ($assignment !== null) {
            return $assignment->user;
        }

        $employee = Employee::query()->where('department_id', $department->id)->where('staff_type', 'teaching')->where('status', EmployeeStatus::Active)->orderBy('joined_on')->first()
            ?? $this->as($this->admin, fn () => $this->teacher($department, 'Professor', 'hod.'.strtolower($department->code).'@'.self::DOMAIN));
        $this->as($this->admin, fn () => $this->grant($employee->user, 'hod', $department->id));
        $this->added['hods']++;

        return $this->fresh($employee->user);
    }

    private function teacher(Department $department, string $designation = 'Assistant Professor', ?string $email = null): Employee
    {
        $n = Employee::query()->where('department_id', $department->id)->count() + 1;
        $code = strtolower($department->code);

        do {
            $email ??= "faculty{$n}.{$code}@".self::DOMAIN;

            if (! User::query()->where('email', $email)->exists()) {
                break;
            }

            $email = null;
            $n++;
        } while (true);

        $seed = crc32($email);
        $first = self::FIRST[$seed % count(self::FIRST)];
        $title = $designation === 'Professor' ? 'Dr.' : 'Prof.';
        $employee = app(EmployeeService::class)->create(
            ['name' => "{$title} {$first} ".self::LAST[intdiv($seed, 7) % count(self::LAST)], 'email' => $email, 'mobile' => '+9198'.substr((string) $seed, 0, 8)],
            [
                'staff_type' => 'teaching', 'employment_type' => 'permanent', 'department_id' => $department->id,
                'designation_id' => Designation::query()->where('name', $designation)->value('id') ?? Designation::query()->value('id'),
                'joined_on' => Carbon::parse('2015-06-01')->addMonths($seed % 120)->toDateString(), 'gender' => in_array($first, self::FEMALE, true) ? 'female' : 'male',
                'highest_qualification' => $title === 'Dr.' ? 'Ph.D.' : 'M.Tech',
            ],
            $this->admin,
            sendInvite: false,
        );
        $this->activate($employee->user);
        $this->added['teachers']++;

        return $employee;
    }

    /**
     * A classroom for each section running this term and the configured laboratories, in the department.
     */
    private function rooms(Department $department): void
    {
        $sections = Section::query()->whereHas('batch.programme', fn ($q) => $q->where('department_id', $department->id))
            ->whereIn('id', OfferingSection::query()->whereHas('offering', fn ($q) => $q->where('term_id', $this->term->id))->select('section_id'))->count();

        foreach (['classroom' => $sections, 'laboratory' => self::LABS_PER_DEPARTMENT] as $type => $needed) {
            $have = Room::query()->where('department_id', $department->id)->where('type', $type)->count();

            for ($i = $have + 1; $i <= $needed; $i++) {
                $code = $department->code.'-'.($type === 'classroom' ? 'CR' : 'LAB').$i;

                if (Room::query()->where('code', $code)->exists()) {
                    continue;
                }

                Room::query()->create([
                    'department_id' => $department->id, 'code' => $code, 'type' => $type, 'capacity' => $type === 'classroom' ? 66 : 30,
                    'name' => $department->code.' '.($type === 'classroom' ? 'Classroom' : 'Laboratory').' '.$i, 'building' => $department->name.' Block', 'floor' => (string) (1 + $i % 3),
                ]);
                $this->added['rooms']++;
            }
        }
    }

    // ----- subjects ------------------------------------------------------------------------------------------------

    /**
     * Tops each semester's approved curriculum up to the configured theory and lab subjects.
     */
    private function subjects(Programme $programme): void
    {
        $curriculum = Curriculum::query()->where('programme_id', $programme->id)->where('status', CurriculumStatus::Approved)->latest('id')->first();

        if ($curriculum === null) {
            $this->command?->warn("{$programme->code}: no approved curriculum, subjects skipped.");

            return;
        }

        $semesters = min(self::SEMESTERS[$this->level($programme)], $programme->total_terms);

        foreach (range(1, $semesters) as $semester) {
            $entries = CurriculumCourse::query()->with('course')->where('curriculum_id', $curriculum->id)->where('term_number', $semester)->get();
            $theory = $entries->filter(fn (CurriculumCourse $e) => in_array($e->course->type->value, ['theory', 'theory_lab'], true))->count();
            $labs = $entries->filter(fn (CurriculumCourse $e) => $e->course->type->value === 'lab')->count();

            foreach (['theory' => self::THEORY_PER_SEMESTER - $theory, 'lab' => self::LABS_PER_SEMESTER - $labs] as $type => $missing) {
                for ($i = 1; $i <= $missing; $i++) {
                    $course = $this->course($programme, $semester, $type, $i);

                    if (! CurriculumCourse::query()->where('curriculum_id', $curriculum->id)->where('course_id', $course->id)->exists()) {
                        CurriculumCourse::query()->create(['institution_id' => $curriculum->institution_id, 'curriculum_id' => $curriculum->id, 'course_id' => $course->id, 'term_number' => $semester, 'category' => 'core', 'is_elective' => false]);
                    }
                }
            }
        }
    }

    private function course(Programme $programme, int $semester, string $type, int $index): Course
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $programme->code) ?? $programme->code).$semester.($type === 'lab' ? 'L' : 'T').$index;
        $existing = Course::query()->where('code', $code)->first();

        if ($existing !== null) {
            return $existing;
        }

        $titles = $type === 'lab' ? self::LAB_TITLES : self::THEORY_TITLES;
        $title = $titles[($semester * 3 + $index + crc32($programme->code)) % count($titles)];
        $course = Course::query()->create([
            'department_id' => $programme->department_id, 'code' => $code, 'title' => $title.($type === 'lab' ? '' : ' '.$this->roman($semester)), 'type' => $type,
            'credits' => $type === 'lab' ? 1 : 3, 'lecture_hours' => $type === 'lab' ? 0 : 3, 'tutorial_hours' => 0, 'practical_hours' => $type === 'lab' ? 2 : 0,
            'regulation' => '2022 Scheme', 'description' => "{$title} for {$programme->name}, semester {$semester}.",
        ]);

        if ($type !== 'lab') {
            app(AcademicsService::class)->replaceSyllabus($course, collect(range(1, 5))->map(fn (int $u) => [
                'title' => "Unit {$u}: {$title}", 'hours' => 8,
                'topics' => collect(range(1, 3))->map(fn (int $t) => ['title' => "{$title} — topic {$u}.{$t}", 'hours' => $t === 3 ? 2 : 3])->all(),
            ])->all());
        }

        $this->added['subjects']++;

        return $course;
    }

    // ----- batches running this term -----------------------------------------------------------------------------

    /**
     * Batches of the programme in a configured semester this term, with that semester (from the students' records).
     *
     * @return list<array{0: Batch, 1: int}>
     */
    private function runningBatches(Programme $programme): array
    {
        $limit = min(self::SEMESTERS[$this->level($programme)], $programme->total_terms);
        $running = [];

        foreach (Batch::query()->where('programme_id', $programme->id)->orderBy('admission_year')->get() as $batch) {
            $semester = (int) Student::query()->where('batch_id', $batch->id)->where('status', StudentStatus::Active)
                ->selectRaw('current_term_number, count(*) as total')->groupBy('current_term_number')->orderByDesc('total')->value('current_term_number');

            if ($semester >= 1 && $semester <= $limit && $semester % 2 === $this->termParity()) {
                $running[] = [$batch, $semester];
            }
        }

        return $running;
    }

    private function sections(Batch $batch): void
    {
        $have = Section::query()->where('batch_id', $batch->id)->pluck('name')->all();
        $level = $this->level($batch->programme);

        for ($i = 0; count($have) < self::SECTIONS_PER_BATCH[$level]; $i++) {
            $name = chr(ord('A') + $i);

            if (! in_array($name, $have, true)) {
                Section::query()->create(['batch_id' => $batch->id, 'name' => $name, 'capacity' => self::STUDENTS_PER_SECTION[$level]]);
                $have[] = $name;
                $this->added['sections']++;
            }
        }
    }

    private function students(Batch $batch, int $semester): void
    {
        $service = app(StudentService::class);
        $office = $this->user('office@'.self::DOMAIN);
        $programme = $batch->programme;
        $level = $this->level($programme);

        $this->as($office, function () use ($service, $office, $batch, $programme, $level, $semester): void {
            foreach (Section::query()->where('batch_id', $batch->id)->orderBy('name')->get() as $section) {
                $count = Student::query()->where('section_id', $section->id)->count();

                for ($roll = $count + 1; $roll <= self::STUDENTS_PER_SECTION[$level]; $roll++) {
                    $email = strtolower("{$programme->code}.{$batch->admission_year}.{$section->name}.{$roll}").'@students.'.self::DOMAIN;

                    if (User::query()->where('email', $email)->exists()) {
                        continue;
                    }

                    $n = crc32($email);
                    $first = self::FIRST[$n % count(self::FIRST)];
                    $last = self::LAST[intdiv($n, 11) % count(self::LAST)];
                    $student = $service->create(
                        ['name' => "{$first} {$last}", 'email' => $email, 'mobile' => '+919'.str_pad((string) ($n % 999999999), 9, '0', STR_PAD_LEFT)],
                        [
                            'programme_id' => $programme->id, 'batch_id' => $batch->id, 'section_id' => $section->id, 'roll_no' => sprintf('%02d', $roll),
                            'admission_type' => $n % 9 === 0 ? 'management' : 'cet', 'category' => ['GM', 'GM', '2A', '3B', 'SC', 'EWS', 'CAT1', '3A'][$n % 8],
                            'admitted_on' => $batch->admission_year.'-08-0'.(1 + $n % 5), 'current_term_number' => $semester,
                            'date_of_birth' => Carbon::create($batch->admission_year - ($level === 'pg' ? 22 : 18), 1 + $n % 12, 1 + $n % 27)->toDateString(),
                            'gender' => in_array($first, self::FEMALE, true) ? 'female' : 'male', 'nationality' => 'Indian',
                        ],
                        $office,
                        sendInvite: false,
                    );
                    $this->activate($student->user);
                    $this->added['students']++;
                }
            }
        });
    }

    /**
     * The semester's curriculum subjects offered to every section of the batch this term.
     */
    private function offerings(Programme $programme, Batch $batch, int $semester): void
    {
        $academics = app(AcademicsService::class);
        $curriculum = Curriculum::query()->where('programme_id', $programme->id)->where('status', CurriculumStatus::Approved)->latest('id')->first();

        if ($curriculum === null) {
            return;
        }

        $sectionIds = Section::query()->where('batch_id', $batch->id)->pluck('id')->all();

        foreach (CurriculumCourse::query()->with('course')->where('curriculum_id', $curriculum->id)->where('term_number', $semester)->get() as $entry) {
            if (! in_array($entry->course->type->value, ['theory', 'theory_lab', 'lab'], true)) {
                continue;
            }

            $offering = CourseOffering::query()->where('course_id', $entry->course_id)->where('term_id', $this->term->id)->first();

            if ($offering === null) {
                $academics->offer($entry->course, $this->term, $sectionIds, curriculumId: $curriculum->id);
                $this->added['offerings']++;

                continue;
            }

            $current = $offering->sections()->pluck('section_id')->all();

            if (array_diff($sectionIds, $current) !== []) {
                $academics->syncSections($offering, [...$current, ...$sectionIds]);
            }
        }
    }

    /**
     * Lab batches for sections that have none, or whose students are not all in one (unless a published timetable uses them).
     */
    private function labBatches(Batch $batch): void
    {
        $plans = app(SectionPlanService::class);

        foreach (Section::query()->where('batch_id', $batch->id)->get() as $section) {
            $batches = LabBatch::query()->where('section_id', $section->id)->where('term_id', $this->term->id)->pluck('id');
            $unplaced = Student::query()->where('section_id', $section->id)->where('status', StudentStatus::Active)
                ->whereNotIn('id', LabBatchStudent::query()->whereIn('lab_batch_id', $batches)->select('student_id'))->exists();

            if ($batches->isNotEmpty() && ! $unplaced) {
                continue;
            }

            try {
                $made = $plans->distributeLabBatches($section, $this->term, $batches->isEmpty() ? self::LAB_BATCHES[$this->level($batch->programme)] : $batches->count(), null);
                $this->added['lab batches'] += $batches->isEmpty() ? $made->count() : 0;
            } catch (BusinessRuleException $e) {
                $this->command?->warn("{$batch->programme->code} {$batch->admission_year} {$section->name}: ".$e->getMessage());
            }
        }
    }

    // ----- teachers for every class --------------------------------------------------------------------------------

    /**
     * Theory classes get one teacher; lab classes one teacher per lab batch. Teachers are picked by lowest load within
     * their limits; the department gets a new teacher when nobody has room. One over-limit allocation per department
     * is made with a reason so the workload alert can be seen.
     */
    private function allocations(Department $department): void
    {
        $academics = app(AcademicsService::class);
        $classes = OfferingSection::query()->with(['offering.course', 'section', 'allocations'])
            ->whereHas('offering', fn ($q) => $q->where('term_id', $this->term->id)->whereHas('course', fn ($c) => $c->where('department_id', $department->id)->whereIn('type', ['theory', 'theory_lab', 'lab'])))
            ->orderBy('id')->get();

        foreach ($classes as $class) {
            $lab = $class->offering->course->type->value === 'lab';
            $component = $lab ? TeachingComponent::Lab : TeachingComponent::Theory;
            $hours = $lab ? max(2, (int) $class->offering->course->practical_hours) : max(1, (int) $class->offering->course->lecture_hours + (int) $class->offering->course->tutorial_hours);
            if (! $lab) {
                // One teacher per section and subject.
                if ($class->allocations->where('component', '!=', TeachingComponent::Lab)->isEmpty()) {
                    $academics->allocate($class, $this->freeTeacher($department, $hours, []), $component, $hours, $this->admin, null);
                    $this->added['allocations']++;
                }

                continue;
            }

            // Labs: one teacher for each lab batch (or one for the whole section when it has no batches).
            $batches = LabBatch::query()->where('section_id', $class->section_id)->where('term_id', $this->term->id)->orderBy('name')->get();

            foreach ($batches->isEmpty() ? [null] : $batches->all() as $labBatch) {
                $taken = $class->allocations()->where('component', TeachingComponent::Lab)->where('lab_batch_id', $labBatch?->id)->exists();

                if (! $taken) {
                    $teacher = $this->freeTeacher($department, $hours, $class->allocations()->where('component', TeachingComponent::Lab)->pluck('employee_id')->all());
                    $academics->allocate($class, $teacher, $component, $hours, $this->admin, null, $labBatch);
                    $this->added['allocations']++;
                }
            }
        }

        $this->overLimitExample($department, $academics);

        while (Employee::query()->where('department_id', $department->id)->where('staff_type', 'teaching')->where('status', EmployeeStatus::Active)->count() < self::MIN_TEACHERS_PER_DEPARTMENT) {
            $this->teacher($department);
        }
    }

    /**
     * @param  list<int>  $exclude
     */
    private function freeTeacher(Department $department, int $hours, array $exclude): Employee
    {
        $workload = app(WorkloadService::class);
        $teachers = Employee::query()->with('user')->where('department_id', $department->id)->where('staff_type', 'teaching')->where('status', EmployeeStatus::Active)
            ->whereNotIn('id', $exclude)->whereHas('user', fn ($q) => $q->where('email', 'not like', 'principal@%'))->get()
            ->map(fn (Employee $e) => [$e, $workload->check($e, $this->term->id, $hours)])
            ->reject(fn (array $pair) => $pair[1]['over'])
            ->sortBy(fn (array $pair) => $pair[1]['current']);

        return $teachers->first()[0] ?? $this->teacher($department);
    }

    private function overLimitExample(Department $department, AcademicsService $academics): void
    {
        $teacherIds = Employee::query()->where('department_id', $department->id)->pluck('id');

        if (FacultyAllocation::query()->whereIn('employee_id', $teacherIds)->whereNotNull('override_reason')->whereHas('offeringSection.offering', fn ($q) => $q->where('term_id', $this->term->id))->exists()) {
            return;
        }

        $workload = app(WorkloadService::class);
        /** @var Collection<int, Employee> $busiest */
        $busiest = Employee::query()->with('user')->whereIn('id', $teacherIds)->where('staff_type', 'teaching')->where('status', EmployeeStatus::Active)->get()
            ->sortByDesc(fn (Employee $e) => $workload->weeklyLoad($e, $this->term->id));
        $teacher = $busiest->first();
        // A tutorial on a class the teacher already teaches (one teacher per section and subject).
        $class = $teacher === null ? null : OfferingSection::query()->whereHas('offering', fn ($q) => $q->where('term_id', $this->term->id))
            ->whereHas('allocations', fn ($q) => $q->where('employee_id', $teacher->id)->where('component', TeachingComponent::Theory))
            ->whereDoesntHave('allocations', fn ($q) => $q->where('employee_id', $teacher->id)->where('component', TeachingComponent::Tutorial))->first();

        if ($teacher === null || $class === null) {
            return;
        }

        $hours = max(1, $workload->limits($teacher)['weekly'] - $workload->weeklyLoad($teacher, $this->term->id) + 1);

        try {
            $academics->allocate($class, $teacher, TeachingComponent::Tutorial, min($hours, 6), $this->fresh($this->user('principal@'.self::DOMAIN)), 'Covering a vacant post until the new appointment joins');
            $this->added['allocations']++;
        } catch (BusinessRuleException $e) {
            $this->command?->warn("{$department->code}: over-limit example skipped — ".$e->getMessage());
        }
    }

    // ----- term registration ---------------------------------------------------------------------------------------

    private function registrations(): void
    {
        $registrations = app(RegistrationService::class);
        $office = $this->user('office@'.self::DOMAIN);

        Student::query()->with('user')->where('status', StudentStatus::Active)
            ->whereNotIn('id', TermRegistration::query()->where('term_id', $this->term->id)->select('student_id'))
            ->lazyById()->each(function (Student $student) use ($registrations, $office): void {
                try {
                    $registration = $this->as($student->user, fn () => $registrations->register($student, $this->term, []));
                    $this->as($office, fn () => $registrations->decide($registration, true, null, $this->fresh($office)));
                    $this->added['registrations']++;
                } catch (BusinessRuleException) {
                    // nothing offered to the section, or not allowed to register
                }
            });
    }

    // ----- helpers -------------------------------------------------------------------------------------------------

    private function level(Programme $programme): string
    {
        return $programme->level->value === 'ug' ? 'ug' : 'pg';
    }

    private function termParity(): int
    {
        return $this->term->type->value === 'even' ? 0 : 1;
    }

    private function roman(int $n): string
    {
        return ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII'][$n] ?? (string) $n;
    }
}
