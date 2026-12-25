<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Services\PaymentService;
use App\Modules\Billing\Services\WebhookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Data of payment providers is needed to investigate problems, not forever: it may hold personal data of buyers.
 */
#[Signature('billing:prune')]
#[Description('Delete old payment provider logs and the content of old webhook events')]
final class PruneProviderDataCommand extends Command
{
    public function handle(PaymentService $paymentService, WebhookService $webhookService): int
    {
        $this->info("Provider logs deleted: {$paymentService->pruneLogs()}");
        $this->info("Webhook events cleared: {$webhookService->prunePayloads()}");

        return self::SUCCESS;
    }
}
