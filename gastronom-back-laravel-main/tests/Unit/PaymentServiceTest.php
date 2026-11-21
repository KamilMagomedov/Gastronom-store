<?php

namespace Tests\Unit;

use App\Enums\TransactionStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $paymentService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paymentService = app(PaymentService::class);
    }

    public function test_create_transaction(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
            'shipping_amount' => 0,
            'delivery_cost' => 0,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'quantity' => 2,
            'unit_price' => 500.00,
        ]);

        $order->refresh();

        $transaction = $this->paymentService->createTransaction(
            $order,
            'card',
            'sberbank'
        );

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => 1000.00,
            'gateway' => 'sberbank',
            'status' => TransactionStatus::PENDING->value,
        ]);
    }

    public function test_process_payment_success(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'sberbank',
            'gateway_transaction_id' => null,
            'status' => TransactionStatus::PENDING,
        ]);

        $gatewayResponse = [
            'success' => true,
            'transaction_id' => 'ext-txn-123',
            'message' => 'Payment completed',
        ];

        $result = $this->paymentService->processPayment($transaction, $gatewayResponse);

        $this->assertEquals(TransactionStatus::COMPLETED, $result->status);
        $this->assertNotNull($result->processed_at);
        $this->assertEquals('ext-txn-123', $result->gateway_transaction_id);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_process_payment_failure(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'sberbank',
            'status' => TransactionStatus::PENDING,
        ]);

        $gatewayResponse = [
            'success' => false,
            'message' => 'Insufficient funds',
        ];

        $result = $this->paymentService->processPayment($transaction, $gatewayResponse);

        $this->assertEquals(TransactionStatus::FAILED, $result->status);
        $this->assertNotNull($result->processed_at);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'failed',
        ]);
    }

    public function test_refund_transaction(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'paid',
        ]);

        $transaction = Transaction::factory()->completed()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => 1000.00,
        ]);

        $exception = null;

        try {
            $this->paymentService->refundTransaction(
                $transaction,
                500.00,
                'Partial refund'
            );
        } catch (\App\Services\Payment\Exceptions\PaymentException $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(
            \App\Services\Payment\Exceptions\PaymentException::class,
            $exception
        );

        $this->assertSame(
            TransactionStatus::COMPLETED,
            $transaction->fresh()->status
        );

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );
    }

    public function test_refund_exceeds_amount_throws(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
        ]);

        $transaction = Transaction::factory()->completed()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => 500.00,
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $this->paymentService->refundTransaction($transaction, 1000.00);
    }

    public function test_get_customer_transactions(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();

        Order::factory()->count(3)->create(['customer_id' => $customer->id])->each(function ($order) use ($customer) {
            Transaction::factory()->create([
                'order_id' => $order->id,
                'customer_id' => $customer->id,
            ]);
        });

        $transactions = $this->paymentService->getCustomerTransactions($customer);

        $this->assertCount(3, $transactions);
    }

    public function test_get_transaction_stats(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->online()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'total_amount' => 500.00,
        ]);

        Transaction::factory()->completed()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => 500.00,
        ]);

        $stats = $this->paymentService->getTransactionStats($customer);

        $this->assertEquals(1, $stats['total_transactions']);
        $this->assertEquals(1, $stats['completed_transactions']);
        $this->assertEquals(0, $stats['failed_transactions']);
        $this->assertEquals(500.00, $stats['total_amount']);
    }

    public function test_completed_payment_cannot_be_overwritten_by_late_failure(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'sberbank',
            'gateway_transaction_id' => 'payment-123',
            'status' => TransactionStatus::COMPLETED,
            'processed_at' => now(),
        ]);

        $result = $this->paymentService->processPayment(
            $transaction,
            [
                'success' => false,
                'transaction_id' => 'payment-123',
                'message' => 'Late failure notification',
            ]
        );

        $this->assertSame(
            TransactionStatus::COMPLETED,
            $result->fresh()->status
        );

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            'payment-123',
            $transaction->fresh()->gateway_transaction_id
        );
    }

    public function test_cannot_create_transaction_for_already_paid_order(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        try {
            $this->paymentService->createTransaction(
                $order,
                'card',
                'sberbank'
            );

            $this->fail(
                'Expected already paid order to be rejected.'
            );
        } catch (\DomainException $exception) {
            $this->assertSame(
                'Order is already paid',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            0,
            Transaction::query()
                ->where('order_id', $order->id)
                ->count()
        );
    }

    public function test_process_payment_rejects_mismatched_gateway_transaction_id(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'pending',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'sberbank',
            'gateway_transaction_id' => 'payment-123',
            'status' => TransactionStatus::PENDING,
        ]);

        try {
            $this->paymentService->processPayment(
                $transaction,
                [
                    'success' => true,
                    'transaction_id' => 'payment-999',
                ]
            );

            $this->fail('Expected payment ID mismatch to be rejected.');
        } catch (\DomainException $exception) {
            $this->assertSame(
                'Payment transaction ID mismatch',
                $exception->getMessage()
            );
        }

        $transaction->refresh();

        $this->assertSame(
            TransactionStatus::PENDING,
            $transaction->status
        );

        $this->assertSame(
            'payment-123',
            $transaction->gateway_transaction_id
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_tinkoff_refund_cannot_be_marked_refunded_without_bank_confirmation(): void
    {
        $customer = \App\Models\Customer::factory()->create();

        $order = \App\Models\Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        $transaction = \App\Models\Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'gateway_transaction_id' => '123456',
            'amount' => '1000.00',
            'status' => \App\Enums\TransactionStatus::COMPLETED,
        ]);

        $exception = null;

        try {
            app(\App\Services\PaymentService::class)
                ->refundTransaction(
                    $transaction,
                    null,
                    'Customer requested refund'
                );
        } catch (\App\Services\Payment\Exceptions\PaymentException $e) {
            $exception = $e;
        }

        // No confirmed bank refund means no local refund.
        $this->assertSame(
            \App\Enums\TransactionStatus::COMPLETED,
            $transaction->fresh()->status
        );

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        $this->assertInstanceOf(
            \App\Services\Payment\Exceptions\PaymentException::class,
            $exception
        );
    }

    public function test_other_gateway_refund_requires_provider_confirmation(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        $transaction = Transaction::factory()->completed()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'stripe',
            'amount' => '1000.00',
        ]);

        try {
            $this->paymentService->refundTransaction(
                $transaction,
                500.00
            );

            $this->fail('Refund must be blocked');
        } catch (\App\Services\Payment\Exceptions\PaymentException $e) {
            $this->assertSame(
                'Refund requires verified provider confirmation',
                $e->getMessage()
            );
        }

        $this->assertSame(
            TransactionStatus::COMPLETED,
            $transaction->fresh()->status
        );

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );
    }

    public function test_refund_rejects_zero_and_negative_amounts(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        $transaction = Transaction::factory()->completed()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => '1000.00',
        ]);

        foreach ([0.00, -100.00] as $amount) {
            try {
                $this->paymentService->refundTransaction(
                    $transaction,
                    $amount
                );

                $this->fail('Invalid refund amount was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(
                    'Refund amount must be positive',
                    $e->getMessage()
                );
            }

            $this->assertSame(
                TransactionStatus::COMPLETED,
                $transaction->fresh()->status
            );

            $this->assertSame(
                'paid',
                $order->fresh()->payment_status
            );
        }
    }
}
