<?php

declare(strict_types=1);

namespace App\Services\Goodman\Payments\Gateways;

use App\Services\Goodman\Payments\GoodmanCheckout;
use Closure;

final class PayKeeperGateway extends Gateway
{
    public static function create(string $provider, array $keys, array $order, Closure $request, array $urls, array $buyer): array
    {
        $ref = $order['reference'];
        $amount = GoodmanCheckout::textAmount($order['cents']);
        $name = $order['title'];
        $id = $keys['apiKey'];
        $secret = $keys['secret'];
        $fields = ['sum' => $amount, 'clientid' => $ref, 'orderid' => $ref, 'service_name' => $name];

        return ['id' => $ref, 'url' => $id, 'fields' => $fields + ['sign' => hash('sha256', $amount.$ref.$ref.$name.$secret)]];
    }

    public static function callback(string $provider, array $keys, string $raw, array $server, array $query, Closure $request, Closure $find): array
    {
        $secret = $keys['secret'];
        $data = self::postFields($raw);
        $transfer = $data['id'] ?? '';
        $cents = GoodmanCheckout::cents($data['sum'] ?? '');
        $ref = $data['orderid'] ?? '';
        if ($cents === null || $ref === '' || ($data['clientid'] ?? '') !== $ref || $transfer === ''
            || ! hash_equals(md5($transfer.GoodmanCheckout::textAmount($cents).$ref.$ref.$secret), $data['key'] ?? '')) {
            self::invalid();
        }

        return self::acknowledgment('OK '.md5($transfer.$secret))
            + self::signal($ref, $ref, $cents, 'RUB', $transfer);
    }
}
