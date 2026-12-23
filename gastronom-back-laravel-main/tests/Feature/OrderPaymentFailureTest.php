<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\InvalidOrderStatusException;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\OrderService;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderPaymentFailureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public static function handlers(): array
    {
        return [
            'BaseAcquirerGateway' => [true],
            'PaymentService' => [false],
        ];
    }

    #[DataProvider('handlers')]
    public function test_late_failure_preserves_other_success_and_prevents_cancellation(bool $gateway): void
    {
        $order = $this->order();
        $first = $this->attempt($order);
        $second = $this->attempt($order)->load('order');
        $duplicate = $second->fresh();

        app(PaymentService::class)->processPayment($first, ['success' => true]);
        $paid = $order->fresh()->getRawOriginal();
        $completed = $first->fresh()->getRawOriginal();
        $this->assertSame('paid', $paid['payment_status']);
        $this->assertSame('completed', $completed['status']);

        $this->travel(1)->minute();
        $this->reject($second, $gateway);
        $failure = $second->fresh()->getRawOriginal();
        $this->assertSame('failed', $failure['status']);
        $this->assertNotNull($failure['processed_at']);
        $this->travel(1)->minute();
        $this->reject($duplicate, $gateway);

        $this->assertSame($failure, $second->fresh()->getRawOriginal());
        $this->assertSame($completed, $first->fresh()->getRawOriginal());
        $this->assertSame($paid, $order->fresh()->getRawOriginal());
        $this->expectException(InvalidOrderStatusException::class);
        app(OrderService::class)->cancelOrder($order);
    }

    public static function settledOrders(): iterable
    {
        foreach (self::handlers() as $handler => [$gateway]) {
            foreach ([PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED, PaymentStatus::REFUNDED] as $status) {
                yield "$handler / $status->value" => [$gateway, $status];
            }
        }
    }

    #[DataProvider('settledOrders')]
    public function test_failure_preserves_settled_orders_without_payment_history(bool $gateway, PaymentStatus $status): void
    {
        $order = $this->order($status);
        $attempt = $this->attempt($order);
        $this->reject($attempt, $gateway);

        $this->assertTrue($attempt->fresh()->isFailed());
        $this->assertSame($status->value, $order->fresh()->payment_status);
    }

    #[DataProvider('handlers')]
    public function test_only_the_last_bank_failure_marks_the_order_failed(bool $gateway): void
    {
        foreach ([TransactionStatus::PROCESSING, TransactionStatus::PENDING] as $status) {
            $order = $this->order();
            $other = $this->attempt($order, $status);
            $this->reject($this->attempt($order), $gateway);

            $this->assertSame('pending', $order->fresh()->payment_status);
            $this->assertSame($status, $other->fresh()->status);

            $duplicate = $other->fresh();
            $this->reject($other, $gateway);
            $this->assertSame('failed', $order->fresh()->payment_status);
            $this->assertTrue($other->fresh()->isFailed());

            $this->travel(1)->minute();
            $this->reject($duplicate, $gateway);
            $this->assertSame('failed', $order->fresh()->payment_status);
        }
    }

    #[DataProvider('handlers')]
    public function test_completed_attempt_protects_an_order_with_stale_payment_status(bool $gateway): void
    {
        $order = $this->order();
        $completed = $this->attempt($order, TransactionStatus::COMPLETED);
        $this->reject($this->attempt($order), $gateway);

        $this->assertNotSame('failed', $order->fresh()->payment_status);
        $this->assertTrue($completed->fresh()->isCompleted());
        $this->expectException(InvalidOrderStatusException::class);
        app(OrderService::class)->cancelOrder($order);
    }

    public function test_cancellation_checks_completed_payments_even_if_order_status_is_stale(): void
    {
        $order = $this->order();
        $this->attempt($order, TransactionStatus::COMPLETED);

        $this->expectException(InvalidOrderStatusException::class);
        app(OrderService::class)->cancelOrder($order);
    }

    public function test_a_full_refund_still_allows_an_otherwise_valid_cancellation(): void
    {
        $order = $this->order(PaymentStatus::REFUNDED);
        $this->attempt($order, TransactionStatus::COMPLETED);

        app(OrderService::class)->cancelOrder($order);

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame('refunded', $order->fresh()->payment_status);
    }

    private function order(PaymentStatus $status = PaymentStatus::PENDING): Order
    {
        return Order::factory()->create([
            'status' => OrderStatus::PENDING->value,
            'payment_status' => $status->value,
            'shipping_amount' => 0,
            'delivery_cost' => 100,
        ]);
    }

    private function attempt(Order $order, TransactionStatus $status = TransactionStatus::PENDING): Transaction
    {
        return Transaction::factory()->for($order)->create([
            'customer_id' => $order->customer_id,
            'amount' => $order->total_amount,
            'status' => $status,
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
            'processed_at' => $status === TransactionStatus::COMPLETED ? now() : null,
        ]);
    }

    private function reject(Transaction $attempt, bool $gateway): void
    {
        if ($gateway) {
            $handler = new class extends TinkoffGateway
            {
                public function reject(Transaction $attempt): Transaction
                {
                    return $this->markAsFailed($attempt);
                }
            };
            $handler->reject($attempt);
        } else {
            app(PaymentService::class)->processPayment($attempt, ['success' => false]);
        }
    }
}
