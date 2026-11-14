<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use App\Modules\AI\Models\TextInsight;
use App\Modules\AI\Prompts\TextTagger;
use App\Modules\Feedback\Authorization\FeedbackPermissions;
use App\Shared\Authorization\DepartmentScope;
use App\Shared\Settings\SettingsRepository;
use App\Shared\Tenancy\CurrentInstitution;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sentiment, language and topic tags for feedback comments and complaints, and the numbers built from them.
 * Tagging runs nightly and on demand; only text not yet tagged is sent.
 */
class TextAnalytics
{
    public function __construct(private AiGateway $ai, private TextTagger $tagger, private CurrentInstitution $institution, private SettingsRepository $settings) {}

    /**
     * Tag up to $max new texts. Returns how many were tagged.
     */
    public function analysePending(?User $user, int $max = 100): int
    {
        $pending = $this->pending($max);
        $done = 0;

        foreach ($pending->chunk(TextTagger::BATCH) as $batch) {
            $texts = $batch->values()->mapWithKeys(fn (array $row, int $i): array => [$i + 1 => $row['text']])->all();
            $items = collect((array) ($this->ai->run('feedback', $user, fn ($m) => $this->tagger->tag($m, $texts))->json['items'] ?? []))->keyBy('id');

            foreach ($batch->values() as $i => $row) {
                $done += $this->save($row, (array) ($items[$i + 1] ?? [])) ? 1 : 0;
            }
        }

        return $done;
    }

    /**
     * Store tags for one pending text (also used by the demo seeder with known tags). False when the tags are unusable.
     *
     * @param  array{source: string, source_id: int, label: string|null, department_id: int|null, employee_id: int|null, written_on: string}  $row
     * @param  array<string, mixed>  $tags  sentiment, language, topics
     */
    public function save(array $row, array $tags): bool
    {
        if (! in_array($tags['sentiment'] ?? null, TextInsight::SENTIMENTS, true)) {
            return false;
        }

        TextInsight::query()->updateOrCreate(['source' => $row['source'], 'source_id' => $row['source_id']], [
            'institution_id' => $this->institution->id(),
            'label' => $row['label'],
            'department_id' => $row['department_id'],
            'employee_id' => $row['employee_id'],
            'sentiment' => $tags['sentiment'],
            'language' => in_array($tags['language'] ?? null, TextInsight::LANGUAGES, true) ? $tags['language'] : 'other',
            'topics' => collect((array) ($tags['topics'] ?? []))->map(fn ($t): string => mb_strtolower(trim((string) $t)))->filter()->unique()->take(3)->values()->all(),
            'written_on' => $row['written_on'],
        ]);

        return true;
    }

    public function pendingCount(): int
    {
        return $this->surveyComments()->count() + $this->complaints()->count();
    }

    /**
     * Texts not tagged yet, oldest first.
     *
     * @return Collection<int, array{source: string, source_id: int, text: string, label: string|null, department_id: int|null, employee_id: int|null, written_on: string}>
     */
    public function pending(int $max): Collection
    {
        $comments = $this->surveyComments()->limit($max)->get([
            'survey_answers.id', 'survey_answers.text', 'surveys.title', 'courses.department_id', 'survey_responses.submitted_on',
            DB::raw('(select min(fa.employee_id) from faculty_allocations fa where fa.offering_section_id = survey_responses.offering_section_id) as employee_id'),
        ])->map(fn ($r): array => ['source' => 'survey', 'source_id' => (int) $r->id, 'text' => (string) $r->text, 'label' => $r->title, 'department_id' => $r->department_id === null ? null : (int) $r->department_id, 'employee_id' => $r->employee_id === null ? null : (int) $r->employee_id, 'written_on' => (string) $r->submitted_on]);

        $complaints = $this->complaints()->limit(max(0, $max - $comments->count()))->get(['complaints.id', 'complaints.subject', 'complaints.description', 'complaint_categories.name', 'complaints.created_at'])
            ->map(fn ($r): array => ['source' => 'complaint', 'source_id' => (int) $r->id, 'text' => $r->subject.'. '.$r->description, 'label' => $r->name, 'department_id' => null, 'employee_id' => null, 'written_on' => substr((string) $r->created_at, 0, 10)]);

        return $comments->concat($complaints)->values();
    }

