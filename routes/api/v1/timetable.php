<?php

use App\Modules\Timetable\Http\Controllers\CalendarFeedController;
use App\Modules\Timetable\Http\Controllers\GeneratorController;
use App\Modules\Timetable\Http\Controllers\ScheduleController;
use App\Modules\Timetable\Http\Controllers\SlotTemplateController;
use App\Modules\Timetable\Http\Controllers\TimetableController;
use App\Modules\Timetable\Http\Controllers\TimetablePdfController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready'])->group(function (): void {
    Route::get('slot-templates', [SlotTemplateController::class, 'index'])->name('slot-templates.index');
    Route::post('slot-templates', [SlotTemplateController::class, 'store'])->name('slot-templates.store');
    Route::patch('slot-templates/{slotTemplate}', [SlotTemplateController::class, 'update'])->name('slot-templates.update');
    Route::delete('slot-templates/{slotTemplate}', [SlotTemplateController::class, 'destroy'])->name('slot-templates.destroy');

    Route::get('timetables', [TimetableController::class, 'index'])->name('timetables.index');
    Route::post('timetables', [TimetableController::class, 'store'])->name('timetables.store');
    Route::get('timetables/pdf', [TimetablePdfController::class, 'pdf'])->name('timetables.pdf');
    Route::get('timetables/{timetable}', [TimetableController::class, 'show'])->name('timetables.show');
    Route::delete('timetables/{timetable}', [TimetableController::class, 'destroy'])->name('timetables.destroy');
    Route::post('timetables/{timetable}/entries', [TimetableController::class, 'storeEntry'])->name('timetables.entries.store');
    Route::post('timetables/{timetable}/publish', [TimetableController::class, 'publish'])->name('timetables.publish');
    Route::post('timetables/{timetable}/unpublish', [TimetableController::class, 'unpublish'])->name('timetables.unpublish');
    Route::patch('timetable-entries/{timetableEntry}', [TimetableController::class, 'updateEntry'])->name('timetable-entries.update');
    Route::delete('timetable-entries/{timetableEntry}', [TimetableController::class, 'destroyEntry'])->name('timetable-entries.destroy');

    // Generator, availability, locking and utilisation
    Route::get('timetable-generations', [GeneratorController::class, 'index'])->name('timetable-generations.index');
    Route::post('timetable-generations', [GeneratorController::class, 'store'])->middleware('throttle:10,1')->name('timetable-generations.store');
    Route::get('timetable-generations/preview', [GeneratorController::class, 'preview'])->name('timetable-generations.preview');
    Route::get('timetable-generations/readiness', [GeneratorController::class, 'readiness'])->name('timetable-generations.readiness');
    Route::get('timetable-generations/{generation}', [GeneratorController::class, 'show'])->name('timetable-generations.show');
    Route::post('timetable-entries/{timetableEntry}/lock', [GeneratorController::class, 'lock'])->name('timetable-entries.lock');
    Route::get('employees/{employee}/availability', [GeneratorController::class, 'availability'])->name('employees.availability');
    Route::put('employees/{employee}/availability', [GeneratorController::class, 'saveAvailability'])->name('employees.availability.update');
    Route::get('timetable-reports/utilisation', [GeneratorController::class, 'utilisation'])->name('timetable-reports.utilisation');

    Route::get('timetable-view/targets', [ScheduleController::class, 'targets'])->name('timetable-view.targets');
    Route::get('timetable-view/week', [ScheduleController::class, 'week'])->name('timetable-view.week');
    Route::get('timetable-view/day', [ScheduleController::class, 'day'])->name('timetable-view.day');
    Route::get('me/timetable', [ScheduleController::class, 'mine'])->name('me.timetable');
    Route::get('timetable-adjustments', [ScheduleController::class, 'adjustments'])->name('timetable-adjustments.index');
    Route::post('timetable-adjustments', [ScheduleController::class, 'adjust'])->name('timetable-adjustments.store');
    Route::post('timetable-adjustments/extra', [ScheduleController::class, 'extra'])->name('timetable-adjustments.extra');
    Route::delete('timetable-adjustments/{timetableAdjustment}', [ScheduleController::class, 'undo'])->name('timetable-adjustments.destroy');
});

Route::middleware(['auth:sanctum', 'resolve.institution', 'account.ready'])->get('me/timetable/calendar-link', [CalendarFeedController::class, 'link'])->name('me.timetable.calendar-link');
Route::middleware(['signed', 'throttle:60,1'])->get('calendar/{campus}/{member}/timetable.ics', [CalendarFeedController::class, 'feed'])->name('timetable.ics');
