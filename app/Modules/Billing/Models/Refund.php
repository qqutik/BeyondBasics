<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\RefundReasonEnum;
use App\Modules\Billing\Enums\RefundStatusEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money given back for an order. Refunds of one order change only while the order row is locked.
 *
 * @property int $id
 * @property string $uuid Public identifier and the idempotency key of the provider's call
 * @property int $order_id
 * @property int|null $order_item_id null: everything that was left of the order
 * @property int $amount Minor units, in the currency of the order
 * @property RefundReasonEnum $reason
 * @property string|null $provider_refund_id Id in the provider's system, null until it has accepted the refund
 * @property RefundStatusEnum $status
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Order $order
 */
#[Fillable(['order_id', 'order_item_id', 'amount', 'reason'])]
#[Hidden(['id', 'order_id', 'order_item_id'])]
final class Refund extends Model
{
    use HasUuids;

    /**
     * Same default as the DB. status and provider_refund_id are not fillable: only the provider's answer changes them.
     */
    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isPending(): bool
    {
        return $this->status === RefundStatusEnum::PENDING;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'reason' => RefundReasonEnum::class,
            'status' => RefundStatusEnum::class,
        ];
    }
}
