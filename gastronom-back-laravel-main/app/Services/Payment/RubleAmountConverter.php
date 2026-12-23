<?php

namespace App\Services\Payment;

use App\Services\Payment\Exceptions\PaymentException;

final class RubleAmountConverter
{
    /**
     * transactions.amount is DECIMAL(10, 2). Reject non-strings even from weakly typed callers.
     */
    public static function toKopecks(mixed $amount): int
    {
        if (! is_string($amount) || ! preg_match('/\A(0|[1-9][0-9]{0,7})\.([0-9]{2})\z/', $amount, $parts)) {
            throw new PaymentException('Invalid transaction amount');
        }

        $rubles = (int) $parts[1];
        $kopecks = (int) $parts[2];

        if (($rubles === 0 && $kopecks === 0) || $rubles > intdiv(PHP_INT_MAX - $kopecks, 100)) {
            throw new PaymentException('Invalid transaction amount');
        }

        return $rubles * 100 + $kopecks;
    }
}
