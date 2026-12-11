<?php

namespace Tests\Feature;

use App\Enums\TransactionStatus;
use App\Enums\OrderStatus;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use Mockery;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InspectStaleTinkoffPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_lists_only_stale_processing_tinkoff_payments(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'pending',
        ]);

        $stale = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'status' => TransactionStatus::PROCESSING,
            'gateway_order_id' => 'stale-attempt-1',
            'created_at' => now()->subMinutes(20),
        ]);

        $this->assertTrue(
            $stale->fresh()->created_at->lessThanOrEqualTo(
                now()->subMinutes(10)
            ),
            'Stale transaction must be older than 10 minutes.'
        );

        $recent = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'status' => TransactionStatus::PROCESSING,
            'gateway_order_id' => 'recent-attempt-1',
        ]);

        $completed = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'status' => TransactionStatus::COMPLETED,
            'gateway_order_id' => 'completed-attempt-1',
            'created_at' => now()->subMinutes(30),
        ]);

        $otherGateway = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'sberbank',
            'status' => TransactionStatus::PROCESSING,
        ]);

        $otherGateway->timestamps = false;
        $otherGateway->update(['created_at' => now()->subMinutes(40)]);

        $this->artisan('payments:inspect-stale-tinkoff', [
            '--minutes' => 10,
        ])
            ->expectsOutputToContain(
                'Transaction #'.$stale->id.' | Order #'.$order->id
            )
            ->expectsOutput(
                'Found 1 stale Tinkoff payment attempts.'
            )
            ->assertSuccessful();

        $this->assertSame(
            TransactionStatus::PROCESSING,
            $stale->fresh()->status
        );

        $this->assertSame(
            TransactionStatus::PROCESSING,
            $recent->fresh()->status
        );

        $this->assertSame(
            TransactionStatus::COMPLETED,
            $completed->fresh()->status
        );
    }

    public function test_command_rejects_invalid_minutes(): void
    {
        $this->artisan('payments:inspect-stale-tinkoff', [
            '--minutes' => 0,
        ])
            ->expectsOutput('Minutes must be a positive integer.')
            ->assertFailed();
    }

    public function test_command_can_inspect_bank_without_modifying_payment(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => 'pending',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'status' => TransactionStatus::PROCESSING,
            'amount' => $order->total_amount,
            'gateway_order_id' => 'stale-bank-check-1',
            'gateway_transaction_id' => null,
            'created_at' => now()->subMinutes(20),
        ]);

        $gateway = Mockery::mock(TinkoffGateway::class);

        $gateway->shouldReceive('isAvailable')
            ->once()
            ->andReturn(true);

        $gateway->shouldReceive('checkOrderStatus')
            ->once()
            ->with('stale-bank-check-1')
            ->andReturn([
                'Success' => true,
                'OrderId' => 'stale-bank-check-1',
                'Payments' => [
                    [
                        'PaymentId' => 12345,
                        'Amount' => (int) round(
                            (float) $order->total_amount * 100
                        ),
                        'Status' => 'CONFIRMED',
                    ],
                ],
            ]);

        $manager = Mockery::mock(PaymentManager::class);

        $manager->shouldReceive('resolve')
            ->once()
            ->with('tinkoff')
            ->andReturn($gateway);

        $this->app->instance(PaymentManager::class, $manager);

        $this->artisan('payments:inspect-stale-tinkoff', [
            '--minutes' => 10,
            '--check-bank' => true,
        ])
            ->expectsOutputToContain(
                'Bank status: CONFIRMED | Classification: confirmed'
            )
            ->assertSuccessful();

        // Bank inspection must never change payment state.
        $this->assertSame(
            TransactionStatus::PROCESSING,
            $transaction->fresh()->status
        );

        $this->assertNull(
            $transaction->fresh()->gateway_transaction_id
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );
    }

    public function test_bank_inspection_failure_does_not_modify_payment(): void
    {
        $customer = Customer::factory()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => \App\Enums\OrderStatus::PENDING->value,
            'payment_status' => 'pending',
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'status' => TransactionStatus::PROCESSING,
            'amount' => $order->total_amount,
            'gateway_order_id' => 'timeout-inspection-1',
            'gateway_transaction_id' => null,
            'created_at' => now()->subMinutes(20),
        ]);

        $gateway = \Mockery::mock(TinkoffGateway::class);

        $gateway->shouldReceive('isAvailable')
            ->once()
            ->andReturn(true);

        $gateway->shouldReceive('checkOrderStatus')
            ->once()
            ->with('timeout-inspection-1')
            ->andThrow(new \RuntimeException('Bank timeout'));

        $manager = \Mockery::mock(PaymentManager::class);

        $manager->shouldReceive('resolve')
            ->once()
            ->with('tinkoff')
            ->andReturn($gateway);

        $this->app->instance(PaymentManager::class, $manager);

        $this->artisan('payments:inspect-stale-tinkoff', [
            '--minutes' => 10,
            '--check-bank' => true,
        ])
            ->expectsOutputToContain(
                'Bank inspection failed for transaction #'.$transaction->id
            )
            ->assertFailed();

        // Bank errors must not change local payment state.
        $this->assertSame(
            TransactionStatus::PROCESSING,
            $transaction->fresh()->status
        );

        $this->assertNull(
            $transaction->fresh()->gateway_transaction_id
        );

        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertSame(
            1,
            $order->transactions()->count()
        );
    }
}
