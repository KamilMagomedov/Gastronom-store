<?php

namespace App\Services\Payment;

use App\Enums\Currency;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Payment\Exceptions\PaymentException;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class TinkoffPaymentLink
{
    /** @return HasMany<Transaction, Order> */
    public static function attemptsFor(Order $order): HasMany
    {
        $attempts = $order->transactions()->where('gateway', 'tinkoff');

        // MySQL 5.7 renders both 1999.0 and 1999 as "1999" when reading the JSON document.
        if ($order->getConnection()->getDriverName() === 'mysql') {
            $attempts->select('transactions.*')
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Amount')) AS bank_amount_type")
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Currency')) AS bank_currency_type");
        }

        return $attempts;
    }

    public static function validatedAmount(Transaction $transaction, int $orderAmountInKopecks): int
    {
        $amount = RubleAmountConverter::toKopecks($transaction->amount);

        if ($transaction->gateway !== 'tinkoff'
            || $transaction->getRawOriginal('currency') !== Currency::RUB->value
            || $transaction->getRawOriginal('bank_amount_type') === 'DOUBLE'
            || $transaction->getRawOriginal('bank_currency_type') === 'DOUBLE'
            || $amount !== $orderAmountInKopecks) {
            throw new PaymentException('Payment amount mismatch');
        }

        return $amount;
    }

    public static function fromResponse(mixed $response, ?string $paymentId, int $amountInKopecks): ?string
    {
        if (! is_array($response)) {
            return null;
        }

        if ((array_key_exists('Amount', $response) && $response['Amount'] !== $amountInKopecks)
            || (array_key_exists('Currency', $response) && ! in_array($response['Currency'], [643, '643', 'RUB'], true))) {
            throw new PaymentException('Payment amount mismatch');
        }

        $url = $response['PaymentURL'] ?? $response['paymentURL'] ?? null;
        if (! $paymentId || trim($paymentId) === ''
            || ! is_string($url)
            || ! filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return null;
        }

        return $url;
    }
}
