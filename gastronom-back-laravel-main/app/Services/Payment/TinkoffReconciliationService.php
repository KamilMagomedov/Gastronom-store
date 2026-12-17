<?php

namespace App\Services\Payment;

use App\Enums\TransactionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Transaction;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Gateways\TinkoffGateway;

class TinkoffReconciliationService
{
    public function inspect(
        Transaction $transaction,
        TinkoffGateway $gateway
    ): array {
        $current = $transaction->fresh();

        if (
            ! $current
            || $current->gateway !== 'tinkoff'
            || ! in_array(
                $current->status,
                [
                    TransactionStatus::PROCESSING,
                    TransactionStatus::PENDING,
                ],
                true
            )
        ) {
            throw new PaymentException(
                'Transaction is not eligible for reconciliation'
            );
        }

        if (! $current->gateway_order_id) {
            throw new PaymentException(
                'Gateway order ID is missing'
            );
        }

        $response = $gateway->checkOrderStatus(
            (string) $current->gateway_order_id
        );

        if (($response['Success'] ?? null) !== true) {
          throw new PaymentException(
              'Invalid bank response'
          );
        }

        if (
            ! isset($response['OrderId'])
            || ! is_scalar($response['OrderId'])
            || (string) $response['OrderId'] !== (string) $current->gateway_order_id
        ) {
            throw new PaymentException(
                'Bank order ID mismatch'
            );
        }

        if (
          ! array_key_exists('Payments', $response)
          || ! is_array($response['Payments'])
          || ! array_is_list($response['Payments'])
        ) {
          throw new PaymentException(
              'Invalid bank payments response'
          );
        }

        $payments = $response['Payments'];

        if (
            $current->gateway_transaction_id === null
            && count($payments) > 1
        ) {
            throw new PaymentException(
                'Ambiguous bank payments'
            );
        }

        // Convert the decimal transaction amount to kopecks.
        $amount = (string) $current->amount;

        if (! preg_match('/^\d+\.\d{2}$/', $amount)) {
            throw new PaymentException(
                'Invalid transaction amount'
            );
        }

        [$rubles, $kopecks] = explode('.', $amount);

        $expectedAmount = ((int) $rubles * 100) + (int) $kopecks;

        $matchingPayments = [];

        if ($current->gateway_transaction_id !== null) {
            $expectedPaymentId = (string) $current->gateway_transaction_id;

            foreach ($payments as $payment) {
                if (! is_array($payment)) {
                    throw new PaymentException(
                        'Invalid bank payments response'
                    );
                }

                $paymentId = $payment['PaymentId'] ?? null;

                if (
                    ! is_int($paymentId)
                    && ! (is_string($paymentId) && ctype_digit($paymentId))
                ) {
                    throw new PaymentException(
                        'Bank payment ID mismatch'
                    );
                }

                if ((string) $paymentId === $expectedPaymentId) {
                    $matchingPayments[] = $payment;
                }
            }

            if (count($matchingPayments) !== 1) {
                throw new PaymentException(
                    'Bank payment ID mismatch'
                );
            }
        } else {
            // Multiple bank payments without a local PaymentId
            // cannot be matched unambiguously.
            $matchingPayments = $payments;
        }

        foreach ($matchingPayments as $payment) {
          if (
              ! is_array($payment)
              || ! isset($payment['Amount'])
              || ! is_int($payment['Amount'])
              || $payment['Amount'] !== $expectedAmount
          ) {
              throw new PaymentException(
                  'Bank payment amount mismatch'
              );
          }

          $status = $payment['Status'] ?? null;

          if (
              ! is_string($status)
              || trim($status) === ''
          ) {
              throw new PaymentException(
                  'Invalid bank payment status'
              );
          }

          $knownStatuses = [
            'NEW',
            'FORM_SHOWED',
            'AUTHORIZING',
            'AUTH_FAIL',
            '3DS_CHECKING',
            '3DS_CHECKED',
            'AUTHORIZED',
            'CONFIRMING',
            'CONFIRMED',
            'REVERSING',
            'REVERSED',
            'PARTIAL_REVERSED',
            'REFUNDING',
            'REFUNDED',
            'PARTIAL_REFUNDED',
            'CANCELED',
            'REJECTED',
          ];

          if (! in_array($status, $knownStatuses, true)) {
            throw new PaymentException(
                'Unknown bank payment status'
            );
          }
        }
        return $response;
    }

