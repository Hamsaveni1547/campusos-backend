<?php

namespace Tests\Feature\QuestionBank;

use App\Models\User;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\QuestionBank\Models\PaperAccessLog;
use App\Modules\QuestionBank\Models\QuestionPaper;
use App\Modules\QuestionBank\Notifications\PaperSettingNotification;
use App\Modules\QuestionBank\Notifications\PaperSettingUpdateNotification;
use App\Modules\QuestionBank\Services\QuestionBankService;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PaperSettingTest extends TestCase
{
    use RefreshDatabase;

    private function activate(string $email): User
    {
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->forceFill(['password' => Hash::make(UserFactory::PASSWORD), 'status' => UserStatus::Active, 'email_verified_at' => now(), 'must_change_password' => false])->save();

        return $user;
    }

    public function test_request_setters_submit_build_compare_finalise_and_print(): void
    {
        Notification::fake();
        $institution = $this->institution();
        $admin = $this->member($institution, ['institution_admin']);
        $examiner = $this->member($institution, ['examiner']);
        $department = $this->api('POST', 'departments', $admin, ['code' => 'CSE', 'name' => 'Computer Science'])->json('data');
        $course = $this->api('POST', 'courses', $admin, ['department_id' => $department['id'], 'code' => '21CS51', 'title' => 'DBMS', 'type' => 'theory', 'credits' => 4])->json('data.id');
        $blueprint = $this->api('POST', 'courses/'.$course.'/paper-blueprints', $admin, ['name' => 'IA paper', 'duration_minutes' => 90, 'avoid_recent_papers' => 0, 'sections' => [
            ['name' => 'Part A', 'type' => 'short', 'marks' => 2, 'count' => 2], ['name' => 'Part B', 'type' => 'long', 'marks' => 10, 'count' => 1],
        ]])->assertCreated()->json('data.id');

        $employees = [];
        foreach (['asha', 'bala', 'chetan'] as $name) {
            $employees[$name] = $this->api('POST', 'employees', $admin, ['name' => 'Dr. '.ucfirst($name), 'email' => "{$name}@example.edu", 'staff_type' => 'teaching', 'employment_type' => 'permanent', 'joined_on' => '2020-06-01', 'send_invite' => false])->json('data.id');
        }
        [$asha, $bala, $chetan] = [$this->activate('asha@example.edu'), $this->activate('bala@example.edu'), $this->activate('chetan@example.edu')];

        $this->api('POST', 'paper-requests', $asha, ['course_id' => $course])->assertForbidden();
        $this->api('POST', 'paper-requests', $admin, ['course_id' => $course, 'blueprint_id' => $blueprint, 'title' => 'IA2 paper', 'deadline' => now()->addWeek()->toDateString(), 'min_submissions' => 3, 'setter_ids' => [$employees['asha'], $employees['bala']]])
            ->assertStatus(422)->assertJsonPath('code', 'TOO_FEW_SETTERS');
        $ask = ['course_id' => $course, 'blueprint_id' => $blueprint, 'title' => 'IA2 paper', 'deadline' => now()->addWeek()->toDateString(), 'min_submissions' => 2, 'margin' => 2, 'setter_ids' => [$employees['asha'], $employees['bala']]];
        $this->api('POST', 'paper-requests', $admin, $ask)->assertStatus(422)->assertJsonPath('code', 'EXAM_REQUIRED');
        $test = ['exam_title' => 'Second Internal Assessment Test', 'exam_date' => now()->addDays(10)->toDateString(), 'starts_at' => '10:00', 'ends_at' => '11:30'];
        $request = $this->api('POST', 'paper-requests', $admin, [...$ask, ...$test])
            ->assertCreated()->assertJsonCount(2, 'data.setters')->assertJsonPath('data.exam.title', 'Second Internal Assessment Test')->assertJsonPath('data.exam.starts_at', '10:00')
            ->assertJsonPath('data.margin', 2)->assertJsonPath('data.demand.needed', 6)->json('data.id');
        $this->api('POST', 'paper-requests/'.$request.'/remind', $admin)->assertOk()->assertJsonPath('data.reminded', 2);
        Notification::assertSentTo($asha, PaperSettingUpdateNotification::class);
        Notification::assertSentTo([$asha, $bala], PaperSettingNotification::class);
        Notification::assertNotSentTo($chetan, PaperSettingNotification::class);

        $this->api('GET', 'paper-requests', $asha)->assertOk()->assertJsonPath('data.invitations.0.my_status', 'invited')->assertJsonCount(0, 'data.requests');
        $this->api('GET', 'paper-requests/'.$request.'/mine', $chetan)->assertForbidden();

        // Each setter is asked for the paper's places × 2: four 2-mark short questions and two 10-mark long ones.
        $demand = $this->api('GET', 'paper-requests/'.$request.'/mine', $asha)->assertOk()->assertJsonPath('data.demand.have', 0)->json('data.demand.rows');
        $this->assertSame([[2.0, 'short', 4], [10.0, 'long', 2]], collect($demand)->map(fn ($r) => [(float) $r['marks'], $r['type'], $r['needed']])->sortBy(0)->values()->all());

        // Each setter adds 3 short and 1 long question with weightage; coverage shows when the blueprint is met.
        foreach (['asha' => $asha, 'bala' => $bala] as $name => $setter) {
            foreach (range(1, 3) as $n) {
                $this->api('POST', 'paper-requests/'.$request.'/mine/questions', $setter, ['unit' => $n, 'type' => 'short', 'marks' => 2, 'co_code' => 'CO'.$n, 'bloom_level' => 'remember', 'difficulty' => 'easy', 'weightage' => $n, 'text' => "{$name}: define term {$n}.", 'answer' => "Term {$n} is…"])->assertOk();
            }
            $mine = $this->api('POST', 'paper-requests/'.$request.'/mine/questions', $setter, ['unit' => 4, 'type' => 'long', 'marks' => 10, 'difficulty' => 'medium', 'text' => "{$name}: design a schema for a library."])->assertOk()
                ->assertJsonPath('data.my_status', 'in_progress')->assertJsonPath('data.coverage.ready', true)->assertJsonPath('data.coverage.marks', 16)->json('data');
            if ($name === 'asha') {
                $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'generate'])->assertStatus(422)->assertJsonPath('code', 'WAITING_FOR_SETTERS');
            }
            $this->api('POST', 'paper-requests/'.$request.'/mine/submit', $setter)->assertOk()->assertJsonPath('data.my_status', 'submitted');
        }
        $this->api('POST', 'paper-requests/'.$request.'/mine/questions', $asha, ['unit' => 1, 'type' => 'short', 'marks' => 2, 'difficulty' => 'easy', 'text' => 'Late question'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_SUBMITTED');
        Notification::assertSentTo($admin, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'Dr. Bala submitted') && str_contains($n->values['message'], '2 of 2'));

        // Setter questions stay out of the open bank until the paper is final.
        $this->api('GET', 'courses/'.$course.'/questions', $admin)->assertOk()->assertJsonCount(0, 'data');

        $board = $this->api('GET', 'paper-requests/'.$request, $admin)->assertOk()->assertJsonPath('data.pool.sections.0.available', 6)->assertJsonPath('data.setters.0.status', 'submitted')
            ->assertJsonPath('data.setters.0.demand', ['needed' => 6, 'have' => 4, 'complete' => false]);

        $papers = $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'generate', 'count' => 2])->assertCreated()->assertJsonCount(2, 'data.papers')->json('data.papers');
        $this->assertSame(14.0, (float) $papers[0]['stats']['marks']);
        $this->assertSame('generated', $papers[0]['origin']);

        $pool = collect($this->api('GET', 'paper-requests/'.$request.'/pool', $admin)->assertOk()->assertJsonCount(8, 'data')->json('data'));
        $short = $pool->where('type', 'short')->pluck('id')->values();
        $long = $pool->where('type', 'long')->pluck('id')->values();
        $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'manual', 'sections' => [[$short[0]], [$long[0]]]])->assertStatus(422)->assertJsonPath('code', 'SECTION_COUNT');
        $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'manual', 'sections' => [[$short[0], $long[1]], [$long[0]]]])->assertStatus(422)->assertJsonPath('code', 'QUESTION_MISMATCH');
        $all = $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'manual', 'sections' => [[$short[0], $short[1]], [$long[0]]]])->assertCreated()->json('data.papers');
        $this->assertSame(['generated', 'generated', 'manual'], array_column($all, 'origin'));

        $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'variants', 'base_paper_id' => $papers[0]['id'], 'count' => 1])->assertCreated()->assertJsonCount(4, 'data.papers');
        $preview = $this->api('GET', 'paper-requests/'.$request.'/papers/'.$papers[0]['id'], $admin)->assertOk()->json('data.sections');
        $this->assertCount(2, $preview[0]['questions']);
        $this->assertNotNull($preview[0]['questions'][0]['answer']);
        $this->api('GET', 'paper-requests/'.$request.'/papers/'.$papers[0]['id'], $admin)->assertJsonPath('data.layout.header.exam', 'Second Internal Assessment Test')
            ->assertJsonPath('data.layout.header.max_marks', 14)->assertJsonPath('data.layout.sections.1.rows.0.number', '3')->assertJsonPath('data.layout.columns.co', true);

        // Composer: place one question by hand and lock it, auto-fill the rest; a sample keeps the locked place.
        $view = $this->api('GET', 'paper-requests/'.$request.'/composer', $admin)->assertOk()->assertJsonPath('data.paper', null)->assertJsonPath('data.source', 'pool')->assertJsonCount(3, 'data.places')->json('data');
        $keys = array_column($view['places'], 'key');
        $first = collect($view['questions'])->first(fn (array $q) => in_array($keys[0], $q['fits'], true));
        $compose = 'paper-requests/'.$request.'/compose';
        $this->api('POST', $compose, $admin, ['placements' => [$keys[0] => $long[0]]])->assertStatus(422)->assertJsonPath('code', 'QUESTION_MISMATCH');
        $draft = $this->api('POST', $compose, $admin, ['placements' => [$keys[0] => $first['id']], 'locked' => [$keys[0]]])->assertCreated()
            ->assertJsonPath('data.paper.empty', [$keys[1], $keys[2]])->json('data.paper.id');
        $this->api('POST', 'paper-requests/'.$request.'/finalise', $admin, ['paper_id' => $draft])->assertStatus(422)->assertJsonPath('code', 'PAPER_INCOMPLETE');
        $filled = $this->api('POST', $compose, $admin, ['paper_id' => $draft, 'fill' => true])->assertOk()->assertJsonPath('data.paper.empty', [])->assertJsonPath('data.short', [])->json('data.places');
        $this->assertSame([$first['id'], true], [$filled[0]['question'], $filled[0]['locked']]);
        $sample = collect($this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'variants', 'base_paper_id' => $draft, 'count' => 1])->assertCreated()->json('data.papers'))->last();
        $places = $this->api('GET', 'paper-requests/'.$request.'/composer?paper='.$sample['id'], $admin)->assertOk()->json('data.places');
        $this->assertSame($first['id'], $places[0]['question'], 'the locked place is kept');
        $this->assertNotSame($filled[2]['question'], $places[2]['question'], 'other places get a different question');
        $this->api('GET', 'paper-requests/'.$request.'/composer?source=bank', $admin)->assertOk()->assertJsonPath('data.source', 'bank')->assertJsonCount(0, 'data.questions');

        // Choose the final paper: other candidates go, its questions join the bank, and it goes for review.
        $this->api('POST', 'paper-requests/'.$request.'/finalise', $admin, ['paper_id' => $papers[0]['id']])->assertOk()
            ->assertJsonPath('data.status', 'finalised')->assertJsonCount(1, 'data.papers')->assertJsonPath('data.papers.0.final', true)->assertJsonPath('data.papers.0.status', 'submitted');
        $final = QuestionPaper::query()->where('ulid', $papers[0]['id'])->firstOrFail();
        $this->assertSame(['Second Internal Assessment Test', '10:00'], [$final->exam_title, substr((string) $final->starts_at, 0, 5)], 'the paper carries its exam, so the release window works');
        $this->assertSame(now()->addDays(10)->setTime(9, 30)->format('Y-m-d H:i'), app(QuestionBankService::class)->window($final)[0]?->format('Y-m-d H:i'));
        $this->api('GET', 'courses/'.$course.'/questions', $admin)->assertOk()->assertJsonCount(3, 'data');
        $this->api('POST', 'paper-requests/'.$request.'/build', $admin, ['mode' => 'generate'])->assertStatus(409);
        Notification::assertSentTo($examiner, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'sent 21CS51 Set') && $n->path === '/question-papers/'.$papers[0]['id']);
        Notification::assertNotSentTo($admin, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'for review'));

        // Printing: the paper and the answer key as PDFs, each logged; a setter cannot print.
        $this->api('GET', 'question-papers/'.$papers[0]['id'].'/pdf', $admin)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->api('GET', 'question-papers/'.$papers[0]['id'].'/answer-key.pdf', $admin)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->api('GET', 'question-papers/'.$papers[0]['id'].'/pdf', $asha)->assertForbidden();
        $this->assertSame(['viewed', 'printed', 'answer_key'], PaperAccessLog::query()->orderBy('id')->pluck('action')->all());
        $this->api('GET', 'question-papers/'.$papers[0]['id'].'/answer-key', $admin)->assertOk()->assertJsonPath('data.layout.answers', true)->assertJsonPath('data.layout.header.set_code', $papers[0]['set_code']);
        $this->api('GET', 'question-papers/'.$papers[0]['id'].'/content', $admin)->assertOk()->assertJsonPath('data.layout.answers', false)->assertJsonPath('data.layout.sections.0.rows.0.answer', null);

        // The exam cell returns it: the HOD is told why, and the request reopens so the paper can be changed.
        $move = fn (string $action, array $body = []) => $this->api('POST', 'question-papers/'.$papers[0]['id'].'/'.$action, $examiner, $body);
        $move('review', ['approve' => false, 'remarks' => 'Q3 repeats last year.'])->assertOk();
        Notification::assertSentTo($admin, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'returned') && str_contains($n->values['message'], 'Q3 repeats last year.') && str_contains((string) $n->path, '/compose?paper='));
        $this->api('GET', 'paper-requests/'.$request, $admin)->assertJsonPath('data.status', 'open')->assertJsonPath('data.papers.0.status', 'draft');

        // Chosen again, approved (HOD told), sealed (HOD told when it opens).
        $this->api('POST', 'paper-requests/'.$request.'/finalise', $admin, ['paper_id' => $papers[0]['id']])->assertOk()->assertJsonPath('data.status', 'finalised');
        $move('review', ['approve' => true])->assertOk();
        Notification::assertSentTo($admin, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'approved by'));
        $move('seal')->assertOk();
        Notification::assertSentTo($admin, PaperSettingUpdateNotification::class, fn ($n) => str_contains($n->values['message'], 'is sealed. It can be opened for printing from'));

    }
}
