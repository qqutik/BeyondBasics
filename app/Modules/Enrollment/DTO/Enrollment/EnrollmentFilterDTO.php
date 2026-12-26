<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\DTO\Enrollment;

use App\Modules\Enrollment\DTO\BaseDTO;

final class EnrollmentFilterDTO extends BaseDTO
{
    public function __construct(public readonly int $perPage) {}
}
