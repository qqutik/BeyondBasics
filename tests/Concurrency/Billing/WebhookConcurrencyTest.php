<?php

declare(strict_types=1);

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Models\WebhookEvent;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\DTO\WebhookEventDTO;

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
