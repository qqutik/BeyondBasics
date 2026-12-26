<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\DTO\Coupon\CouponValidateDTO;
use App\Modules\Billing\DTO\Order\CheckoutDTO;
use App\Modules\Billing\DTO\Order\CheckoutResultDTO;
use App\Modules\Billing\DTO\Order\OrderAmountsDTO;
use App\Modules\Billing\DTO\Order\OrderItemAmountsDTO;
use App\Modules\Billing\Enums\CheckoutSessionStatusEnum;
use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Exceptions\CheckoutConflictException;
use App\Modules\Billing\Exceptions\PaymentProviderException;
use App\Modules\Billing\Models\Coupon;
use App\Modules\Billing\Models\Order;
use App\Modules\Billing\Models\OrderItem;
use App\Modules\Billing\Repositories\OrderRepository;
use App\Modules\Billing\Sdk\DTO\CheckoutLineItemDTO;
use App\Modules\Billing\Sdk\DTO\CheckoutSessionRequestDTO;
use App\Modules\Catalog\Contracts\CourseDirectoryContract;
use App\Modules\Catalog\DTO\Course\CourseDirectoryDTO;
use App\Modules\Enrollment\Contracts\EnrollmentContract;
use App\Shared\ValueObjects\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Turns a cart into an order and a payment page. Calls to the provider are made outside DB transactions,
 * so every step has to survive a parallel checkout or a payment that happens in between.
 */
