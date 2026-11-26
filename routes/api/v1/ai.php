<?php

use App\Modules\AI\Http\Controllers\AiDocumentController;
use App\Modules\AI\Http\Controllers\AiFeatureController;
use App\Modules\AI\Http\Controllers\AiModelsController;
use App\Modules\AI\Http\Controllers\AiQuestionController;
use App\Modules\AI\Http\Controllers\AiUsageController;
use App\Modules\AI\Http\Controllers\AssistantController;
use App\Modules\AI\Http\Controllers\TextInsightsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready', 'throttle:30,1'])->prefix('ai')->name('ai.')->group(function (): void {
    Route::get('status', [AiFeatureController::class, 'status'])->name('status');
    Route::get('usage', AiUsageController::class)->name('usage');
    Route::get('models', [AiModelsController::class, 'index'])->name('models');
    Route::post('models/test', [AiModelsController::class, 'test'])->name('models.test');

    // A1: helpers on existing screens
    Route::post('announcements/draft', [AiFeatureController::class, 'draftAnnouncement'])->name('announcements.draft');
    Route::post('announcements/rewrite', [AiFeatureController::class, 'rewriteAnnouncement'])->name('announcements.rewrite');
    Route::get('announcements/{announcement}/summary', [AiFeatureController::class, 'summariseAnnouncement'])->name('announcements.summary');
    Route::post('complaints/suggest-category', [AiFeatureController::class, 'suggestComplaintCategory'])->name('complaints.suggest');
    Route::get('complaints/{complaint}/triage', [AiFeatureController::class, 'triageComplaint'])->name('complaints.triage');
    Route::get('surveys/{survey}/insights', [AiFeatureController::class, 'surveyInsights'])->name('surveys.insights');

    Route::get('dashboard/explain', [AiFeatureController::class, 'explainDashboard'])->name('dashboard.explain');

    // Question bank: drafts and tag suggestions
    Route::post('courses/{course}/questions/generate', [AiQuestionController::class, 'generate'])->name('questions.generate');
    Route::post('courses/{course}/questions/suggest-tags', [AiQuestionController::class, 'suggestTags'])->name('questions.tags');

    // Admissions: read a document and compare it with the form
    Route::post('applications/{application}/documents/{document}/read', [AiDocumentController::class, 'readApplicationDocument'])->name('applications.documents.read');
    Route::post('me/applications/{application}/documents/{document}/check', [AiDocumentController::class, 'checkMyDocument'])->middleware('throttle:10,1')->name('me.applications.documents.check');
    Route::get('applications/{application}/documents/{document}/read', [AiDocumentController::class, 'applicationDocumentState'])->name('applications.documents.state');
    Route::get('me/applications/{application}/documents/{document}/check', [AiDocumentController::class, 'myDocumentState'])->name('me.applications.documents.state');

    // Sentiment and topics across comments and complaints
    Route::get('insights/text', [TextInsightsController::class, 'index'])->name('insights.text');
    Route::post('insights/text/analyse', [TextInsightsController::class, 'analyse'])->name('insights.text.analyse');

    // A2: Ask CampusOS assistant
    Route::get('assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('assistant/messages', [AssistantController::class, 'ask'])->name('assistant.ask');
    Route::get('assistant/conversations/{conversation}', [AssistantController::class, 'show'])->name('assistant.show');
    Route::delete('assistant/conversations/{conversation}', [AssistantController::class, 'destroy'])->name('assistant.destroy');
});
