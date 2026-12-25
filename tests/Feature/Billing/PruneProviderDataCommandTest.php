<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Enums\PaymentProviderLogTypeEnum;
use App\Modules\Billing\Models\PaymentProviderLog;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\freezeSecond;

function providerLog(int $orderId, Carbon $createdAt): PaymentProviderLog
{
    $log = new PaymentProviderLog([
        'order_id' => $orderId,
        'provider' => PaymentProviderEnum::STRIPE,
        'type' => PaymentProviderLogTypeEnum::CHECKOUT_CREATE,
        'response' => ['id' => 'cs_1'],
    ]);
    $log->created_at = $createdAt;
    $log->save();

    return $log;
}

function agedWebhookEvent(string $id, Carbon $createdAt, ?Carbon $processedAt): WebhookEvent
{
    $webhookEvent = app(WebhookEventRepository::class)->storeOnce(
        PaymentProviderEnum::STRIPE,
        new WebhookEventDTO(id: $id, type: 'x', payload: ['email' => 'buyer@example.com']),
    );
    $webhookEvent->created_at = $createdAt;
    $webhookEvent->processed_at = $processedAt;
    $webhookEvent->save();

    return $webhookEvent;
}

function pruneProviderData(): string
{
    expect(Artisan::call('billing:prune'))->toBe(0);

    return Artisan::output();
}

it('deletes only provider logs older than 90 days', function () {
    freezeSecond();
    $orderId = billingOrder()->id;
    providerLog($orderId, now()->subDays(90)->subSecond());
    $kept = providerLog($orderId, now()->subDays(90));

    pruneProviderData();

    expect(PaymentProviderLog::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('deletes more logs than fit into one batch', function () {
    $row = [
        'order_id' => billingOrder()->id,
        'provider' => 'stripe',
        'type' => 'checkout_create',
        'response' => '{}',
        'created_at' => now()->subDays(91),
    ];
    PaymentProviderLog::query()->insert(array_fill(0, 1001, $row));

    expect(pruneProviderData())->toContain('Provider logs deleted: 1001')
        ->and(PaymentProviderLog::query()->count())->toBe(0);
});

it('clears the payload of events processed more than 90 days ago and keeps their rows', function () {
    freezeSecond();
    $old = agedWebhookEvent('evt_old', now()->subDays(91), now()->subDays(90)->subSecond());
    // Received long ago, but applied later: 90 days are counted from the processing.
    $recent = agedWebhookEvent('evt_recent', now()->subDays(91), now()->subDays(90));

    pruneProviderData();

    expect($old->refresh()->payload)->toBe([])
        ->and($old->event_id)->toBe('evt_old')
        ->and($old->isProcessed())->toBeTrue()
        ->and($recent->refresh()->payload)->toBe(['email' => 'buyer@example.com']);
});

it('keeps the payload of an event that is still not processed, however old', function () {
    $webhookEvent = agedWebhookEvent('evt_1', now()->subYear(), null);

    pruneProviderData();

    expect($webhookEvent->refresh()->payload)->toBe(['email' => 'buyer@example.com']);
});

it('does not clear the same event twice', function () {
    agedWebhookEvent('evt_1', now()->subDays(91), now()->subDays(91));

    expect(pruneProviderData())->toContain('Webhook events cleared: 1')
        ->and(pruneProviderData())->toContain('Webhook events cleared: 0');
});

it('does not process a cleared event again when it is delivered once more', function () {
    Queue::fake();
    $order = billingOrder();
    $event = stripeCheckoutEvent($order);
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    $webhookEvent = agedWebhookEvent('evt_1', now()->subDays(91), now()->subDays(91));
    pruneProviderData();

    postWebhook($body)->assertOk();

    Queue::assertNothingPushed();
    expect(WebhookEvent::query()->count())->toBe(1)
        ->and($webhookEvent->refresh()->payload)->toBe([]);
});

it('is scheduled once a day without overlapping', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'billing:prune'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('30 3 * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
