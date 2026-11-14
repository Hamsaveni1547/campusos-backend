<?php

namespace Database\Seeders\Demo;

use App\Modules\Academics\Models\Course;
use App\Modules\Admissions\Enums\ApplicationStatus;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Modules\AI\Services\TextAnalytics;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\HR\Models\Employee;
use App\Modules\Learning\Models\LearningGoal;
use App\Modules\Learning\Models\QuizAttempt;
use App\Modules\Mentoring\Services\RiskScorer;
use App\Modules\QuestionBank\Models\PaperBlueprint;
use App\Modules\QuestionBank\Models\PaperRequest;
use App\Modules\QuestionBank\Models\PaperRequestSetter;
use App\Modules\QuestionBank\Services\PaperSettingService;
use App\Modules\Students\Models\Student;
use App\Shared\Files\FileStorage;
use Database\Seeders\Support\CampusSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Data for the AI and candidate-journey demos, without calling any AI provider:
 * textbooks per course (learning pathway), university numbers for senior batches,
 * a marks-card image for the submitted applicant (OCR check, one deliberate mismatch),
 * and known sentiment/topic tags for every comment and complaint, spread over recent months (Feedback mood).
 */
class AiDemoSeeder extends CampusSeeder
{
    /** Known tags for the demo comments: text => [sentiment, language, topics]. */
    private const COMMENT_TAGS = [
        'More examples in class please' => ['neutral', 'en', ['teaching examples']],
        'Very clear explanations' => ['positive', 'en', ['teaching clarity']],
        'Pace is a little fast' => ['negative', 'en', ['teaching pace']],
        'Please share notes before class' => ['neutral', 'en', ['class notes']],
        'Lab sessions are very useful' => ['positive', 'en', ['lab sessions']],
        'Good use of real-world cases' => ['positive', 'en', ['teaching examples']],
        'Lab computers are slow and many do not work' => ['negative', 'en', ['lab equipment']],
        'Too many assignments in the same week as IA tests' => ['negative', 'en', ['workload', 'exam schedule']],
        'Projector in the classroom is not clear' => ['negative', 'en', ['classroom facilities']],
        'Doubt clearing sessions before IA would help' => ['neutral', 'en', ['doubt sessions']],
        'ಪಾಠ ತುಂಬಾ ಚೆನ್ನಾಗಿ ಅರ್ಥವಾಗುತ್ತದೆ' => ['positive', 'kn', ['teaching clarity']],
        'ಪಾಠದ ವೇಗ ಸ್ವಲ್ಪ ಜಾಸ್ತಿ ಇದೆ' => ['negative', 'kn', ['teaching pace']],
        'ಲ್ಯಾಬ್‌ನಲ್ಲಿ ಕಂಪ್ಯೂಟರ್‌ಗಳು ಕೆಲಸ ಮಾಡುತ್ತಿಲ್ಲ' => ['negative', 'kn', ['lab equipment']],
        'Explains super, but notes ಬೇಗ ಕೊಡಿ' => ['positive', 'mixed', ['teaching clarity', 'class notes']],
        'ಉದಾಹರಣೆಗಳು ಇನ್ನೂ ಹೆಚ್ಚು ಬೇಕು' => ['neutral', 'kn', ['teaching examples']],
        'Very supportive teacher, ತುಂಬಾ ಧನ್ಯವಾದಗಳು' => ['positive', 'mixed', ['teacher support']],
    ];

    /** Complaint subject => [sentiment, language, topics]. */
    private const COMPLAINT_TAGS = [
        'Drinking water cooler not working on the 2nd floor' => ['negative', 'en', ['drinking water']],
        'Lab manual not available for DS lab' => ['negative', 'en', ['lab equipment', 'study material']],
        'Wi-Fi drops in the library' => ['negative', 'en', ['wi-fi']],
        'IA2 marks not updated' => ['neutral', 'en', ['exam marks']],
        'Request a confidential meeting' => ['neutral', 'en', ['counselling']],
        'ಕ್ಯಾಂಟೀನ್ ಊಟದ ಗುಣಮಟ್ಟ' => ['negative', 'kn', ['canteen food']],
        'Fee receipt not received' => ['negative', 'en', ['fee receipts']],
    ];

