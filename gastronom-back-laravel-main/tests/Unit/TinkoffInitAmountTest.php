<?php

namespace Tests\Unit;

use App\Enums\TransactionStatus;
use App\Models\Order;
use App\Models\Transaction;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\TinkoffReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TinkoffInitAmountTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://rest-api-test.tinkoff.ru/v2';

    private const LINK = 'https://example.test/pay/123';

    private TinkoffGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->gateway = new TinkoffGateway([
            'api_url' => self::API,
            'terminal_key' => 'test-terminal',
            'secret_key' => 'test-password',
        ]);
    }

    public function test_init_uses_the_reservation_even_if_the_caller_has_an_unsaved_total(): void
    {
        $this->fakeInit();
        $order = $this->order('42.00');
        $order->total_amount = '11.00';

        $this->gateway->createPayment($order);

        $this->assertReservedAmount('42.00', 4200);
        $this->assertSame('11.00', $order->total_amount);
    }

    public static function exactAmounts(): array
    {
        return [
            '19.99' => ['19.99', 1999],
            '10.12' => ['10.12', 1012],
            '9.95' => ['9.95', 995],
            '0.29' => ['0.29', 29],
        ];
    }

    #[DataProvider('exactAmounts')]
    public function test_init_sends_every_kopeck(string $amount, int $kopecks): void
    {
        $this->fakeInit();
        $this->gateway->createPayment($this->order($amount));

        $this->assertReservedAmount($amount, $kopecks);
    }

    public function test_delivery_change_before_reservation_supersedes_a_stale_order(): void
    {
        $this->fakeInit();
        $stale = $this->order('10.00');
        $stale->fresh()->update(['delivery_cost' => '25.50']);
        $this->assertSame('10.00', $stale->total_amount);
        $this->assertSame('25.50', $stale->fresh()->total_amount);

        $this->gateway->createPayment($stale);

        $this->assertReservedAmount('25.50', 2550);
    }

    public function test_matching_pending_link_is_reused_despite_a_stale_order(): void
    {
        $this->fakeInit();
        $order = $this->order('10.00');
        $order->fresh()->update(['delivery_cost' => '19.99']);
        $pending = $this->pending($order, '19.99');

        $result = $this->gateway->createPayment($order);

        $this->assertSame(self::LINK, $result['payment_url']);
        $this->assertSame($pending->id, $result['transaction_id']);
        $this->assertSame($pending->getRawOriginal(), $pending->fresh()->getRawOriginal());
        $this->assertDatabaseCount('transactions', 1);
        Http::assertNothingSent();
    }

    public function test_pending_link_matching_only_the_stale_order_is_refused_without_reinit(): void
    {
        $this->fakeInit();
        $order = $this->order('19.99');
        $order->fresh()->update(['delivery_cost' => '20.00']);
        $pending = $this->pending($order, '19.99');

        $this->assertRejected($order, 'Payment amount mismatch');

        $this->assertDatabaseCount('transactions', 1);
        $this->assertSame($pending->getRawOriginal(), $pending->fresh()->getRawOriginal());
    }

    public function test_pending_link_with_a_known_incorrect_bank_amount_is_not_reissued(): void
    {
        $this->fakeInit();
        $order = $this->order('19.99');
        $pending = $this->pending($order, '19.99');
        $pending->update(['gateway_response' => ['PaymentURL' => self::LINK, 'Amount' => 1998]]);
        $pending->refresh();

        $this->assertRejected($order, 'Payment amount mismatch');
        $this->assertSame($pending->getRawOriginal(), Transaction::query()->sole()->getRawOriginal());
    }

    public function test_inconsistent_init_response_keeps_the_attempt_for_reconciliation_without_exposing_a_link(): void
    {
        Http::fake([self::API.'/Init' => Http::response([
            'Success' => true, 'PaymentId' => '123', 'PaymentURL' => self::LINK, 'Amount' => 1998,
        ])]);
        $order = $this->order('19.99');

        for ($call = 0; $call < 2; $call++) {
            try {
                $this->gateway->createPayment($order);
                $this->fail('The bank reported a different amount.');
            } catch (PaymentException $exception) {
                $this->assertSame('Payment amount mismatch', $exception->getMessage());
            }
        }

        Http::assertSentCount(1);
        $attempt = Transaction::query()->sole();
        $this->assertTrue($attempt->isPending());
        $this->assertSame('123', $attempt->gateway_transaction_id);
        $this->assertSame('19.99', $attempt->amount);
        $this->assertSame(1998, $attempt->gateway_response['Amount']);
    }

    public function test_matching_bank_amount_allows_the_same_link_on_both_calls(): void
    {
        Http::fake([self::API.'/Init' => Http::response([
            'Success' => true, 'PaymentId' => '123', 'PaymentURL' => self::LINK, 'Amount' => 1999,
        ])]);
        $order = $this->order('19.99');

        $first = $this->gateway->createPayment($order);
        $this->assertSame(self::LINK, $first['payment_url']);
        $this->assertSame($first, $this->gateway->createPayment($order));
        Http::assertSentCount(1);
    }

    public function test_timeout_preserves_the_exact_processing_reservation_and_blocks_retry(): void
    {
        $order = $this->order('0.29');
        $requests = [];
        $level = DB::transactionLevel();
        Http::fake([self::API.'/Init' => function (Request $request) use (&$requests, $level): void {
            $this->assertSame($level, DB::transactionLevel());
            $requests[] = $request;
            throw new ConnectionException('Init timeout');
        }]);

        try {
            $this->gateway->createPayment($order);
            $this->fail('Expected a timeout.');
        } catch (ConnectionException $exception) {
            $this->assertSame('Init timeout', $exception->getMessage());
        }

        $attempt = Transaction::query()->sole();
        $this->assertSame(TransactionStatus::PROCESSING, $attempt->status);
        $this->assertSame('0.29', $attempt->amount);
        $this->assertNull($attempt->gateway_transaction_id);
        try {
            $this->gateway->createPayment($order->fresh());
            $this->fail('Retry must not initialize another payment.');
        } catch (PaymentException $exception) {
            $this->assertSame('Payment initialization is already in progress', $exception->getMessage());
        }

        $this->assertCount(1, $requests);
        $this->assertSame($attempt->gateway_order_id, $requests[0]['OrderId']);
        $this->assertSame($attempt->getRawOriginal(), Transaction::query()->sole()->getRawOriginal());
        $this->assertSame(29, $requests[0]['Amount']);
    }

    public function test_pending_link_in_another_currency_is_not_a_matching_ruble_payment(): void
    {
        $this->fakeInit();
        $order = $this->order('19.99');
        $pending = $this->pending($order, '19.99');
        $pending->update(['currency' => 'USD']);

        $this->assertRejected($order, 'Payment amount mismatch');
        $this->assertDatabaseCount('transactions', 1);
        $this->assertTrue($pending->fresh()->isPending());
    }

    public function test_invalid_local_amount_is_refused_before_reconciliation_contacts_the_bank(): void
    {
        Http::fake();
        $attempt = $this->pending($this->order('19.99'), '0.00');

        try {
            (new TinkoffReconciliationService)->inspect($attempt, $this->gateway);
            $this->fail('Expected invalid amount rejection.');
        } catch (PaymentException $exception) {
            $this->assertSame('Invalid transaction amount', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertSame($attempt->getRawOriginal(), $attempt->fresh()->getRawOriginal());
    }

    public function test_full_init_payload_is_signed_with_the_final_amount_and_attempt_id(): void
    {
        $this->fakeInit();
        $order = $this->order('19.99');
        $this->gateway->createPayment($order);

        $attempt = Transaction::query()->sole();
        $id = $attempt->gateway_order_id;
        $this->assertTrue(Str::isUuid($id));
        $callback = route('api.v1.payments.callback', ['order' => $order->id]);
        $notification = route('api.payments.webhook', ['gateway' => 'tinkoff']);
        $description = 'Заказ №'.$order->id;
        // Scalar fields in alphabetical order, with Password and without nested DATA.
        $token = hash('sha256', '1999'.'643'.$description.$callback.$notification.$id.'test-password'.$callback.'test-terminal');

        Http::assertSentCount(1);
        $request = Http::recorded()->sole()[0];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::API.'/Init', $request->url());
        $this->assertTrue($request->hasHeader('Idempotence-Key', $id));
        $this->assertSame([
            'TerminalKey' => 'test-terminal',
            'Amount' => 1999,
            'Currency' => 643,
            'OrderId' => $id,
            'Description' => $description,
            'SuccessURL' => $callback,
            'FailURL' => $callback,
            'NotificationURL' => $notification,
            'DATA' => ['order_id' => (string) $order->id, 'customer_id' => (string) $order->customer_id],
            'Token' => $token,
        ], $request->data());
    }

    public static function invalidTotals(): array
    {
        return [
            'zero' => ['0.00'],
            'negative' => ['-0.01'],
            'exceeds transaction precision' => ['100000000.00'],
        ];
    }

    #[DataProvider('invalidTotals')]
    public function test_invalid_total_is_rejected_before_reservation(string $total): void
    {
        $this->fakeInit();
        $order = $this->order('1.00');
        $order->updateQuietly(['total_amount' => $total]);

        $this->assertRejected($order, 'Invalid transaction amount');
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_an_unexpected_stored_amount_rolls_back_the_reservation_before_init(): void
    {
        $this->fakeInit();
        $order = $this->order('19.99');
        Transaction::created(static function (Transaction $attempt): void {
            Transaction::query()->whereKey($attempt->id)->update(['amount' => '19.98']);
        });

        $this->assertRejected($order, 'Payment amount mismatch');
        $this->assertDatabaseCount('transactions', 0);
    }

    private function fakeInit(): void
    {
        Http::fake([self::API.'/Init' => Http::response([
            'Success' => true, 'PaymentId' => '123', 'PaymentURL' => self::LINK,
        ])]);
    }

    private function assertReservedAmount(string $amount, int $kopecks): void
    {
        $attempt = Transaction::query()->sole();
        $this->assertSame(TransactionStatus::PENDING, $attempt->status);
        $this->assertSame($amount, $attempt->amount);
        Http::assertSentCount(1);
        $request = Http::recorded()->sole()[0];
        $this->assertSame($attempt->gateway_order_id, $request['OrderId']);
        $this->assertSame($kopecks, $request['Amount']);
    }

    private function assertRejected(Order $order, string $message): void
    {
        try {
            $this->gateway->createPayment($order);
            $this->fail('Expected payment rejection before Init.');
        } catch (PaymentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    private function order(string $delivery): Order
    {
        return Order::factory()->create([
            'status' => 'pending',
            'payment_status' => 'pending',
            'shipping_amount' => '0.00',
            'delivery_cost' => $delivery,
        ]);
    }

    private function pending(Order $order, string $amount): Transaction
    {
        return Transaction::factory()->pending()->for($order)->create([
            'customer_id' => $order->customer_id,
            'amount' => $amount,
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
            'gateway_order_id' => (string) Str::uuid(),
            'gateway_transaction_id' => '123',
            'gateway_response' => ['PaymentURL' => self::LINK],
        ])->refresh();
    }
}
