<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\OrderService;
use App\Services\PaymentService;
use Closure;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderPaymentStatusProtectionTest extends TestCase
{
    use RefreshDatabase;

    public static function downgrades(): iterable
    {
        foreach ([PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED, PaymentStatus::REFUNDED] as $from) {
            foreach ([PaymentStatus::PENDING, PaymentStatus::FAILED] as $to) {
                yield "{$from->value} to {$to->value}" => [$from, $to];
            }
        }
    }

    #[DataProvider('downgrades')]
    public function test_settled_status_cannot_be_reset_even_without_a_transaction(PaymentStatus $from, PaymentStatus $to): void
    {
        $order = $this->order($from);
        $this->assertFalse($order->transactions()->exists());

        $this->assertRejected($order, fn () => $order->update(['payment_status' => $to->value]));
        $this->assertRejected($order, fn () => $order->updateQuietly(['payment_status' => $to]));
        $this->assertRejected($order, fn () => $order->update(['delivery_cost' => 1]));
    }

    public function test_paid_cash_order_cannot_be_reopened_by_a_stale_order_service_call(): void
    {
        $order = $this->order(PaymentStatus::PENDING, cash: true);
        $failed = $order->fresh();
        $failed->update(['payment_status' => 'failed']);
        app(OrderService::class)->updatePaymentStatus($order, PaymentStatus::PAID);

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertRejected($failed, fn () => app(OrderService::class)->updatePaymentStatus($failed, PaymentStatus::PENDING));
        $this->assertRejected($order, fn () => $order->update(['payment_status' => PaymentStatus::FAILED]));
    }

    public function test_completions_protect_against_both_resets_even_with_cached_relations(): void
    {
        $order = $this->order(PaymentStatus::PAID)->load('transactions');
        $this->complete($order);
        $this->assertRejected($order, fn () => $order->update(['payment_status' => 'pending']));
        $this->assertRejected($order, fn () => $order->update(['payment_status' => PaymentStatus::FAILED]));
    }

    public function test_transaction_evidence_blocks_a_reset_despite_stale_order_status(): void
    {
        $order = $this->order(PaymentStatus::PENDING)->load('transactions');
        $this->complete($order);
        $this->assertRejected($order, fn () => $order->update(['payment_status' => 'failed']));
    }

    public function test_arithmetic_update_cannot_reset_payment_via_extra_fields(): void
    {
        $order = $this->order(PaymentStatus::PAID);
        $this->assertRejected($order, fn () => $order->increment('delivery_floor', 1, ['payment_status' => 'pending']));
    }

    public function test_retry_payment_and_existing_refund_transitions_remain_available(): void
    {
        $order = $this->order(PaymentStatus::PENDING);
        foreach (['failed', PaymentStatus::PENDING, 'paid', PaymentStatus::PARTIALLY_REFUNDED, 'refunded'] as $status) {
            $this->assertTrue($order->update(['payment_status' => $status]));
            $this->assertSame(is_string($status) ? $status : $status->value, $order->refresh()->payment_status);
        }

        $order = $this->order(PaymentStatus::PAID);
        $this->complete($order);
        $this->assertTrue($order->update(['payment_status' => PaymentStatus::REFUNDED]));
        $this->assertSame('refunded', $order->fresh()->payment_status);
    }

    public function test_a_new_local_attempt_after_failure_is_allowed(): void
    {
        $order = $this->order(PaymentStatus::FAILED);
        $retry = app(PaymentService::class)->createTransaction($order, 'card', 'tinkoff');
        $this->assertSame(TransactionStatus::PENDING, $retry->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_a_cash_checkout_can_still_be_confirmed_after_a_pending_cash_transaction(): void
    {
        $order = $this->order(PaymentStatus::PENDING, cash: true);
        $service = app(PaymentService::class);
        $cash = $service->createTransaction($order, 'cash');
        $service->processPayment($cash, ['success' => true]);

        $this->assertTrue($cash->fresh()->isCompleted());
        $this->assertSame('paid', $order->refresh()->payment_status);
        $this->assertRejected($order, fn () => $order->updateQuietly(['payment_status' => 'pending']));
    }

    private function order(PaymentStatus $status, bool $cash = false): Order
    {
        return Order::factory()->create([
            'payment_method_id' => $cash ? PaymentMethod::factory()->cash() : null,
            'status' => 'pending',
            'payment_status' => $status->value,
            'delivery_floor' => '1',
            'delivery_cost' => '100.00',
        ]);
    }

    private function complete(Order $order): void
    {
        Transaction::factory()->completed()->for($order)->create([
            'customer_id' => $order->customer_id,
            'amount' => $order->total_amount,
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
        ]);
    }

    private function assertRejected(Order $order, Closure $write): void
    {
        $before = $order->fresh()->getRawOriginal();
        $connection = $order->getConnection();
        $connection->enableQueryLog();
        try {
            $write();
            $this->fail('Expected a protected order update to be rejected.');
        } catch (DomainException) {
            $sql = array_column($connection->getQueryLog(), 'query');
            $this->assertDoesNotMatchRegularExpression('/^update\b/im', implode("\n", $sql));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        $this->assertSame($before, $order->refresh()->getRawOriginal());
    }
}
