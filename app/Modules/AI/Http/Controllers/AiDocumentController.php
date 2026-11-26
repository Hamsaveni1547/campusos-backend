<?php

namespace App\Modules\AI\Http\Controllers;

use App\Models\User;
use App\Modules\Admissions\Authorization\AdmissionsPermissions;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Modules\AI\Services\AdmissionDocumentReader;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * AI reading of admission documents for verifiers (OCR + typed-vs-read comparison).
 *
 * @tags AI
 */
class AiDocumentController extends Controller
{
    /**
     * Start (or return) the AI reading of an application's document. Answers at once: `status` done (with `result`:
     * kind, verdict, `fields[]` typed vs read), reading (poll GET), failed (`message`, `retry_after` seconds) or none.
     */
    public function readApplicationDocument(Request $request, Application $application, string $document, AdmissionDocumentReader $reader): JsonResponse
    {
        Gate::authorize(AdmissionsPermissions::ApplicationsVerify);

        return $this->answer($reader->start($application, $this->document($application, $document), $this->me($request)));
    }

    /**
     * Where the reading of an application's document stands (for polling).
     */
    public function applicationDocumentState(Application $application, string $document, AdmissionDocumentReader $reader): JsonResponse
    {
        Gate::authorize(AdmissionsPermissions::ApplicationsVerify);

        return $this->answer($reader->state($this->document($application, $document)));
    }

    /**
     * The applicant checks their own upload: is it the document asked for, and does it match the form? Same answers.
     */
    public function checkMyDocument(Request $request, string $application, string $document, AdmissionDocumentReader $reader): JsonResponse
    {
        $owned = $this->owned($request, $application);

        return $this->answer($reader->start($owned, $this->document($owned, $document), $this->me($request)));
    }

    public function myDocumentState(Request $request, string $application, string $document, AdmissionDocumentReader $reader): JsonResponse
    {
        return $this->answer($reader->state($this->document($this->owned($request, $application), $document)));
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function answer(array $state): JsonResponse
    {
        return ApiResponse::data($state, $state['status'] === 'reading' ? 202 : 200);
    }

    private function document(Application $application, string $ulid): ApplicationDocument
    {
        return ApplicationDocument::query()->where('application_id', $application->id)->where('ulid', $ulid)->with('file')->firstOrFail();
    }

    private function owned(Request $request, string $ulid): Application
    {
        return Application::query()->where('ulid', $ulid)->where('user_id', $this->me($request)->id)->firstOrFail();
    }

    private function me(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