    /** Well-known textbooks for the featured courses; others get a generic pair. */
    private const TEXTBOOKS = [
        'Database Management Systems' => ['Fundamentals of Database Systems, Elmasri and Navathe (Pearson)', 'Database System Concepts, Silberschatz, Korth and Sudarshan (McGraw Hill)'],
        'Computer Networks' => ['Computer Networking: A Top-Down Approach, Kurose and Ross (Pearson)', 'Data Communications and Networking, Forouzan (McGraw Hill)'],
        'Operating Systems' => ['Operating System Concepts, Silberschatz, Galvin and Gagne (Wiley)', 'Modern Operating Systems, Tanenbaum (Pearson)'],
        'Data Structures and Applications' => ['Fundamentals of Data Structures in C, Horowitz, Sahni and Anderson-Freed (Universities Press)', 'Data Structures Using C, Reema Thareja (Oxford)'],
        'Machine Learning' => ['Machine Learning, Tom M. Mitchell (McGraw Hill)', 'Hands-On Machine Learning, Aurélien Géron (O\'Reilly)'],
        'Cloud Computing' => ['Cloud Computing: Concepts, Technology and Architecture, Erl (Pearson)', 'Mastering Cloud Computing, Buyya, Vecchiola and Selvi (McGraw Hill)'],
        'Design and Analysis of Algorithms' => ['Introduction to the Design and Analysis of Algorithms, Levitin (Pearson)', 'Introduction to Algorithms, Cormen et al. (MIT Press)'],
        'Theory of Computation' => ['Introduction to Automata Theory, Languages and Computation, Hopcroft, Motwani and Ullman (Pearson)', 'An Introduction to Formal Languages and Automata, Peter Linz (Jones and Bartlett)'],
    ];

    protected function seed(): void
    {
        $this->textbooks();
        $this->universityNumbers();
        $this->marksCard();
        $tagged = $this->tags();
        $this->learning();
        $this->paperSetting();
        app(RiskScorer::class)->refresh(Student::query()->where('status', 'active')->get());

        $this->command?->info("AI demo data seeded: {$tagged} comments and complaints tagged.");
    }

    private function textbooks(): void
    {
        Course::query()->whereNull('textbooks')->each(function (Course $course): void {
            $course->forceFill(['textbooks' => self::TEXTBOOKS[$course->title] ?? [
                $course->title.': Principles and Practice (VTU prescribed text)',
                'A Textbook of '.$course->title.' (reference)',
            ]])->saveQuietly();
        });
    }

    /**
     * Senior batches already have their VTU-style USN, e.g. 1BI24CS007; the newest batch is still waiting for it.
     */
    private function universityNumbers(): void
    {
        $serial = [];

        Student::query()->with('batch', 'programme')->whereNull('university_no')->whereHas('batch', fn ($q) => $q->where('admission_year', '<', 2025))->orderBy('id')
            ->each(function (Student $student) use (&$serial): void {
                $branch = substr((string) preg_replace('/[^A-Z]/', '', (string) preg_replace('/^(BE|MTECH)-/', '', strtoupper($student->programme->code))), 0, 2) ?: 'XX';
                $prefix = '1BI'.str_pad((string) ($student->batch->admission_year % 100), 2, '0', STR_PAD_LEFT).$branch;
                $serial[$prefix] = ($serial[$prefix] ?? 0) + 1;
                $student->forceFill(['university_no' => $prefix.str_pad((string) $serial[$prefix], 3, '0', STR_PAD_LEFT)])->saveQuietly();
            });
    }

    /**
     * The submitted applicant (applicant@) uploads a marks card whose percentage differs from the form (74.60 vs 78.4),
     * so "Read with AI" flags one mismatch.
     */
    private function marksCard(): void
    {
        $application = Application::query()->with('user')->where('status', ApplicationStatus::Submitted)->orderBy('id')->first();

        if ($application === null || ApplicationDocument::query()->where('application_id', $application->id)->exists() || ! function_exists('imagecreatetruecolor')) {
            return;
        }

        $personal = (array) $application->personal;
        $path = tempnam(sys_get_temp_dir(), 'mc').'.png';
        $this->drawMarksCard($path, strtoupper((string) ($personal['full_name'] ?? $application->user->name)), (string) ($personal['date_of_birth'] ?? '2000-01-10'));

        $this->as($application->user, function () use ($application, $path): void {
            $file = app(FileStorage::class)->store(new UploadedFile($path, 'diploma-marks-card.png', 'image/png', null, true), 'document', $this->fresh($application->user));
            ApplicationDocument::query()->create(['application_id' => $application->id, 'document_type' => 'marks_card', 'file_id' => $file->id]);
        });

        @unlink($path);
    }

