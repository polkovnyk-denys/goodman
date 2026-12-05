<?php

declare(strict_types=1);

namespace App\Http\Controllers\Goodman;

use App\Services\Goodman\GoodmanApplication;
use App\Services\Goodman\GoodmanConfig;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CheckoutController
{
    public function __invoke(Request $request, GoodmanApplication $application): Response
    {
        $action = $request->query('checkout');
        $store = $request->query('store');
        if ($action === 'tochka_oauth') {
            $state = $request->query('state');
            $store = is_string($state) && preg_match('/^(main|[1-9][0-9]{0,17})\.[a-f0-9]{64}$/D', $state, $match) ? $match[1] : null;
        }

        if (! is_string($action) || ! is_string($store) || GoodmanConfig::checkout($store) === null) {
            return response('', 404);
        }
        if ($store === 'main') {
            $bot = $application->mainBot();
        } else {
            $projects = $application->projects();
            $project = $projects->checkoutProject($store);
            if ($project === null) {
                return response('', 404);
            }
            $bot = $projects->bot($project);
        }

        return $bot->websiteCheckout($request, $action);
    }
}
