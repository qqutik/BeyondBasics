<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Enums\PaymentProviderEnum;
use App\Modules\Billing\Services\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final readonly class WebhookController
{
    public function __construct(private WebhookService $service) {}

    public function store(Request $request, PaymentProviderEnum $provider): Response
    {
        $this->service->receive(
            $provider,
            $request->getContent(),
            $request->headers->get($this->service->getSignatureHeader($provider)) ?? '',
        );

        return response()->noContent(Response::HTTP_OK);
    }
}
