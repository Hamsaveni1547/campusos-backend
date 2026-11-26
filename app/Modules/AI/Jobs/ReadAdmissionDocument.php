<?php

namespace App\Modules\AI\Jobs;

use App\Modules\AI\Services\AdmissionDocumentReader;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Reads one admission document with AI after the response has been sent (so no click waits on the AI, and no
 * queue worker is needed). Holds ids only; the outcome is stored on the document.
 */
class ReadAdmissionDocument
{
    use Dispatchable;

    public function __construct(public int $applicationId, public int $documentId, public int $userId) {}

    public function handle(AdmissionDocumentReader $reader): void
    {
        $reader->read($this->applicationId, $this->documentId, $this->userId);
    }
}
