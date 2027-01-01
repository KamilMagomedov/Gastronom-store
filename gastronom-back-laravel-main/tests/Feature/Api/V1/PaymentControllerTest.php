<?php

namespace Tests\Feature\Api\V1;

use App\Models\Acquirer;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Transaction;
use App\Notifications\OrderCreatedNotification;
use App\Services\Payment\PaymentManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentControllerTest extends TestCase
{
    use RefreshDatabase;

    private function configureTinkoffForTest(Acquirer $acquirer): void
    {
        $config = $acquirer->config ?? [];

        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => $config['terminal_key'] ?? null,
            'secret_key' => $config['secret_key'] ?? null,
        ]);
    }

    public function test_initiate_requires_authentication(): void
    {
        $order = Order::factory()->create();

        $response = $this->postJson(route('api.v1.payments.initiate', $order));

        $response->assertStatus(401);
    }

    public function test_initiate_returns_unauthorized_for_other_customer(): void
    {
        $customer1 = Customer::factory()->create();
        $customer2 = Customer::factory()->create();
        Sanctum::actingAs($customer1, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer2->id]);

        $response = $this->postJson(route('api.v1.payments.initiate', $order));

        $response->assertStatus(403);
    }

    public function test_initiate_fails_for_non_online_payment_method(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $paymentMethod = PaymentMethod::factory()->cash()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
        ]);

        $response = $this->postJson(route('api.v1.payments.initiate', $order));

        $response->assertStatus(422);
    }

    public function test_initiate_fails_for_already_paid_order(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_status' => 'paid',
        ]);

        $response = $this->postJson(route('api.v1.payments.initiate', $order));

        $response->assertStatus(422);
    }

    public function test_store_creates_order_and_sends_notification(): void
    {
        Notification::fake();

        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $cart = Cart::factory()->create(['customer_id' => $customer->id]);

        $product = Product::factory()->create([
            'price' => 50.00,
            'stock_quantity' => 10,
            'in_stock' => true,
        ]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50.00,
            'total' => 100.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
            'delivery_apartment' => '123',
            'delivery_postal_code' => '12345',
            'delivery_latitude' => '40.71280000',
            'delivery_longitude' => '-74.00600000',
            'delivery_building' => 'A',
            'delivery_entrance' => '5',
            'delivery_floor' => '3',
            'notes' => 'Order notes',
        ];

        $response = $this->postJson(route('api.v1.orders.store'), $orderData);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        Notification::assertSentTo(
            $customer,
            OrderCreatedNotification::class,
            function (OrderCreatedNotification $notification) use ($customer) {
                return $notification->order->customer_id === $customer->id;
            }
        );
    }

    public static function unverifiedGatewayEvents(): iterable
    {
        foreach (['sberbank', 'vtb', 'alfa', 'psb', 'gazprom'] as $gateway) {
            yield "$gateway success" => [$gateway, 'payment.succeeded'];
            yield "$gateway cancellation" => [$gateway, 'payment.canceled'];
        }
    }

    #[DataProvider('unverifiedGatewayEvents')]
    public function test_unsigned_webhook_cannot_create_a_transaction_or_change_an_order(
        string $gateway,
        string $event
    ): void {
        $acquirer = Acquirer::factory()->create(['code' => $gateway, 'is_active' => true]);
        $method = PaymentMethod::factory()->for($acquirer)->create(['gateway' => $gateway]);
        $order = Order::factory()->create([
            'payment_method_id' => $method->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $response = $this->postJson(route('api.payments.webhook', ['gateway' => $gateway]), [
            'gateway' => $gateway,
            'event' => $event,
            'object' => [
                'id' => 'test-txn-'.$order->id,
                'amount' => ['value' => $order->total_amount, 'currency' => 'RUB'],
                'metadata' => [
                    'order_id' => (string) $order->id,
                    'customer_id' => (string) $order->customer_id,
                ],
            ],
        ]);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('transactions', ['order_id' => $order->id]);
        $response->assertBadRequest()->assertContent('ERROR');
    }

    public static function existingPaymentEvents(): iterable
    {
        yield 'cross-gateway confirmation' => ['tinkoff', 'payment.succeeded'];
        yield 'same-gateway confirmation' => ['sberbank', 'payment.succeeded'];
        yield 'same-gateway cancellation' => ['sberbank', 'payment.canceled'];
    }

    #[DataProvider('existingPaymentEvents')]
    public function test_unsigned_webhook_cannot_mutate_an_existing_payment(string $gateway, string $event): void
    {
        $sberbank = Acquirer::factory()->sberbank()->create();
        $method = $gateway === 'tinkoff'
            ? PaymentMethod::factory()->sbp()->create()
            : PaymentMethod::factory()->for($sberbank)->create(['gateway' => 'sberbank']);
        $order = Order::factory()->create([
            'payment_method_id' => $method->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);
        $transaction = Transaction::factory()->pending()->create([
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'payment_method' => 'card',
            'gateway' => $gateway,
            'gateway_order_id' => 'attempt-1',
            'gateway_transaction_id' => '123456',
            'amount' => $order->total_amount,
        ]);
        $before = $transaction->fresh()->getAttributes();

        $response = $this->postJson(route('api.payments.webhook', ['gateway' => 'sberbank']), [
            'event' => $event,
            'object' => [
                'id' => $transaction->gateway_transaction_id,
                'metadata' => ['order_id' => $order->id],
            ],
        ]);

        $this->assertSame($before, $transaction->fresh()->getAttributes());
        $this->assertSame(1, $order->transactions()->count());
        $this->assertSame('pending', $order->fresh()->payment_status);
        $response->assertBadRequest()->assertContent('ERROR');
    }

    public static function invalidTinkoffSignatures(): iterable
    {
        yield 'missing server secret' => [null, ''];
        yield 'empty server secret' => ['', ''];
        yield 'blank server secret' => ['   ', '   '];
        yield 'missing token' => ['test-secret', null];
        yield 'wrong token' => ['test-secret', 'wrong-secret'];
    }

    #[DataProvider('invalidTinkoffSignatures')]
    public function test_tinkoff_webhook_requires_a_valid_signature(
        ?string $configuredSecret,
        ?string $signingSecret
    ): void {
        $method = PaymentMethod::factory()->sbp()->create();
        $this->configureTinkoffForTest($method->acquirer);
        config()->set('services.tinkoff.secret_key', $configuredSecret);
        $order = Order::factory()->create([
            'payment_method_id' => $method->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $payload = [
            'TerminalKey' => config('services.tinkoff.terminal_key'),
            'OrderId' => (string) $order->id,
            'PaymentId' => '123456',
            'Amount' => (int) round((float) $order->total_amount * 100),
            'Status' => 'CONFIRMED',
            'Success' => true,
            'ErrorCode' => '0',
        ];
        if ($signingSecret !== null) {
            $tokenData = $payload + ['Password' => $signingSecret];
            ksort($tokenData);
            $payload['Token'] = hash('sha256', implode('', $tokenData));
        }

        $response = $this->postJson(route('api.payments.webhook', ['gateway' => 'tinkoff']), $payload);

        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertDatabaseMissing('transactions', ['order_id' => $order->id]);
        $response->assertBadRequest()->assertContent('ERROR');
    }

    public function test_callback_returns_order_status(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
        ]);

        $response = $this->getJson(route('api.v1.payments.callback', $order));

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'order_id' => $order->id,
                    'payment_status' => $order->payment_status,
                ],
            ]);
    }

    public function test_initiate_with_invalid_payment_method_type(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $paymentMethod = PaymentMethod::factory()->online()->create();
        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $response = $this->postJson(route('api.v1.payments.initiate', $order), [
            'payment_method_type' => 'invalid_type',
        ]);

        $response->assertStatus(422);
    }

    public function test_webhook_handles_sbp_payment_succeeded(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $paymentId = '900000'.$order->id;

        $payload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $response = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $payload
        );

        $response->assertStatus(200);

        $this->assertSame('OK', $response->getContent());

        $this->assertDatabaseHas('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_tinkoff_webhook_rejects_wrong_amount(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $paymentId = 'wrong-amount-'.$order->id;

        $payload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100) + 100,
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $response = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $payload
        );

        $response->assertStatus(400);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'pending',
        ]);

        $this->assertDatabaseMissing('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
        ]);
    }

    public function test_tinkoff_webhook_rejects_wrong_terminal_key(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $paymentId = 'wrong-terminal-'.$order->id;

        $payload = [
            'TerminalKey' => 'foreign-terminal-key',
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $response = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $payload
        );

        $response->assertStatus(400);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'pending',
        ]);

        $this->assertDatabaseMissing('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
        ]);
    }

    public function test_confirmed_tinkoff_webhook_preserves_order_financial_totals(): void
    {
        $this->assertWebhookPreservesTotals();
    }

    public function test_duplicate_confirmed_webhook_preserves_order_financial_totals(): void
    {
        $this->assertWebhookPreservesTotals(repeat: true);
    }

    private function assertWebhookPreservesTotals(bool $repeat = false): void
    {
        $method = PaymentMethod::factory()->sbp()->create();
        $this->configureTinkoffForTest($method->acquirer);
        $order = Order::factory()->create([
            'payment_method_id' => $method->id,
            'status' => 'pending',
            'payment_status' => 'pending',
            'shipping_amount' => '25.25',
            'delivery_cost' => '74.75',
        ]);
        OrderItem::factory()->for($order)->create(['quantity' => 2, 'unit_price' => '300.00']);

        // The amount sent to the bank differs from the current item total.
        $order->updateQuietly(['subtotal' => '900.00', 'total_amount' => '1000.00']);
        $totals = $order->refresh()->only(['subtotal', 'shipping_amount', 'delivery_cost', 'total_amount']);
        $transaction = Transaction::factory()->pending()->create([
            'order_id' => $order->id,
            'customer_id' => $order->customer_id,
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
            'amount' => '1000.00',
            'gateway_order_id' => 'attempt-totals',
            'gateway_transaction_id' => '123456',
        ]);
        $payload = [
            'TerminalKey' => config('services.tinkoff.terminal_key'),
            'OrderId' => $transaction->gateway_order_id,
            'PaymentId' => $transaction->gateway_transaction_id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'ErrorCode' => '0',
            'Amount' => 100000,
        ];
        $tokenData = $payload + ['Password' => config('services.tinkoff.secret_key')];
        ksort($tokenData);
        $payload['Token'] = hash('sha256', implode('', $tokenData));

        $url = route('api.payments.webhook', ['gateway' => 'tinkoff']);
        $this->postJson($url, $payload)->assertOk()->assertContent('OK');
        if ($repeat) {
            $this->postJson($url, $payload)->assertOk()->assertContent('OK');
        }

        $this->assertSame('paid', $order->refresh()->payment_status);
        $this->assertTrue($transaction->refresh()->isCompleted());
        $this->assertNotNull($transaction->processed_at);
        $this->assertSame(1, $order->transactions()->count());
        $this->assertSame('1000.00', $transaction->amount);
        $this->assertSame($totals, $order->only(array_keys($totals)));
    }

    public function test_duplicate_tinkoff_confirmed_webhook_is_idempotent(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $paymentId = 'duplicate-'.$order->id;

        $payload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        Carbon::setTestNow('2026-09-21 20:00:00');

        try {
            $firstResponse = $this->postJson(
                route('api.payments.webhook', ['gateway' => 'tinkoff']),
                $payload
            );

            $firstResponse->assertStatus(200);

            $transaction = \App\Models\Transaction::where(
                'gateway_transaction_id',
                $paymentId
            )->firstOrFail();

            $order->refresh();

            $firstProcessedAt = $transaction->processed_at;
            $firstTransactionUpdatedAt = $transaction->updated_at;
            $firstOrderUpdatedAt = $order->updated_at;

            Carbon::setTestNow('2026-09-21 20:05:00');

            $secondResponse = $this->postJson(
                route('api.payments.webhook', ['gateway' => 'tinkoff']),
                $payload
            );

            $secondResponse->assertStatus(200);
            $this->assertSame('OK', $secondResponse->getContent());

            $transaction->refresh();
            $order->refresh();

            $this->assertSame(1, \App\Models\Transaction::where(
                'gateway_transaction_id',
                $paymentId
            )->count());

            $this->assertTrue(
                $transaction->processed_at->equalTo($firstProcessedAt)
            );

            $this->assertTrue(
                $transaction->updated_at->equalTo($firstTransactionUpdatedAt)
            );

            $this->assertTrue(
                $order->updated_at->equalTo($firstOrderUpdatedAt)
            );

            $this->assertSame('paid', $order->payment_status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_tinkoff_rejected_webhook_does_not_downgrade_completed_payment(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $paymentId = 'terminal-state-'.$order->id;

        $confirmedPayload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $confirmedPayload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $confirmedPayload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $firstResponse = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $confirmedPayload
        );

        $firstResponse->assertStatus(200);

        $rejectedPayload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => false,
            'Status' => 'REJECTED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '1',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $rejectedPayload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $rejectedPayload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $secondResponse = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $rejectedPayload
        );

        $secondResponse->assertStatus(200);

        $this->assertDatabaseHas('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_tinkoff_reversed_and_canceled_webhooks_do_not_downgrade_completed_payment(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();
        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $signPayload = function (array $payload) use ($acquirer): array {
            $tokenData = $payload;
            $tokenData['Password'] = $acquirer->config['secret_key'];

            ksort($tokenData);

            $payload['Token'] = hash(
                'sha256',
                implode('', array_map(
                    static fn ($value) => (string) $value,
                    $tokenData
                ))
            );

            return $payload;
        };

        foreach (['REVERSED', 'CANCELED'] as $terminalStatus) {
            $order = Order::factory()->create([
                'customer_id' => $customer->id,
                'payment_method_id' => $paymentMethod->id,
                'status' => 'pending',
                'payment_status' => 'pending',
            ]);

            $paymentId = strtolower($terminalStatus).'-'.$order->id;

            $amount = (int) round(
                ((float) $order->total_amount) * 100
            );

            $confirmedPayload = $signPayload([
                'TerminalKey' => $acquirer->config['terminal_key'],
                'OrderId' => (string) $order->id,
                'Success' => true,
                'Status' => 'CONFIRMED',
                'PaymentId' => $paymentId,
                'ErrorCode' => '0',
                'Amount' => $amount,
            ]);

            $confirmedResponse = $this->postJson(
                route('api.payments.webhook', ['gateway' => 'tinkoff']),
                $confirmedPayload
            );

            $confirmedResponse->assertStatus(200);
            $this->assertSame('OK', $confirmedResponse->getContent());

            $terminalPayload = $signPayload([
                'TerminalKey' => $acquirer->config['terminal_key'],
                'OrderId' => (string) $order->id,
                'Success' => false,
                'Status' => $terminalStatus,
                'PaymentId' => $paymentId,
                'ErrorCode' => '1',
                'Amount' => $amount,
            ]);

            $terminalResponse = $this->postJson(
                route('api.payments.webhook', ['gateway' => 'tinkoff']),
                $terminalPayload
            );

            $terminalResponse->assertStatus(200);
            $this->assertSame('OK', $terminalResponse->getContent());

            $this->assertDatabaseHas('transactions', [
                'order_id' => $order->id,
                'gateway_transaction_id' => $paymentId,
                'status' => 'completed',
            ]);

            $this->assertSame(
                1,
                \App\Models\Transaction::where(
                    'gateway_transaction_id',
                    $paymentId
                )->count()
            );

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'payment_status' => 'paid',
            ]);
        }
    }

    public function test_tinkoff_webhook_recovers_from_concurrent_transaction_creation(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => 'pending',
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $paymentId = 'concurrent-'.$order->id;

        $payload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(((float) $order->total_amount) * 100),
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $concurrentTransactionCreated = false;

        \Illuminate\Support\Facades\DB::listen(
            function ($query) use (
                &$concurrentTransactionCreated,
                $paymentId,
                $order
            ): void {
                if ($concurrentTransactionCreated) {
                    return;
                }

                $sql = strtolower($query->sql);

                $hasPaymentId = in_array(
                    $paymentId,
                    array_map(
                        static fn ($value) => (string) $value,
                        $query->bindings
                    ),
                    true
                );

                if (
                    str_starts_with(ltrim($sql), 'select')
                    && str_contains($sql, 'transactions')
                    && $hasPaymentId
                ) {
                    $concurrentTransactionCreated = true;

                    $order->transactions()->create([
                        'customer_id' => $order->customer_id,
                        'amount' => $order->total_amount,
                        'currency' => 'RUB',
                        'payment_method' => 'card',
                        'gateway' => 'tinkoff',
                        'gateway_transaction_id' => $paymentId,
                        'status' => \App\Enums\TransactionStatus::PENDING,
                        'gateway_response' => [
                            'simulated_concurrent_request' => true,
                        ],
                    ]);
                }
            }
        );

        $response = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $payload
        );

        $response->assertStatus(200);
        $this->assertSame('OK', $response->getContent());

        $this->assertTrue($concurrentTransactionCreated);

        $this->assertSame(
            1,
            \App\Models\Transaction::where(
                'gateway_transaction_id',
                $paymentId
            )->count()
        );

        $this->assertDatabaseHas('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => 'paid',
        ]);
    }

    public function test_completed_transaction_is_only_processed_once_with_stale_concurrent_instances(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $transaction = $order->transactions()->create([
            'customer_id' => $customer->id,
            'amount' => $order->total_amount,
            'currency' => 'RUB',
            'payment_method' => 'card',
            'gateway' => 'tinkoff',
            'gateway_transaction_id' => 'stale-concurrent-'.$order->id,
            'status' => \App\Enums\TransactionStatus::PENDING,
            'gateway_response' => [],
        ]);

        $firstInstance = \App\Models\Transaction::findOrFail($transaction->id);
        $secondInstance = \App\Models\Transaction::findOrFail($transaction->id);

        $gateway = new class extends \App\Services\Payment\Gateways\TinkoffGateway
        {
            public function complete(\App\Models\Transaction $transaction): \App\Models\Transaction
            {
                return $this->markAsCompleted($transaction);
            }
        };

        Carbon::setTestNow('2026-09-22 09:00:00');

        try {
            $gateway->complete($firstInstance);

            $transaction->refresh();
            $order->refresh();

            $firstProcessedAt = $transaction->processed_at;
            $firstTransactionUpdatedAt = $transaction->updated_at;
            $firstOrderUpdatedAt = $order->updated_at;

            Carbon::setTestNow('2026-09-22 09:05:00');

            $gateway->complete($secondInstance);

            $transaction->refresh();
            $order->refresh();

            $this->assertTrue(
                $transaction->processed_at->equalTo($firstProcessedAt)
            );

            $this->assertTrue(
                $transaction->updated_at->equalTo($firstTransactionUpdatedAt)
            );

            $this->assertTrue(
                $order->updated_at->equalTo($firstOrderUpdatedAt)
            );

            $this->assertSame(
                \App\Enums\TransactionStatus::COMPLETED,
                $transaction->status
            );

            $this->assertSame('paid', $order->payment_status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_completed_transaction_cannot_be_failed_by_stale_concurrent_instance(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $transaction = $order->transactions()->create([
            'customer_id' => $customer->id,
            'amount' => $order->total_amount,
            'currency' => 'RUB',
            'payment_method' => 'card',
            'gateway' => 'tinkoff',
            'gateway_transaction_id' => 'conflicting-concurrent-'.$order->id,
            'status' => \App\Enums\TransactionStatus::PENDING,
            'gateway_response' => [],
        ]);

        $completedInstance = \App\Models\Transaction::findOrFail(
            $transaction->id
        );

        $staleFailedInstance = \App\Models\Transaction::findOrFail(
            $transaction->id
        );

        $gateway = new class extends \App\Services\Payment\Gateways\TinkoffGateway
        {
            public function complete(
                \App\Models\Transaction $transaction
            ): \App\Models\Transaction {
                return $this->markAsCompleted($transaction);
            }

            public function fail(
                \App\Models\Transaction $transaction
            ): \App\Models\Transaction {
                return $this->markAsFailed(
                    $transaction,
                    'Concurrent payment failure'
                );
            }
        };

        Carbon::setTestNow('2026-09-22 10:00:00');

        try {
            $gateway->complete($completedInstance);

            $transaction->refresh();
            $order->refresh();

            $firstProcessedAt = $transaction->processed_at;
            $firstTransactionUpdatedAt = $transaction->updated_at;
            $firstOrderUpdatedAt = $order->updated_at;
            $firstNotes = $transaction->notes;

            Carbon::setTestNow('2026-09-22 10:05:00');

            $gateway->fail($staleFailedInstance);

            $transaction->refresh();
            $order->refresh();

            $this->assertSame(
                \App\Enums\TransactionStatus::COMPLETED,
                $transaction->status
            );

            $this->assertSame('paid', $order->payment_status);

            $this->assertTrue(
                $transaction->processed_at->equalTo($firstProcessedAt)
            );

            $this->assertTrue(
                $transaction->updated_at->equalTo(
                    $firstTransactionUpdatedAt
                )
            );

            $this->assertTrue(
                $order->updated_at->equalTo($firstOrderUpdatedAt)
            );

            $this->assertSame(
                $firstNotes,
                $transaction->notes
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_failed_transaction_cannot_be_completed_by_stale_concurrent_instance(): void
    {
        $customer = Customer::factory()->create();
        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $transaction = $order->transactions()->create([
            'customer_id' => $customer->id,
            'amount' => $order->total_amount,
            'currency' => 'RUB',
            'payment_method' => 'card',
            'gateway' => 'tinkoff',
            'gateway_transaction_id' => 'failed-concurrent-'.$order->id,
            'status' => \App\Enums\TransactionStatus::PENDING,
            'gateway_response' => [],
        ]);

        $failedInstance = \App\Models\Transaction::findOrFail(
            $transaction->id
        );

        $staleCompletedInstance = \App\Models\Transaction::findOrFail(
            $transaction->id
        );

        $gateway = new class extends \App\Services\Payment\Gateways\TinkoffGateway
        {
            public function fail(
                \App\Models\Transaction $transaction
            ): \App\Models\Transaction {
                return $this->markAsFailed(
                    $transaction,
                    'Concurrent payment failure'
                );
            }

            public function complete(
                \App\Models\Transaction $transaction
            ): \App\Models\Transaction {
                return $this->markAsCompleted($transaction);
            }
        };

        Carbon::setTestNow('2026-09-22 10:00:00');

        try {
            $gateway->fail($failedInstance);

            $transaction->refresh();
            $order->refresh();

            $firstProcessedAt = $transaction->processed_at;
            $firstTransactionUpdatedAt = $transaction->updated_at;
            $firstOrderUpdatedAt = $order->updated_at;
            $firstNotes = $transaction->notes;

            Carbon::setTestNow('2026-09-22 10:05:00');

            $gateway->complete($staleCompletedInstance);

            $transaction->refresh();
            $order->refresh();

            $this->assertSame(
                \App\Enums\TransactionStatus::FAILED,
                $transaction->status
            );

            $this->assertSame('failed', $order->payment_status);

            $this->assertTrue(
                $transaction->processed_at->equalTo($firstProcessedAt)
            );

            $this->assertTrue(
                $transaction->updated_at->equalTo(
                    $firstTransactionUpdatedAt
                )
            );

            $this->assertTrue(
                $order->updated_at->equalTo($firstOrderUpdatedAt)
            );

            $this->assertSame(
                $firstNotes,
                $transaction->notes
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_initiate_hides_internal_payment_provider_errors(): void
    {
        $customer = Customer::factory()->create();

        Sanctum::actingAs($customer, guard: 'customers');

        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'payment_status' => 'pending',
        ]);

        $paymentManagerMock = Mockery::mock(PaymentManager::class);

        $paymentManagerMock
            ->shouldReceive('initiateOnlinePayment')
            ->once()
            ->with(
                Mockery::on(
                    static fn (Order $passedOrder): bool =>
                        $passedOrder->id === $order->id
                ),
                null
            )
            ->andThrow(new \RuntimeException(
                'SQLSTATE[23000]: UNIQUE constraint failed: '
                .'transactions.gateway_transaction_id'
            ));

        $this->app->instance(
            PaymentManager::class,
            $paymentManagerMock
        );

        $response = $this->postJson(
            route('api.v1.payments.initiate', $order)
        );

        $response
            ->assertStatus(502)
            ->assertJsonPath(
                'message',
                'Payment service is temporarily unavailable'
            )
            ->assertJsonPath('success', false);

        $body = $response->getContent();

        $this->assertStringNotContainsString(
            'SQLSTATE',
            $body
        );

        $this->assertStringNotContainsString(
            'transactions',
            $body
        );

        $this->assertStringNotContainsString(
            'gateway_transaction_id',
            $body
        );
    }

    public function test_tinkoff_confirmed_webhook_for_cancelled_order_records_payment(): void
    {
        $customer = Customer::factory()->create();

        $paymentMethod = PaymentMethod::factory()->sbp()->create();

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => 'cancelled',
            'payment_status' => 'pending',
        ]);

        $acquirer = $paymentMethod->acquirer()->firstOrFail();

        $this->configureTinkoffForTest($acquirer);

        $paymentId = 'late-confirmed-'.$order->id;

        $payload = [
            'TerminalKey' => $acquirer->config['terminal_key'],
            'OrderId' => (string) $order->id,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => $paymentId,
            'ErrorCode' => '0',
            'Amount' => (int) round(
                ((float) $order->total_amount) * 100
            ),
        ];

        $tokenData = $payload;
        $tokenData['Password'] = $acquirer->config['secret_key'];

        ksort($tokenData);

        $payload['Token'] = hash(
            'sha256',
            implode('', array_map(
                static fn ($value) => (string) $value,
                $tokenData
            ))
        );

        $response = $this->postJson(
            route('api.payments.webhook', ['gateway' => 'tinkoff']),
            $payload
        );

        $response->assertStatus(200);

        $this->assertDatabaseHas('transactions', [
            'order_id' => $order->id,
            'gateway_transaction_id' => $paymentId,
            'status' => 'completed',
        ]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'payment_status' => 'paid',
        ]);
    }
}
