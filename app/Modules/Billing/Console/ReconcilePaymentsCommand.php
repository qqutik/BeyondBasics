<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Services\PaymentReconciliationService;
use App\Modules\Billing\Services\RefundService;
use App\Modules\Billing\Services\WebhookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The safety net for webhooks that were lost or could not be applied. Safe to run at any time.
 */
#[Signature('billing:reconcile')]
#[Description('Finish what lost payment webhooks should have done')]
final class ReconcilePaymentsCommand extends Command
{
    public function handle(
        WebhookService $webhookService,
        RefundService $refundService,
        PaymentReconciliationService $reconciliationService,
    ): int {
        $this->info("Webhook events queued again: {$webhookService->requeueStuck()}");
        $this->info("Refunds queued again: {$refundService->requeueUnsent()}");
        $this->info("Accepted refunds checked: {$reconciliationService->syncAcceptedRefunds()}");
        $this->info("Refunds of closed orders repeated: {$reconciliationService->retryClosedOrderRefunds()}");
        $this->info("Unfinished orders checked: {$reconciliationService->syncStaleOrders()}");

        return self::SUCCESS;
    }
}
