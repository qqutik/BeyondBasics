<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\DTO\Order\OrderAmountsDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the cart costs with the coupon. The split between authors and the platform is not shown to the buyer.
 */
final class CouponDiscountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OrderAmountsDTO $amountsDTO */
        $amountsDTO = $this->resource;

        return [
            'subtotal' => $amountsDTO->subtotal->amount(),
            'discount' => $amountsDTO->discount->amount(),
            'total' => $amountsDTO->total->amount(),
            'currency' => $amountsDTO->total->currency(),
        ];
    }
}
