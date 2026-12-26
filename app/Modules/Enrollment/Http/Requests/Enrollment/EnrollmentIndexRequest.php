<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Requests\Enrollment;

use App\Modules\Enrollment\DTO\Enrollment\EnrollmentFilterDTO;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

final class EnrollmentIndexRequest extends FormRequest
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
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.Config::integer('enrollment.pagination.max_per_page')],
        ];
    }

    public function toDTO(): EnrollmentFilterDTO
    {
        return new EnrollmentFilterDTO(
            // filled(): an empty "per_page=" is null here, and integer() would turn it into 0.
            perPage: $this->filled('per_page')
                ? $this->integer('per_page')
                : Config::integer('enrollment.pagination.per_page'),
        );
    }
}
