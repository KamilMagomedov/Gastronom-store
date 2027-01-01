<?php

namespace Tests\Integration;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Tests\TinkoffWebhookFixture;

/** Two independent sessions on a disposable gastronom_b1_test. Fixtures must commit before the race. */
class TinkoffWebhookConcurrencyTest extends TestCase
{
    private Connection $peer;

    private Order $order;

    private Transaction $attempt;

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        $this->logs = new TestHandler;
        Log::swap(new Logger('fixture', [$this->logs]));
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

        $manager = new PaymentManager;
        $manager->register('tinkoff', new TinkoffGateway(['terminal_key' => 'fixture-terminal', 'secret_key' => 'fixture-password']));
        $this->app->instance(PaymentManager::class, $manager);
        $method = PaymentMethod::factory()->create(['gateway' => 'tinkoff_sbp']);
        $this->order = Order::factory()->for($method, 'paymentMethod')->create([
            'status' => 'pending', 'payment_status' => 'pending', 'shipping_amount' => '0.00', 'delivery_cost' => '19.99',
        ])->refresh();
        $this->attempt = Transaction::factory()->for($this->order)->create([
            'customer_id' => $this->order->customer_id, 'amount' => '19.99', 'currency' => 'RUB',
            'gateway' => 'tinkoff', 'payment_method' => 'card', 'status' => 'processing',
            'gateway_order_id' => 'f3-'.$this->order->id, 'gateway_transaction_id' => null,
            'gateway_response' => null, 'processed_at' => null,
        ])->refresh();
    }

    private function webhook(string $status = 'CONFIRMED', string $prefix = '8804'): TestResponse
    {
        $success = in_array($status, ['AUTHORIZED', 'CONFIRMED'], true);
        $payload = [
            'TerminalKey' => 'fixture-terminal', 'OrderId' => $this->attempt->gateway_order_id,
            'PaymentId' => $prefix.$this->order->id, 'Status' => $status, 'Success' => $success,
            'ErrorCode' => $success ? '0' : '1', 'Amount' => 1999,
        ];
        $payload['Token'] = TinkoffWebhookFixture::token($payload, 'fixture-password');
        $response = $this->postJson(route('api.payments.webhook', ['gateway' => 'tinkoff']), $payload);
        Http::assertNothingSent();

        return $response;
    }

    private function snapshot(): array
    {
        return [$this->order->fresh()->getRawOriginal(), $this->order->transactions()->sole()->getRawOriginal()];
    }

    public function test_timeout_waiting_for_order_leaves_no_metadata_and_allows_retry(): void
    {
        $initial = $this->snapshot();
        $result = $this->peer->transaction(function (): TestResponse {
            Order::on('peer')->lockForUpdate()->findOrFail($this->order->id);

            return $this->webhook();
        });
        $this->assertSame($initial, $this->snapshot());
        $result->assertServerError()->assertContent('ERROR');
        foreach ($this->logs->getRecords() as $record) {
            $this->assertDoesNotMatchRegularExpression('/SQLSTATE|fixture-|8804|Token/', json_encode($record, JSON_THROW_ON_ERROR));
        }

        $this->webhook()->assertOk()->assertContent('OK');
        $committed = $this->snapshot();
        $this->assertSame('paid', $committed[0]['payment_status']);
        $this->assertSame('completed', $committed[1]['status']);
        $this->travel(1)->minute();
        $this->webhook()->assertOk()->assertContent('OK');
        $this->assertSame($committed, $this->snapshot());
    }

    public static function overlappingEvents(): array
    {
        return [
            'same confirmation' => ['CONFIRMED', 'CONFIRMED', '8804', true],
            'late authorization' => ['CONFIRMED', 'AUTHORIZED', '8804', true],
            'late rejection' => ['CONFIRMED', 'REJECTED', '8804', true],
            'different id rejection' => ['CONFIRMED', 'REJECTED', '8805', false],
            'different id confirmation' => ['CONFIRMED', 'CONFIRMED', '8805', false],
            'late conflicting confirmation' => ['REJECTED', 'CONFIRMED', '8804', false],
        ];
    }

    #[DataProvider('overlappingEvents')]
    public function test_webhook_rechecks_an_attempt_committed_by_another_session(string $winner, string $late, string $id, bool $safe): void
    {
        $committed = null;
        $result = DB::transaction(function () use ($winner, $late, $id, &$committed): TestResponse {
            $this->assertNull($this->attempt->fresh()->gateway_transaction_id);
            DB::setDefaultConnection('peer');
            try {
                $this->webhook($winner)->assertOk()->assertContent('OK');
                $committed = [
                    Order::on('peer')->findOrFail($this->order->id)->getRawOriginal(),
                    Transaction::on('peer')->findOrFail($this->attempt->id)->getRawOriginal(),
                ];
            } finally {
                DB::setDefaultConnection('mysql');
            }
            $this->assertNull($this->attempt->fresh()->gateway_transaction_id);

            return $this->webhook($late, $id);
        });

        $this->assertSame('8804'.$this->order->id, $committed[1]['gateway_transaction_id']);
        $this->assertSame($committed, $this->snapshot());
        if ($safe) {
            $result->assertOk()->assertContent('OK');
        } else {
            $this->assertContains($result->status(), [400, 409]);
            $result->assertContent('ERROR');
        }
        $this->webhook($winner)->assertOk()->assertContent('OK');
        $this->assertSame($committed, $this->snapshot());
    }

    public function test_confirmation_follows_authorization_committed_by_peer(): void
    {
        DB::transaction(function (): void {
            $this->assertNull($this->attempt->fresh()->gateway_transaction_id);
            DB::setDefaultConnection('peer');
            try {
                $this->webhook('AUTHORIZED')->assertOk()->assertContent('OK');
                $this->assertSame('pending', Order::on('peer')->findOrFail($this->order->id)->payment_status);
                $this->assertSame('8804'.$this->order->id, Transaction::on('peer')->findOrFail($this->attempt->id)->gateway_transaction_id);
            } finally {
                DB::setDefaultConnection('mysql');
            }

            $this->assertNull($this->attempt->fresh()->gateway_transaction_id);
            $this->webhook()->assertOk()->assertContent('OK');
        });

        $committed = $this->snapshot();
        $this->assertSame('paid', $committed[0]['payment_status']);
        $this->assertSame('completed', $committed[1]['status']);
        $this->assertSame('8804'.$this->order->id, $committed[1]['gateway_transaction_id']);
        $this->webhook('AUTHORIZED')->assertOk()->assertContent('OK');
        $this->assertSame($committed, $this->snapshot());
    }

    public function test_amount_is_rechecked_after_another_session_changes_it(): void
    {
        DB::transaction(function (): void {
            $this->assertSame('19.99', $this->attempt->fresh()->amount);
            $this->peer->transaction(function (): void {
                Order::on('peer')->lockForUpdate()->findOrFail($this->order->id);
                Transaction::on('peer')->lockForUpdate()->findOrFail($this->attempt->id)->update(['amount' => '19.98']);
            });
            $this->assertSame('19.99', $this->attempt->fresh()->amount);
            $this->webhook()->assertStatus(400)->assertContent('ERROR');
        });
        $this->assertSame('pending', $this->order->fresh()->payment_status);
        $this->assertSame('19.98', $this->attempt->fresh()->amount);
        $this->assertNull($this->attempt->fresh()->gateway_transaction_id);
        $this->assertNull($this->attempt->fresh()->gateway_response);
    }
}
