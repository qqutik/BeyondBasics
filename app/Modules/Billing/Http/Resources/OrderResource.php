<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class OrderResource extends JsonResource
{
    /** @var array<int, CourseDirectoryDTO> */
    private array $courses = [];

    /**
     * @param  array<int, CourseDirectoryDTO>  $courses  keyed by course id
     */
    public function withCourses(array $courses): self
    {
        $this->courses = $courses;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Order $order */
        $order = $this->resource;

        return [
            'uuid' => $order->uuid,
            'status' => $order->status,
            'provider' => $order->provider,
            'total' => $order->total,
            'subtotal' => $order->subtotal,
            'discount' => $order->discount,
            'currency' => $order->currency,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at->toIso8601String(),
            // Only on the order page: the list does not load items.
            'items' => $this->whenLoaded('items', fn (): array => $order->items->map($this->itemToArray(...))->all()),
        ];
    }

    /**
     * The author's share and the platform fee are not shown to the buyer.
     *
     * @return array<string, mixed>
     */
    private function itemToArray(OrderItem $item): array
    {
        $courseDTO = $this->courses[$item->course_id] ?? null;

        return [
            // Known even when the course is gone from the catalog: a refund of one course is requested by it.
            'course_id' => $item->course_id,
            'course' => $courseDTO === null ? null : [
                'uuid' => $courseDTO->uuid,
                'slug' => $courseDTO->slug,
                'title' => $courseDTO->title,
            ],
            'price' => $item->price,
            'discount' => $item->discount,
        ];
    }
}
