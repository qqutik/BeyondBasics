<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\PaymentProviderLogTypeEnum;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One outgoing call to a payment provider. Append-only: rows are never updated, only deleted after the retention period.
 *
 * @property int $id
 * @property int $order_id
 * @property PaymentProviderEnum $provider
 * @property PaymentProviderLogTypeEnum $type
 * @property string|null $external_id Id of the object in the provider's system, null when it was not created
 * @property array<string, mixed>|null $request
 * @property array<string, mixed> $response
 * @property int|null $http_status null when there was no response (timeout, no connection)
 * @property Carbon $created_at
 */
#[Fillable(['order_id', 'provider', 'type', 'external_id', 'request', 'response', 'http_status'])]
final class PaymentProviderLog extends Model
{
    public const null UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => PaymentProviderEnum::class,
            'type' => PaymentProviderLogTypeEnum::class,
            'request' => 'array',
            'response' => 'array',
            'http_status' => 'integer',
        ];
    }
}
