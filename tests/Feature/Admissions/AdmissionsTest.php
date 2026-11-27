<?php

namespace Tests\Feature\Admissions;

use App\Models\User;
use App\Modules\Admissions\Models\AdmissionSeat;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Notifications\ApplicationStatusNotification;
use App\Modules\Institution\Models\Institution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AdmissionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * An open cycle with two seat rows (CET: 2 seats, min 60%; Management: 1 seat).
     *
     * @return array{institution: Institution, admin: User, cycle: array<string, mixed>, cet: string, management: string}
     */
    private function openCycle(): array
    {
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);

        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $programme = $this->api('POST', 'programmes', $admin, ['department_id' => $department['id'], 'code' => 'BE-CSE', 'name' => 'B.E. Computer Science', 'level' => 'ug', 'duration_years' => 4])->json('data');
        $year = $this->api('POST', 'academic-years', $admin, ['name' => '2026-27', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(11)->toDateString()])->json('data');

        $cycle = $this->api('POST', 'admission-cycles', $admin, [
            'academic_year_id' => $year['id'], 'name' => 'B.E. 2026', 'opens_on' => now()->subDay()->toDateString(), 'closes_on' => now()->addMonth()->toDateString(),
            'offer_valid_days' => 5, 'required_documents' => ['marks_card'],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');

        $this->api('POST', 'admission-cycles/'.$cycle['id'].'/open', $admin)->assertStatus(422)->assertJsonPath('code', 'NO_SEATS');

        $cet = $this->api('POST', 'admission-cycles/'.$cycle['id'].'/seats', $admin, ['programme_id' => $programme['id'], 'quota' => 'cet', 'total' => 2, 'min_percentage' => 60, 'admission_fee' => 85000])
            ->assertCreated()->assertJsonPath('data.available', 2)->json('data.id');
        $management = $this->api('POST', 'admission-cycles/'.$cycle['id'].'/seats', $admin, ['programme_id' => $programme['id'], 'quota' => 'management', 'total' => 1])
            ->assertCreated()->assertJsonPath('data.needs_approval', true)->json('data.id');
        $this->api('POST', 'admission-cycles/'.$cycle['id'].'/seats', $admin, ['programme_id' => $programme['id'], 'quota' => 'cet', 'total' => 5])
            ->assertStatus(409)->assertJsonPath('code', 'SEAT_ROW_EXISTS');

        $this->api('POST', 'admission-cycles/'.$cycle['id'].'/open', $admin)->assertOk()->assertJsonPath('data.is_accepting', true);

        return ['institution' => $institution, 'admin' => $admin, 'cycle' => $cycle, 'cet' => $cet, 'management' => $management];
    }

    /**
     * Applicant fills the form, uploads the marks card and submits.
     */
    private function submittedApplication(User $applicant, string $seat, float $percentage = 82.5): string
    {
        $id = $this->api('POST', 'me/applications', $applicant, [
            'seat_id' => $seat,
            'category' => 'GM',
            'personal' => ['full_name' => $applicant->name, 'date_of_birth' => '2008-05-14', 'gender' => 'female'],
            'academic' => ['board' => 'Karnataka PUC', 'percentage' => $percentage, 'year_of_passing' => 2026],
            'entrance' => ['exam' => 'KCET', 'rank' => 4512],
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertStatus(422)->assertJsonPath('code', 'DOCUMENTS_MISSING');

        $fileId = $this->api('POST', 'files', $applicant, ['file' => UploadedFile::fake()->create('marks.pdf', 80, 'application/pdf'), 'purpose' => 'document'])->assertCreated()->json('data.id');
        $this->api('POST', 'me/applications/'.$id.'/documents', $applicant, ['document_type' => 'marks_card', 'file_id' => $fileId])->assertOk();

        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.can_edit', false);

        return $id;
    }

    private function verifyAll(User $staff, string $application): void
    {
        $document = $this->api('GET', 'applications/'.$application, $staff)->json('data.documents.0.id');
        $this->api('POST', 'applications/'.$application.'/documents/'.$document.'/review', $staff, ['verified' => true])->assertOk();
    }

    public function test_previous_qualifications_are_configured_entered_and_their_marks_cards_required(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'cycle' => $cycle, 'cet' => $cet] = $this->openCycle();
        $all = ['board', 'institution', 'register_number', 'year_of_passing', 'score'];
        $this->api('PUT', 'admission-cycles/'.$cycle['id'], $admin, ['qualifications' => [['level' => 'puc', 'required' => true, 'fields' => $all], ['level' => 'sslc', 'required' => true, 'fields' => $all], ['level' => 'degree', 'required' => false, 'fields' => ['board']]]])
            ->assertOk()
            ->assertJsonPath('data.qualifications.0.level', 'sslc')->assertJsonPath('data.qualifications.0.document_label', 'SSLC marks card')
            ->assertJsonPath('data.required_documents', ['sslc_marks_card', 'puc_marks_card', 'marks_card'])
            ->assertJsonPath('data.other_documents', ['marks_card']);
        $this->api('PUT', 'admission-cycles/'.$cycle['id'], $admin, ['qualifications' => [['level' => 'phd', 'required' => true, 'fields' => []]]])->assertUnprocessable();

        $applicant = $this->member($institution, ['applicant']);
        $sslc = ['board' => 'KSEEB', 'institution' => 'Sri Vidya High School', 'register_number' => '2019 12345', 'year_of_passing' => 2022, 'score_type' => 'percentage', 'score' => '91.2'];
        $id = $this->api('POST', 'me/applications', $applicant, [
            'seat_id' => $cet, 'category' => 'GM', 'personal' => ['full_name' => $applicant->name, 'date_of_birth' => '2008-05-14', 'gender' => 'female'],
            'academic' => ['education' => ['sslc' => $sslc, 'puc' => ['board' => 'Karnataka PUC', 'year_of_passing' => 2024, 'score_type' => 'percentage', 'score' => '84.5']]],
        ])->assertCreated()->assertJsonPath('data.qualifying_percentage', 84.5)->assertJsonPath('data.qualifications.1.label', 'PUC / 12th')->json('data.id');

        // PUC is missing its school and register number; the optional degree is not asked for.
        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertStatus(422)->assertJsonPath('code', 'APPLICATION_INCOMPLETE')
            ->assertJsonPath('message', 'Complete your previous education details: PUC / 12th: school / college, register number.');

        $puc = ['board' => 'Karnataka PUC', 'institution' => 'Vidya PU College', 'register_number' => 'PU-778812', 'year_of_passing' => 2024, 'score_type' => 'percentage', 'score' => '84.5'];
        $this->api('PUT', 'me/applications/'.$id, $applicant, ['academic' => ['education' => ['sslc' => $sslc, 'puc' => $puc]]])->assertOk();
        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertStatus(422)->assertJsonPath('code', 'DOCUMENTS_MISSING')->assertJsonPath('context.missing', ['sslc_marks_card', 'puc_marks_card', 'marks_card']);

        foreach (['sslc_marks_card', 'puc_marks_card', 'marks_card'] as $type) {
            $file = $this->api('POST', 'files', $applicant, ['file' => UploadedFile::fake()->create($type.'.pdf', 80, 'application/pdf'), 'purpose' => 'document'])->json('data.id');
            $this->api('POST', 'me/applications/'.$id.'/documents', $applicant, ['document_type' => $type, 'file_id' => $file])->assertOk();
        }
        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.academic.education.puc.register_number', 'PU-778812');
    }

    public function test_full_cet_admission_from_application_to_student(): void
    {
        Notification::fake();
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant']);

        $this->api('GET', 'admissions/cycles/open', $applicant)->assertOk()->assertJsonPath('data.0.seats.0.quota', 'cet');
        $this->api('GET', 'admissions/options', $applicant)->assertOk()->assertJsonPath('data.quotas.0.label', 'CET / Government')->assertJsonPath('data.categories.0.value', 'GM')
            ->assertJsonPath('data.qualification_levels.1.document_label', 'PUC marks card')->assertJsonPath('data.qualification_fields.2.value', 'register_number');

        $id = $this->submittedApplication($applicant, $cet);
        $this->api('PUT', 'me/applications/'.$id, $applicant, ['category' => 'SC'])->assertStatus(409)->assertJsonPath('code', 'APPLICATION_LOCKED');

        $this->api('POST', 'applications/'.$id.'/complete-verification', $admin)->assertStatus(422)->assertJsonPath('code', 'DOCUMENTS_NOT_VERIFIED');
        $this->verifyAll($admin, $id);

        $this->api('POST', 'applications/'.$id.'/complete-verification', $admin)->assertOk()->assertJsonPath('data.status', 'eligible');
        $this->api('POST', 'applications/'.$id.'/offer', $admin)->assertOk()
            ->assertJsonPath('data.status', 'offered')
            ->assertJsonPath('data.seat.filled', 1);

        $this->api('POST', 'applications/'.$id.'/confirm', $admin, ['fee_amount' => 85000, 'fee_reference' => 'RCPT-1'])->assertStatus(409);
        $this->api('POST', 'me/applications/'.$id.'/accept-offer', $applicant)->assertOk()->assertJsonPath('data.status', 'offer_accepted');

        $admitted = $this->api('POST', 'applications/'.$id.'/confirm', $admin, ['fee_amount' => 85000, 'fee_reference' => 'RCPT-1'])->assertOk()
            ->assertJsonPath('data.status', 'admitted')
            ->assertJsonPath('data.fee_reference', 'RCPT-1')
            ->json('data');

        $this->assertStringStartsWith($institution->code.now()->format('y').'BECSE', $admitted['register_no']);
        $this->assertSame(['draft', 'submitted', 'verified', 'eligible', 'offered', 'offer_accepted', 'admitted'], array_column($admitted['history'], 'to'));
        $this->assertTrue($applicant->fresh()->roleAssignments()->whereHas('role', fn ($query) => $query->where('name', 'student'))->exists());

        $this->api('GET', 'me/student', $applicant)->assertOk()
            ->assertJsonPath('data.register_no', $admitted['register_no'])
            ->assertJsonPath('data.application_no', $admitted['application_no'])
            ->assertJsonPath('data.documents.0.status', 'approved');

        Notification::assertSentTo($applicant, ApplicationStatusNotification::class);
    }

    public function test_public_intake_online_fee_turns_the_candidate_into_a_student_and_usn_is_added_later(): void
    {
        Notification::fake();
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();

        $this->getJson('/api/v1/public/'.strtolower($institution->code).'/admissions')->assertOk()
            ->assertJsonPath('data.institution.code', $institution->code)
            ->assertJsonPath('data.cycles.0.name', 'B.E. 2026')
            ->assertJsonPath('data.cycles.0.seats.0.available', 2);
        $this->getJson('/api/v1/public/NOPE/admissions')->assertNotFound();

        $applicant = $this->member($institution, ['applicant']);
        $id = $this->submittedApplication($applicant, $cet);
        $this->api('POST', 'me/applications/'.$id.'/pay', $applicant, ['method' => 'upi', 'outcome' => 'success'])->assertStatus(422)->assertJsonPath('code', 'NOT_PAYABLE');

        $this->verifyAll($admin, $id);
        $this->api('POST', 'applications/'.$id.'/complete-verification', $admin)->assertOk();
        $this->api('POST', 'applications/'.$id.'/offer', $admin)->assertOk();
        $this->api('POST', 'me/applications/'.$id.'/accept-offer', $applicant)->assertOk();

        $this->api('POST', 'me/applications/'.$id.'/pay', $applicant, ['method' => 'upi', 'outcome' => 'failure'])->assertStatus(422)->assertJsonPath('code', 'PAYMENT_FAILED');
        $admitted = $this->api('POST', 'me/applications/'.$id.'/pay', $applicant, ['method' => 'upi', 'outcome' => 'success'])->assertOk()
            ->assertJsonPath('data.status', 'admitted')->json('data');

        $this->assertStringStartsWith('Online SIM', $admitted['fee_reference']);
        $this->assertSame(85000.0, (float) $admitted['fee_amount']);
        $roles = $applicant->fresh()->roleAssignments()->effective()->with('role')->get()->pluck('role.name')->all();
        $this->assertSame(['student'], $roles, 'the candidate role ends at admission');
        Notification::assertSentTo($applicant, ApplicationStatusNotification::class, fn ($n) => str_contains((string) $n->remarks, $admitted['register_no']));

        $this->api('POST', 'students/university-numbers', $admin, ['rows' => [
            ['register_no' => $admitted['register_no'], 'university_no' => '1rv26cs001'],
            ['register_no' => 'NOPE-1', 'university_no' => '1RV26CS002'],
        ]])->assertOk()->assertJsonPath('data.saved', 1)->assertJsonPath('data.problems.0.register_no', 'NOPE-1');

        $this->api('GET', 'me/student', $applicant)->assertOk()->assertJsonPath('data.university_no', '1RV26CS001');
        $this->api('GET', 'students?filter[search]=1RV26CS001', $admin)->assertOk()->assertJsonPath('data.0.register_no', $admitted['register_no']);
    }

    public function test_seats_never_go_over_the_matrix_and_withdrawal_frees_a_seat(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $ids = [];

        foreach (range(1, 3) as $n) {
            $applicant = $this->member($institution, ['applicant'], ['email' => "applicant{$n}@example.edu"]);
            $id = $this->submittedApplication($applicant, $cet);
            $this->verifyAll($admin, $id);
            $this->api('POST', 'applications/'.$id.'/complete-verification', $admin)->assertOk();
            $ids[] = [$applicant, $id];
        }

        $this->api('POST', 'applications/'.$ids[0][1].'/offer', $admin)->assertOk();
        $this->api('POST', 'applications/'.$ids[1][1].'/offer', $admin)->assertOk();
        $this->api('POST', 'applications/'.$ids[2][1].'/offer', $admin)->assertStatus(409)->assertJsonPath('code', 'NO_SEATS_LEFT');

        $this->api('POST', 'me/applications/'.$ids[0][1].'/withdraw', $ids[0][0], ['reason' => 'Joined elsewhere'])->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->assertSame(1, AdmissionSeat::query()->where('ulid', $cet)->value('filled'));

        $this->api('POST', 'applications/'.$ids[2][1].'/offer', $admin)->assertOk();
    }

    public function test_ai_reads_a_marks_card_and_flags_what_differs_from_the_form(): void
    {
        config(['ai.provider' => 'gemini', 'ai.fallback' => 'none', 'ai.providers.gemini.key' => 'g']);
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant'], ['name' => 'Ananya Rao']);
        $id = $this->submittedApplication($applicant, $cet);
        $document = $this->api('GET', 'applications/'.$id, $admin)->json('data.documents.0.id');

        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'kind' => 'puc_marks_card', 'confidence' => 0.93, 'legible' => true, 'name' => 'RAO ANANYA', 'date_of_birth' => '2008-05-14', 'board' => 'Department of Pre-University Education, Karnataka',
            'year_of_passing' => 2026, 'percentage' => 78.2, 'register_number' => '123456', 'notes' => 'Clear scan.',
        ])]]]]]])]);

        // The click answers at once; the reading runs after the response, then the state is polled.
        $read = 'ai/applications/'.$id.'/documents/'.$document.'/read';
        $this->api('POST', $read, $admin)->assertStatus(202)->assertJsonPath('data.status', 'reading');
        $result = $this->api('GET', $read, $admin)->assertOk()->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result.kind', 'puc_marks_card')->assertJsonPath('data.result.mismatches', 1)->json('data.result.fields');
        $match = collect($result)->pluck('match', 'field')->all();
        $this->assertSame(['name' => true, 'date_of_birth' => true, 'board' => true, 'year_of_passing' => true, 'percentage' => false, 'register_number' => null], $match);

        Http::assertSent(fn (Request $r) => isset($r['contents'][0]['parts'][0]['inline_data']) && $r['contents'][0]['parts'][0]['inline_data']['mime_type'] === 'application/pdf');

        // Read once per file: the second call uses the saved reading.
        $this->api('POST', $read, $admin)->assertOk()->assertJsonPath('data.status', 'done');
        Http::assertSentCount(1);

        // Details corrected after the reading are compared again when it is shown, without reading the document again.
        $application = Application::query()->where('ulid', $id)->firstOrFail();
        $application->forceFill(['academic' => [...$application->academic, 'percentage' => 78.2]])->save();
        $again = $this->api('GET', $read, $admin)->assertOk()->assertJsonPath('data.result.mismatches', 0)->assertJsonMissingPath('data.result.read')->json('data.result.fields');
        $this->assertTrue(collect($again)->firstWhere('field', 'percentage')['match']);
        Http::assertSentCount(1);

        $this->api('POST', 'ai/applications/'.$id.'/documents/'.$document.'/read', $applicant)->assertForbidden();
    }

    public function test_a_busy_ai_never_breaks_the_review_and_is_not_retried_for_a_minute(): void
    {
        config(['ai.provider' => 'gemini', 'ai.fallback' => 'none', 'ai.providers.gemini.key' => 'g']);
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant'], ['name' => 'Ananya Rao']);
        $id = $this->submittedApplication($applicant, $cet);
        $document = $this->api('GET', 'applications/'.$id, $admin)->json('data.documents.0.id');
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);
        $read = 'ai/applications/'.$id.'/documents/'.$document.'/read';

        $this->api('POST', $read, $admin)->assertStatus(202);
        $state = $this->api('GET', $read, $admin)->assertOk()->assertJsonPath('data.status', 'failed')->json('data');
        $this->assertGreaterThan(0, $state['retry_after']);
        $this->assertStringContainsString('try again in', $state['message']);

        // Within the minute: the same failure is returned, the busy AI is not called again.
        $calls = count(Http::recorded());
        $this->api('POST', $read, $admin)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->assertCount($calls, Http::recorded());

        // Reviewing the document still works.
        $this->api('POST', 'applications/'.$id.'/documents/'.$document.'/review', $admin, ['verified' => true])->assertOk();

        $this->travel(61)->seconds();
        $this->api('POST', $read, $admin)->assertStatus(202);
        $this->assertGreaterThan($calls, count(Http::recorded()), 'after the minute it reads again');
    }

    public function test_low_marks_are_ineligible_and_corrections_reopen_the_form(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant']);
        $id = $this->submittedApplication($applicant, $cet, 55);

        $document = $this->api('GET', 'applications/'.$id, $admin)->json('data.documents.0.id');
        $this->api('POST', 'applications/'.$id.'/documents/'.$document.'/review', $admin, ['verified' => false])->assertStatus(422)->assertJsonPath('code', 'REMARKS_REQUIRED');
        $this->api('POST', 'applications/'.$id.'/documents/'.$document.'/review', $admin, ['verified' => false, 'remarks' => 'Blurred scan'])->assertOk()->assertJsonPath('data.documents.0.status', 'rejected');

        $this->api('POST', 'applications/'.$id.'/request-correction', $admin, ['remarks' => 'Upload a clear marks card'])->assertOk()->assertJsonPath('data.status', 'correction_requested');

        $fileId = $this->api('POST', 'files', $applicant, ['file' => UploadedFile::fake()->create('marks2.pdf', 60, 'application/pdf'), 'purpose' => 'document'])->json('data.id');
        $this->api('POST', 'me/applications/'.$id.'/documents', $applicant, ['document_type' => 'marks_card', 'file_id' => $fileId])->assertOk()->assertJsonPath('data.documents.0.status', 'pending');
        $this->api('POST', 'me/applications/'.$id.'/submit', $applicant)->assertOk()->assertJsonPath('data.status', 'submitted');

        $this->verifyAll($admin, $id);
        $this->api('POST', 'applications/'.$id.'/complete-verification', $admin)->assertOk()
            ->assertJsonPath('data.status', 'ineligible')
            ->assertJsonPath('data.remarks', 'Qualifying percentage 55.00 is below the minimum of 60.00.');
    }

    public function test_management_quota_needs_the_heads_approval(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'management' => $management] = $this->openCycle();
        $head = $this->member($institution, ['institution_head']);
        $staff = $this->member($institution, ['admin_staff']);
        $applicant = $this->member($institution, ['applicant']);

        $id = $this->submittedApplication($applicant, $management, 50);
        $this->verifyAll($staff, $id);
        $this->api('POST', 'applications/'.$id.'/complete-verification', $staff)->assertOk()->assertJsonPath('data.status', 'eligible');

        $this->api('POST', 'applications/'.$id.'/offer', $staff)->assertStatus(409)->assertJsonPath('code', 'APPROVAL_REQUIRED');
        $this->api('POST', 'applications/'.$id.'/approve', $staff)->assertForbidden();
        $this->api('POST', 'applications/'.$id.'/approve', $head, ['remarks' => 'Approved by principal'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->api('POST', 'applications/'.$id.'/offer', $staff)->assertOk()->assertJsonPath('data.status', 'offered');
    }

    public function test_unaccepted_offers_expire_and_release_the_seat(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant']);
        $id = $this->submittedApplication($applicant, $cet);
        $this->verifyAll($admin, $id);
        $this->api('POST', 'applications/'.$id.'/complete-verification', $admin);
        $this->api('POST', 'applications/'.$id.'/offer', $admin)->assertOk();

        $this->travel(6)->days();
        $this->artisan('admissions:expire-offers')->assertSuccessful();

        $this->assertSame('expired', Application::query()->where('ulid', $id)->value('status')->value);
        $this->assertSame(0, AdmissionSeat::query()->where('ulid', $cet)->value('filled'));

        $this->travelBack();
        $this->api('POST', 'me/applications/'.$id.'/accept-offer', $applicant)->assertStatus(409)->assertJsonPath('code', 'INVALID_STATUS');
    }

    public function test_access_rules(): void
    {
        ['institution' => $institution, 'admin' => $admin, 'cycle' => $cycle, 'cet' => $cet] = $this->openCycle();
        $applicant = $this->member($institution, ['applicant']);
        $other = $this->member($institution, ['applicant'], ['email' => 'other@example.edu']);
        $faculty = $this->member($institution, ['faculty']);

        $id = $this->submittedApplication($applicant, $cet);

        $this->api('POST', 'me/applications', $applicant, ['seat_id' => $cet])->assertStatus(409)->assertJsonPath('code', 'APPLICATION_EXISTS');
        $this->api('GET', 'me/applications/'.$id, $other)->assertNotFound();
        $this->api('GET', 'applications', $applicant)->assertForbidden();
        $this->api('POST', 'admission-cycles', $faculty, ['name' => 'X'])->assertForbidden();
        $this->api('GET', 'applications', $admin)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->api('GET', 'applications/summary?filter[cycle]='.$cycle['id'], $admin)->assertOk()->assertJsonPath('data.submitted', 1);

        $outsider = $this->member($this->institution(['code' => 'BMS']), ['institution_admin'], ['email' => 'admin@bms.edu']);
        $this->api('GET', 'applications/'.$id, $outsider)->assertNotFound();

        $this->api('DELETE', 'admission-cycles/'.$cycle['id'], $admin)->assertStatus(409)->assertJsonPath('code', 'IN_USE');
        $this->api('POST', 'admission-cycles/'.$cycle['id'].'/close', $admin)->assertOk();
        $this->api('POST', 'me/applications', $other, ['seat_id' => $cet])->assertStatus(409)->assertJsonPath('code', 'CYCLE_CLOSED');
    }
}
