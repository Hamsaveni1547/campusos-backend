<?php

use App\Modules\QuestionBank\Http\Controllers\PaperSettingController;
use App\Modules\QuestionBank\Http\Controllers\PatternController;
use App\Modules\QuestionBank\Http\Controllers\QuestionBankController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready'])->group(function (): void {
    Route::get('qbank/options', [QuestionBankController::class, 'options'])->name('qbank.options');

    // Questions
    Route::get('qbank/courses', [QuestionBankController::class, 'courses'])->name('qbank.courses');
    Route::get('courses/{course}/questions', [QuestionBankController::class, 'questions'])->name('questions.index');
    Route::post('courses/{course}/questions', [QuestionBankController::class, 'storeQuestion'])->name('questions.store');
    Route::get('courses/{course}/question-form', [QuestionBankController::class, 'formOptions'])->name('questions.form-options');
    Route::get('courses/{course}/question-coverage', [QuestionBankController::class, 'coverage'])->name('questions.coverage');
    Route::get('questions/{question}', [QuestionBankController::class, 'showQuestion'])->name('questions.show');
    Route::patch('questions/{question}', [QuestionBankController::class, 'updateQuestion'])->name('questions.update');
    Route::post('questions/{question}/retire', [QuestionBankController::class, 'retireQuestion'])->name('questions.retire');

    // Blueprints
    Route::get('courses/{course}/paper-blueprints', [QuestionBankController::class, 'blueprints'])->name('paper-blueprints.index');
    Route::post('courses/{course}/paper-blueprints', [QuestionBankController::class, 'storeBlueprint'])->name('paper-blueprints.store');
    Route::patch('paper-blueprints/{blueprint}', [QuestionBankController::class, 'updateBlueprint'])->name('paper-blueprints.update');
    Route::delete('paper-blueprints/{blueprint}', [QuestionBankController::class, 'destroyBlueprint'])->name('paper-blueprints.destroy');
    Route::get('courses/{course}/upcoming-exams', [QuestionBankController::class, 'exams'])->name('qbank.upcoming-exams');
    // Paper patterns (sections, mixed marks, parts, choice rules)
    Route::get('qbank/pattern-templates', [PatternController::class, 'templates'])->name('paper-patterns.templates');
    Route::post('paper-patterns/check', [PatternController::class, 'check'])->name('paper-patterns.check');
    Route::post('courses/{course}/paper-patterns', [PatternController::class, 'store'])->name('paper-patterns.store');
    Route::get('paper-patterns/{blueprint}', [PatternController::class, 'show'])->name('paper-patterns.show');
    Route::put('paper-patterns/{blueprint}', [PatternController::class, 'update'])->name('paper-patterns.update');

    Route::post('paper-blueprints/{blueprint}/generate', [QuestionBankController::class, 'generate'])->name('paper-blueprints.generate');

    // Papers
    Route::get('question-papers', [QuestionBankController::class, 'papers'])->name('question-papers.index');
    Route::get('question-papers/{paper}', [QuestionBankController::class, 'show'])->name('question-papers.show');
    Route::delete('question-papers/{paper}', [QuestionBankController::class, 'destroy'])->name('question-papers.destroy');
    Route::get('question-papers/{paper}/content', [QuestionBankController::class, 'content'])->name('question-papers.content');
    Route::get('question-papers/{paper}/answer-key', [QuestionBankController::class, 'answerKey'])->middleware('throttle:20,1')->name('question-papers.answer-key-layout');
    Route::get('question-papers/{paper}/access-logs', [QuestionBankController::class, 'logs'])->name('question-papers.logs');
    Route::post('question-papers/{paper}/{action}', [QuestionBankController::class, 'transition'])->whereIn('action', ['submit', 'review', 'seal'])->name('question-papers.transition');
});

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready'])->group(function (): void {
    // Paper-setting requests (HOD / exam cell) and setters
    Route::get('paper-requests', [PaperSettingController::class, 'index'])->name('paper-requests.index');
    Route::post('paper-requests', [PaperSettingController::class, 'store'])->name('paper-requests.store');
    Route::get('paper-requests/{paperRequest}', [PaperSettingController::class, 'show'])->name('paper-requests.show');
    Route::get('paper-requests/{paperRequest}/pool', [PaperSettingController::class, 'pool'])->name('paper-requests.pool');
    Route::post('paper-requests/{paperRequest}/build', [PaperSettingController::class, 'build'])->middleware('throttle:20,1')->name('paper-requests.build');
    Route::get('paper-requests/{paperRequest}/papers/{paper}', [PaperSettingController::class, 'paper'])->name('paper-requests.paper');
    Route::get('paper-requests/{paperRequest}/composer', [PaperSettingController::class, 'composer'])->name('paper-requests.composer');
    Route::post('paper-requests/{paperRequest}/compose', [PaperSettingController::class, 'compose'])->name('paper-requests.compose');
    Route::post('paper-requests/{paperRequest}/remind', [PaperSettingController::class, 'remind'])->middleware('throttle:5,1')->name('paper-requests.remind');
    Route::post('paper-requests/{paperRequest}/finalise', [PaperSettingController::class, 'finalise'])->name('paper-requests.finalise');
    Route::get('paper-requests/{paperRequest}/mine', [PaperSettingController::class, 'mine'])->name('paper-requests.mine');
    Route::post('paper-requests/{paperRequest}/mine/questions', [PaperSettingController::class, 'storeQuestion'])->name('paper-requests.mine.store');
    Route::patch('paper-requests/{paperRequest}/mine/questions/{question}', [PaperSettingController::class, 'updateQuestion'])->name('paper-requests.mine.update');
    Route::delete('paper-requests/{paperRequest}/mine/questions/{question}', [PaperSettingController::class, 'destroyQuestion'])->name('paper-requests.mine.destroy');
    Route::post('paper-requests/{paperRequest}/mine/submit', [PaperSettingController::class, 'submit'])->name('paper-requests.mine.submit');

    // Printing (logged; sealed papers only in the release window)
    Route::get('question-papers/{paper}/pdf', [PaperSettingController::class, 'printPaper'])->middleware('throttle:20,1')->name('question-papers.pdf');
    Route::get('question-papers/{paper}/answer-key.pdf', [PaperSettingController::class, 'printAnswerKey'])->middleware('throttle:20,1')->name('question-papers.answer-key');
});
