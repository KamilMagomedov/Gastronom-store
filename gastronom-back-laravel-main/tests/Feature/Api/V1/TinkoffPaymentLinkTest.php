<?php

namespace Tests\Feature\Api\V1;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Transaction;
use App\Services\Payment\OrderPaymentStateReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TinkoffPaymentLinkTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://rest-api-test.tinkoff.ru/v2';

    private const LINK = 'https://example.test/checkout/123';

    private Customer $customer;

    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.tinkoff' => [
            'api_url' => self::API,
            'terminal_key' => 'test-terminal',
            'secret_key' => 'test-password',
        ]]);
        $this->customer = Customer::factory()->create();
        Sanctum::actingAs($this->customer, guard: 'customers');
        $this->method = PaymentMethod::factory()->sbp()->create();
    }

    public function test_order_show_does_not_expose_a_link_for_a_different_bank_payment_id(): void
    {
        Http::fake([]);
        $order = $this->order();
        $transaction = $this->pending($order, [
            'Amount' => 1999, 'Currency' => 643, 'OrderId' => 'attempt-123',
            'TerminalKey' => 'test-terminal', 'PaymentId' => '456',
            'PaymentURL' => 'https://example.test/checkout/456',
        ]);

        $response = $this->getJson(route('api.v1.orders.show', $order));
        $response->assertOk()->assertJsonPath('data.payment_url', null);
        $this->assertHidden($response);
        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    public function test_reader_refuses_a_link_when_only_the_bank_amount_differs(): void
    {
        Http::fake();
        $order = $this->order();
        $this->pending($order, ['Amount' => 1998]);

        $this->assertSame([
            'status' => 'unknown',
            'payment_url' => null,
        ], app(OrderPaymentStateReader::class)->read($order));

        Http::assertNothingSent();
    }

    public function test_order_show_never_returns_the_rejected_link_or_changes_payment_history(): void
    {
        Http::fake();
        $order = $this->order();
        $transaction = $this->pending($order, ['Amount' => 1998]);

        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));

        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    public function test_reinitiating_a_mismatched_pending_payment_does_not_return_or_replace_the_link(): void
    {
        Http::fake();
        $order = $this->order();
        $transaction = $this->pending($order, ['Amount' => 1998]);

        $this->postJson(route('api.v1.payments.initiate', $order))
            ->assertUnprocessable()->assertJsonPath('message', 'Payment amount mismatch')
            ->assertDontSee('example.test');

        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    public static function rejectedInitAmounts(): array
    {
        return [
            'one kopeck short' => ['1998'],
            'non-integer JSON number' => ['1999.0'],
        ];
    }

    #[DataProvider('rejectedInitAmounts')]
    public function test_rejected_init_stays_rejected_on_retry_and_repeated_get(string $jsonAmount): void
    {
        $this->fakeInit($jsonAmount);
        $order = $this->order();
        $initiate = route('api.v1.payments.initiate', $order);
        $this->postJson($initiate)->assertUnprocessable()
            ->assertJsonPath('message', 'Payment amount mismatch')->assertDontSee('example.test');
        $transaction = Transaction::query()->sole();
        $this->assertTrue($transaction->isPending());
        $this->assertSame('123', $transaction->gateway_transaction_id);
        $this->assertSame(self::LINK, $transaction->gateway_response['PaymentURL']);

        $this->postJson($initiate)->assertUnprocessable()->assertDontSee('example.test');
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));

        $this->assertUnchanged($order, $transaction);
        Http::assertSentCount(1);
    }

    public static function safeResponses(): array
    {
        return [
            'consistent ids with different JSON types' => [[
                'PaymentId' => 123, 'paymentId' => '123', 'OrderId' => 'attempt-123',
                'TerminalKey' => 'test-terminal', 'Amount' => 1999, 'Currency' => '643',
            ]],
            'exact kopecks' => [['Amount' => 1999, 'Currency' => 643, 'PaymentURL' => self::LINK]],
            'legacy response without Amount' => [['paymentURL' => self::LINK]],
        ];
    }

    #[DataProvider('safeResponses')]
    public function test_safe_pending_link_is_reused_by_both_endpoints(array $response): void
    {
        Http::fake();
        $order = $this->order();
        $transaction = $this->pending($order, $response);
        $this->getJson(route('api.v1.orders.show', $order))->assertOk()
            ->assertJsonPath('data.payment_initiation_status', 'ready')
            ->assertJsonPath('data.payment_url', self::LINK);
        $this->postJson(route('api.v1.payments.initiate', $order))->assertOk()
            ->assertJsonPath('data.payment_url', self::LINK)
            ->assertJsonPath('data.transaction_id', $transaction->id);

        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    public static function unsafeResponses(): array
    {
        return [
            'foreign bank payment id' => [['PaymentId' => '456'], []],
            'foreign lower case payment id' => [['paymentId' => 456], []],
            'significant leading zeros' => [['PaymentId' => '00123'], []],
            'conflicting id aliases' => [['PaymentId' => '123', 'paymentId' => '456'], []],
            'null payment id is not missing' => [['PaymentId' => null, 'paymentId' => '123'], []],
            'floating point payment id' => [['PaymentId' => 123.0], []],
            'floating point payment id alias' => [['paymentId' => 123.0], []],
            'floating point order id' => [['OrderId' => 456.0], ['gateway_order_id' => '456']],
            'foreign attempt' => [['OrderId' => 'attempt-456'], []],
            'foreign terminal' => [['TerminalKey' => 'other-terminal'], []],
            'explicit null terminal' => [['TerminalKey' => null], []],
            'cash attempt' => [[], ['payment_method' => 'cash']],
            'smaller amount' => [['Amount' => 1998], []],
            'larger amount' => [['Amount' => 2000], []],
            'numeric string' => [['Amount' => '1999'], []],
            'decimal string' => [['Amount' => '19.99'], []],
            'fraction' => [['Amount' => 1999.5], []],
            'float with zero fraction' => [['Amount' => 1999.0], []],
            'null is not missing' => [['Amount' => null], []],
            'boolean' => [['Amount' => true], []],
            'array' => [['Amount' => [1999]], []],
            'zero' => [['Amount' => 0], []],
            'non-ruble transaction' => [['Amount' => 1999], ['currency' => 'USD']],
            'non-ruble response' => [['Amount' => 1999, 'Currency' => 840], []],
            'non-integer currency code' => [['Amount' => 1999, 'Currency' => 643.0], []],
            'other gateway' => [['Amount' => 1999], ['gateway' => 'sberbank']],
            'legacy wrong total' => [[], ['amount' => '19.98']],
            'legacy wrong currency' => [[], ['currency' => 'EUR']],
            'legacy missing bank ID' => [[], ['gateway_transaction_id' => null]],
            'legacy insecure URL' => [['PaymentURL' => 'http://example.test/pay'], []],
        ];
    }

    #[DataProvider('unsafeResponses')]
    public function test_invalid_pending_link_is_unavailable_without_any_mutation(array $response, array $attributes): void
    {
        Http::fake();
        $order = $this->order();
        $transaction = $this->pending($order, $response, $attributes);
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->postJson(route('api.v1.payments.initiate', $order))
            ->assertUnprocessable()->assertDontSee('example.test');

        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    public function test_matching_legacy_numeric_order_id_and_lowercase_payment_id_are_accepted(): void
    {
        Http::fake([]);
        $order = $this->order();
        $attempt = $this->pending($order, [
            'OrderId' => $order->id, 'paymentId' => 123,
        ], ['gateway_order_id' => null]);
        $this->getJson(route('api.v1.orders.show', $order))->assertOk()->assertJsonPath('data.payment_url', self::LINK);
        $this->postJson(route('api.v1.payments.initiate', $order))->assertOk()->assertJsonPath('data.payment_url', self::LINK);
        $this->assertUnchanged($order, $attempt);
        Http::assertNothingSent();
    }

    public function test_foreign_customer_cannot_supply_a_pending_link(): void
    {
        Http::fake([]);
        $order = $this->order();
        $attempt = $this->pending($order, ['PaymentId' => '123'], ['customer_id' => Customer::factory()->create()->id]);

        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->postJson(route('api.v1.payments.initiate', $order))->assertUnprocessable()->assertDontSee('example.test');
        $this->assertUnchanged($order, $attempt);
        Http::assertNothingSent();
    }

    public function test_reinitiating_a_foreign_link_never_returns_it_or_replaces_the_attempt(): void
    {
        Http::fake([]);
        $order = $this->order();
        $attempt = $this->pending($order, ['PaymentId' => '456', 'Amount' => 1999]);

        for ($i = 0; $i < 2; $i++) {
            $this->postJson(route('api.v1.payments.initiate', $order))
                ->assertUnprocessable()->assertDontSee('example.test');
            $this->assertUnchanged($order, $attempt);
        }
        Http::assertNothingSent();
    }

    public static function conflictingInitResponses(): iterable
    {
        yield 'different order' => [['OrderId' => 'another-attempt']];
        yield 'different terminal' => [['TerminalKey' => 'another-terminal']];
        yield 'conflicting aliases' => [['paymentId' => '456']];
    }

    #[DataProvider('conflictingInitResponses')]
    public function test_new_init_with_conflicting_identity_never_binds_a_foreign_id(array $changes): void
    {
        Http::fake([self::API.'/Init' => Http::response($changes + [
            'Success' => true, 'PaymentId' => '123', 'Amount' => 1999, 'PaymentURL' => self::LINK,
        ])]);
        $order = $this->order();
        $url = route('api.v1.payments.initiate', $order);
        $this->postJson($url)->assertUnprocessable()->assertDontSee('example.test');
        $attempt = $order->transactions()->sole();
        $this->assertSame('processing', $attempt->status->value);
        $this->assertSame(Http::recorded()->sole()[0]['OrderId'], $attempt->gateway_order_id);
        $this->assertNull($attempt->gateway_transaction_id);
        $this->assertNull($attempt->gateway_response);
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->postJson($url)->assertUnprocessable()->assertDontSee('example.test');
        $this->assertUnchanged($order, $attempt);
        Http::assertSentCount(1);
    }

    public function test_checkout_and_other_order_endpoints_do_not_expose_a_rejected_init_link(): void
    {
        $this->fakeInit('1998');
        $delivery = DeliveryMethod::factory()->create(['cost' => '0.00']);
        $product = Product::factory()->create(['price' => '19.99', 'stock_quantity' => 5, 'in_stock' => true]);
        $cart = Cart::factory()->for($this->customer)->create(['total_amount' => '19.99']);
        CartItem::factory()->for($cart)->for($product)->create([
            'quantity' => 1, 'price' => '19.99', 'total' => '19.99',
        ]);

        $this->assertHidden($this->postJson(route('api.v1.orders.store'), [
            'delivery_method' => $delivery->id,
            'payment_method' => $this->method->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
            'delivery_building' => '5',
        ]));
        $order = Order::query()->sole();
        $transaction = Transaction::query()->sole();
        $this->assertSame(1999, Http::recorded()->sole()[0]['Amount']);
        $this->assertSame(1998, $transaction->gateway_response['Amount']);
        $this->getJson(route('api.v1.orders.index'))->assertOk()->assertDontSee('example.test');
        $this->getJson(route('api.v1.payments.callback', $order))->assertOk()->assertDontSee('example.test');
        $this->postJson(route('api.v1.orders-repeat.check'), ['order_id' => $order->id])
            ->assertOk()->assertDontSee('example.test');
        $this->postJson(route('api.v1.orders-repeat.store'), ['order_id' => $order->id])
            ->assertUnprocessable()->assertDontSee('example.test');
        $this->patchJson(route('api.v1.orders.update', $order), ['notes' => 'Delivery note'])
            ->assertOk()->assertJsonPath('data.payment_url', null)->assertDontSee('example.test');
        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));

        $this->assertUnchanged($order, $transaction);
        Http::assertSentCount(1);
    }

    public function test_missing_bank_amount_does_not_allow_a_zero_ruble_payment(): void
    {
        Http::fake();
        $order = $this->order();
        $order->update(['delivery_cost' => '0.00']);
        $this->pending($order, [], ['amount' => '0.00']);

        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->postJson(route('api.v1.payments.initiate', $order))->assertUnprocessable()->assertDontSee('example.test');
        Http::assertNothingSent();
    }

    public function test_case_insensitive_gateway_lookup_cannot_bypass_the_tinkoff_check(): void
    {
        Http::fake();
        $this->method->update(['acquirer_id' => null, 'gateway' => 'TINKOFF_sbp']);
        $order = $this->order();
        $transaction = $this->pending($order, ['Amount' => 1998]);

        $this->assertHidden($this->getJson(route('api.v1.orders.show', $order)));
        $this->assertUnchanged($order, $transaction);
        Http::assertNothingSent();
    }

    private function fakeInit(string $jsonAmount): void
    {
        $body = '{"Success":true,"PaymentId":"123","PaymentURL":"'.self::LINK.'","Amount":'.$jsonAmount.'}';
        Http::fake([self::API.'/Init' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);
    }

    private function order(): Order
    {
        return Order::factory()->for($this->customer)->for($this->method, 'paymentMethod')->create([
            'status' => 'pending', 'payment_status' => 'pending',
            'shipping_amount' => '0.00', 'delivery_cost' => '19.99',
        ])->refresh();
    }

    private function pending(Order $order, array $response, array $attributes = []): Transaction
    {
        if (! array_key_exists('paymentURL', $response)) {
            $response += ['PaymentURL' => self::LINK];
        }

        return Transaction::factory()->pending()->for($order)->for($this->customer)->create($attributes + [
            'gateway' => 'tinkoff', 'payment_method' => 'card', 'currency' => 'RUB',
            'amount' => '19.99', 'gateway_order_id' => 'attempt-123',
            'gateway_transaction_id' => '123', 'gateway_response' => $response,
        ])->refresh();
    }

    private function assertHidden(TestResponse $response): void
    {
        $response->assertOk()->assertJsonPath('data.payment_initiation_status', 'unknown')
            ->assertJsonPath('data.payment_url', null)->assertDontSee('example.test');
    }

    private function assertUnchanged(Order $order, Transaction $transaction): void
    {
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('19.99', $order->fresh()->total_amount);
        $this->assertSame($transaction->getRawOriginal(), Transaction::query()->sole()->getRawOriginal());
    }
}
