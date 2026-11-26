<?php

namespace Tests\Feature\Academics;

use App\Models\User;
use App\Modules\Academics\Enums\CurriculumStatus;
use App\Modules\Academics\Models\Course;
use App\Modules\Academics\Models\Curriculum;
use App\Modules\Assessment\Models\CourseOutcome;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Institution\Models\Programme;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SyllabusUploadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A one-subject syllabus in the college's layout, made as a real PDF.
     */
    private function pdf(): UploadedFile
    {
        $html = '<p>II Semester</p><p>SCHEME Department of: Master of Computer Applications</p>'
            .'<p>Semester - II</p><p>Database Management Systems</p>'
            .'<p>Course Code MMC201 (PCC) CIE Marks 50</p><p>Teaching Hours/Week (L:P:SDA/T) 3:0:0 SEE Marks 50</p>'
            .'<p>Total Hours of Pedagogy 40 hours Theory Total Marks 100</p><p>Credits 03 Exam Hours 03</p>'
            .'<p>Module-1</p><p>Introduction: Purpose of Database System. Entity Relationship Model: Entity types, Attributes and Keys.</p>'
            .'<p>Module-2</p><p>Relational Model: Relational Model Concepts. Relational Algebra: JOIN and DIVISION.</p>'
            .'<p>Text Books:</p><p>Fundamentals of Database Systems, Elmasri and Navathe, Pearson.</p>'
            .'<p>Course outcome (Course Skill Set)</p><p>CO1 Demonstrate the basic concepts of a database management system L2</p><p>CO2 Design entity relationship diagrams for real world problems L3</p>';

        return UploadedFile::fake()->createWithContent('MCA II Sem.pdf', Pdf::loadHTML($html)->output());
    }

    public function test_the_hod_uploads_reviews_and_saves_a_semester_syllabus_and_students_can_read_it(): void
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $department = $this->api('POST', 'departments', $admin, ['code' => 'MCA', 'name' => 'Master of Computer Applications'])->json('data.id');
        $programme = $this->api('POST', 'programmes', $admin, ['department_id' => $department, 'code' => 'MCA', 'name' => 'MCA', 'level' => 'pg', 'duration_years' => 2])->json('data.id');
        // An approved scheme already exists: saving must not change it, but make a new draft version.
        $approved = Curriculum::query()->create(['programme_id' => Programme::query()->where('ulid', $programme)->value('id'), 'regulation' => '2022 Scheme', 'version' => 1]);
        $approved->forceFill(['status' => CurriculumStatus::Approved])->save();

        $file = $this->api('POST', 'files', $admin, ['file' => $this->pdf(), 'purpose' => 'document'])->assertCreated()->json('data.id');
        $id = $this->api('POST', 'syllabus-documents', $admin, ['programme_id' => $programme, 'regulation' => '2022 Scheme', 'semester' => 2, 'file_id' => $file])
            ->assertCreated()->assertJsonPath('data.status', 'parsing')->json('data.id');

        // Parsed after the response: one subject, ready for review.
        $doc = $this->api('GET', 'syllabus-documents/'.$id, $admin)->assertOk()->assertJsonPath('data.status', 'review')->assertJsonPath('data.courses.0.code', 'MMC201')
            ->assertJsonPath('data.courses.0.credits', 3)->assertJsonPath('data.courses.0.existing', null)->json('data');
        $this->assertSame(['CO1', 'CO2'], array_column($doc['courses'][0]['outcomes'], 'code'));

        // The HOD corrects the title, then saves.
        $edited = [...$doc['courses'][0], 'title' => 'Database Management Systems (DBMS)'];
        unset($edited['existing']);
        $this->api('PUT', 'syllabus-documents/'.$id, $admin, ['courses' => [$edited]])->assertOk()->assertJsonPath('data.courses.0.title', 'Database Management Systems (DBMS)');
        $saved = $this->api('POST', 'syllabus-documents/'.$id.'/save', $admin)->assertOk()->assertJsonPath('data.status', 'saved')
            ->assertJsonPath('data.summary.created', 1)->assertJsonPath('data.summary.curriculum.new_version', true)->assertJsonPath('data.summary.curriculum.status', 'draft')->json('data');

        $course = Course::query()->where('code', 'MMC201')->firstOrFail();
        $this->assertSame(['Database Management Systems (DBMS)', 3.0, 3, 0, 0], [$course->title, (float) $course->credits, $course->lecture_hours, $course->practical_hours, $course->tutorial_hours]);
        $this->assertSame([50.0, 50.0, 3.0], [$course->evaluation()['cie'], $course->evaluation()['see'], $course->evaluation()['see_hours']]);
        $this->assertSame(['Module 1: Introduction', 'Module 2: Relational Model'], $course->units()->orderBy('number')->pluck('title')->all());
        $this->assertSame(['understand', 'apply'], CourseOutcome::query()->where('course_id', $course->id)->orderBy('code')->pluck('bloom_level')->all());
        $this->assertSame(CurriculumStatus::Approved, $approved->fresh()->status, 'the approved scheme is untouched');
        $this->assertSame([[$course->id, 2]], Curriculum::query()->where('version', 2)->firstOrFail()->entries()->get()->map(fn ($e) => [$e->course_id, $e->term_number])->all());
        $this->assertSame(2, $saved['curriculum']['version']);

        // A student of the programme reads it; the PDF opens for them.
        $this->api('POST', 'students', $admin, ['name' => 'Asha Rao', 'email' => 'asha@example.edu', 'programme_id' => $programme, 'admission_type' => 'cet', 'admitted_on' => '2026-08-01', 'send_invite' => false])->assertCreated();
        $student = User::query()->where('email', 'asha@example.edu')->firstOrFail();
        $student->forceFill(['password' => Hash::make(UserFactory::PASSWORD), 'status' => UserStatus::Active, 'email_verified_at' => now(), 'must_change_password' => false])->save();
        $this->api('GET', 'me/syllabus', $student)->assertOk()->assertJsonPath('data.0.semester', 2)->assertJsonPath('data.0.courses.0.code', 'MMC201');
        $this->api('GET', 'files/'.$file.'/download-url', $student)->assertOk();
    }
}
