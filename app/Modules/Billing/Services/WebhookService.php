<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Exceptions\InvalidWebhookException;
use App\Modules\Billing\Jobs\ProcessWebhookJob;
use App\Modules\Billing\Repositories\WebhookEventRepository;
use App\Modules\Billing\Sdk\PaymentGatewayFactory;
use Illuminate\Support\Facades\Config;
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
        private RefundService $refundService,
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
     * Queues again the events whose job was lost or has used up its attempts.
     *
     * @return int how many events were queued
     */
    public function requeueStuck(): int
    {
        $queuedBefore = now()->subMinutes(Config::integer('billing.reconciliation.webhook_stuck_minutes'));
        $queued = 0;

        foreach ($this->repository->findStuck($queuedBefore) as $webhookEvent) {
            // Marked first: while no worker is running, every run would add one more job for the same event.
            $this->repository->markAsQueued($webhookEvent);
            ProcessWebhookJob::dispatch($webhookEvent->id);
            $queued++;
        }

        return $queued;
    }

    /**
     * Removes the content of the events that were processed before the retention period.
     * An unprocessed event keeps it: it still has to be applied.
     *
     * @return int how many events were cleared
     */
    public function prunePayloads(): int
    {
        $processedBefore = now()->subDays(Config::integer('billing.retention.days'));
        $batch = Config::integer('billing.retention.batch');
        $total = 0;

        do {
            $cleared = $this->repository->clearPayloads($processedBefore, $batch);
            $total += $cleared;
        } while ($cleared === $batch);

        return $total;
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

            $gateway = $this->gatewayFactory->make($webhookEvent->provider);
            $sessionDTO = $gateway->findWebhookCheckout($webhookEvent->type, $webhookEvent->payload);
            $refundDTO = $gateway->findWebhookRefund($webhookEvent->type, $webhookEvent->payload);

            // A type we do not handle counts as processed.
            if ($sessionDTO !== null) {
                $this->orderService->applyCheckout($webhookEvent->provider, $sessionDTO);
            } elseif ($refundDTO !== null) {
                $this->refundService->applyWebhook($refundDTO);
            }

            $this->repository->markAsProcessed($webhookEvent);
        });
    }
}
