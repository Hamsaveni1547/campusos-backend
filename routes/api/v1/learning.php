<?php

use App\Modules\Learning\Http\Controllers\LearningController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready'])->group(function (): void {
    // Student: my learning pathway
    Route::get('me/learning', [LearningController::class, 'mine'])->name('me.learning');
    Route::put('me/learning/goal', [LearningController::class, 'setGoal'])->name('me.learning.goal');
    Route::post('me/learning/plan', [LearningController::class, 'plan'])->middleware('throttle:20,1')->name('me.learning.plan');
    Route::post('me/learning/career-advice', [LearningController::class, 'careerAdvice'])->middleware('throttle:20,1')->name('me.learning.career');
    Route::post('me/learning/quizzes', [LearningController::class, 'startQuiz'])->middleware('throttle:20,1')->name('me.learning.quizzes.start');
    Route::post('me/learning/quizzes/{attempt}/submit', [LearningController::class, 'submitQuiz'])->name('me.learning.quizzes.submit');

    // Teachers, HODs and mentors
    Route::get('students/{student}/learning', [LearningController::class, 'studentPathway'])->name('students.learning');
    Route::get('classes/{class}/learning', [LearningController::class, 'classOutcomes'])->name('classes.learning');
});
