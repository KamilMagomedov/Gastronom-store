<?php

namespace App\Services\Payment\Gateways;

use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Payment\Contracts\PaymentGateway;
use App\Services\Payment\Exceptions\PaymentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

abstract class BaseAcquirerGateway implements PaymentGateway
{
    protected array $config;

    protected string $gatewayName;

    protected string $apiUrl;

    public function __construct(array $config = [])
    {
        $this->config = $config;
    }

    abstract protected function buildCreatePaymentPayload(Order $order): array;

    abstract protected function getCreatePaymentEndpoint(): string;

    abstract protected function parseCreatePaymentResponse(array $response, Order $order): array;

    public function isAvailable(): bool
    {
        return ! empty($this->config);
    }

    public function createPayment(Order $order): array
    {
        $idempotenceKey = (string) Str::uuid();
        $payload = $this->buildCreatePaymentPayload($order);
        $endpoint = $this->getCreatePaymentEndpoint();

        $response = $this->sendRequest('POST', $endpoint, $payload, $idempotenceKey);

        if (! $response['success']) {
            Log::error("{$this->getGatewayName()} createPayment failed", [
                'order_id' => $order->id,
                'status' => $response['status'] ?? null,
                'body' => $response['body'] ?? null,
            ]);

            throw new \RuntimeException(
                'Payment creation failed: '.($response['body']['description'] ?? 'Unknown error')
            );
        }

        $data = $response['body'];
        $result = $this->parseCreatePaymentResponse($data, $order);

        $gatewayTransactionId = $result['gateway_transaction_id']
        ?? $data['id']
        ?? null;

        try {
            $transaction = Transaction::query()->createOrFirst(
                [
                    'order_id' => $order->id,
                    'customer_id' => $order->customer_id,
                    'gateway' => $this->getGatewayName(),
                    'gateway_transaction_id' => $gatewayTransactionId,
                ],
                [
                    'amount' => $order->total_amount,
                    'currency' => 'RUB',
                    'payment_method' => 'card',
                    'status' => TransactionStatus::PENDING,
                    'gateway_response' => $data,
                ]
            );
        } catch (UniqueConstraintViolationException $e) {
            throw new \RuntimeException(
                'Payment transaction does not belong to this order',
                0,
                $e
            );
        }

        return [
            'payment_url' => $result['payment_url'] ?? null,
            'transaction_id' => $transaction->id,
            'gateway_transaction_id' => $result['gateway_transaction_id'] ?? $data['id'] ?? null,
            'payment_method_type' => $result['payment_method_type'] ?? 'bank_card',
        ];
    }

    public function handleWebhook(array $payload): Transaction
    {
        throw new PaymentException('Webhook verification is not implemented for this gateway');
    }

    protected function markAsCompleted(Transaction $transaction): Transaction
    {
        return DB::transaction(function () use ($transaction): Transaction {
            $order = $transaction->order()->lockForUpdate()->firstOrFail();
            $updated = Transaction::query()
                ->whereKey($transaction->getKey())
                ->where('order_id', $order->getKey())
                ->whereIn('status', [
                    TransactionStatus::PENDING->value,
                    TransactionStatus::PROCESSING->value,
                ])
                ->update([
                    'status' => TransactionStatus::COMPLETED->value,
                    'processed_at' => now(),
                ]);

            if ($updated === 0) {
                return $transaction->refresh();
            }

            $order->update([
                'payment_status' => PaymentStatus::PAID->value,
            ]);

            return $transaction->refresh();
        });
    }

    protected function markAsFailed(
        Transaction $transaction,
        string $reason = 'Payment failed'
    ): Transaction {
        return DB::transaction(function () use ($transaction, $reason): Transaction {
            $order = $transaction->order()->lockForUpdate()->firstOrFail();
            $updated = Transaction::query()
                ->whereKey($transaction->getKey())
                ->where('order_id', $order->getKey())
                ->whereIn('status', [
                    TransactionStatus::PENDING->value,
                    TransactionStatus::PROCESSING->value,
                ])
                ->update([
                    'status' => TransactionStatus::FAILED->value,
                    'processed_at' => now(),
                    'notes' => $reason,
                ]);

            if ($updated === 0) {
                return $transaction->refresh();
            }

            $order->applyPaymentFailure();

            return $transaction->refresh();
        });
    }

    protected function sendRequest(string $method, string $url, array $data = [], ?string $idempotenceKey = null): array
    {
        $http = \Illuminate\Support\Facades\Http::withHeaders([
            'Content-Type' => 'application/json',
        ]);

        if ($idempotenceKey) {
            $http = $http->withHeader('Idempotence-Key', $idempotenceKey);
        }

        $this->authenticateRequest($http);

        $response = $http->$method($url, $data);

        return [
            'success' => $response->successful(),
            'status' => $response->status(),
            'body' => $response->json() ?? [],
        ];
    }

    protected function authenticateRequest($http): void
    {
        // Override in specific gateway if needed (e.g. basic auth)
    }
}
