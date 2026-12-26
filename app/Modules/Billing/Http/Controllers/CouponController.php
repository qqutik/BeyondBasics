<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Http\Requests\Coupon\CouponIndexRequest;
use App\Modules\Billing\Http\Requests\Coupon\CouponRequest;
use App\Modules\Billing\Http\Requests\Coupon\CouponValidateRequest;
use App\Modules\Billing\Http\Resources\CouponDiscountResource;
use App\Modules\Billing\Http\Resources\CouponResource;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Services\CheckoutService;
use App\Modules\Billing\Services\CouponAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Everything except validate() is for admins, see the routes.
 */
final readonly class CouponController
{
    public function __construct(
        private CouponAdminService $couponAdminService,
        private CheckoutService $checkoutService,
    ) {}

    public function index(CouponIndexRequest $request): AnonymousResourceCollection
    {
        $coupons = $this->couponAdminService->findAll($request->toDTO());
        $authorDTOs = $this->couponAdminService->getAuthors(array_values($coupons->items()));

        return CouponResource::collection(
            $coupons->through(static fn (Coupon $coupon): CouponResource => (new CouponResource($coupon))
                ->withAuthors($authorDTOs)),
        );
    }

    public function show(int $couponId): CouponResource
    {
        return $this->toResource($this->couponAdminService->findOneById($couponId));
    }

    public function store(CouponRequest $request): JsonResponse
    {
        return $this->toResource($this->couponAdminService->store($request->toDTO()))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(CouponRequest $request, int $couponId): CouponResource
    {
        return $this->toResource($this->couponAdminService->update($request->toDTO(), $couponId));
    }

    public function destroy(int $couponId): CouponResource
    {
        return $this->toResource($this->couponAdminService->destroy($couponId));
    }

    public function validate(CouponValidateRequest $request): CouponDiscountResource
    {
        return new CouponDiscountResource($this->checkoutService->previewCoupon($request->toDTO()));
    }

    private function toResource(Coupon $coupon): CouponResource
    {
        return (new CouponResource($coupon))->withAuthors($this->couponAdminService->getAuthors([$coupon]));
    }
}
