<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Coupon\CouponDTO;
use App\Modules\Billing\DTO\Coupon\CouponFilterDTO;
use App\Modules\Billing\Enums\CouponTypeEnum;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Repositories\CouponRepository;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Identity\Contracts\UserDirectoryContract;
use App\Modules\Identity\DTO\User\UserDirectoryDTO;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Coupons as admins manage them. What a buyer does with a coupon is in CouponService.
 */
final readonly class CouponAdminService
{
    private const string UNIQUE_CODE_INDEX = 'coupons_code_unique';

    /**
     * What an order was priced with: it must stay readable from the coupon afterwards.
     */
    private const array FROZEN_AFTER_USE = ['code', 'type', 'value', 'currency'];

    public function __construct(
        private CouponRepository $repository,
        private OrderRepository $orderRepository,
        private CourseDirectoryContract $courseDirectoryContract,
        private UserDirectoryContract $userDirectoryContract,
    ) {}

    /**
     * @return LengthAwarePaginator<int, Coupon>
     */
    public function findAll(CouponFilterDTO $filterDTO): LengthAwarePaginator
    {
        return $this->repository->findAll($filterDTO);
    }

    public function findOneById(int $couponId): Coupon
    {
        return $this->repository->findOneById($couponId);
    }

    /**
     * Authors the coupons are limited to. A deleted user is missing from the result.
     *
     * @param  list<Coupon>  $coupons
     * @return array<int, UserDirectoryDTO> keyed by user id
     */
    public function getAuthors(array $coupons): array
    {
        $userIds = array_map(static fn (Coupon $coupon): ?int => $coupon->user_id, $coupons);

        return $this->userDirectoryContract->findMany(array_values(array_unique(array_filter($userIds))));
    }

    /**
     * @throws ValidationException
     */
    public function store(CouponDTO $couponDTO): Coupon
    {
        return $this->save(new Coupon, $couponDTO);
    }

    /**
     * Changes only the sent fields.
     *
     * @throws ValidationException
     */
    public function update(CouponDTO $couponDTO, int $couponId): Coupon
    {
        // The lock also stops new orders with this coupon: their foreign key check waits for it.
        return DB::transaction(
            fn (): Coupon => $this->save($this->repository->findOneByIdForUpdate($couponId), $couponDTO),
        );
    }

    /**
     * @throws ValidationException
     */
    public function destroy(int $couponId): Coupon
    {
        return DB::transaction(function () use ($couponId): Coupon {
            $coupon = $this->repository->findOneByIdForUpdate($couponId);

            if ($this->orderRepository->hasAnyWithCoupon($coupon->id)) {
                $this->refuse('coupon', 'The coupon has orders and cannot be deleted. Set expires_at to turn it off.');
            }

            $this->repository->destroy($coupon);

            return $coupon;
        });
    }

    private function save(Coupon $coupon, CouponDTO $couponDTO): Coupon
    {
        $coupon->fill(array_filter(
            $couponDTO->toArray(),
            static fn (string $field): bool => $field !== 'author_uuid' && $couponDTO->has($field),
            ARRAY_FILTER_USE_KEY,
        ));

        if ($couponDTO->has('author_uuid')) {
            $coupon->user_id = $this->getAuthorId($coupon, $couponDTO->authorUuid);
        }

        $this->assertNotFrozen($coupon);
        $this->assertConsistent($coupon);
        $this->assertCourse($coupon);

        try {
            // Its own transaction: after a failed INSERT Postgres refuses everything else in the outer one.
            DB::transaction(fn () => $this->repository->save($coupon));
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== self::UNIQUE_CODE_INDEX) {
                throw $exception;
            }

            $this->refuse('code', 'A coupon with this code already exists.');
        }

        return $coupon;
    }

    private function getAuthorId(Coupon $coupon, ?string $authorUuid): ?int
    {
        if ($authorUuid === null) {
            return null;
        }

        $authorDTO = $this->userDirectoryContract->findOneByUuid($authorUuid);

        // Someone who is not an author anymore may stay on the coupon, but cannot be put on it.
        if ($authorDTO === null || ($authorDTO->id !== $coupon->user_id && ! $authorDTO->isAuthor())) {
            $this->refuse('author_uuid', 'The author does not exist.');
        }

        return $authorDTO->id;
    }

    private function assertNotFrozen(Coupon $coupon): void
    {
        if (! $coupon->exists) {
            return;
        }

        $changed = array_keys(Arr::only($coupon->getDirty(), self::FROZEN_AFTER_USE));

        // Any order counts, also an unpaid one: its discount was calculated with these values.
        if ($changed !== [] && $this->orderRepository->hasAnyWithCoupon($coupon->id)) {
            throw ValidationException::withMessages(
                array_fill_keys($changed, 'This cannot be changed: the coupon already has orders.'),
            );
        }
    }

    /**
     * The same rules as the CHECK constraints of the table. An update sends only a part of the fields,
     * so they can be compared only after they are merged with the saved ones.
     */
    private function assertConsistent(Coupon $coupon): void
    {
        if ($coupon->type === CouponTypeEnum::PERCENT) {
            if ($coupon->value > 100) {
                $this->refuse('value', 'A percent coupon cannot give more than 100%.');
            }

            if ($coupon->currency !== null) {
                $this->refuse('currency', 'A percent coupon has no currency.');
            }
        }

        if ($coupon->type === CouponTypeEnum::FIXED && $coupon->currency === null) {
            $this->refuse('currency', 'A fixed coupon needs a currency.');
        }

        if ($coupon->max_uses !== null && $coupon->max_uses < $coupon->used_count) {
            $this->refuse('max_uses', "The coupon has already been used {$coupon->used_count} times.");
        }

        if ($coupon->valid_from !== null && $coupon->expires_at?->lte($coupon->valid_from) === true) {
            $this->refuse('expires_at', 'The coupon must expire after it starts.');
        }
    }

    /**
     * Only when the limits change: a coupon of a course that was deleted later can still be turned off.
     */
    private function assertCourse(Coupon $coupon): void
    {
        if ($coupon->course_id === null || ! $coupon->isDirty(['course_id', 'user_id'])) {
            return;
        }

        $courseDTO = $this->courseDirectoryContract->findOneById($coupon->course_id);

        if ($courseDTO === null) {
            $this->refuse('course_id', 'The course does not exist.');
        }

        if ($coupon->user_id !== null && ! $courseDTO->isOwnedBy($coupon->user_id)) {
            $this->refuse('course_id', 'The course belongs to another author, the coupon would never apply.');
        }
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
