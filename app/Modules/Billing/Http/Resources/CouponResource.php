<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\Models\Coupon;
use App\Modules\Identity\DTO\User\UserDirectoryDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * For admins only: shows the limits and how often the coupon was used.
 */
final class CouponResource extends JsonResource
{
    /** @var array<int, UserDirectoryDTO> */
    private array $authors = [];

    /**
     * @param  array<int, UserDirectoryDTO>  $authors  keyed by user id
     */
    public function withAuthors(array $authors): self
    {
        $this->authors = $authors;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Coupon $coupon */
        $coupon = $this->resource;
        $authorDTO = $this->authors[$coupon->user_id] ?? null;

        return [
            'id' => $coupon->id,
            'code' => $coupon->code,
            'type' => $coupon->type,
            'value' => $coupon->value,
            'currency' => $coupon->currency,
            'max_uses' => $coupon->max_uses,
            'used_count' => $coupon->used_count,
            'valid_from' => $coupon->valid_from?->toIso8601String(),
            'expires_at' => $coupon->expires_at?->toIso8601String(),
            'course_id' => $coupon->course_id,
            // A deleted author has no data, but the coupon is still not for everybody.
            'is_for_author' => $coupon->user_id !== null,
            'author' => $authorDTO === null ? null : ['uuid' => $authorDTO->uuid, 'name' => $authorDTO->name],
            'created_at' => $coupon->created_at->toIso8601String(),
        ];
    }
}
