<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Requests\Order\CheckoutRequest;
use App\Modules\Billing\Http\Resources\CheckoutResource;
use App\Modules\Billing\Services\CheckoutService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final readonly class CheckoutController
{
    public function __construct(private CheckoutService $service) {}

    public function store(CheckoutRequest $request): JsonResponse
    {
        return (new CheckoutResource($this->service->checkout($request->toDTO())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
