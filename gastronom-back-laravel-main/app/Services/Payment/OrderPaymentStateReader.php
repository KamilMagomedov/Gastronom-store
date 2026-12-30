<?php

namespace App\Services\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Services\Payment\Exceptions\PaymentException;

class OrderPaymentStateReader
{
    public function read(Order $order): array
    {

        if (
            in_array($order->payment_status, [
                PaymentStatus::PAID->value,
                PaymentStatus::REFUNDED->value,
                PaymentStatus::PARTIALLY_REFUNDED->value,
            ], true)
            || in_array($order->status, [
                OrderStatus::CANCELLED->value,
                OrderStatus::REFUNDED->value,
            ], true)
        ) {
            return [
                'status' => null,
                'payment_url' => null,
            ];
        }

        $order->loadMissing('paymentMethod.acquirer');

        $method = $order->paymentMethod;

        if (! $method) {
            return [
                'status' => null,
                'payment_url' => null,
            ];
        }

        // Cash or another offline payment method.
        if (
            $method->acquirer_id === null
            && $method->gateway === null
        ) {
            return [
                'status' => 'not_required',
                'payment_url' => null,
            ];
        }

        $gatewayCode = $method->acquirer?->code;

        if (! $gatewayCode && $method->gateway) {
            $gatewayCode = explode(
                '_',
                $method->gateway,
                2
            )[0];
        }

        // Do not read transactions from unrelated gateways.
        if (! $gatewayCode) {
            return [
                'status' => 'unknown',
                'payment_url' => null,
            ];
        }

        $attempts = $gatewayCode === 'tinkoff'
            ? TinkoffPaymentLink::attemptsFor($order)
            : $order->transactions()->where('gateway', $gatewayCode);
        $transaction = $attempts->latest('id')->first();

        // A case-insensitive SQL match must not route a T-Bank link through another reader.
        if ($transaction?->status === TransactionStatus::PROCESSING
            || ($transaction?->gateway === 'tinkoff' && $gatewayCode !== 'tinkoff')) {
            return [
                'status' => 'unknown',
                'payment_url' => null,
            ];
        }

        if ($gatewayCode === 'tinkoff' && $transaction?->status === TransactionStatus::PENDING) {
            try {
                $amount = TinkoffPaymentLink::validatedAmount(
                    $transaction,
                    RubleAmountConverter::toKopecks($order->total_amount)
                );
                $url = TinkoffPaymentLink::fromResponse(
                    $transaction->gateway_response,
                    $transaction->gateway_transaction_id,
                    $amount
                );
            } catch (PaymentException) {
                $url = null;
            }

            return [
                'status' => $url === null ? 'unknown' : 'ready',
                'payment_url' => $url,
            ];
        }

        if (
          $transaction
          && $transaction->status === TransactionStatus::PENDING
        ) {
          $gatewayResponse = $transaction->gateway_response ?? [];

          $paymentUrl = $gatewayResponse['PaymentURL']
              ?? $gatewayResponse['paymentURL']
              ?? null;

          $hasPaymentId = is_string(
              $transaction->gateway_transaction_id
          ) && $transaction->gateway_transaction_id !== '';

          $validUrl = is_string($paymentUrl)
              && filter_var($paymentUrl, FILTER_VALIDATE_URL)
              && parse_url($paymentUrl, PHP_URL_SCHEME) === 'https';

          $amountMatches = (string) $transaction->amount
              === (string) $order->total_amount;

          if ($hasPaymentId && $validUrl && $amountMatches) {
              return [
                  'status' => 'ready',
                  'payment_url' => $paymentUrl,
              ];
          }

          return [
              'status' => 'unknown',
              'payment_url' => null,
          ];
        }

        if (
            $transaction
            && $transaction->status === TransactionStatus::FAILED
        ) {
            return [
                'status' => 'failed',
                'payment_url' => null,
            ];
        }

        // An online payment is not confirmed as safe to retry.
        // This also covers missing or inconsistent transactions.
        return [
            'status' => 'unknown',
            'payment_url' => null,
        ];
    }
}
