<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests\Coupon;

use App\Modules\Billing\DTO\Coupon\CouponValidateDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

/**
 * POST /api/coupons/validate { course_ids: [1, 2], coupon_code: "SUMMER10" }
 *
 * The same fields and rules as in CheckoutRequest, only here the code is required.
 */
final class CouponValidateRequest extends FormRequest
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
            'coupon_code' => ['required', 'string', 'regex:/^[A-Z0-9_-]{3,32}$/D'],
        ];
    }

    public function toDTO(): CouponValidateDTO
    {
        $userId = Auth::id();

        return new CouponValidateDTO(
            userId: is_numeric($userId) ? (int) $userId : 0,
            courseIds: array_values(array_map(
                static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0,
                $this->array('course_ids'),
            )),
            couponCode: $this->string('coupon_code')->toString(),
        );
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->input('coupon_code')))]);
        }
    }
}
