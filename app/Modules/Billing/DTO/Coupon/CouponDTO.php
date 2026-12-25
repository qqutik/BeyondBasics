<?php

declare(strict_types=1);

namespace App\Modules\Billing\DTO\Coupon;

use App\Modules\Billing\DTO\BaseDTO;
use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Support\Carbon;

/**
 * What an admin wants to store or change. A field that was not sent is null here and missing from $fields:
 * an update must tell "make it unlimited" from "keep the limit".
 */
final class CouponDTO extends BaseDTO
{
    /**
     * @param  list<string>  $fields  names of the sent fields, as in the request
     * @param  string|null  $code  upper case, as stored
     * @param  Carbon|null  $validFrom  in the timezone of the application
     * @param  Carbon|null  $expiresAt  in the timezone of the application
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $code,
        public readonly ?CouponTypeEnum $type,
        public readonly ?int $value,
        public readonly ?CurrencyEnum $currency,
        public readonly ?int $maxUses,
        public readonly ?Carbon $validFrom,
        public readonly ?Carbon $expiresAt,
        public readonly ?int $courseId,
        public readonly ?string $authorUuid,
    ) {}

    public function has(string $field): bool
    {
        return in_array($field, $this->fields, true);
    }
}