    private function surveyComments(): Builder
    {
        return DB::table('survey_answers')
            ->join('survey_responses', 'survey_responses.id', '=', 'survey_answers.survey_response_id')
            ->join('surveys', 'surveys.id', '=', 'survey_responses.survey_id')
            ->leftJoin('offering_sections', 'offering_sections.id', '=', 'survey_responses.offering_section_id')
            ->leftJoin('course_offerings', 'course_offerings.id', '=', 'offering_sections.course_offering_id')
            ->leftJoin('courses', 'courses.id', '=', 'course_offerings.course_id')
            ->leftJoin('text_insights', fn ($j) => $j->on('text_insights.source_id', '=', 'survey_answers.id')->where('text_insights.source', 'survey'))
            ->where('surveys.institution_id', $this->institution->id())
            ->whereNotNull('survey_answers.text')->whereRaw("trim(survey_answers.text) <> ''")
            ->whereNull('text_insights.id')
            ->orderBy('survey_answers.id');
    }

    private function complaints(): Builder
    {
        return DB::table('complaints')
            ->join('complaint_categories', 'complaint_categories.id', '=', 'complaints.complaint_category_id')
            ->leftJoin('text_insights', fn ($j) => $j->on('text_insights.source_id', '=', 'complaints.id')->where('text_insights.source', 'complaint'))
            ->where('complaints.institution_id', $this->institution->id())
            ->whereNull('text_insights.id')
            ->orderBy('complaints.id');
    }

    /**
     * Numbers for the insights page. A HOD sees their department's comments only (no complaints).
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, int $months, ?int $departmentId = null): array
    {
        $departments = DepartmentScope::for($user, [FeedbackPermissions::ResultsView], homeDepartment: true);
        $from = now()->startOfMonth()->subMonths($months - 1);

        $rows = TextInsight::query()->where('institution_id', $this->institution->id())->where('written_on', '>=', $from->toDateString())
            ->when($departments !== null, fn ($q) => $q->whereIn('department_id', $departments))
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->get(['source', 'label', 'department_id', 'employee_id', 'sentiment', 'language', 'topics', 'written_on']);

        $mood = fn (Collection $set): array => ['positive' => $set->where('sentiment', 'positive')->count(), 'neutral' => $set->where('sentiment', 'neutral')->count(), 'negative' => $set->where('sentiment', 'negative')->count(), 'total' => $set->count()];
        $names = DB::table('departments')->whereIn('id', $rows->pluck('department_id')->filter()->unique())->pluck('name', 'id');
        $minimum = (int) $this->settings->get('feedback', 'min_responses');
        $teacherRows = $rows->where('source', 'survey')->whereNotNull('employee_id')->groupBy('employee_id')->filter(fn (Collection $set): bool => $set->count() >= $minimum);
        $teachers = DB::table('employees')->join('users', 'users.id', '=', 'employees.user_id')->whereIn('employees.id', $teacherRows->keys())->pluck('users.name', 'employees.id');

        return [
            'months' => $months,
            'pending' => $this->pendingCount(),
            'totals' => $mood($rows),
            'languages' => $rows->countBy('language')->all(),
            'trend' => collect(range($months - 1, 0))->map(function (int $back) use ($rows, $mood): array {
                $month = now()->startOfMonth()->subMonths($back)->format('Y-m');

                return ['month' => $month, ...$mood($rows->filter(fn (TextInsight $r): bool => $r->written_on->format('Y-m') === $month))];
            })->values()->all(),
            'departments' => $rows->whereNotNull('department_id')->groupBy('department_id')->map(fn (Collection $set, $id): array => ['name' => (string) ($names[$id] ?? '—'), ...$mood($set)])->sortByDesc('total')->values()->all(),
            'topics' => $rows->flatMap(fn (TextInsight $r): array => array_map(fn (string $t): array => ['topic' => $t, 'sentiment' => $r->sentiment], $r->topics))
                ->groupBy('topic')->map(fn (Collection $set, string $topic): array => ['topic' => $topic, 'mentions' => $set->count(), 'negative' => $set->where('sentiment', 'negative')->count(), 'positive' => $set->where('sentiment', 'positive')->count()])
                ->sortByDesc('mentions')->take(12)->values()->all(),
            'complaints' => $rows->where('source', 'complaint')->groupBy('label')->map(fn (Collection $set, string $label): array => ['category' => $label, ...$mood($set)])->sortByDesc('total')->values()->all(),
            'teachers' => $teacherRows->map(fn (Collection $set, $id): array => ['name' => (string) ($teachers[$id] ?? '—'), ...$mood($set)])->sortByDesc('total')->values()->all(),
            'teacher_minimum' => $minimum,
        ];
    }
}
