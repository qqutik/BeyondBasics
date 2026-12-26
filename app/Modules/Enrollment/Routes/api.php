<?php

declare(strict_types=1);

use App\Modules\Enrollment\Http\Controllers\EnrollmentController;
use App\Modules\Enrollment\Http\Controllers\LessonProgressController;
use App\Modules\Enrollment\Http\Controllers\StudentCourseController;

Route::middleware('auth:api')->group(function (): void {
    Route::post('courses/{uuid}/enroll', [EnrollmentController::class, 'store'])->whereUuid('uuid')->middleware('throttle:enroll');

    Route::controller(StudentCourseController::class)->prefix('me/courses')->group(function (): void {
        Route::get('/', 'index');
        Route::get('{uuid}', 'show')->whereUuid('uuid');
        // At most 18 digits: a longer number does not fit into an integer.
        Route::get('{uuid}/lessons/{lessonId}', 'showLesson')->whereUuid('uuid')->where('lessonId', '[0-9]{1,18}');
    });

    Route::controller(LessonProgressController::class)
        ->prefix('me/courses/{uuid}/lessons/{lessonId}')
        ->whereUuid('uuid')
        ->where(['lessonId' => '[0-9]{1,18}'])
        ->group(function (): void {
            Route::post('progress', 'store')->middleware('throttle:lesson-progress');
            Route::post('complete', 'complete');
        });
});
