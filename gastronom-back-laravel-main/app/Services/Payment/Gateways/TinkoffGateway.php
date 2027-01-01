<?php

namespace App\Services\Payment\Gateways;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Payment\Contracts\PaymentGateway;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Exceptions\WebhookConflictException;
use App\Services\Payment\RubleAmountConverter;
use App\Services\Payment\TinkoffPaymentLink;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TinkoffGateway extends BaseAcquirerGateway implements PaymentGateway
{
    protected string $gatewayName = 'tinkoff';

    protected string $apiUrl = '';

    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $this->apiUrl = rtrim(
            trim((string) ($config['api_url'] ?? '')),
            '/'
        );
    }

    public function isAvailable(): bool
    {
        $allowedUrls = [
            'https://rest-api-test.tinkoff.ru/v2',
            'https://securepay.tinkoff.ru/v2',
        ];

        return ! empty($this->config['terminal_key'])
            && ! empty($this->config['secret_key'])
            && in_array($this->apiUrl, $allowedUrls, true);
    }

    public function getGatewayName(): string
    {
        return $this->gatewayName;
    }

    public function checkOrderStatus(string $gatewayOrderId): array
    {
        if (! $this->isAvailable()) {
            throw new PaymentException(
                'Tinkoff payment gateway is not configured'
            );
        }

        if ($gatewayOrderId === '') {
            throw new PaymentException(
                'Gateway order ID is required'
            );
        }

        $payload = [
            'TerminalKey' => $this->config['terminal_key'],
            'OrderId' => $gatewayOrderId,
        ];

        $payload['Token'] = $this->generateToken($payload);

        $response = $this->sendRequest(
            'POST',
            $this->apiUrl.'/CheckOrder',
            $payload
        );

        $data = $response['body'];

        if (
            ! $response['success']
            || ($data['Success'] ?? false) !== true
        ) {
            throw new PaymentException(
                'Unable to retrieve payment status from provider'
            );
        }

        return $data;
    }

    public function createPayment(Order $order): array
    {
        if (! $this->isAvailable()) {
            throw new PaymentException(
                'Tinkoff payment gateway is not configured'
            );
        }

        $reservation = DB::transaction(function () use ($order): array {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedOrder->getRawOriginal('payment_status')
                === PaymentStatus::PAID->value
            ) {
                throw new PaymentException('Order is already paid');
            }

            if (
                $lockedOrder->getRawOriginal('status')
                === OrderStatus::CANCELLED->value
            ) {
                throw new PaymentException(
                    'Cannot initiate payment for cancelled order'
                );
            }

            // All three checks need current reads, even inside a repeatable-read transaction.
            $hasCompletedPayment = Transaction::query()
                ->where('order_id', $lockedOrder->id)
                ->where('status', TransactionStatus::COMPLETED->value)
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasCompletedPayment) {
                throw new PaymentException(
                    'Order already has a completed payment'
                );
            }

            // Do not initiate payment when another gateway
            // already has an unresolved payment attempt.
            $hasOtherActivePayment = Transaction::query()
                ->where('order_id', $lockedOrder->id)
                ->where('gateway', '!=', $this->getGatewayName())
                ->whereIn('status', [
                    TransactionStatus::PENDING->value,
                    TransactionStatus::PROCESSING->value,
                ])
                ->lockForUpdate()
                ->first(['id']) !== null;

            if ($hasOtherActivePayment) {
                throw new PaymentException(
                    'Order has an active payment with another gateway'
                );
            }

            $existingTransaction = TinkoffPaymentLink::attemptsFor($lockedOrder)
                ->whereIn('status', [
                    TransactionStatus::PENDING->value,
                    TransactionStatus::PROCESSING->value,
                ])
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($existingTransaction?->status === TransactionStatus::PROCESSING) {
                return [
                    'transaction' => $existingTransaction,
                    'created' => false,
                ];
            }

            $orderAmount = RubleAmountConverter::toKopecks($lockedOrder->total_amount);
            $transaction = $existingTransaction ?? Transaction::query()->create([
                'order_id' => $lockedOrder->id,
                'customer_id' => $lockedOrder->customer_id,
                'amount' => $lockedOrder->total_amount,
                'currency' => 'RUB',
                'payment_method' => 'card',
                'gateway' => $this->getGatewayName(),
                'gateway_order_id' => (string) Str::uuid(),
                'gateway_transaction_id' => null,
                'status' => TransactionStatus::PROCESSING,
                'gateway_response' => null,
            ])->refresh();

            $amountInKopecks = TinkoffPaymentLink::validatedAmount($transaction, $orderAmount);

            return [
                'transaction' => $transaction,
                'created' => $existingTransaction === null,
                'order' => $lockedOrder,
                'amountInKopecks' => $amountInKopecks,
            ];
        });

        /** @var Transaction $transaction */
        $transaction = $reservation['transaction'];

        if (! $reservation['created']) {
            if ($transaction->status === TransactionStatus::PENDING) {
                $paymentUrl = TinkoffPaymentLink::fromResponse(
                    $transaction->gateway_response,
                    $transaction->gateway_transaction_id,
                    $reservation['amountInKopecks']
                );

                if ($paymentUrl !== null) {
                    return [
                        'payment_url' => $paymentUrl,
                        'transaction_id' => $transaction->id,
                        'gateway_transaction_id' => $transaction->gateway_transaction_id,
                        'payment_method_type' => 'bank_card',
                    ];
                }
            }

            throw new PaymentException(
                'Payment initialization is already in progress'
            );
        }

        $payload = $this->buildCreatePaymentPayload(
            $reservation['order'],
            (string) $transaction->gateway_order_id,
            $reservation['amountInKopecks']
        );

        $response = $this->sendRequest(
            'POST',
            $this->getCreatePaymentEndpoint(),
            $payload,
            (string) $transaction->gateway_order_id
        );

        $data = $response['body'];

        if (
            ! $response['success']
            || (($data['Success'] ?? true) !== true)
        ) {
            Log::error('tinkoff createPayment failed', [
                'order_id' => $order->id,
                'transaction_id' => $transaction->id,
                'gateway_order_id' => $transaction->gateway_order_id,
                'status' => $response['status'] ?? null,
                'body' => $data,
            ]);

            throw new \RuntimeException('Payment creation failed');
        }

        $result = $this->parseCreatePaymentResponse($data, $order);

        $gatewayTransactionId = $result['gateway_transaction_id']
            ?? $data['PaymentId']
            ?? $data['paymentId']
            ?? null;

        if (
            $gatewayTransactionId === null
            || (string) $gatewayTransactionId === ''
        ) {
            throw new \RuntimeException(
                'Payment provider response missing transaction id'
            );
        }

        $gatewayTransactionId = (string) $gatewayTransactionId;

        try {
            $transaction = DB::transaction(
                function () use (
                    $transaction,
                    $gatewayTransactionId,
                    $data
                ): Transaction {
                    $currentTransaction = Transaction::query()
                        ->whereKey($transaction->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (
                        $currentTransaction->gateway_transaction_id !== null
                        && (string) $currentTransaction->gateway_transaction_id
                            !== $gatewayTransactionId
                    ) {
                        throw new \RuntimeException(
                            'Tinkoff payment id mismatch'
                        );
                    }

                    if (
                        $currentTransaction->status
                        === TransactionStatus::PROCESSING
                    ) {
                        $currentTransaction->update([
                            'gateway_transaction_id' => $gatewayTransactionId,
                            'status' => TransactionStatus::PENDING,
                            'gateway_response' => $data,
                        ]);
                    }

                    return $currentTransaction->refresh();
                }
            );
        } catch (UniqueConstraintViolationException $exception) {
            throw new \RuntimeException(
                'Payment transaction does not belong to this order',
                0,
                $exception
            );
        }

        // Preserve the provider ID for reconciliation even if the link cannot be issued.
        $paymentUrl = TinkoffPaymentLink::fromResponse($data, $gatewayTransactionId, $reservation['amountInKopecks']);

        return [
            'payment_url' => $paymentUrl,
            'transaction_id' => $transaction->id,
            'gateway_transaction_id' => $gatewayTransactionId,
            'payment_method_type' => $result['payment_method_type']
                ?? 'bank_card',
        ];
    }

    protected function getCreatePaymentEndpoint(): string
    {
        return $this->apiUrl.'/Init';
    }

    protected function buildCreatePaymentPayload(
        Order $order,
        ?string $gatewayOrderId = null,
        ?int $amountInKopecks = null
    ): array {
        if (! $gatewayOrderId || $amountInKopecks === null || $amountInKopecks <= 0) {
            throw new PaymentException('Payment reservation is required');
        }

        $payload = [
            'TerminalKey' => $this->config['terminal_key'] ?? '',
            'Amount' => $amountInKopecks,
            'Currency' => 643,
            'OrderId' => $gatewayOrderId,
            'Description' => 'Заказ №'.$order->id,
            'SuccessURL' => route('api.v1.payments.callback', ['order' => $order->id]),
            'FailURL' => route('api.v1.payments.callback', ['order' => $order->id]),
            'NotificationURL' => route('api.payments.webhook', [
                'gateway' => $this->getGatewayName(),
            ]),
            'DATA' => [
                'order_id' => (string) $order->id,
                'customer_id' => (string) $order->customer_id,
            ],
        ];

        $payload['Token'] = $this->generateToken($payload);

        return $payload;
    }

    protected function parseCreatePaymentResponse(array $response, Order $order): array
    {
        return [
            'payment_url' => $response['PaymentURL'] ?? $response['paymentURL'] ?? null,
            'gateway_transaction_id' => $response['PaymentId'] ?? $response['paymentId'] ?? null,
            'payment_method_type' => 'bank_card',
        ];
    }

    private function isValidNotificationToken(array $payload): bool
    {
        $secretKey = $this->config['secret_key'] ?? null;

        if (! is_string($secretKey) || trim($secretKey) === '') {
            return false;
        }

        $receivedToken = $payload['Token'] ?? null;

        if (! is_string($receivedToken) || $receivedToken === ''
            || array_key_exists('Password', $payload)
            || (array_key_exists('Success', $payload) && ! is_bool($payload['Success']))) {
            return false;
        }

        // Sign a separate set of root values so the stored notification keeps its JSON types.
        $fields = ['Password' => $secretKey];
        foreach ($payload as $key => $value) {
            if ($key === 'Token' || ! is_scalar($value)) {
                continue;
            }

            $fields[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        ksort($fields, SORT_STRING);

        return hash_equals(hash('sha256', implode('', $fields)), $receivedToken);
    }

    public function handleWebhook(array $payload): Transaction
    {
        if (! $this->isValidNotificationToken($payload)) {
            throw new PaymentException('Invalid Tinkoff webhook token');
        }

        $terminalKey = $payload['TerminalKey'] ?? null;
        $expectedTerminalKey = $this->config['terminal_key'] ?? null;

        if (
            ! is_string($terminalKey)
            || ! is_string($expectedTerminalKey)
            || $expectedTerminalKey === ''
            || $terminalKey !== $expectedTerminalKey
        ) {
            throw new PaymentException('Invalid Tinkoff terminal key');
        }

        $bankOrderId = $this->webhookIdentifier($payload['OrderId'] ?? null);
        $paymentId = $this->webhookIdentifier($payload['PaymentId'] ?? null);
        $amount = $payload['Amount'] ?? null;
        $status = $payload['Status'] ?? null;
        if ((! is_int($amount) && ! is_string($amount))
            || (array_key_exists('Currency', $payload) && ! in_array($payload['Currency'], [643, '643', 'RUB'], true))
            || ! is_string($status)
            || (isset($payload['Message']) && ! is_string($payload['Message']))
            || ($status === 'REJECTED' && ($payload['Success'] ?? null) !== false)
            || ($status === 'CONFIRMED' && (($payload['Success'] ?? null) !== true
                || ! in_array($payload['ErrorCode'] ?? null, ['0', 0], true)))) {
            throw new PaymentException('Invalid Tinkoff notification');
        }

        // This read only locates the candidate. Never write through a pre-lock instance.
        $candidates = Transaction::query()
            ->where('gateway_order_id', $bankOrderId)
            ->orWhere('gateway_transaction_id', $paymentId)
            ->get(['id', 'order_id']);
        $candidate = $candidates->first();
        if ($candidates->count() > 1) {
            throw new WebhookConflictException($candidate->order_id);
        }
        if (! $candidate && (! ctype_digit($bankOrderId) || (string) (int) $bankOrderId !== $bankOrderId)) {
            throw new PaymentException('Tinkoff payment attempt not found');
        }

        $orderId = $candidate?->order_id ?? (int) $bankOrderId;
        $attemptId = $candidate?->id;

        return DB::transaction(function () use ($orderId, $attemptId, $bankOrderId, $paymentId, $amount, $payload): Transaction {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if (! $order) {
                throw new PaymentException('Tinkoff order not found');
            }

            $query = TinkoffPaymentLink::attemptsFor($order);
            if ($attemptId !== null) {
                $query->whereKey($attemptId);
            } else {
                $query->where('gateway_transaction_id', $paymentId);
            }
            $attempt = $query->lockForUpdate()->first();
            if (! $attempt && ($attemptId !== null || $bankOrderId !== (string) $order->id
                || $order->transactions()->lockForUpdate()->first(['id']))) {
                throw new WebhookConflictException($order->id);
            }

            $expected = RubleAmountConverter::toKopecks($order->total_amount);
            if ((string) $amount !== (string) $expected) {
                throw new PaymentException('Tinkoff webhook amount mismatch');
            }

            if ($attempt) {
                $this->validateWebhookAttempt($order, $attempt, $bankOrderId, $paymentId, $expected);
            }

            $method = $order->paymentMethod()->sharedLock()->first();
            $gateway = $method?->acquirer_id
                ? $method->acquirer()->sharedLock()->value('code')
                : $method?->acquirer_code;
            if ($gateway !== $this->getGatewayName()) {
                throw new PaymentException('Order does not belong to Tinkoff');
            }

            return $this->applyWebhook($order, $attempt, $paymentId, $payload);
        });
    }

    private function webhookIdentifier(mixed $value): string
    {
        if ((! is_string($value) && ! is_int($value)) || ! $value || trim((string) $value) !== (string) $value) {
            throw new PaymentException('Invalid Tinkoff webhook identifier');
        }

        return (string) $value;
    }

    private function validateWebhookAttempt(
        Order $order,
        Transaction $attempt,
        string $bankOrderId,
        string $paymentId,
        int $expected,
    ): void {
        if ($attempt->gateway_transaction_id !== null && $attempt->gateway_transaction_id !== $paymentId) {
            throw new PaymentException('Tinkoff webhook payment id mismatch');
        }

        if ($attempt->gateway !== $this->getGatewayName()
            || ($attempt->gateway_order_id ?? (string) $order->id) !== $bankOrderId
            || $attempt->customer_id !== $order->customer_id
            || $attempt->getRawOriginal('payment_method') === 'cash'
            || $attempt->getRawOriginal('currency') !== 'RUB'
            || RubleAmountConverter::toKopecks($attempt->amount) !== $expected) {
            throw new PaymentException('Tinkoff payment attempt mismatch');
        }

        $response = $attempt->gateway_response;
        $storedId = $response['PaymentId'] ?? $response['paymentId'] ?? null;
        if ($storedId !== null && ((! is_string($storedId) && ! is_int($storedId)) || (string) $storedId !== $paymentId)) {
            throw new WebhookConflictException($order->id);
        }
    }

    private function validateStoredInit(Order $order, Transaction $attempt, string $paymentId): void
    {
        try {
            $amount = TinkoffPaymentLink::validatedAmount($attempt, RubleAmountConverter::toKopecks($order->total_amount));
            TinkoffPaymentLink::fromResponse($attempt->gateway_response, $paymentId, $amount);
        } catch (PaymentException) {
            throw new WebhookConflictException($order->id);
        }
    }

    /** The order and the matching attempt are locked until the caller commits. */
    private function applyWebhook(
        Order $order,
        ?Transaction $attempt,
        string $paymentId,
        array $payload,
    ): Transaction {
        $status = $payload['Status'];
        $confirmed = $status === 'CONFIRMED';
        $declined = in_array($status, ['REJECTED', 'REVERSED', 'CANCELED'], true);
        $intermediate = in_array($status, [
            'NEW', 'FORM_SHOWED', 'AUTHORIZING', '3DS_CHECKING', '3DS_CHECKED',
            'AUTHORIZED', 'CONFIRMING', 'AUTH_FAIL',
        ], true);
        if (! $confirmed && ! $declined && ! $intermediate) {
            throw new WebhookConflictException($order->id);
        }

        if ($order->status === OrderStatus::REFUNDED->value || in_array($order->payment_status, [
            PaymentStatus::REFUNDED->value, PaymentStatus::PARTIALLY_REFUNDED->value,
        ], true)) {
            throw new WebhookConflictException($order->id);
        }

        $paid = $order->payment_status === PaymentStatus::PAID->value;
        if ($attempt && ! in_array($attempt->status, [TransactionStatus::PROCESSING, TransactionStatus::PENDING], true)) {
            if ($attempt->gateway_transaction_id !== $paymentId) {
                throw new WebhookConflictException($order->id);
            }

            $recordedStatus = $attempt->gateway_response['Status'] ?? null;
            if ($attempt->isCompleted() && $paid && ! in_array($recordedStatus, [
                'REJECTED', 'REVERSED', 'CANCELED', 'REFUNDED', 'PARTIAL_REFUNDED',
            ], true)) {
                return $attempt;
            }
            if ($attempt->isFailed() && $declined && $recordedStatus === $status
                && ($paid || $order->payment_status === PaymentStatus::FAILED->value || $order->hasActiveBankPayment())) {
                return $attempt;
            }

            throw new WebhookConflictException($order->id);
        }

        if ($paid && (! $attempt || ! $declined)) {
            throw new WebhookConflictException($order->id);
        }

        if (! $declined && $order->transactions()
            ->whereIn('status', [TransactionStatus::COMPLETED, TransactionStatus::REFUNDED])
            ->lockForUpdate()->first(['id'])) {
            throw new WebhookConflictException($order->id);
        }

        if ($attempt && ! $intermediate) {
            $this->validateStoredInit($order, $attempt, $paymentId);
        }

        // Only unambiguous legacy orders can arrive without a reserved attempt.
        $attempt ??= $order->transactions()->make([
            'customer_id' => $order->customer_id,
            'gateway' => $this->getGatewayName(),
            'amount' => $order->total_amount,
            'currency' => 'RUB',
            'payment_method' => 'card',
            'status' => TransactionStatus::PENDING,
        ]);
        $attempt->gateway_transaction_id = $paymentId;

        if (! $intermediate) {
            $attempt->gateway_response = $payload;
            $attempt->status = $confirmed ? TransactionStatus::COMPLETED : TransactionStatus::FAILED;
            $attempt->processed_at = now();
            if ($declined) {
                $attempt->notes = $payload['Message'] ?? 'Payment failed';
            }
        }

        if ($attempt->isDirty() && ! $attempt->save()) {
            throw new \RuntimeException('Payment attempt was not saved');
        }

        if (! $intermediate) {
            $saved = $confirmed
                ? $order->update(['payment_status' => PaymentStatus::PAID->value])
                : $order->applyPaymentFailure();
            if (! $saved) {
                throw new \RuntimeException('Payment status was not saved');
            }
        }

        return $attempt;
    }

    protected function authenticateRequest($http): void
    {
        if (! empty($this->config['api_token'])) {
            $http->withToken($this->config['api_token']);
        }
    }

    private function generateToken(array $payload): string
    {
        $secretKey = $this->config['secret_key'] ?? '';

        $data = array_filter(
            $payload,
            static fn ($value, $key) =>
                $key !== 'Token'
                && ! is_array($value)
                && ! is_object($value),
            ARRAY_FILTER_USE_BOTH
        );

        $data['Password'] = $secretKey;

        ksort($data);

        return hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $data
            ))
        );
    }
}
