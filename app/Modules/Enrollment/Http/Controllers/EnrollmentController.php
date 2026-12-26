<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Controllers;

use App\Modules\Enrollment\Http\Resources\EnrollmentResource;
use App\Modules\Enrollment\Services\EnrollmentService;
use Illuminate\Support\Facades\Auth;

final readonly class EnrollmentController
{
    public function __construct(private EnrollmentService $service) {}

    /**
     * 201 for a new enrollment, 200 for the one the student already has: the resource takes it from the model.
     */
    public function store(string $uuid): EnrollmentResource
    {
        $enrollment = $this->service->enroll($this->getUserId(), $uuid);

        abort_if($enrollment === null, 404);

        return new EnrollmentResource($enrollment);
    }

    /**
     * Same as in Catalog: the guard returns int|string|null, the routes guarantee a logged-in user.
     */
    private function getUserId(): int
    {
        $id = Auth::id();

        return is_numeric($id) ? (int) $id : 0;
    }
}
