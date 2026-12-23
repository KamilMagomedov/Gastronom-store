<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\OrderService;
use Closure;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderFinancialImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private const TOTALS = [
        'subtotal' => '900.00',
        'shipping_amount' => '25.25',
        'delivery_cost' => '74.75',
        'total_amount' => '1000.00',
    ];

    public function test_saving_a_paid_order_again_preserves_all_totals(): void
    {
        $order = $this->orderWithSnapshot(PaymentStatus::PAID);

        $this->assertTrue($order->save());
        $this->assertSnapshot($order);
    }

    public function test_a_stale_order_can_save_address_and_notes_after_payment(): void
    {
        $order = $this->orderWithSnapshot();
        $order->fresh()->update(['payment_status' => PaymentStatus::PAID->value]);

        $order->update(['delivery_street' => 'Лесная', 'notes' => 'Позвонить']);

        $this->assertSnapshot($order);
        $this->assertSame('Лесная', $order->delivery_street);
        $this->assertSame('Позвонить', $order->notes);
        $this->assertSame(PaymentStatus::PAID->value, $order->payment_status);
    }

    public function test_completing_a_paid_order_records_sales_without_repricing_it(): void
    {
        $order = $this->orderWithSnapshot(PaymentStatus::PAID);

        app(OrderService::class)->updateOrderStatus($order, OrderStatus::COMPLETED);

        $this->assertSnapshot($order);
        $this->assertSame(OrderStatus::COMPLETED->value, $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertDatabaseHas('product_sales', [
            'product_id' => $order->orderItems()->sole()->product_id,
            'total_quantity' => 2,
            'total_revenue' => 600,
        ]);
    }

    public function test_direct_recalculation_respects_payment_and_refunds(): void
    {
        $order = $this->orderWithSnapshot(PaymentStatus::PAID);
        foreach ([PaymentStatus::PAID, PaymentStatus::PARTIALLY_REFUNDED, PaymentStatus::REFUNDED] as $status) {
            $order->update(['payment_status' => $status->value]);
            $order->recalculateTotals();

            $this->assertSnapshot($order);
            $this->assertRejected($order, fn () => $order->update(['delivery_cost' => 1]));
        }
    }

    public function test_direct_financial_edits_are_rejected_before_any_order_update(): void
    {
        $order = $this->orderWithSnapshot();
        $order->fresh()->update(['payment_status' => PaymentStatus::PAID->value]);

        foreach (array_keys(self::TOTALS) as $field) {
            $order->{$field} = 1;
            $order->notes = 'Rejected';
            $this->assertRejected($order, fn () => $order->save());
        }

        $this->assertRejected($order, fn () => $order->updateQuietly(['subtotal' => 1]));
        $this->assertRejected($order, fn () => $order->increment('total_amount'));
        $this->assertRejected($order, fn () => $order->decrement('shipping_amount'));

        Order::updating(function (Order $saving): void {
            $saving->total_amount = 1;
        });
        $this->assertRejected($order, fn () => $order->update(['notes' => 'Rejected']));
        $this->assertNull($order->fresh()->notes);
    }

    public function test_payment_confirmation_cannot_include_a_change_to_the_amount(): void
    {
        $order = $this->orderWithSnapshot();

        foreach ([PaymentStatus::PAID->value, PaymentStatus::PAID] as $confirmation) {
            $this->assertRejected($order, fn () => $order->update([
                'payment_status' => $confirmation,
                'total_amount' => 1,
            ]));
        }

        $this->assertSame(PaymentStatus::PENDING->value, $order->fresh()->payment_status);
    }

    public function test_processing_without_a_bank_id_locks_totals_even_with_cached_transactions(): void
    {
        $order = $this->orderWithSnapshot()->load('transactions');
        $this->recordPayment($order, TransactionStatus::PROCESSING);
        $this->recordPayment($order, TransactionStatus::FAILED);

        $this->assertRejected($order, fn () => $order->update(['shipping_amount' => 1]));
        $order->update(['delivery_city' => 'Москва']);
        $order->recalculateTotals();

        $this->assertSnapshot($order);
        $this->assertSame('Москва', $order->delivery_city);
    }

    public function test_pending_bank_payment_locks_totals_but_allows_notes(): void
    {
        $order = $this->orderWithSnapshot();
        $this->recordPayment($order, TransactionStatus::PENDING);

        $order->update(['notes' => 'Позвонить']);
        $order->recalculateTotals();

        $this->assertSnapshot($order);
        $this->assertSame('Позвонить', $order->notes);
        $this->assertRejected($order, fn () => $order->update(['delivery_cost' => 1]));
    }

    public function test_completed_transaction_locks_totals_even_when_order_is_still_pending(): void
    {
        $order = $this->orderWithSnapshot();
        $this->recordPayment($order, TransactionStatus::COMPLETED);

        $order->recalculateTotals();

        $this->assertSnapshot($order);
        $this->assertRejected($order, fn () => $order->update(['total_amount' => 1]));
    }

    public function test_pending_orders_recalculate_using_current_charges_before_a_bank_attempt(): void
    {
        foreach ([PaymentMethod::factory()->sbp(), PaymentMethod::factory()->cash()] as $method) {
            $order = Order::factory()->for($method, 'paymentMethod')->create([
                'status' => OrderStatus::PENDING->value,
                'payment_status' => PaymentStatus::PENDING->value,
                'delivery_cost' => '74.75',
                'shipping_amount' => '25.25',
            ]);
            $this->assertSame('100.00', $order->fresh()->total_amount);
            OrderItem::factory()->for($order)->create(['quantity' => 2, 'unit_price' => '300.00']);
            $this->assertSame('700.00', $order->fresh()->total_amount);

            if ($order->paymentMethod->gateway === null) {
                $this->recordPayment($order, TransactionStatus::PENDING, cash: true);
            }

            $order->fresh()->update(['delivery_cost' => '84.75']);
            $order->recalculateTotals();
            $this->assertSame('710.00', $order->refresh()->total_amount);

            if ($order->paymentMethod->gateway !== null) {
                $this->recordPayment($order, TransactionStatus::FAILED);
                $this->recordPayment($order, TransactionStatus::CANCELLED);
            }

            $order->update(['shipping_amount' => '35.25']);
            $this->assertSame('720.00', $order->total_amount);
            $this->assertSame('720.00', $order->fresh()->total_amount);
        }
    }

    private function orderWithSnapshot(PaymentStatus $status = PaymentStatus::PENDING): Order
    {
        $order = Order::factory()->for(PaymentMethod::factory()->sbp(), 'paymentMethod')->create([
            'status' => OrderStatus::READY->value,
            'payment_status' => PaymentStatus::PENDING->value,
            'notes' => null,
        ]);
        OrderItem::factory()->for($order)->create(['quantity' => 2, 'unit_price' => '300.00']);

        // The recorded amount differs from the current sum of the items.
        Order::query()->whereKey($order->id)->update(self::TOTALS + ['payment_status' => $status->value]);

        return $order->fresh();
    }

    private function recordPayment(Order $order, TransactionStatus $status, bool $cash = false): void
    {
        Transaction::factory()->for($order)->create([
            'customer_id' => $order->customer_id,
            'gateway' => $cash ? null : 'tinkoff',
            'payment_method' => $cash ? 'cash' : 'card',
            'gateway_transaction_id' => $cash || $status === TransactionStatus::PROCESSING ? null : fake()->uuid(),
            'status' => $status,
            'amount' => $order->total_amount,
        ]);
    }

    private function assertSnapshot(Order $order): void
    {
        $this->assertSame(self::TOTALS, $order->refresh()->only(array_keys(self::TOTALS)));
    }

    private function assertRejected(Order $order, Closure $write): void
    {
        $connection = $order->getConnection();
        $connection->enableQueryLog();
        try {
            $write();
            $this->fail('Expected a financial edit to be rejected.');
        } catch (DomainException) {
            $sql = array_column($connection->getQueryLog(), 'query');
            $this->assertDoesNotMatchRegularExpression('/^update\b/im', implode("\n", $sql));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertSnapshot($order);
    }
}
