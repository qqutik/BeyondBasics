<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests\Coupon;

use App\Modules\Billing\DTO\Coupon\CouponDTO;
use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Shared\Enums\CurrencyEnum;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Validation\Rule;

/**
 * POST /api/coupons and PUT /api/coupons/{id}. An update changes only the fields that are sent,
 * so how they fit together (type and currency, both dates) is checked by the service.
 */
final class CouponRequest extends FormRequest
{
    // coupons.value and coupons.max_uses are 4-byte integers.
    private const int MAX_INTEGER = 2_147_483_647;

    // With an offset or with "Z". Whole seconds, as the columns store them.
    private const string DATE_FORMAT = 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp';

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
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            // Same format as the coupons_code_format CHECK, upper-cased in prepareForValidation().
            'code' => [...$required, 'string', 'regex:/^[A-Z0-9_-]{3,32}$/D'],
            'type' => [...$required, Rule::enum(CouponTypeEnum::class)],
            'value' => [...$required, 'integer', 'min:1', 'max:'.self::MAX_INTEGER],
            'currency' => ['nullable', Rule::enum(CurrencyEnum::class)],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_INTEGER],
            'valid_from' => ['nullable', self::DATE_FORMAT],
            'expires_at' => ['nullable', self::DATE_FORMAT],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'author_uuid' => ['nullable', 'uuid'],
        ];
    }

    public function toDTO(): CouponDTO
    {
        return new CouponDTO(
            fields: array_values(array_filter(array_keys($this->rules()), fn (string $field): bool => $this->has($field))),
            code: $this->filled('code') ? $this->string('code')->toString() : null,
            type: $this->enum('type', CouponTypeEnum::class),
            value: $this->filled('value') ? $this->integer('value') : null,
            currency: $this->enum('currency', CurrencyEnum::class),
            maxUses: $this->filled('max_uses') ? $this->integer('max_uses') : null,
            validFrom: $this->toDate('valid_from'),
            expiresAt: $this->toDate('expires_at'),
            courseId: $this->filled('course_id') ? $this->integer('course_id') : null,
            authorUuid: $this->filled('author_uuid') ? $this->string('author_uuid')->toString() : null,
        );
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }
    }

    /**
     * Eloquent saves the wall clock time and drops the offset, so 12:00+02:00 has to become 10:00 first.
     */
    private function toDate(string $field): ?Carbon
    {
        return $this->filled($field)
            ? Carbon::parse($this->string($field)->toString())->setTimezone(Config::string('app.timezone'))
            : null;
    }
}
