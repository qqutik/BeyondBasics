<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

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
