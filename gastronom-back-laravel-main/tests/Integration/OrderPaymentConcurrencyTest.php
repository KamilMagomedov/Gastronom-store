<?php

namespace Tests\Integration;

use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\PaymentService;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Run this file separately on a disposable, migrated MySQL database named gastronom_b1_test.
 * Two sessions need committed fixtures, so the suite must not run inside RefreshDatabase.
 */
class OrderPaymentConcurrencyTest extends TestCase
{
    private Connection $peer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', config('database.default'));
        $config = config('database.connections.mysql');
        $this->assertEmpty($config['url']);
        $this->assertSame('gastronom_b1_test', $config['database']);
        config(['database.connections.peer' => $config]);
        $this->peer = DB::connection('peer');

        foreach ([DB::connection(), $this->peer] as $session) {
            $this->assertSame('gastronom_b1_test', $session->scalar('SELECT DATABASE()'));
            $session->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $session->statement('SET SESSION innodb_lock_wait_timeout = 1');
        }

        $this->assertNotSame(DB::scalar('SELECT CONNECTION_ID()'), $this->peer->scalar('SELECT CONNECTION_ID()'));
    }

    public function test_failure_rechecks_other_attempts_after_a_concurrent_completion(): void
    {
        $order = $this->order();
        $first = $this->attempt($order);
        $second = $this->attempt($order);

        DB::transaction(function () use ($order, $first, $second): void {
            $this->assertTrue($first->fresh()->isPending());
            $this->peer->transaction(function () use ($order, $first): void {
                Order::on('peer')->lockForUpdate()->findOrFail($order->id);
                Transaction::on('peer')->findOrFail($first->id)->markAsCompleted();
            });

            // A consistent read still sees the old version until the outer transaction commits.
            $this->assertSame(TransactionStatus::PENDING, $first->fresh()->status);
            app(PaymentService::class)->processPayment($second, ['success' => false]);
        });

        $this->assertTrue($first->fresh()->isCompleted());
        $this->assertTrue($second->fresh()->isFailed());
        $this->assertNotSame('failed', $order->fresh()->payment_status);
    }

    public function test_failure_waits_for_confirmation_and_retry_preserves_the_paid_order(): void
    {
        $order = $this->order();
        $first = $this->attempt($order);
        $second = $this->attempt($order);
        $service = app(PaymentService::class);

        $this->peer->transaction(function () use ($order, $first, $second, $service): void {
            $locked = Order::on('peer')->lockForUpdate()->findOrFail($order->id);
            Transaction::on('peer')->findOrFail($first->id)->markAsCompleted();
            $locked->update(['payment_status' => 'paid']);
            try {
                $service->processPayment($second, ['success' => false]);
                $this->fail('The second connection must wait for the order lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, $exception->errorInfo[1]);
                $this->assertStringContainsString('orders', $exception->getSql());
            }
        });

        $this->assertTrue($second->fresh()->isPending());
        $service->processPayment($second, ['success' => false]);
        $this->assertTrue($first->fresh()->isCompleted());
        $this->assertTrue($second->fresh()->isFailed());
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_stale_order_cannot_undo_a_cash_confirmation_in_another_session(): void
    {
        $order = Order::factory()->for(PaymentMethod::factory()->cash(), 'paymentMethod')
            ->create(['status' => 'pending', 'payment_status' => 'pending']);
        DB::transaction(function () use ($order): void {
            $stale = Order::findOrFail($order->id);
            Order::on('peer')->findOrFail($order->id)->update(['payment_status' => 'paid']);

            try {
                $stale->updateQuietly(['payment_status' => PaymentStatus::FAILED]);
                $this->fail('The new payment must be visible under the order lock.');
            } catch (DomainException) {
                $this->assertSame('paid', Order::query()->lockForUpdate()->findOrFail($order->id)->payment_status);
            }
        });
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public static function concurrentChanges(): array
    {
        return [
            'amount changed' => [['amount' => '19.98'], 'Payment amount mismatch'],
            'payment completed' => [['status' => 'completed'], 'Order already has a completed payment'],
        ];
    }

    #[DataProvider('concurrentChanges')]
    public function test_init_rechecks_the_pending_attempt_after_a_concurrent_change(array $changes, string $message): void
    {
        Http::fake();
        $gateway = new TinkoffGateway([
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test-terminal',
            'secret_key' => 'test-password',
        ]);
        $order = $this->order();
        $order->updateQuietly(['total_amount' => '19.99']);
        $attempt = $this->attempt($order);
        $attempt->update(['gateway_response' => ['PaymentURL' => 'https://example.test/pay']]);

        DB::transaction(function () use ($order, $attempt, $gateway, $changes, $message): void {
            $this->assertTrue($attempt->fresh()->isPending());
            $this->peer->transaction(function () use ($order, $attempt, $changes): void {
                Order::on('peer')->lockForUpdate()->findOrFail($order->id);
                Transaction::on('peer')->lockForUpdate()->findOrFail($attempt->id)->update($changes);
            });

            $this->assertSame('19.99', $attempt->fresh()->amount);
            $this->assertTrue($attempt->fresh()->isPending());
            try {
                $gateway->createPayment($order);
                $this->fail('The old payment link must not be returned.');
            } catch (PaymentException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        });

        Http::assertNothingSent();
        $this->assertSame(1, $order->transactions()->count());
        $this->assertDatabaseHas('transactions', ['id' => $attempt->id] + $changes);
    }

    private function order(): Order
    {
        return Order::factory()->create(['status' => 'pending', 'payment_status' => 'pending']);
    }

    private function attempt(Order $order): Transaction
    {
        return Transaction::factory()->pending()->for($order)->create([
            'customer_id' => $order->customer_id,
            'amount' => $order->total_amount,
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
        ]);
    }
}
