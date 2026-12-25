<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\OrderStatusEnum;
use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Events\OrderPaidEvent;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use App\Modules\Billing\Services\WebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

use function Pest\Laravel\assertDatabaseCount;

it('stores an event once when it is delivered several times at the same moment', function () {
    $sumOfIds = sumOfParallelRuns(8, static fn (): int => app(WebhookEventRepository::class)->storeOnce(
        PaymentProviderEnum::STRIPE,
        new WebhookEventDTO(id: 'evt_1', type: 'x', payload: []),
    )->id);

    assertDatabaseCount('webhook_events', 1);

    // No delivery failed, and each of them got the same row.
    expect($sumOfIds)->toBe(8 * WebhookEvent::query()->firstOrFail()->id);
});

it('completes an order once when several jobs process its payment at the same moment', function () {
    $order = billingOrder();
    billingOrderItem($order);

    // Different events, so the lock on the event itself does not help: only the lock on the order does.
    foreach (range(1, 8) as $number) {
        $payload = stripeCheckoutEvent($order, id: "evt_{$number}");
        app(WebhookEventRepository::class)->storeOnce(
            PaymentProviderEnum::STRIPE,
            new WebhookEventDTO(id: "evt_{$number}", type: 'checkout.session.completed', payload: $payload),
        );
    }

    $announced = sumOfParallelRuns(8, static function (): int {
        $announced = 0;
        Event::listen(OrderPaidEvent::class, static function () use (&$announced): void {
            $announced++;
        });

        // Every worker takes an event of its own: the lock is held until its connection closes.
        $webhookEvent = WebhookEvent::query()->orderBy('id')->get()->firstOrFail(
            static fn (WebhookEvent $event): bool => DB::scalar('SELECT pg_try_advisory_lock(?)', [$event->id]) === true,
        );
        app(WebhookService::class)->process($webhookEvent->id);

        return $announced;
    });

    expect($announced)->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatusEnum::SUCCESS)
        ->and(WebhookEvent::query()->whereNull('processed_at')->count())->toBe(0);
});
