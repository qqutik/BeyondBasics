<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Repositories\CouponRepository;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CouponService
{
    private const string ONCE_PER_USER_INDEX = 'orders_coupon_once_per_user';

    private const string COUPON_FOREIGN_KEY = 'orders_coupon_id_foreign';

    public function __construct(
        private CouponRepository $repository,
        private OrderRepository $orderRepository,
    ) {}

    /**
     * The coupon, if this user can use it now for at least one of the courses. Reserves nothing:
     * the limits are finally decided by reserve().
     *
     * @param  string  $code  upper case, as stored
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     *
     * @throws ValidationException
     */
    public function findUsableByCode(string $code, array $courseDTOs, int $userId): Coupon
    {
        $coupon = $this->repository->findOneByCode($code);

        // One answer for "no such code" and "not active", so codes cannot be guessed by the difference.
        if ($coupon === null || ! $coupon->isValidAt(now())) {
            $this->refuseAsNotActive();
        }

        $coveredCourseDTOs = array_filter(
            $courseDTOs,
            static fn (CourseDirectoryDTO $courseDTO): bool => $coupon->appliesTo($courseDTO->id, $courseDTO->authorId),
        );

        if ($coveredCourseDTOs === []) {
            $this->refuse('The coupon does not apply to the selected courses.');
        }

        foreach ($coveredCourseDTOs as $courseDTO) {
            if ($coupon->currency !== null && $coupon->currency !== $courseDTO->currency) {
                $this->refuse('The coupon is for another currency.');
            }
        }

        if ($this->orderRepository->hasPaidWithCoupon($userId, $coupon->id)) {
            $this->refuseAsAlreadyUsed();
        }

        // The last use may be held by the buyer's own unpaid order: a new checkout cancels it and frees the coupon.
        if (! $coupon->hasUsesLeft() && $this->orderRepository->findOnePending($userId)?->coupon_id !== $coupon->id) {
            $this->refuseAsUsedUp();
        }

        return $coupon;
    }

    /**
     * Creates the order and takes one use of its coupon in one transaction: either both happen or none.
     *
     * The order goes first. Abandoning an order locks order → coupon; taking the coupon before the insert
     * would be the opposite order and could deadlock with it.
     *
     * @template TOrder
     *
     * @param  Closure(): TOrder  $createOrder
     * @return TOrder
     *
     * @throws ValidationException no uses left, or the user already holds or used the coupon
     */
    public function reserve(Coupon $coupon, Closure $createOrder): mixed
    {
        try {
            return DB::transaction(function () use ($coupon, $createOrder): mixed {
                $order = $createOrder();

                if (! $this->repository->reserve($coupon->id)) {
                    $this->refuseAsUsedUp();
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Two parallel checkouts passed findUsableByCode(). Other unique indexes are not about the coupon.
            if ($exception->index !== self::ONCE_PER_USER_INDEX) {
                throw $exception;
            }

            $this->refuseAsAlreadyUsed();
        } catch (QueryException $exception) {
            // An admin deleted the coupon after findUsableByCode().
            if (! str_contains($exception->getMessage(), self::COUPON_FOREIGN_KEY)) {
                throw $exception;
            }

            $this->refuseAsNotActive();
        }
    }

    private function refuseAsNotActive(): never
    {
        $this->refuse('The coupon does not exist or is not active.');
    }

    private function refuseAsAlreadyUsed(): never
    {
        $this->refuse('You have already used this coupon.');
    }

    private function refuseAsUsedUp(): never
    {
        $this->refuse('The coupon has no uses left.');
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['coupon_code' => $message]);
    }
}
