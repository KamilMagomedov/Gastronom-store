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
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Currency')) AS bank_currency_type")
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.PaymentId')) AS bank_payment_id_type")
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.paymentId')) AS bank_alias_type")
                ->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.OrderId')) AS bank_order_id_type");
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

    public static function paymentId(array $response): ?string
    {
        $id = null;
        foreach (['PaymentId', 'paymentId'] as $key) {
            if (! array_key_exists($key, $response)) {
                continue;
            }
            $value = self::identifier($response[$key]);
            if ($id !== null && $value !== $id) {
                throw new PaymentException('Conflicting payment identifiers');
            }
            $id = $value;
        }

        return $id;
    }

    public static function identifier(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value)) || ! $value || trim((string) $value) !== (string) $value) {
            throw new PaymentException('Invalid payment identifier');
        }

        return (string) $value;
    }

    public static function assertIdentity(
        Order $order,
        Transaction $attempt,
        ?string $terminalKey,
        ?string $paymentId,
        array $response,
    ): void {
        if ($attempt->order_id !== $order->id || $attempt->customer_id !== $order->customer_id
            || $attempt->gateway !== 'tinkoff' || $attempt->getRawOriginal('payment_method') === 'cash'
            || ($attempt->gateway_transaction_id !== null && $attempt->gateway_transaction_id !== $paymentId)) {
            throw new PaymentException('Payment attempt mismatch');
        }

        $bankId = self::paymentId($response);
        if ($attempt->getRawOriginal('bank_payment_id_type') === 'DOUBLE'
            || $attempt->getRawOriginal('bank_alias_type') === 'DOUBLE'
            || $attempt->getRawOriginal('bank_order_id_type') === 'DOUBLE'
            || ($bankId !== null && $bankId !== $paymentId)
            || (array_key_exists('OrderId', $response)
                && self::identifier($response['OrderId']) !== ($attempt->gateway_order_id ?? (string) $order->id))
            || (array_key_exists('TerminalKey', $response)
                && ($terminalKey === null || $terminalKey === '' || $response['TerminalKey'] !== $terminalKey))) {
            throw new PaymentException('Payment attempt mismatch');
        }
    }

    public static function validatedResponse(
        Order $order,
        Transaction $attempt,
        ?string $terminalKey,
        ?string $paymentId,
        ?array $init = null,
    ): array {
        $response = $init ?? $attempt->gateway_response ?? [];
        if (! is_array($response)) {
            throw new PaymentException('Invalid payment response');
        }
        self::assertIdentity($order, $attempt, $terminalKey, $paymentId, $response);
        $amount = self::validatedAmount($attempt, RubleAmountConverter::toKopecks($order->total_amount));

        // A final notification can contain an exact string amount. Init requires integer kopecks.
        $notification = $init === null && ($attempt->isCompleted() || $attempt->isFailed())
            && in_array($response['Status'] ?? null, ['CONFIRMED', 'REJECTED', 'REVERSED', 'CANCELED'], true);
        if ((array_key_exists('Amount', $response) && $response['Amount'] !== $amount
            && ! ($notification && $response['Amount'] === (string) $amount))
            || (array_key_exists('Currency', $response) && ! in_array($response['Currency'], [643, '643', 'RUB'], true))) {
            throw new PaymentException('Payment amount mismatch');
        }

        return $response;
    }

    public static function forAttempt(Order $order, Transaction $attempt, ?string $terminalKey, ?array $init = null): ?string
    {
        $paymentId = $attempt->gateway_transaction_id;
        $response = self::validatedResponse($order, $attempt, $terminalKey, $paymentId, $init);
        $url = $response['PaymentURL'] ?? $response['paymentURL'] ?? null;
        if (! $paymentId || trim($paymentId) !== $paymentId
            || ! is_string($url)
            || ! filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return null;
        }

        return $url;
    }
}