    private function drawMarksCard(string $path, string $name, string $dob): void
    {
        $img = imagecreatetruecolor(900, 620);
        $white = imagecolorallocate($img, 255, 255, 255);
        $ink = imagecolorallocate($img, 20, 30, 60);
        $line = imagecolorallocate($img, 120, 130, 160);
        imagefill($img, 0, 0, $white);
        imagerectangle($img, 10, 10, 889, 609, $line);
        imagerectangle($img, 14, 14, 885, 605, $line);

        $rows = [
            [5, 30, 'DEPARTMENT OF TECHNICAL EDUCATION, KARNATAKA'],
            [5, 55, 'DIPLOMA IN COMPUTER SCIENCE AND ENGINEERING - STATEMENT OF MARKS'],
            [4, 100, 'NAME OF THE CANDIDATE : '.$name],
            [4, 125, 'DATE OF BIRTH          : '.$dob],
            [4, 150, 'REGISTER NUMBER        : 459CS23014'],
            [4, 175, 'YEAR OF PASSING        : 2026 (MAY/JUNE)'],
            [4, 220, 'SUBJECT                                  MAX     OBTAINED'],
            [4, 245, 'Data Structures with C                   100        78'],
            [4, 270, 'Computer Networks                        100        71'],
            [4, 295, 'Database Management Systems              100        80'],
            [4, 320, 'Operating Systems                        100        69'],
            [4, 345, 'Web Programming                          100        84'],
            [4, 370, 'Software Engineering                     100        72'],
            [4, 395, 'Project Work                             200       150'],
            [4, 420, 'Internship                               200       142'],
            [5, 470, 'GRAND TOTAL : 746 / 1000      PERCENTAGE : 74.60      CLASS : FIRST CLASS'],
            [3, 560, 'This is a sample document generated for the CampusOS demo.'],
        ];

        foreach ($rows as [$font, $y, $text]) {
            imagestring($img, $font, 40, $y, $text, $ink);
        }

        imagepng($img, $path);
        imagedestroy($img);
    }

    /**
     * The demo student has chosen a career track and finished one practice quiz.
     */
    private function learning(): void
    {
        $student = Student::query()->whereHas('user', fn ($q) => $q->where('email', 'student@'.self::DOMAIN))->first();
        $outcome = $student === null ? null : CourseOutcome::query()->whereIn('course_id', DB::table('course_offerings')->join('course_registrations', 'course_registrations.course_offering_id', '=', 'course_offerings.id')
            ->join('term_registrations', 'term_registrations.id', '=', 'course_registrations.term_registration_id')->where('term_registrations.student_id', $student->id)->pluck('course_offerings.course_id'))->orderBy('id')->first();

        if ($student === null || $outcome === null || LearningGoal::query()->where('student_id', $student->id)->exists()) {
            return;
        }

        LearningGoal::query()->create(['institution_id' => $student->institution_id, 'student_id' => $student->id, 'track' => 'software_developer']);
        $questions = collect(range(1, 5))->map(fn (int $n) => ['text' => "Sample practice question {$n} on {$outcome->code}?", 'options' => ['Option A', 'Option B', 'Option C', 'Option D'], 'answer' => $n % 4, 'hint' => 'Revise the unit notes for this outcome.', 'source' => 'ai'])->all();
        $attempt = QuizAttempt::query()->create(['institution_id' => $student->institution_id, 'student_id' => $student->id, 'course_id' => $outcome->course_id, 'co_code' => $outcome->code, 'questions' => $questions, 'total' => 5]);
        $attempt->forceFill(['answers' => [1, 2, 0, 0, 1], 'score' => 3, 'completed_at' => now()->subDays(2)])->save();
    }

