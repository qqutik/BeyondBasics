<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\DTO\Order\CheckoutResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CheckoutResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CheckoutResultDTO $resultDTO */
        $resultDTO = $this->resource;

        return [
            'order_uuid' => $resultDTO->orderUuid,
            'status' => $resultDTO->status,
            'checkout_url' => $resultDTO->checkoutUrl,
        ];
    }
}
