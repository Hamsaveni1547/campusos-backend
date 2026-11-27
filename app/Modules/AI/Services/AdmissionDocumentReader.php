<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Modules\AI\Jobs\ReadAdmissionDocument;
use App\Shared\Exceptions\BusinessRuleException;
use Throwable;

/**
 * Runs the AI reading of an admission document in the background so nobody waits on the AI in a click: start()
 * answers at once with the stored result or "reading", the reading itself runs after the response is sent (no queue
 * worker needed), and state() is polled until it is done. A failed reading is not retried for a minute.
 */
class AdmissionDocumentReader
{
    /** Seconds before a failed document may be read again. */
    public const COOLDOWN = 60;

    /** A reading still "reading" after this long is treated as lost and may start again. */
    private const STALE = 150;

    /** Background readings get more time than a click would. */
    private const BUDGET = 90;

    public function __construct(private AdmissionDocumentCheck $check) {}

    /**
     * @return array<string, mixed>
     */
    public function start(Application $application, ApplicationDocument $document, User $user): array
    {
        $document->loadMissing('file');
        $state = $this->state($document);

        if ($state['status'] === 'done' || ($state['status'] === 'failed' && $state['retry_after'] > 0) || ($state['status'] === 'reading' && $document->ai_checked_at?->gt(now()->subSeconds(self::STALE)))) {
            return $state;
        }

        $document->forceFill(['ai_status' => 'reading', 'ai_error' => null, 'ai_checked_at' => now()])->save();
        ReadAdmissionDocument::dispatchAfterResponse($application->id, $document->id, $user->id);

        return $this->state($document);
    }

    /**
     * Read now (runs after the response, or in a test). Never throws: the outcome is stored on the document.
     */
    public function read(int $applicationId, int $documentId, int $userId): void
    {
        @set_time_limit(self::BUDGET + 30);
        $document = ApplicationDocument::query()->withoutGlobalScopes()->with('file')->findOrFail($documentId); // after the response: no institution context

        // Only a reading that was started and not finished yet (a job can run twice; never read twice).
        if ($document->ai_status !== 'reading') {
            return;
        }

        try {
            $result = $this->check->check(Application::query()->withoutGlobalScopes()->findOrFail($applicationId), $document, User::query()->findOrFail($userId), self::BUDGET);
            $document->forceFill(['ai_status' => 'done', 'ai_result' => [...$result, 'checksum' => $document->file->checksum_sha256], 'ai_error' => null, 'ai_checked_at' => now()])->save();
        } catch (BusinessRuleException $e) {
            $document->forceFill(['ai_status' => 'failed', 'ai_error' => $e->getMessage(), 'ai_checked_at' => now()])->save();
        } catch (Throwable $e) {
            report($e);
            $document->forceFill(['ai_status' => 'failed', 'ai_error' => 'The document could not be read. Try again in a minute.', 'ai_checked_at' => now()])->save();
        }
    }

    /**
     * @return array{status: string, result: array<string, mixed>|null, message: string|null, retry_after: int}
     */
    public function state(ApplicationDocument $document): array
    {
        $document->loadMissing('file');
        $fresh = ($document->ai_result['checksum'] ?? null) === $document->file?->checksum_sha256;
        $result = null;

        if ($document->ai_status === 'done' && $fresh) {
            // Compare again with the form as it is now: the applicant may have entered or corrected details since.
            $application = Application::query()->withoutGlobalScopes()->find($document->application_id);
            $result = ($application !== null ? $this->check->recompare($application, $document, $document->ai_result) : null) ?? $document->ai_result;
            unset($result['read'], $result['checksum']);
        }
        $status = match (true) {
            $document->ai_status === 'done' && $fresh => 'done',
            $document->ai_status === 'reading' => 'reading',
            $document->ai_status === 'failed' => 'failed',
            default => 'none',
        };
        $retry = $status === 'failed' && $document->ai_checked_at !== null
            ? max(0, self::COOLDOWN - (int) $document->ai_checked_at->diffInSeconds(now(), true))
            : 0;

        return [
            'status' => $status,
            'result' => $status === 'done' ? $result : null,
            'message' => $status === 'failed' ? ($document->ai_error ?? 'AI is busy right now.').($retry > 0 ? " You can try again in {$retry} s." : '') : null,
            'retry_after' => $retry,
        ];
    }
}
