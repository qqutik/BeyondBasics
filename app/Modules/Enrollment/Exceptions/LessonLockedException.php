<?php

declare(strict_types=1);

namespace App\Modules\Enrollment\Exceptions;

use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The lesson is in the student's course but its time has not come yet (403). The answer says when it opens.
 */
final class LessonLockedException extends AccessDeniedHttpException
{
    public function __construct(private readonly DateTimeInterface $unlocksAt)
    {
        parent::__construct('This lesson is not open yet.');
    }

    public function render(): JsonResponse
    {
        return new JsonResponse([
            'message' => $this->getMessage(),
            'unlocks_at' => $this->unlocksAt->format(DateTimeInterface::ATOM),
        ], $this->getStatusCode());
    }
}
