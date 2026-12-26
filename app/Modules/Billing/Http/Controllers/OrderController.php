<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Requests\Order\OrderIndexRequest;
use App\Modules\Billing\Http\Resources\OrderResource;
use App\Modules\Billing\Services\OrderService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

final readonly class OrderController
{
    public function __construct(private OrderService $service) {}

    public function index(OrderIndexRequest $request): AnonymousResourceCollection
    {
        return OrderResource::collection($this->service->findAll($request->toDTO(), $this->getUserId()));
    }

    public function show(string $uuid): OrderResource
    {
        $order = $this->service->findOneByUuid($uuid, $this->getUserId());

        return (new OrderResource($order))->withCourses($this->service->getCourses($order));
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
