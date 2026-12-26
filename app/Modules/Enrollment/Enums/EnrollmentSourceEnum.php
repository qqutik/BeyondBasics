<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Enums;

/**
 * How the student got the course:
 *  - PURCHASE: paid for in Billing, always has an order item
 *  - FREE:     enrolled in a free course, Billing knows nothing about it
 */
enum EnrollmentSourceEnum: string
{
    case PURCHASE = 'purchase';
    case FREE = 'free';
}
