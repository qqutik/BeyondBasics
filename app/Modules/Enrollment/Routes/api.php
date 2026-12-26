<?php

declare(strict_types=1);

use App\Modules\Enrollment\Http\Controllers\EnrollmentController;

Route::middleware('auth:api')->group(function (): void {
    Route::post('courses/{uuid}/enroll', [EnrollmentController::class, 'store'])->whereUuid('uuid')->middleware('throttle:enroll');
});
