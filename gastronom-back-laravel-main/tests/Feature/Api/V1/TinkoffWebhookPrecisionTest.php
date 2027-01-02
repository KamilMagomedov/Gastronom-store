<?php

namespace Tests\Feature\Api\V1;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\Gateways\TinkoffGateway;
use App\Services\Payment\PaymentManager;
use App\Services\Payment\TinkoffNotificationDecoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PostCondition;
use Tests\TestCase;

class TinkoffWebhookPrecisionTest extends TestCase
{
    use RefreshDatabase;

    // The nested Data and Receipt are outside the fixed F3-SIGN control signature.
    private const CONFIRMED = '{"TerminalKey":"fixture-terminal","OrderId":"attempt-test","PaymentId":"000123","Amount":1999,"Success":true,"Status":"CONFIRMED","ErrorCode":"0","Token":"6f54291d1bfb1bdf554028d10e67754852fb0bd0c96991f41631fec9b5b72165"}';

    private Transaction $attempt;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake([]);
        $manager = new PaymentManager;
        $manager->register('tinkoff', new TinkoffGateway([
            'terminal_key' => 'fixture-terminal', 'secret_key' => 'fixture-password',
        ]));
        $this->app->instance(PaymentManager::class, $manager);
        $order = Order::factory()->for(PaymentMethod::factory()->sbp(), 'paymentMethod')->create([
            'status' => 'pending', 'payment_status' => 'pending',
            'shipping_amount' => '0.00', 'delivery_cost' => '19.99',
        ]);
        $this->attempt = Transaction::factory()->for($order)->create([
            'customer_id' => $order->customer_id, 'gateway' => 'tinkoff',
            'amount' => '19.99', 'currency' => 'RUB', 'payment_method' => 'card',
            'gateway_order_id' => 'attempt-test', 'gateway_transaction_id' => '000123',
            'status' => 'pending', 'processed_at' => null,
            'gateway_response' => ['OrderId' => 'attempt-test', 'PaymentId' => '000123', 'Amount' => 1999],
        ]);
    }

    #[PostCondition]
    protected function noBankRequests(): void
    {
        Http::assertNothingSent();
    }

    private function notify(string $member): TestResponse
    {
        return $this->call('POST', route('api.payments.webhook', ['gateway' => 'tinkoff']), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], '{'.$member.','.substr(self::CONFIRMED, 1));
    }

    private function snapshot(): array
    {
        return [Order::query()->sole()->getRawOriginal(), Transaction::query()->sole()->getRawOriginal()];
    }

    public static function unsafeNumbers(): iterable
    {
        yield 'D2F-01 rounded fraction' => ['4.9999999999999999'];
        yield 'D2F-01 beyond binary precision' => ['9007199254740993.0'];
        yield 'D2F-01 exponential form' => ['9.007199254740993e15'];
        yield 'D2F-02 underflow' => ['1e-400'];
        yield 'D2F-02 negative underflow' => ['-2.7e-450'];
        yield 'D2F-02 extreme exponent' => ['1e-'.str_repeat('9', 2000)];
        yield 'D2F-03 below min' => ['-9223372036854775809'];
        yield 'D2F-03 above max' => ['9223372036854775808'];
        yield 'D2F-03 rounded decimal near max' => ['9223372036854775806.0'];
        yield 'D2F-03 rounded decimal near min' => ['-9223372036854775807.0'];
    }

    #[DataProvider('unsafeNumbers')]
    public function test_unsafe_numbers_are_rejected_without_financial_writes(string $number): void
    {
        $before = $this->snapshot();
        $response = $this->notify('"Data":{"items":[{"value":'.$number.'}]}');
        $response->assertBadRequest()->assertContent('ERROR');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_d2f_04_exact_integers_and_literal_strings_are_preserved(): void
    {
        $this->notify('"Data":[-9223372036854775808,9223372036854775807,9007199254740993,"000123","1e-400","9223372036854775808"]')
            ->assertOk()->assertContent('OK');
        $this->assertSame([PHP_INT_MIN, PHP_INT_MAX, 9007199254740993, '000123', '1e-400', '9223372036854775808'],
            $this->attempt->fresh()->gateway_response['Data']);
    }

    public function test_d2f_05_receipt_quantities_with_fractions_are_preserved(): void
    {
        $this->notify('"Receipt":{"Items":[{"Quantity":99999.123456},{"Quantity":1e-6},{"Quantity":0.1250}]}')
            ->assertOk()->assertContent('OK');
        $items = $this->attempt->fresh()->gateway_response['Receipt']['Items'];
        $this->assertSame([99999.123456, 0.000001, 0.125], array_column($items, 'Quantity'));
    }

    public function test_d2f_08_only_the_notification_root_is_converted_for_the_gateway(): void
    {
        $payload = TinkoffNotificationDecoder::decode('{"Data":{"items":[{"0":"a"},{}],"empty":[]}}');
        $this->assertIsObject($payload['Data']);
        $this->assertIsArray($payload['Data']->items);
        $this->assertIsObject($payload['Data']->items[0]);
        $this->assertIsObject($payload['Data']->items[1]);
        $this->assertSame([], $payload['Data']->empty);
    }

    public function test_d2f_08_nul_prefixed_keys_cannot_hide_duplicates_or_flatten_siblings(): void
    {
        $body = '{"Data":{"\u0000key":[{},[],{"0":false}]}}';
        $this->assertSame($body, json_encode(TinkoffNotificationDecoder::decode($body), JSON_THROW_ON_ERROR));
        $this->expectException(PaymentException::class);
        TinkoffNotificationDecoder::decode('{"Data":{"\u0000key":true,"\u0000\u006bey":false}}');
    }

    public static function containers(): iterable
    {
        yield 'D2F-06 empty object' => ['{}'];
        yield 'D2F-06 empty list' => ['[]'];
        yield 'D2F-07 numeric keys' => ['{"0":"zero","1":"one"}'];
        yield 'D2F-08 mixed' => ['[{},[],{"0":[{},{"1":true}]},{"items":[[],{"0":null}]}]'];
        yield 'D2F-08 escaped punctuation' => ['[{"a":"[{},]"},{"0":{}},[{"b":[]},{}]]'];
    }

    #[DataProvider('containers')]
    public function test_d2f_09_assignment_preserves_the_kind_of_every_container(string $json): void
    {
        $this->attempt->gateway_response = TinkoffNotificationDecoder::decode('{"Data":'.$json.'}');
        $raw = $this->attempt->getAttributes()['gateway_response'];
        $this->assertSame('{"Data":'.$json.'}', $raw);
        $this->assertSame($raw, json_encode($this->attempt->gateway_response, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('containers')]
    public function test_d2f_10_database_reload_and_reserialization_preserve_containers(string $json): void
    {
        $this->notify('"Data":'.$json)->assertOk()->assertContent('OK');
        $attempt = $this->attempt->fresh();
        $raw = json_decode($attempt->getRawOriginal('gateway_response'), false, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($json, json_encode($raw->Data, JSON_THROW_ON_ERROR));
        $this->assertSame($json, json_encode($attempt->gateway_response['Data'], JSON_THROW_ON_ERROR));
        $this->assertSame($json, json_encode($attempt->toArray()['gateway_response']['Data'], JSON_THROW_ON_ERROR));
        $attempt->gateway_response = $attempt->gateway_response;
        $this->assertSame($json, json_encode(json_decode($attempt->getAttributes()['gateway_response'])->Data, JSON_THROW_ON_ERROR));

        if (DB::getDriverName() === 'mysql') {
            $type = DB::table('transactions')->selectRaw("JSON_TYPE(JSON_EXTRACT(gateway_response, '$.Data')) AS kind")->sole();
            $this->assertSame($json[0] === '{' ? 'OBJECT' : 'ARRAY', $type->kind);
        }
    }

    public function test_d2f_11_root_precision_loss_is_rejected_before_signature_verification(): void
    {
        $this->expectException(PaymentException::class);
        TinkoffNotificationDecoder::decode('{"Amount":1999,"Extra":1.00000000000000001}');
    }

    public function test_d2f_12_rejection_then_valid_delivery_and_replay(): void
    {
        $before = $this->snapshot();
        $rejected = $this->notify('"Data":{"x":1e-400}');
        $this->assertSame($before, $this->snapshot());
        $rejected->assertBadRequest()->assertContent('ERROR');
        $member = '"Data":[{},[],{"0":"001"}]';
        $this->notify($member)->assertOk()->assertContent('OK');
        $after = $this->snapshot();
        $this->assertSame('paid', $after[0]['payment_status']);
        $this->assertSame('completed', $after[1]['status']);
        $this->assertSame('000123', $after[1]['gateway_transaction_id']);
        $this->assertSame('19.99', $this->attempt->fresh()->amount);
        $this->travel(1)->minute();
        $this->notify($member)->assertOk()->assertContent('OK');
        $this->assertSame($after, $this->snapshot());
    }
}
