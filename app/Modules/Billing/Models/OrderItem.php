<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\DTO\Order\OrderPaidItemDTO;
use App\Shared\Enums\CurrencyEnum;
use App\Shared\ValueObjects\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One course in an order. Written once at checkout and never changed. Amounts are in the order's currency.
 *
 * @property int $id
 * @property int $order_id
 * @property int $course_id Catalog course. DB-level FK only: no Eloquent relation across modules.
 * @property int $course_version_id Published version the student bought
 * @property int $author_id Identity user who earns author_share, fixed at the moment of purchase
 * @property int $price Minor units, before the discount
 * @property int $discount Minor units: this item's part of the order discount
 * @property int $author_share Minor units: price - discount - platform_fee
 * @property int $platform_fee Minor units
 */
#[Fillable(['course_id', 'course_version_id', 'author_id', 'price', 'discount', 'author_share', 'platform_fee'])]
#[Hidden(['id', 'order_id'])]
final class OrderItem extends Model
{
    public $timestamps = false;

    protected $attributes = [
        'discount' => 0,
    ];

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * What the buyer paid for this item.
     *
     * @param  CurrencyEnum  $currency  of the order
     */
    public function paidMoney(CurrencyEnum $currency): Money
    {
        return Money::of($this->price - $this->discount, $currency);
    }

    /**
     * @param  CurrencyEnum  $currency  of the order
     */
    public function toPaidItemDTO(CurrencyEnum $currency): OrderPaidItemDTO
    {
        return new OrderPaidItemDTO(
            orderItemId: $this->id,
            courseId: $this->course_id,
            courseVersionId: $this->course_version_id,
            authorId: $this->author_id,
            price: Money::of($this->price, $currency),
            discount: Money::of($this->discount, $currency),
            authorShare: Money::of($this->author_share, $currency),
            platformFee: Money::of($this->platform_fee, $currency),
        );
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'discount' => 'integer',
            'author_share' => 'integer',
            'platform_fee' => 'integer',
        ];
    }
}
