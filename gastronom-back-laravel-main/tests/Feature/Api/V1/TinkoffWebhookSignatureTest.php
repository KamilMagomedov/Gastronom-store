<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PostCondition;
use Tests\TestCase;

class TinkoffWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    /** Synthetic fixtures with fixed digests calculated independently using Python hashlib. */
    private const CONFIRMED = [
        'TerminalKey' => 'fixture-terminal', 'OrderId' => 'attempt-test', 'PaymentId' => '000123',
        'Amount' => 1999, 'Success' => true, 'Status' => 'CONFIRMED', 'ErrorCode' => '0',
        'Token' => '6f54291d1bfb1bdf554028d10e67754852fb0bd0c96991f41631fec9b5b72165',
    ];

    private const AUTHORIZED = [
        'Status' => 'AUTHORIZED',
        'Token' => '357cf29193ad24f653e3eef9aed925e548acfa15219118eee9ea42012e56771d',
    ] + self::CONFIRMED;

    /** JSON literal false, inferred from the bank's true example. Not a bank-published vector. */
    private const REJECTED = [
        'Status' => 'REJECTED', 'Success' => false, 'ErrorCode' => '1',
        'Token' => 'ccb3075f3cdfe3b870e4e1350e9c3ad4714aae08e2b97371fef8febf32b4a778',
    ] + self::CONFIRMED;

    private Order $order;

    private TestHandler $logs;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        $this->logs = new TestHandler;
        Log::swap(new Logger('fixture', [$this->logs]));
        $manager = new PaymentManager;
        $manager->register('tinkoff', new TinkoffGateway([
            'terminal_key' => 'fixture-terminal', 'secret_key' => 'fixture-password',
        ]));
        $this->app->instance(PaymentManager::class, $manager);

        $this->order = Order::factory()->for(PaymentMethod::factory()->sbp(), 'paymentMethod')->create([
            'status' => 'pending', 'payment_status' => 'pending',
            'shipping_amount' => '0.00', 'delivery_cost' => '19.99',
        ]);
        Transaction::factory()->for($this->order)->create([
            'customer_id' => $this->order->customer_id, 'gateway' => 'tinkoff',
            'amount' => '19.99', 'currency' => 'RUB', 'payment_method' => 'card',
            'gateway_order_id' => 'attempt-test', 'gateway_transaction_id' => null,
            'status' => 'processing', 'gateway_response' => null, 'processed_at' => null,
        ]);
    }

    private function postBody(string $body, array $query = []): TestResponse
    {
        $url = route('api.payments.webhook', ['gateway' => 'tinkoff']);
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        return $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    private function notify(array $payload, array $query = []): TestResponse
    {
        return $this->postBody(json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT), $query);
    }

    private function snapshot(): array
    {
        return [$this->order->fresh()->getRawOriginal(), $this->order->transactions()->sole()->getRawOriginal()];
    }

    #[PostCondition]
    protected function assertSafeDiagnostics(): void
    {
        Http::assertNothingSent();
        foreach ($this->logs->getRecords() as $record) {
            $this->assertSame([], $record->extra);
            $this->assertSame([], array_diff(array_keys($record->context), ['order_id', 'exception_class']));
            $this->assertDoesNotMatchRegularExpression(
                '/fixture-|000123|attempt-test|[a-f0-9]{64}|SQLSTATE|Token|Password|Заказ/u',
                json_encode([$record->message, $record->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            );
        }
    }

    public static function events(): iterable
    {
        yield 'integer amount and padded string payment id' => [self::CONFIRMED];
        yield 'synthetic JSON false' => [self::REJECTED];
        yield 'string amount and integer payment id' => [[
            'PaymentId' => 123, 'Amount' => '1999',
            'Token' => 'bd10b417d4a51ccf10989eff2ee9ef9e3969e6a378de4f35f6c8c14c7307c10a',
        ] + self::CONFIRMED];
        yield 'UTF-8 whitespace and ignored nested values' => [[
            'Message' => '  Заказ №42 🥐  ', 'Empty' => '', 'Optional' => null,
            'Data' => ['Success' => false], 'Receipt' => ['Items' => [['Amount' => 1]]],
            'Token' => '89b7f022aac67a08c41315fdb78c19766f67a1dca7857cf1e3aee9bdfdf54ef7',
        ] + self::CONFIRMED];
        yield 'other root boolean contributes to token' => [[
            'Extra' => false, 'Token' => '33e50a1bd47e1e8c237ee448986d44c0dfe20797ca61cb5796ba7f66d75b33e7',
        ] + self::CONFIRMED];
    }

    #[DataProvider('events')]
    public function test_raw_body_preserves_values_and_json_types(array $payload): void
    {
        $this->notify($payload)->assertOk()->assertContent('OK');
        $attempt = $this->order->transactions()->sole();
        $this->assertSame($payload['Success'] ? 'paid' : 'failed', $this->order->fresh()->payment_status);
        $this->assertSame($payload['Success'] ? 'completed' : 'failed', $attempt->status->value);
        $this->assertSame('19.99', $this->order->fresh()->total_amount);
        $this->assertSame('19.99', $attempt->amount);
        $this->assertSame((string) $payload['PaymentId'], $attempt->gateway_transaction_id);
        foreach ($payload as $name => $value) {
            $this->assertSame($value, $attempt->gateway_response[$name]);
        }
        $this->assertCount(count($payload), $attempt->gateway_response);

        if (DB::getDriverName() === 'mysql') {
            $types = DB::table('transactions')->where('id', $attempt->id)->selectRaw(
                "JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Amount')) AS amount_type,
                JSON_TYPE(JSON_EXTRACT(gateway_response, '$.PaymentId')) AS payment_id_type,
                JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Success')) AS success_type"
            )->first();
            $this->assertSame(is_int($payload['Amount']) ? 'INTEGER' : 'STRING', $types->amount_type);
            $this->assertSame(is_int($payload['PaymentId']) ? 'INTEGER' : 'STRING', $types->payment_id_type);
            $this->assertSame('BOOLEAN', $types->success_type);
        }
    }

    public function test_query_cannot_augment_or_replace_signed_json(): void
    {
        $this->notify(self::CONFIRMED, ['Extra' => 'query', 'Amount' => 4, 'Token' => 'bad'])
            ->assertOk()->assertContent('OK');
        $stored = $this->order->transactions()->sole()->gateway_response;
        $this->assertArrayNotHasKey('Extra', $stored);
        $this->assertSame(1999, $stored['Amount']);
        $this->assertSame(self::CONFIRMED['Token'], $stored['Token']);
    }

    public function test_gateway_receives_original_body_independently_of_signature_validation(): void
    {
        $body = ['Message' => '  text  ', 'Empty' => '', 'Success' => false, 'Amount' => 1999.0];
        $gateway = $this->mock(TinkoffGateway::class);
        $received = null;
        $gateway->shouldReceive('handleWebhook')->once()->andReturnUsing(static function (array $payload) use (&$received): Transaction {
            $received = $payload;

            return new Transaction;
        });
        app(PaymentManager::class)->register('tinkoff', $gateway);
        $this->notify($body, ['Extra' => 'query'])->assertOk();
        $this->assertSame($body, $received);
    }

    public static function invalidEvents(): iterable
    {
        yield 'incorrect digest' => [['Token' => str_repeat('0', 64)]];
        yield 'old PHP true as 1' => [['Token' => 'c3886efb2218b9e9d6850a2974b87b5e6d2ec66a6d73846bdc83a7cccabc0a87']];
        yield 'old PHP false as empty' => [['Token' => '3a3c4f77f47ca9b14598451bc2450e2ca4cca390d51957419925410c6b7bfea2'] + self::REJECTED];
        yield 'foreign terminal even with matching digest' => [[
            'TerminalKey' => 'other-terminal', 'Token' => 'a5a950dbeef946b3b8c1ba9600b0ed1087582c9f7fef59925bd0484f7affe3a2',
        ]];
        yield 'amount changed' => [['Amount' => 1998]];
        yield 'signed amount does not match order' => [['Amount' => 1998, 'Token' => '7cd9c152813eb95220d1f4ac3d4214f68618c619ddb57d002b4b1da3117ad9f5']];
        yield 'float cannot replace integer' => [['Amount' => 1999.0]];
        yield 'payment id changed' => [['PaymentId' => '000124']];
        yield 'leading zeros lost' => [['PaymentId' => 123]];
        yield 'added root field' => [['Extra' => false]];
        yield 'textual success' => [['Success' => 'true']];
        yield 'textual failure' => [['Success' => 'false'] + self::REJECTED];
        yield 'textual authorization' => [['Success' => 'true'] + self::AUTHORIZED];
        yield 'reserved password field' => [['Password' => 'fixture-untrusted']];
        yield 'null success' => [['Success' => null, 'Token' => '9a6f60d45de21bc649e02acd8c90788db710ed9af4c8f8da1808a01efc3fce39']];
        yield 'padded token' => [['Token' => ' '.self::CONFIRMED['Token'].' ']];
        yield 'query cannot supply signature' => [[], 'Token'];
        yield 'query cannot supply payment id' => [[], 'PaymentId'];
        yield 'query cannot supply amount' => [[], 'Amount'];
        yield 'query cannot supply success' => [[], 'Success'];
    }

    #[DataProvider('invalidEvents')]
    public function test_invalid_notification_never_mutates_financial_data(array $changes, ?string $fromQuery = null): void
    {
        $body = $changes + self::CONFIRMED;
        $query = [];
        if ($fromQuery !== null) {
            $query[$fromQuery] = $body[$fromQuery];
            unset($body[$fromQuery]);
        }
        $before = $this->snapshot();
        $this->notify($body, $query)->assertBadRequest()->assertContent('ERROR');
        $this->assertSame($before, $this->snapshot());
        $this->assertNotEmpty($this->logs->getRecords());
    }

    public function test_malformed_or_non_object_json_cannot_fall_back_to_query(): void
    {
        $before = $this->snapshot();
        foreach (['', 'null', '42', '[{}]', '{"Status":'] as $body) {
            $this->postBody($body, self::CONFIRMED)->assertBadRequest()->assertContent('ERROR');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public static function deliveryOrders(): iterable
    {
        yield 'authorization first' => [self::AUTHORIZED, self::CONFIRMED];
        yield 'confirmation first' => [self::CONFIRMED, self::AUTHORIZED];
    }

    #[DataProvider('deliveryOrders')]
    public function test_replays_preserve_confirmation_in_both_delivery_orders(array $first, array $second): void
    {
        $this->notify($first)->assertOk()->assertContent('OK');
        $snapshot = $this->snapshot();
        $this->assertSame($first === self::AUTHORIZED ? 'pending' : 'paid', $snapshot[0]['payment_status']);
        $this->travel(1)->minute();
        $this->notify($first)->assertOk()->assertContent('OK');
        $this->assertSame($snapshot, $this->snapshot());

        $this->notify($second)->assertOk()->assertContent('OK');
        $completed = $this->snapshot();
        if ($first === self::CONFIRMED) {
            $this->assertSame($snapshot, $completed);
        }
        $this->travel(1)->minute();
        $this->notify($second)->assertOk()->assertContent('OK');
        $this->assertSame($completed, $this->snapshot());
        $this->assertSame('paid', $completed[0]['payment_status']);
        $this->assertSame('completed', $completed[1]['status']);
        $this->assertSame('000123', $completed[1]['gateway_transaction_id']);
        $this->assertSame(self::CONFIRMED['Token'], $this->order->transactions()->sole()->gateway_response['Token']);
    }
}
