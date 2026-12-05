<?php

declare(strict_types=1);

namespace App\Http\Controllers\Goodman;

use App\Services\Goodman\GoodmanApplication;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LegacyEndpointController
{
    public function __invoke(Request $request, GoodmanApplication $application): Response
    {
        return $request->query->has('checkout')
            ? (new CheckoutController)($request, $application)
            : (new TelegramWebhookController)($request, $application);
    }
}