  public function inspectSummary(
    Transaction $transaction,
    TinkoffGateway $gateway
  ): array {
    // Capture the latest database state before contacting the bank.
    $initial = $transaction->fresh();

    if (! $initial) {
        throw new PaymentException(
            'Transaction changed during reconciliation'
        );
    }

    // Reuse the existing bank response validation.
    $response = $this->inspect($transaction, $gateway);

    // A webhook may have changed the transaction during the request.
    $current = $transaction->fresh();

    if (
        ! $current
        || ! in_array(
            $current->status,
            [
                TransactionStatus::PROCESSING,
                TransactionStatus::PENDING,
            ],
            true
        )
        || $current->status !== $initial->status
        || $current->gateway !== $initial->gateway
        || $current->gateway_order_id !== $initial->gateway_order_id
        || $current->gateway_transaction_id !== $initial->gateway_transaction_id
        || $current->order_id !== $initial->order_id
        || (string) $current->amount !== (string) $initial->amount
        || (string) $current->gateway_order_id !== (string) $response['OrderId']
    ) {
        throw new PaymentException(
            'Transaction changed during reconciliation'
        );
    }

    $payments = $response['Payments'];

    if ($payments === []) {
        return [
            'payment_id' => null,
            'bank_status' => null,
            'classification' => 'unknown',
        ];
    }

    // Find the payment belonging to this transaction.
    if ($current->gateway_transaction_id !== null) {
        $payments = array_values(array_filter(
            $payments,
            fn (array $payment): bool =>
                (string) $payment['PaymentId']
                    === (string) $current->gateway_transaction_id
        ));
    }

    if (count($payments) !== 1) {
        throw new PaymentException(
            'Bank payment ID mismatch'
        );
    }

    $payment = $payments[0];

    $classifier = new TinkoffPaymentStatusClassifier();

    return [
        'payment_id' => (string) $payment['PaymentId'],
        'bank_status' => $payment['Status'],
        'classification' => $classifier->classify(
            $payment['Status']
        ),
    ];
  }

    public function confirmFromBank(
        Transaction $transaction,
        TinkoffGateway $gateway
    ): Transaction {
        $before = $transaction->fresh();

        if (! $before) {
            throw new PaymentException(
                'Transaction changed during reconciliation'
            );
        }

        // Already completed: never initiate another bank request.
        if ($before->status === TransactionStatus::COMPLETED) {
            return $before;
        }

        // Verify the actual result with the bank first.
        $summary = $this->inspectSummary($before, $gateway);

        // Only a verified CONFIRMED payment can be applied.
        if (($summary['classification'] ?? null) !== 'confirmed') {
            return $before->fresh();
        }

        $bankPaymentId = $summary['payment_id'] ?? null;

        if (
            ! is_string($bankPaymentId)
            || $bankPaymentId === ''
            || ! ctype_digit($bankPaymentId)
        ) {
            throw new PaymentException(
                'Invalid bank payment ID'
            );
        }

        return DB::transaction(function () use (
            $before,
            $bankPaymentId
        ): Transaction {
            // Re-read under a database lock. The webhook may
            // have updated this transaction since CheckOrder.
            $current = Transaction::query()
                ->whereKey($before->id)
                ->lockForUpdate()
                ->first();

            if (
                ! $current
                || ! in_array(
                    $current->status,
                    [
                        TransactionStatus::PROCESSING,
                        TransactionStatus::PENDING,
                    ],
                    true
                )
                || $current->status !== $before->status
                || $current->gateway !== 'tinkoff'
                || $current->gateway !== $before->gateway
                || $current->gateway_order_id !== $before->gateway_order_id
                || $current->gateway_transaction_id
                    !== $before->gateway_transaction_id
                || $current->order_id !== $before->order_id
                || (string) $current->amount !== (string) $before->amount
            ) {
                throw new PaymentException(
                    'Transaction changed during reconciliation'
                );
            }

            if (
                $current->gateway_transaction_id !== null
                && (string) $current->gateway_transaction_id
                    !== $bankPaymentId
            ) {
                throw new PaymentException(
                    'Bank payment ID mismatch'
                );
            }

            $order = Order::query()
                ->whereKey($current->order_id)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                throw new PaymentException(
                    'Order is not available for reconciliation'
                );
            }

            // Cancelled/refunded orders require manual review.
            if (
                in_array(
                    $order->getRawOriginal('status'),
                    [
                        OrderStatus::CANCELLED->value,
                        OrderStatus::REFUNDED->value,
                    ],
                    true
                )
                || in_array(
                    $order->getRawOriginal('payment_status'),
                    [
                        PaymentStatus::PAID->value,
                        PaymentStatus::REFUNDED->value,
                        PaymentStatus::PARTIALLY_REFUNDED->value,
                    ],
                    true
                )
                || (string) $order->total_amount
                    !== (string) $current->amount
            ) {
                throw new PaymentException(
                    'Order is not eligible for automatic payment confirmation'
                );
            }

            // Another completed payment must never be overwritten.
            $hasOtherCompletedPayment = Transaction::query()
                ->where('order_id', $order->id)
                ->where('id', '!=', $current->id)
                ->where('status', TransactionStatus::COMPLETED->value)
                ->exists();

            if ($hasOtherCompletedPayment) {
                throw new PaymentException(
                    'Order already has another completed payment'
                );
            }

            $current->update([
                'gateway_transaction_id' => $bankPaymentId,
                'status' => TransactionStatus::COMPLETED,
                'processed_at' => now(),
            ]);

            $order->update([
                'payment_status' => PaymentStatus::PAID->value,
            ]);

            return $current->refresh();
        }, 3);
    }
}
