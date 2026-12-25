<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Jobs\ProcessWebhookJob;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;
use App\Modules\Billing\Services\WebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\call;
use function Pest\Laravel\freezeSecond;
use function Pest\Laravel\travel;

use Stripe\WebhookSignature;
use Symfony\Component\HttpFoundation\Response;

const WEBHOOK_SECRET = 'whsec_not_a_real_secret';

beforeEach(function () {
    config(['services.stripe.webhook_secret' => WEBHOOK_SECRET]);
});

function webhookBody(string $type = 'checkout.session.completed'): string
{
    // The spaces matter: a body that was decoded and encoded again would not match the signature.
    return '{ "id": "evt_1", "object": "event", "type": "'.$type.'", "data": {"object": {"id": "cs_1"}} }';
}

/**
 * Posts the exact bytes, like the provider does.
 *
 * @return TestResponse<Response>
 */
function postWebhook(string $body, ?string $signature = null, string $provider = 'stripe'): TestResponse
{
    return call('POST', "/api/webhooks/{$provider}", server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => $signature ?? WebhookSignature::generateSignatureHeader($body, WEBHOOK_SECRET),
    ], content: $body);
}

function storedWebhookEvent(string $type = 'checkout.session.completed'): WebhookEvent
{
    return app(WebhookEventRepository::class)->storeOnce(
        PaymentProviderEnum::STRIPE,
        new WebhookEventDTO(id: 'evt_1', type: $type, payload: ['id' => 'evt_1']),
    );
}

it('stores a signed event without a login and queues its processing', function () {
    Queue::fake([ProcessWebhookJob::class]);

    postWebhook(webhookBody())->assertOk()->assertContent('');

    assertDatabaseCount('webhook_events', 1);
    $webhookEvent = WebhookEvent::query()->firstOrFail();

    expect($webhookEvent->provider)->toBe(PaymentProviderEnum::STRIPE)
        ->and($webhookEvent->event_id)->toBe('evt_1')
        ->and($webhookEvent->type)->toBe('checkout.session.completed')
        ->and($webhookEvent->payload)->toEqual(json_decode(webhookBody(), true))
        ->and($webhookEvent->processed_at)->toBeNull();

    Queue::assertPushed(ProcessWebhookJob::class, static fn (ProcessWebhookJob $job): bool => $job->webhookEventId === $webhookEvent->id);
});

it('returns 400 and stores nothing when the signature is not valid', function (Closure $signature) {
    Queue::fake([ProcessWebhookJob::class]);
    $header = $signature(webhookBody());

    postWebhook(webhookBody(), is_string($header) ? $header : '')->assertBadRequest();

    assertDatabaseCount('webhook_events', 0);
    Queue::assertNotPushed(ProcessWebhookJob::class);
})->with([
    'other secret' => [fn (string $body): string => WebhookSignature::generateSignatureHeader($body, 'whsec_other')],
    'expired' => [fn (string $body): string => WebhookSignature::generateSignatureHeader($body, WEBHOOK_SECRET, time() - 3600)],
    'no signature' => [fn (): string => ''],
]);

it('returns 404 for a provider it does not know', function () {
    postWebhook(webhookBody(), provider: 'paypal')->assertNotFound();

    assertDatabaseCount('webhook_events', 0);
});

it('does nothing when a processed event is delivered again', function () {
    Queue::fake([ProcessWebhookJob::class]);
    app(WebhookService::class)->process(storedWebhookEvent()->id);

    postWebhook(webhookBody())->assertOk();

    assertDatabaseCount('webhook_events', 1);
    Queue::assertNotPushed(ProcessWebhookJob::class);
});

it('queues an unprocessed event again when it is delivered again', function () {
    Queue::fake([ProcessWebhookJob::class]);

    postWebhook(webhookBody())->assertOk();
    postWebhook(webhookBody())->assertOk();

    assertDatabaseCount('webhook_events', 1);
    Queue::assertPushedTimes(ProcessWebhookJob::class, 2);
});

it('keeps events of different providers with the same id apart', function () {
    $row = ['event_id' => 'evt_1', 'type' => 'x', 'payload' => '{}'];

    DB::table('webhook_events')->insert([['provider' => 'stripe', ...$row], ['provider' => 'other', ...$row]]);

    assertDatabaseCount('webhook_events', 2);
});

it('marks an event of an unknown type as processed', function () {
    freezeSecond();
    $webhookEvent = storedWebhookEvent('something.new');

    ProcessWebhookJob::dispatchSync($webhookEvent->id);

    expect($webhookEvent->refresh()->processed_at?->equalTo(now()))->toBeTrue();
});

it('does not process an event twice', function () {
    freezeSecond();
    $webhookEvent = storedWebhookEvent();
    ProcessWebhookJob::dispatchSync($webhookEvent->id);
    $processedAt = $webhookEvent->refresh()->processed_at;

    travel(5)->minutes();
    ProcessWebhookJob::dispatchSync($webhookEvent->id);

    expect($webhookEvent->refresh()->processed_at)->toEqual($processedAt);
});

it('leaves the event unprocessed when the job fails, and a retry processes it', function () {
    $webhookEvent = storedWebhookEvent();

    // Fails after the row has been updated: only a rollback can leave processed_at empty.
    WebhookEvent::updated(static fn () => throw new RuntimeException('The worker has failed.'));

    expect(fn () => ProcessWebhookJob::dispatchSync($webhookEvent->id))->toThrow(RuntimeException::class, 'The worker has failed.')
        ->and($webhookEvent->refresh()->processed_at)->toBeNull();

    WebhookEvent::flushEventListeners();
    ProcessWebhookJob::dispatchSync($webhookEvent->id);

    expect($webhookEvent->refresh()->processed_at)->not->toBeNull();
});

it('retries a failed job with growing delays, within the reservation time of the queue', function () {
    $job = new ProcessWebhookJob(1);

    expect($job->tries)->toBe(5)
        ->and($job->backoff)->toBe([10, 60, 300, 900])
        ->and($job->timeout)->toBeLessThan(config()->integer('queue.connections.database.retry_after'));
});