    /**
     * A paper-setting request in progress: three CSE setters for DBMS IA2, two have submitted, one is still working.
     */
    private function paperSetting(): void
    {
        $course = Course::query()->with('department')->where('code', 'like', '%CS51')->first();

        if ($course === null || PaperRequest::query()->exists()) {
            return;
        }

        $hod = $this->user('hod.'.strtolower($course->department->code).'@'.self::DOMAIN);
        $setters = Employee::query()->with('user')->where('department_id', $course->department_id)->where('staff_type', 'teaching')->where('user_id', '!=', $hod->id)->orderBy('id')->limit(3)->get()->pluck('user');

        if ($setters->count() < 3) {
            return;
        }

        $service = app(PaperSettingService::class);
        $blueprint = $this->as($hod, fn () => PaperBlueprint::query()->create(['course_id' => $course->id, 'name' => 'IA2 paper (30 marks)', 'duration_minutes' => 75, 'avoid_recent_papers' => 0, 'sections' => [
            ['name' => 'Part A', 'type' => 'short', 'marks' => 2.0, 'count' => 5, 'attempt' => null, 'units' => null, 'bloom_levels' => null, 'difficulty' => null],
            ['name' => 'Part B', 'type' => 'long', 'marks' => 10.0, 'count' => 2, 'attempt' => null, 'units' => null, 'bloom_levels' => null, 'difficulty' => null],
        ]]));
        $request = $this->as($hod, fn () => $service->create($course, $blueprint, ['title' => 'IA2 paper · '.$course->code, 'deadline' => now()->addDays(5)->toDateString(), 'instructions' => 'Cover units 3 to 5; include at least one design question.', 'min_submissions' => 2], $setters, $this->fresh($hod)));

        $topics = ['functional dependency', 'normal forms', 'lossless join', 'transaction', 'serializability', 'two-phase locking', 'deadlock', 'recovery log', 'indexing', 'B+ tree'];

        foreach ($setters->take(2)->values() as $n => $user) {
            $row = PaperRequestSetter::query()->where('paper_request_id', $request->id)->where('user_id', $user->id)->firstOrFail();
            $this->as($user, function () use ($service, $row, $user, $topics, $n): void {
                foreach (array_slice($topics, $n * 4, 6) as $i => $topic) {
                    $service->saveQuestion($row, ['unit' => 3 + $i % 3, 'type' => 'short', 'marks' => 2, 'co_code' => 'CO'.(1 + $i % 3), 'bloom_level' => $i % 2 ? 'understand' : 'remember', 'difficulty' => 'easy', 'weightage' => 1 + ($i + $n) % 5, 'text' => 'Setter '.($n + 1).': explain '.$topic.' briefly.', 'answer' => 'Key points on '.$topic.'.'], $this->fresh($user));
                }
                foreach (['Normalise the given relation up to BCNF, showing each step.', 'Design an ER model for a hospital and map it to tables.', 'Explain conflict serializability with a precedence graph example.'] as $i => $text) {
                    $service->saveQuestion($row, ['unit' => 3 + $i, 'type' => 'long', 'marks' => 10, 'co_code' => 'CO3', 'bloom_level' => 'apply', 'difficulty' => 'medium', 'weightage' => 3 + $i % 3, 'text' => 'Setter '.($n + 1).': '.$text, 'answer' => 'Scheme: steps and final answer (10 marks).'], $this->fresh($user));
                }
                $service->submit($row->refresh());
            });
        }
    }

    private function tags(): int
    {
        $analytics = app(TextAnalytics::class);
        $tagged = 0;

        foreach ($analytics->pending(5000) as $row) {
            $known = $row['source'] === 'survey' ? (self::COMMENT_TAGS[$row['text']] ?? null) : $this->complaintTags($row['text']);

            if ($known === null) {
                continue;
            }

            // Spread over the last four months so the mood trend has a shape; older months were a little gloomier.
            $back = $row['source_id'] % 4;
            $sentiment = $known[0] === 'positive' && $back === 3 && $row['source_id'] % 2 === 0 ? 'neutral' : $known[0];
            $row['written_on'] = now()->subMonths($back)->startOfMonth()->addDays($row['source_id'] % 25)->toDateString();

            $tagged += $analytics->save($row, ['sentiment' => $sentiment, 'language' => $known[1], 'topics' => $known[2]]) ? 1 : 0;
        }

        return $tagged;
    }

    /**
     * @return array{0: string, 1: string, 2: list<string>}|null
     */
    private function complaintTags(string $text): ?array
    {
        foreach (self::COMPLAINT_TAGS as $subject => $tags) {
            if (str_starts_with($text, $subject)) {
                return $tags;
            }
        }

        return null;
    }
}
