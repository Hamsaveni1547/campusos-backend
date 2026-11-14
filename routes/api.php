<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| CampusOS API
|--------------------------------------------------------------------------
|
| Every route is versioned under /api/v1. Module route files live in
| routes/api/v1/{module}.php.
|
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    require __DIR__.'/api/v1/identity.php';
    require __DIR__.'/api/v1/institution.php';
    require __DIR__.'/api/v1/communication.php';
    require __DIR__.'/api/v1/system.php';
    require __DIR__.'/api/v1/shared.php';
    require __DIR__.'/api/v1/admissions.php';
    require __DIR__.'/api/v1/students.php';
    require __DIR__.'/api/v1/academics.php';
    require __DIR__.'/api/v1/timetable.php';
    require __DIR__.'/api/v1/attendance.php';
    require __DIR__.'/api/v1/assessment.php';
    require __DIR__.'/api/v1/exams.php';
    require __DIR__.'/api/v1/qbank.php';
    require __DIR__.'/api/v1/finance.php';
    require __DIR__.'/api/v1/payroll.php';
    require __DIR__.'/api/v1/leave.php';
    require __DIR__.'/api/v1/library.php';
    require __DIR__.'/api/v1/assets.php';
    require __DIR__.'/api/v1/feedback.php';
    require __DIR__.'/api/v1/mentoring.php';
    require __DIR__.'/api/v1/learning.php';
    require __DIR__.'/api/v1/reports.php';
    require __DIR__.'/api/v1/ai.php';
});
