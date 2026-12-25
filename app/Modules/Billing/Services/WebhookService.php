<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Jobs\ProcessWebhookJob;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\PaymentGatewayFactory;
use Illuminate\Support\Facades\DB;

/**
 * Incoming events of payment providers: stored at once, applied later by ProcessWebhookJob.
 */
final readonly class WebhookService
{
    public function __construct(
        private PaymentGatewayFactory $gatewayFactory,
        private WebhookEventRepository $repository,
        private OrderService $orderService,
    ) {}

    public function getSignatureHeader(PaymentProviderEnum $providerEnum): string
    {
        return $this->gatewayFactory->make($providerEnum)->getWebhookSignatureHeader();
    }

    /**
     * @param  string  $payload  raw request body: the signature is calculated from the exact bytes
     *
     * @throws InvalidWebhookException nothing is stored then
     */
    public function receive(PaymentProviderEnum $providerEnum, string $payload, string $signature): void
    {
        $eventDTO = $this->gatewayFactory->make($providerEnum)->parseWebhook($payload, $signature);
        $webhookEvent = $this->repository->storeOnce($providerEnum, $eventDTO);

        // Also for a repeated event that is not processed yet: its first job may have failed or never been queued.
        // An extra job is harmless, process() applies an event once.
        if (! $webhookEvent->isProcessed()) {
            ProcessWebhookJob::dispatch($webhookEvent->id);
        }
    }

    /**
     * Applies a stored event once. The changes and processed_at are saved in one transaction,
     * so a failure leaves the event unprocessed and the job can be repeated.
     */
    public function process(int $webhookEventId): void
    {
        DB::transaction(function () use ($webhookEventId): void {
            $webhookEvent = $this->repository->findOneByIdForUpdate($webhookEventId);

            if ($webhookEvent->isProcessed()) {
                return;
            }

            $sessionDTO = $this->gatewayFactory->make($webhookEvent->provider)
                ->findWebhookCheckout($webhookEvent->type, $webhookEvent->payload);

            // A type we do not handle counts as processed.
            if ($sessionDTO !== null) {
                $this->orderService->applyCheckout($webhookEvent->provider, $sessionDTO);
            }

            $this->repository->markAsProcessed($webhookEvent);
        });
    }
}
