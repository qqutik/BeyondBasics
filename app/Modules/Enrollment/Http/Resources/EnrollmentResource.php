<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Http\Resources;

use App\Modules\Enrollment\Models\Enrollment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EnrollmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Enrollment $enrollment */
        $enrollment = $this->resource;

        return [
            'source' => $enrollment->source,
            'enrolled_at' => $enrollment->enrolled_at->toIso8601String(),
        ];
    }
}
