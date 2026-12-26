<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests\Coupon;

use App\Modules\Billing\DTO\Coupon\CouponFilterDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

final class CouponIndexRequest extends FormRequest
{
    /**
     * The admin role is checked by the route.
     */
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
            'code' => ['nullable', 'string', 'max:32'],

            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.Config::integer('billing.pagination.max_per_page')],
        ];
    }

    public function toDTO(): CouponFilterDTO
    {
        return new CouponFilterDTO(
            code: $this->filled('code') ? $this->string('code')->trim()->upper()->toString() : null,
            perPage: $this->filled('per_page')
                ? $this->integer('per_page')
                : Config::integer('billing.pagination.per_page'),
        );
    }
}
