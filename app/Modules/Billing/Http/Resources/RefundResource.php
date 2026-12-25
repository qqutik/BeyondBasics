<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class RefundResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Refund $refund */
        $refund = $this->resource;

        return [
            'uuid' => $refund->uuid,
            'status' => $refund->status,
            'amount' => $refund->amount,
            'currency' => $refund->order->currency,
            'order_uuid' => $refund->order->uuid,
            'order_status' => $refund->order->status,
            'created_at' => $refund->created_at->toIso8601String(),
        ];
    }
}
