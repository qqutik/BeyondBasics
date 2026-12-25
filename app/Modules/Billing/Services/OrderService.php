<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Order\OrderFilterDTO;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class OrderService
{
    public function __construct(
        private OrderRepository $repository,
        private CourseDirectoryContract $courseDirectoryContract,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    public function findAll(OrderFilterDTO $DTO, int $userId): LengthAwarePaginator
    {
        return $this->repository->findAll($DTO, $userId);
    }

    public function findOneByUuid(string $uuid, int $userId): Order
    {
        return $this->repository->findOneByUuid($uuid, $userId);
    }

    /**
     * Courses of the order's items. A course deleted from the catalog is missing from the result.
     *
     * @return array<int, CourseDirectoryDTO> keyed by course id
     */
    public function getCourses(Order $order): array
    {
        return $this->courseDirectoryContract->findMany(
            array_values($order->items->map(static fn (OrderItem $item): int => $item->course_id)->all()),
        );
    }
}
