<?php

namespace App\Modules\Academics\Jobs;

use App\Modules\Academics\Services\SyllabusImporter;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Parses an uploaded syllabus PDF after the response is sent (no queue worker needed). Holds the id only.
 */
class ParseSyllabus
{
    use Dispatchable;

    public function __construct(public int $documentId) {}

    public function handle(SyllabusImporter $importer): void
    {
        $importer->parse($this->documentId);
    }
}
