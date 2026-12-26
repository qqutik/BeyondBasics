<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests\Order;

use App\Modules\Billing\DTO\Order\CheckoutDTO;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;

/**
 * POST /api/checkout { course_ids: [1, 2], coupon_code?: "SUMMER10", provider?: "stripe" }
 *
 * Checks the shape only. No "exists:courses" here: courses belong to Catalog and are checked
 * through CourseDirectoryContract in the service (exists, published, one currency, not own, not bought).
 * Prices, amounts and redirect URLs are never accepted from the client.
 */
final class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'course_ids' => ['required', 'array', 'list', 'min:1', 'max:'.Config::integer('billing.checkout.max_items')],
            'course_ids.*' => ['required', 'integer', 'min:1', 'distinct'],

            // Same format as the coupons_code_format CHECK, any case: the code is upper-cased in prepareForValidation().
            'coupon_code' => ['nullable', 'string', 'regex:/^[A-Z0-9_-]{3,32}$/'],

            'provider' => ['sometimes', Rule::enum(PaymentProviderEnum::class)],
        ];
    }

    public function toDTO(): CheckoutDTO
    {
        $userId = Auth::id();

        return new CheckoutDTO(
            userId: is_numeric($userId) ? (int) $userId : 0,
            // Already validated as integers; "3" from a form becomes 3.
            courseIds: array_values(array_map(
                static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
                $this->array('course_ids'),
            )),
            couponCode: $this->filled('coupon_code') ? $this->string('coupon_code')->toString() : null,
            provider: $this->enum('provider', PaymentProviderEnum::class)
                ?? PaymentProviderEnum::from(Config::string('billing.checkout.default_provider')),
        );
    }

    /**
     * Coupon codes are case-insensitive for the buyer: " summer10 " is SUMMER10.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->input('coupon_code')))]);
        }
    }
}
