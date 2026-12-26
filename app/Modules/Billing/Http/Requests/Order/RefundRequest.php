<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Requests\Order;

use App\Modules\Billing\DTO\Order\RefundDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

/**
 * POST /api/orders/{uuid}/refund { course_id?: 1 }
 *
 * Without course_id everything that is left of the order is refunded. The amount is never accepted from the client.
 */
final class RefundRequest extends FormRequest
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
            // Not nullable: a client that lost the id must not refund the whole order by accident.
            'course_id' => ['sometimes', 'required', 'integer', 'min:1'],
        ];
    }

    public function toDTO(string $orderUuid): RefundDTO
    {
        $userId = Auth::id();

        return new RefundDTO(
            userId: is_numeric($userId) ? (int) $userId : 0,
            orderUuid: $orderUuid,
            courseId: $this->has('course_id') ? $this->integer('course_id') : null,
        );
    }
}
