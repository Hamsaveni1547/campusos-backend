<?php

namespace App\Modules\AI\Http\Controllers;

use App\Models\User;
use App\Modules\Admissions\Authorization\AdmissionsPermissions;
use App\Modules\Admissions\Models\Application;
use App\Modules\Admissions\Models\ApplicationDocument;
use App\Modules\AI\Services\AdmissionDocumentCheck;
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
     * Read an application's document and compare it with the form: `fields[]` with `typed`, `read`, `match` (null = nothing to compare).
     */
    public function readApplicationDocument(Request $request, Application $application, string $document, AdmissionDocumentCheck $check): JsonResponse
    {
        Gate::authorize(AdmissionsPermissions::ApplicationsVerify);
        $model = ApplicationDocument::query()->where('application_id', $application->id)->where('ulid', $document)->with('file')->firstOrFail();

        /** @var User $user */
        $user = $request->user();

        return ApiResponse::data($check->check($application, $model, $user));
    }
}
