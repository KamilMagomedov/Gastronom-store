<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use Illuminate\Database\Events\QueryExecuted;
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

class TinkoffWebhookJsonTest extends TestCase
{
    use RefreshDatabase;

    // Fixed synthetic F3-SIGN vectors. Keep raw JSON, including repeated names, on the wire.
    private const CONFIRMED = '{"TerminalKey":"fixture-terminal","OrderId":"attempt-test","PaymentId":"000123","Amount":1999,"Success":true,"Status":"CONFIRMED","ErrorCode":"0","Token":"6f54291d1bfb1bdf554028d10e67754852fb0bd0c96991f41631fec9b5b72165"}';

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
    }

    private function pending(string $id = '000123'): void
    {
        Transaction::factory()->for($this->order)->create([
            'customer_id' => $this->order->customer_id, 'gateway' => 'tinkoff',
            'amount' => '19.99', 'currency' => 'RUB', 'payment_method' => 'card',
            'gateway_order_id' => 'attempt-test', 'gateway_transaction_id' => $id,
            'status' => 'pending', 'processed_at' => null,
            'gateway_response' => [
                'PaymentId' => $id, 'OrderId' => 'attempt-test', 'Amount' => 1999,
                'PaymentURL' => 'https://example.test/fixture',
            ],
        ]);
    }

    private function postBody(string $body, array $query = []): TestResponse
    {
        $url = route('api.payments.webhook', ['gateway' => 'tinkoff']);

        return $this->call('POST', $url.($query ? '?'.http_build_query($query) : ''), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body);
    }

    private function snapshot(): array
    {
        return [$this->order->fresh()->getRawOriginal(), Transaction::query()->sole()->getRawOriginal()];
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

    private function assertRejected(string $body, array $query = []): void
    {
        $before = $this->snapshot();
        $financialQueries = 0;
        DB::listen(static function (QueryExecuted $event) use (&$financialQueries): void {
            if (str_contains($event->sql, 'transactions') || str_contains($event->sql, 'orders')) {
                $financialQueries++;
            }
        });

        $result = $this->postBody($body, $query);
        $duringRequest = $financialQueries;
        $after = $this->snapshot();
        $result->assertBadRequest()->assertContent('ERROR');
        $this->assertSame($before, $after);
        $this->assertSame(0, $duringRequest);
        $this->assertNotEmpty($this->logs->getRecords());
    }

    private static function withMember(string $member): string
    {
        return '{'.$member.','.substr(self::CONFIRMED, 1);
    }

    public static function duplicateMembers(): iterable
    {
        foreach ([
            'D2-01 PaymentId' => '"PaymentId":"fixture-other"',
            'D2-02 OrderId' => '"OrderId":"fixture-other"',
            'D2-03 Amount' => '"Amount":1998',
            'D2-04 Token' => '"Token":"fixture-wrong"',
            'D2-05 Success' => '"Success":false',
        ] as $case => $member) {
            yield $case => [$member];
        }
        foreach (explode(',', substr(self::CONFIRMED, 1, -1)) as $member) {
            yield 'D2-06 identical '.explode(':', $member, 2)[0] => [$member];
        }
        yield 'D2-07 escaped payment' => ['"Pay\u006dentId":"fixture-other"'];
        yield 'D2-07 escaped order' => ['"\u004FrderId":"fixture-other"'];
        yield 'D2-07 escaped amount' => ['"\u0041mount":null'];
        yield 'D2-07 escaped token' => ['"T\u006fken":"fixture-wrong"'];
        yield 'D2-07 escaped success' => ['"Succes\u0073":false'];
        yield 'D2-08 status' => ['"Status":"REJECTED"'];
        yield 'D2-08 optional' => ['"Extra":null,"Extra":null'];
        yield 'D2-08 duplicate object' => ['"Data":{"a":[1,2]},"Data":{}'];
        yield 'D2-09 nested object' => ['"Data":{"x":false,"x":true}'];
        yield 'D2-09 nested in array' => ['"Receipt":{"Items":[{"Amount":1999,"Amount":1999}]}'];
        yield 'D2-09 empty keys' => ['"Data":{"":1,"":2}'];
        yield 'D2-09 numeric keys' => ['"Data":{"0":1,"\u0030":2}'];
        yield 'D2-09 escaped surrogate pair' => ['"Data":{"🥐":1,"\uD83E\uDD50":2}'];
        yield 'D2-09 escaped quote' => ['"Data":{"a\"b":1,"a\u0022b":2}'];
    }

    #[DataProvider('duplicateMembers')]
    public function test_duplicate_names_are_rejected_before_financial_processing(string $member): void
    {
        $this->pending();
        $this->assertRejected(self::withMember($member));
    }

    public static function invalidBodies(): iterable
    {
        yield 'D2-12 truncated' => [substr(self::CONFIRMED, 0, -1)];
        yield 'D2-12 trailing data' => [self::CONFIRMED.'{}'];
        yield 'D2-12 invalid escape' => [self::withMember('"Data":{"value":"\q"}')];
        yield 'D2-12 incomplete surrogate' => [self::withMember('"Data":{"value":"\uD800"}')];
        yield 'D2-12 invalid UTF-8' => [self::withMember('"Data":{"value":"'."\xC3\x28".'"}')];
        yield 'D2-12 unescaped newline' => [self::withMember('"Data":{"value":"'."\n".'"}')];
        yield 'D2-12 array root' => ['['.self::CONFIRMED.']'];
        yield 'D2-12 leading zero number' => [str_replace(':1999', ':01999', self::CONFIRMED)];
        yield 'D2-13 payment overflow' => [str_replace('"000123"', '9223372036854775808', self::CONFIRMED)];
        yield 'D2-13 order overflow' => [str_replace('"attempt-test"', '9223372036854775808', self::CONFIRMED)];
        yield 'D2-13 nested overflow' => [self::withMember('"Data":{"code":9223372036854775808}')];
        yield 'D2-13 nested negative overflow' => [self::withMember('"Data":[-9223372036854775809]')];
        yield 'D2-14 amount overflow' => [str_replace(':1999', ':9223372036854775808', self::CONFIRMED)];
        yield 'D2-14 infinity' => [self::withMember('"Data":[1e400]')];
        foreach (['1999.0', '1999.5', '1.999e3', '1999e0', '1e400', 'true', 'null', '[]'] as $number) {
            yield 'D2-15 amount '.$number => [str_replace(':1999', ':'.$number, self::CONFIRMED)];
        }
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_input_preserves_the_existing_init(string $body): void
    {
        $this->pending();
        $this->assertRejected($body);
    }

    public function test_d2_10_different_objects_and_escaped_structural_characters_are_valid(): void
    {
        $this->pending();
        $member = <<<'JSON'
"Data": { "empty": {}, "b": [ ], "list": [
    {"Amount":1,"Text":"\" , : { [ ] } \" \\/ \b\f\n\r\t"},
    {"Amount":2,"Text":"\\","other":"\u0022,\u005c"},
    {"0":"first","1":"second"}, {"x":[[{},[]],null,true,false,-1,0.25,1e2]}
], "🥐":"\uD83E\uDD50", "a":"string", "A":"case", "PaymentId":"nested" }
JSON;
        $this->postBody(self::withMember($member))->assertOk()->assertContent('OK');
        $data = Transaction::query()->sole()->gateway_response['Data'];
        $this->assertSame(1, $data['list'][0]['Amount']);
        $this->assertSame(2, $data['list'][1]['Amount']);
        $this->assertSame('🥐', $data['🥐']);
        $this->assertSame('case', $data['A']);
    }

    public function test_d2_11_a_single_escaped_name_and_d2_16_leading_zeros_are_preserved(): void
    {
        $this->pending();
        $body = str_replace(['"Amount"', '"PaymentId"'], ['"\u0041mount"', '"Payment\u0049d"'], self::CONFIRMED);
        $this->postBody($body)->assertOk()->assertContent('OK');
        $stored = Transaction::query()->sole()->gateway_response;
        $this->assertSame('000123', $stored['PaymentId']);
        $this->assertSame(1999, $stored['Amount']);
        $this->assertTrue($stored['Success']);
    }

    public function test_d2_17_string_amount_and_integer_id_keep_their_types(): void
    {
        $this->pending('123');
        $body = '{"TerminalKey":"fixture-terminal","OrderId":"attempt-test","PaymentId":123,"Amount":"1999","Success":true,"Status":"CONFIRMED","ErrorCode":"0","Token":"bd10b417d4a51ccf10989eff2ee9ef9e3969e6a378de4f35f6c8c14c7307c10a"}';
        $this->postBody($body)->assertOk()->assertContent('OK');
        $stored = Transaction::query()->sole()->gateway_response;
        $this->assertSame(123, $stored['PaymentId']);
        $this->assertSame('1999', $stored['Amount']);
        $this->assertTrue($stored['Success']);
    }

    public function test_d2_17_synthetic_false_is_preserved(): void
    {
        $this->pending();
        $body = '{"TerminalKey":"fixture-terminal","OrderId":"attempt-test","PaymentId":"000123","Amount":1999,"Success":false,"Status":"REJECTED","ErrorCode":"1","Token":"ccb3075f3cdfe3b870e4e1350e9c3ad4714aae08e2b97371fef8febf32b4a778"}';
        $this->postBody($body)->assertOk()->assertContent('OK');
        $this->assertFalse(Transaction::query()->sole()->gateway_response['Success']);
    }

    public function test_d2_18_unicode_whitespace_and_empty_strings_survive_query_parameters(): void
    {
        $this->pending();
        $body = '{"TerminalKey":"fixture-terminal","OrderId":"attempt-test","PaymentId":"000123","Amount":1999,"Success":true,"Status":"CONFIRMED","ErrorCode":"0","Message":"  Заказ №42 🥐  ","Empty":"","Optional":null,"Token":"89b7f022aac67a08c41315fdb78c19766f67a1dca7857cf1e3aee9bdfdf54ef7"}';
        $this->postBody($body, ['Amount' => '1', 'Token' => 'fixture-wrong', 'Extra' => 'query'])->assertOk()->assertContent('OK');
        $stored = Transaction::query()->sole()->gateway_response;
        $this->assertSame('  Заказ №42 🥐  ', $stored['Message']);
        $this->assertSame('', $stored['Empty']);
        $this->assertArrayHasKey('Optional', $stored);
        $this->assertNull($stored['Optional']);
        $this->assertArrayNotHasKey('Extra', $stored);
    }

    public function test_d2_19_query_cannot_rescue_malformed_json(): void
    {
        $this->pending();
        $this->assertRejected('{"Amount":', json_decode(self::CONFIRMED, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_d2_20_a_valid_retry_after_rejection_is_idempotent(): void
    {
        $this->pending();
        $this->assertRejected(self::withMember('"Amount":1999'));
        $this->postBody(self::CONFIRMED)->assertOk()->assertContent('OK');
        $accepted = $this->snapshot();
        $this->assertSame('paid', $accepted[0]['payment_status']);
        $this->assertSame('completed', $accepted[1]['status']);
        $this->travel(1)->minute();
        $this->postBody(self::CONFIRMED)->assertOk()->assertContent('OK');
        $this->assertSame($accepted, $this->snapshot());
    }

    public function test_a_repeated_name_escaped_in_the_last_position_is_rejected(): void
    {
        $this->pending();
        $this->assertRejected(substr(self::CONFIRMED, 0, -1).',"\u0041mount":1999}');
    }

    public static function overflowingFields(): iterable
    {
        foreach (['PaymentId' => '"000123"', 'OrderId' => '"attempt-test"', 'Amount' => '1999'] as $field => $value) {
            yield $field => [str_replace($value, '9223372036854775808', self::CONFIRMED)];
        }
    }

    #[DataProvider('overflowingFields')]
    public function test_overflow_is_rejected_before_dispatch_even_if_the_signature_would_fail(string $body): void
    {
        $this->pending();
        $gateway = $this->mock(TinkoffGateway::class);
        $gateway->shouldReceive('handleWebhook')->andReturn(new Transaction);
        app(PaymentManager::class)->register('tinkoff', $gateway);
        $this->assertRejected($body);
        $gateway->shouldNotHaveReceived('handleWebhook');
    }

    public function test_native_integer_boundaries_and_quoted_identifiers_are_preserved(): void
    {
        $this->pending();
        $body = self::withMember('"Data":{"min":-9223372036854775808,"max":9223372036854775807,"id":"9223372036854775808"}');
        $this->postBody($body)->assertOk()->assertContent('OK');
        $data = Transaction::query()->sole()->gateway_response['Data'];
        $this->assertSame(PHP_INT_MIN, $data['min']);
        $this->assertSame(PHP_INT_MAX, $data['max']);
        $this->assertSame('9223372036854775808', $data['id']);
    }

    public function test_body_and_depth_at_the_limits_are_accepted(): void
    {
        $this->pending();
        $body = self::withMember('"Data":'.str_repeat('[', 63).'0'.str_repeat(']', 63));
        $this->postBody(str_pad($body, 65536))->assertOk()->assertContent('OK');
    }

    public function test_oversized_body_is_rejected(): void
    {
        $this->pending();
        $this->assertRejected(str_pad(self::CONFIRMED, 65537));
    }

    public function test_excessive_nesting_is_rejected(): void
    {
        $this->pending();
        $this->assertRejected(self::withMember('"Data":'.str_repeat('[', 64).'0'.str_repeat(']', 64)));
    }
}