final readonly class CheckoutService
{
    private const string ONE_PENDING_INDEX = 'orders_one_pending_per_user';

    public function __construct(
        private CourseDirectoryContract $courseDirectoryContract,
        private EnrollmentContract $enrollmentContract,
        private CouponService $couponService,
        private OrderPricingService $orderPricingService,
        private OrderService $orderService,
        private PaymentService $paymentService,
        private OrderRepository $orderRepository,
    ) {}

    /**
     * @throws ValidationException the courses or the coupon cannot be bought or used
     * @throws CheckoutConflictException
     * @throws PaymentProviderException
     */
    public function checkout(CheckoutDTO $checkoutDTO): CheckoutResultDTO
    {
        $courseDTOs = $this->getPurchasableCourses($checkoutDTO->userId, $checkoutDTO->courseIds);

        // Before the coupon check: the previous order may hold the last use of the same coupon.
        $this->closePreviousOrder($checkoutDTO->userId);

        $coupon = $checkoutDTO->couponCode === null
            ? null
            : $this->couponService->findUsableByCode($checkoutDTO->couponCode, $courseDTOs, $checkoutDTO->userId);
        $amountsDTO = $this->calculate($courseDTOs, $coupon);

        $order = $this->createOrder($checkoutDTO, $courseDTOs, $coupon, $amountsDTO);

        if ($amountsDTO->total->isZero()) {
            return new CheckoutResultDTO($order->uuid, OrderStatusEnum::SUCCESS, checkoutUrl: null);
        }

        return $this->openPaymentPage($order, $courseDTOs, $amountsDTO);
    }

    /**
     * What a checkout of these courses with the coupon would cost now. Refuses what the checkout would refuse,
     * but reserves nothing and leaves the buyer's pending order alone.
     *
     * @throws ValidationException
     */
    public function previewCoupon(CouponValidateDTO $couponValidateDTO): OrderAmountsDTO
    {
        $courseDTOs = $this->getPurchasableCourses($couponValidateDTO->userId, $couponValidateDTO->courseIds);
        $coupon = $this->couponService
            ->findUsableByCode($couponValidateDTO->couponCode, $courseDTOs, $couponValidateDTO->userId);

        return $this->calculate($courseDTOs, $coupon);
    }

    /**
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     */
    private function calculate(array $courseDTOs, ?Coupon $coupon): OrderAmountsDTO
    {
        $amountsDTO = $this->orderPricingService
            ->calculate($courseDTOs, $coupon, Config::integer('billing.platform_fee_bps'));
        $this->assertPayable($amountsDTO->total);

        return $amountsDTO;
    }

    /**
     * @param  list<int>  $courseIds
     * @return array<int, CourseDirectoryDTO> in the order of the request
     */
    private function getPurchasableCourses(int $userId, array $courseIds): array
    {
        $foundDTOs = $this->courseDirectoryContract->findMany($courseIds);
        $courseDTOs = [];

        foreach ($courseIds as $courseId) {
            $courseDTO = $foundDTOs[$courseId] ?? null;

            // One answer for "no such course" and "not on sale": drafts of other authors are not revealed.
            if ($courseDTO === null || ! $courseDTO->isPublished() || $courseDTO->publishedVersionId === null) {
                $this->refuse("Course {$courseId} is not available.");
            }

            if ($courseDTO->isFree()) {
                $this->refuse("Course {$courseId} is free, it does not need a checkout.");
            }

            if ($courseDTO->isOwnedBy($userId)) {
                $this->refuse("Course {$courseId} is your own.");
            }

            if ($courseDTO->currency !== ($courseDTOs[0] ?? $courseDTO)->currency) {
                $this->refuse('All courses of one order must have the same currency.');
            }

            $courseDTOs[] = $courseDTO;
        }

        $this->assertNotTooExpensive($courseDTOs);
        // Here, so a refused checkout does not cancel the previous order. Checked again in createOrder().
        $this->assertNotBought($userId, $courseIds);

        return $courseDTOs;
    }

    /**
     * Only one pending order per buyer: the newest checkout wins. The session is closed first,
     * otherwise the buyer could still pay for a canceled order.
     */
    private function closePreviousOrder(int $userId): void
    {
        $order = $this->orderRepository->findOnePending($userId);

        if ($order === null) {
            return;
        }

        if ($order->checkout_id !== null) {
            $this->closeSession($order, $order->checkout_id);
        }

        $this->orderService->abandon($order->id, OrderStatusEnum::CANCELED);

        if ($order->checkout_id === null) {
            // A parallel request may have saved its session after we read the order and before we canceled it.
            // Later it cannot: attachCheckout() accepts only a pending order.
            $checkoutId = $this->orderRepository->findOneById($order->id)->checkout_id;

            if ($checkoutId !== null) {
                $this->closeSession($order, $checkoutId);
            }
        }
    }

    private function closeSession(Order $order, string $checkoutId): void
    {
        try {
            $this->paymentService->expireCheckout($order, $checkoutId);
        } catch (PaymentProviderException $exception) {
            // No response at all: asking again would only make the buyer wait longer.
            if ($exception->httpStatus === null) {
                throw $exception;
            }

            // Nobody can pay in a session the provider does not know.
            if ($exception->isNotFound()) {
                return;
            }

            // Refused: most likely the session is not open anymore. Being paid and being expired are not the same.
            match ($this->paymentService->getCheckout($order, $checkoutId)->status) {
                CheckoutSessionStatusEnum::EXPIRED => null,
                CheckoutSessionStatusEnum::COMPLETE => throw CheckoutConflictException::alreadyPaid(),
                CheckoutSessionStatusEnum::OPEN => throw $exception,
            };
        }
    }

    /**
     * Before the prices are added up for the order: a larger sum fits neither the provider nor the columns of orders.
     *
     * @param  list<CourseDirectoryDTO>  $courseDTOs
     */
    private function assertNotTooExpensive(array $courseDTOs): void
    {
        $maximum = Config::integer('billing.checkout.max_subtotal');

        if (array_sum(array_column($courseDTOs, 'price')) > $maximum) {
            $this->refuse("The courses must cost at most {$courseDTOs[0]->currency->format($maximum)} together.");
        }
    }

    private function assertPayable(Money $total): void
    {
        $minimum = Money::of(
            Config::integer("billing.checkout.min_totals.{$total->currency()->value}"),
            $total->currency(),
        );

        if (! $total->isZero() && $total->lessThan($minimum)) {
            $this->refuse("The order total must be at least {$minimum->format()}.");
        }
    }

    /**
     * The order, its items and the coupon use, all or nothing. An order that costs nothing is paid at once.
     *
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     */
    private function createOrder(
        CheckoutDTO $checkoutDTO,
        array $courseDTOs,
        ?Coupon $coupon,
        OrderAmountsDTO $amountsDTO,
    ): Order {
        $create = function () use ($checkoutDTO, $courseDTOs, $coupon, $amountsDTO): Order {
            $order = new Order([
                'provider' => $checkoutDTO->provider,
                'user_id' => $checkoutDTO->userId,
                'subtotal' => $amountsDTO->subtotal->amount(),
                'discount' => $amountsDTO->discount->amount(),
                'total' => $amountsDTO->total->amount(),
                'currency' => $amountsDTO->total->currency(),
                'coupon_id' => $coupon?->id,
            ]);
            $this->orderRepository->store($order, $this->makeItems($courseDTOs, $amountsDTO));

            // Again, now that no other order of the buyer can be pending: one could have been paid
            // since the first check, and the same course would be sold twice.
            $this->assertNotBought($checkoutDTO->userId, $checkoutDTO->courseIds);

            if ($amountsDTO->total->isZero()) {
                $this->orderService->markAsPaid($order->id);
            }

            return $order;
        };

        try {
            return $coupon === null ? DB::transaction($create) : $this->couponService->reserve($coupon, $create);
        } catch (UniqueConstraintViolationException $exception) {
            throw $exception->index === self::ONE_PENDING_INDEX
                ? CheckoutConflictException::parallelCheckout()
                : $exception;
        }
    }

    /**
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     * @return list<OrderItem>
     */
    private function makeItems(array $courseDTOs, OrderAmountsDTO $amountsDTO): array
    {
        $courseDTOs = array_column($courseDTOs, null, 'id');

        return array_map(static fn (OrderItemAmountsDTO $itemDTO): OrderItem => new OrderItem([
            'course_id' => $itemDTO->courseId,
            // The same DTO the price came from, so the version always belongs to the course.
            'course_version_id' => $courseDTOs[$itemDTO->courseId]->publishedVersionId,
            'author_id' => $courseDTOs[$itemDTO->courseId]->authorId,
            'price' => $itemDTO->price->amount(),
            'discount' => $itemDTO->discount->amount(),
            'author_share' => $itemDTO->authorShare->amount(),
            'platform_fee' => $itemDTO->platformFee->amount(),
        ]), $amountsDTO->items);
    }

    /**
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     */
    private function openPaymentPage(Order $order, array $courseDTOs, OrderAmountsDTO $amountsDTO): CheckoutResultDTO
    {
        try {
            $sessionDTO = $this->paymentService
                ->createCheckout($order, $this->makeSessionRequest($order, $courseDTOs, $amountsDTO));
        } catch (PaymentProviderException $exception) {
            // The session may exist after a timeout, but nobody has its URL, so it cannot be paid.
            $this->orderService->abandon($order->id, OrderStatusEnum::FAILED);

            throw $exception;
        }

        if (! $this->orderService->attachCheckout($order->id, $sessionDTO->id)) {
            // A newer checkout canceled this order while the provider was creating the session.
            $this->closeSession($order, $sessionDTO->id);

            throw CheckoutConflictException::parallelCheckout();
        }

        return new CheckoutResultDTO($order->uuid, OrderStatusEnum::PENDING, $sessionDTO->url);
    }

    /**
     * @param  array<int, CourseDirectoryDTO>  $courseDTOs
     */
    private function makeSessionRequest(
        Order $order,
        array $courseDTOs,
        OrderAmountsDTO $amountsDTO,
    ): CheckoutSessionRequestDTO {
        $titles = array_column($courseDTOs, 'title', 'id');
        $lineItemDTOs = array_map(static fn (OrderItemAmountsDTO $itemDTO): CheckoutLineItemDTO => new CheckoutLineItemDTO(
            title: $titles[$itemDTO->courseId],
            price: $itemDTO->price->subtract($itemDTO->discount),
        ), $amountsDTO->items);

        if ($lineItemDTOs === []) {
            throw new LogicException('An order always has items.');
        }

        return new CheckoutSessionRequestDTO(
            orderUuid: $order->uuid,
            lineItems: $lineItemDTOs,
            successUrl: $this->getReturnUrl('success_path', $order),
            cancelUrl: $this->getReturnUrl('cancel_path', $order),
            expiresAt: now()->addMinutes(Config::integer('billing.checkout.ttl_minutes'))->toDateTimeImmutable(),
        );
    }

    private function getReturnUrl(string $pathKey, Order $order): string
    {
        return rtrim(Config::string('app.frontend_url'), '/')
            .str_replace('{uuid}', $order->uuid, Config::string("billing.checkout.{$pathKey}"));
    }

    /**
     * Both checks are needed. The orders know about a payment at once, while the access is given through a queue.
     * The access also covers a course the student enrolled in while it was free.
     *
     * @param  list<int>  $courseIds
     */
    private function assertNotBought(int $userId, array $courseIds): void
    {
        if ($this->orderRepository->hasBoughtAny($userId, $courseIds)) {
            $this->refuse('You have already bought one of these courses.');
        }

        if ($this->enrollmentContract->hasAccessToAny($userId, $courseIds)) {
            $this->refuse('You already have access to one of these courses.');
        }
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['course_ids' => $message]);
    }
}
