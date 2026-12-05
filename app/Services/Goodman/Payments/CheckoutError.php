<?php

declare(strict_types=1);

namespace App\Services\Goodman\Payments;

use App\Services\Goodman\GoodmanLocale;
use RuntimeException;

final class CheckoutError extends RuntimeException
{
    public static function buyer(string $key, int $status): self
    {
        $error = new self(GoodmanLocale::text(GoodmanLocale::DEFAULT, $key), $status);
        $error->buyerKey = $key;

        return $error;
    }

    private ?string $buyerKey = null;

    public function buyerMessage(string $locale): string
    {
        if ($this->buyerKey !== null) {
            return GoodmanLocale::text($locale, $this->buyerKey);
        }

        return $locale === GoodmanLocale::DEFAULT ? $this->getMessage() : GoodmanLocale::text($locale, 'checkout_error');
    }
}
