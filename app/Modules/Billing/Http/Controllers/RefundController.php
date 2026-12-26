<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Requests\Order\RefundRequest;
use App\Modules\Billing\Http\Resources\RefundResource;
use App\Modules\Billing\Services\RefundService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class RefundController
{
    public function __construct(private RefundService $service) {}

    public function store(RefundRequest $request, string $uuid): JsonResponse
    {
        return (new RefundResource($this->service->request($request->toDTO($uuid))))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
