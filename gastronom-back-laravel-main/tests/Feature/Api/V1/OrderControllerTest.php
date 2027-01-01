<?php

namespace Tests\Feature\Api\V1;

use App\DTO\Order\CreateOrderData;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Acquirer;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\Transaction;
use App\Exceptions\InvalidOrderStatusException;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Services\OrderService;
use App\Services\Payment\PaymentManager;
use Mockery\MockInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderControllerTest extends TestCase
{
    use RefreshDatabase;

    protected string $indexRoute;

    protected string $storeRoute;

    protected string $showRoute;

    protected string $updateRoute;

    protected string $cancelRoute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->indexRoute = route('api.v1.orders.index');
        $this->storeRoute = route('api.v1.orders.store');
    }

    public function test_index_returns_orders_successfully(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        Order::factory()->count(3)->create(['customer_id' => $customer->id]);

        $response = $this->getJson($this->indexRoute);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => [
                        'id',
                        'total_amount',
                        'payment_method',
                        'status',
                        'payment_status',
                        'delivered_at',
                        'created_at',
                        'order_summary' => [
                            'image',
                            'product_names',
                            'items_count',
                            'total_price',
                        ],
                    ],
                ],
                'paginator' => [
                    'per_page',
                    'current_page',
                    'last_page',
                    'total',
                    'has_more',
                ],
            ])
            ->assertJson(['success' => true]);
    }

    public function test_index_returns_empty_when_no_orders(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $response = $this->getJson($this->indexRoute);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [],
            ]);
    }

    public function test_index_requires_authentication(): void
    {
        $response = $this->getJson($this->indexRoute);

        $response->assertStatus(401);
    }

    public function test_show_returns_order_successfully(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $response = $this->getJson(route('api.v1.orders.show', $order));

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'total_amount',
                    'shipping_amount',
                    'delivery_method',
                    'delivery_cost',
                    'delivery_address',
                    'delivery_phone',
                    'payment_method',
                    'status',
                    'payment_status',
                    'delivered_at',
                    'created_at',
                    'products' => [
                        '*' => [
                            'id',
                            'name',
                            'slug',
                            'price',
                            'old_price',
                            'sku',
                            'unit',
                            'image',
                            'category' => [
                                'id',
                                'name',
                                'slug',
                                'image',
                            ],
                        ],
                    ],
                ],
            ])
            ->assertJson(['success' => true]);
    }

    public function test_show_returns_not_found_for_nonexistent_order(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $response = $this->getJson(route('api.v1.orders.show', 99999));

        $response->assertStatus(404)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_show_returns_unauthorized_for_other_customer_order(): void
    {
        $customer1 = Customer::factory()->create();
        $customer2 = Customer::factory()->create();
        Sanctum::actingAs($customer1, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer2->id]);

        $response = $this->getJson(route('api.v1.orders.show', $order));

        $response->assertStatus(403);
    }

    public function test_show_requires_authentication(): void
    {
        $order = Order::factory()->create();

        $response = $this->getJson(route('api.v1.orders.show', $order));

        $response->assertStatus(401);
    }

    public function test_store_creates_order_successfully(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'price' => 50.00,
        ]);

        $cart = Cart::factory()->create(['customer_id' => $customer->id]);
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
            'delivery_notes' => 'Test notes',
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

        $response = $this->postJson($this->storeRoute, $orderData);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'total_amount',
                    'shipping_amount',
                    'delivery_method',
                    'delivery_cost',
                    'delivery_address',
                    'delivery_phone',
                    'payment_method',
                    'status',
                    'payment_status',
                    'delivered_at',
                    'created_at',
                ],
            ])
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('orders', [
            'customer_id' => $customer->id,
            'delivery_method_id' => $deliveryMethod->id,
            'payment_method_id' => $paymentMethod->id,
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
            'delivery_apartment' => '123',
            'delivery_floor' => '3',
        ]);
    }

    public function test_store_validation_failure(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $response = $this->postJson($this->storeRoute, []);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'message',
                'errors' => [
                    'delivery_method',
                    'payment_method',
                ],
            ]);
    }

    public function test_store_fails_with_empty_cart(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
        ];

        $response = $this->postJson($this->storeRoute, $orderData);

        $response->assertStatus(422);
    }

    public function test_store_fails_when_stock_insufficient(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();
        $product = Product::factory()->create(['stock_quantity' => 1]);

        $cart = Cart::factory()->create(['customer_id' => $customer->id]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'price' => 100.00,
            'total' => 500.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
        ];

        $response = $this->postJson($this->storeRoute, $orderData);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Недостаточно товара на складе',
            ])
            ->assertJsonStructure([
                'data' => [
                    'insufficient_items' => [
                        '*' => [
                            'product_id',
                            'product_name',
                            'requested',
                            'available',
                        ],
                    ],
                ],
            ]);

        $insufficientItems = $response->json('data.insufficient_items');
        $this->assertCount(1, $insufficientItems);
        $this->assertEquals($product->id, $insufficientItems[0]['product_id']);
        $this->assertEquals(5, $insufficientItems[0]['requested']);
        $this->assertEquals(1, $insufficientItems[0]['available']);

        $this->assertDatabaseMissing('orders', [
            'customer_id' => $customer->id,
        ]);
    }

    public function test_store_stock_is_decremented_on_successful_order(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();
        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'price' => 100.00,
        ]);

        $cart = Cart::factory()->create(['customer_id' => $customer->id]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'price' => 100.00,
            'total' => 300.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
        ];

        $response = $this->postJson($this->storeRoute, $orderData);

        $response->assertStatus(200);

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'stock_quantity' => 7, // 10 - 3
        ]);
    }

    public function test_stale_cart_cannot_sell_last_product_twice(): void
    {
        $customer = Customer::factory()->create();

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 1,
            'in_stock' => true,
            'price' => 100.00,
        ]);

        $firstCart = Cart::factory()->forCustomer($customer)->create([
            'total_items' => 1,
            'total_amount' => 100.00,
        ]);

        CartItem::factory()->create([
            'cart_id' => $firstCart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 100.00,
            'total' => 100.00,
        ]);

        $secondCart = Cart::factory()->forCustomer($customer)->create([
            'total_items' => 1,
            'total_amount' => 100.00,
        ]);

        CartItem::factory()->create([
            'cart_id' => $secondCart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 100.00,
            'total' => 100.00,
        ]);

        // Both carts load the product while stock is still 1.
        $firstCart->load('items.product');
        $secondCart->load('items.product');

        $data = new CreateOrderData(
            deliveryMethod: $deliveryMethod->id,
            paymentMethod: $paymentMethod->id
        );

        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);

        $orderService->createOrderFromCart(
            $firstCart,
            $data
        );

        $product->refresh();

        $this->assertSame(
            0,
            $product->stock_quantity
        );

        try {
            $orderService->createOrderFromCart(
                $secondCart,
                $data
            );

            $this->fail(
                'Expected stale cart to be rejected after stock was consumed.'
            );
        } catch (InsufficientStockException) {
            // Expected.
        }

        $product->refresh();

        $this->assertSame(
            0,
            $product->stock_quantity,
            'Stock must never become negative.'
        );

        $this->assertSame(
            1,
            Order::where('customer_id', $customer->id)->count(),
            'Only one order should be created for the last available unit.'
        );
    }

    public function test_store_requires_authentication(): void
    {
        $response = $this->postJson($this->storeRoute, []);

        $response->assertStatus(401);
    }

    public function test_store_with_cash_payment_does_not_return_payment_url(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->cash()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'price' => 100.00,
        ]);

        $cart = Cart::factory()->create(['customer_id' => $customer->id]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 100.00,
            'total' => 100.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
        ];

        $response = $this->postJson($this->storeRoute, $orderData);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $response->assertJsonPath(
            'data.payment_initiation_status',
            'not_required'
        );

        $paymentUrl = $response->json('data.payment_url');
        $this->assertNull($paymentUrl);
    }

    public function test_update_updates_order_successfully(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $updateData = [
            'delivery_phone' => '+0987654321',
            'delivery_notes' => 'Updated notes',
            'delivery_street' => 'Updated Street',
            'delivery_city' => 'Updated City',
            'delivery_apartment' => '456',
            'delivery_postal_code' => '67890',
            'delivery_latitude' => '51.50740000',
            'delivery_longitude' => '-0.12780000',
            'delivery_building' => 'B',
            'delivery_entrance' => '3',
            'delivery_floor' => '5',
            'notes' => 'Updated order notes',
        ];

        $response = $this->putJson(route('api.v1.orders.update', $order), $updateData);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'id',
                    'total_amount',
                    'shipping_amount',
                    'delivery_method',
                    'delivery_cost',
                    'delivery_address',
                    'delivery_phone',
                    'payment_method',
                    'status',
                    'payment_status',
                    'delivered_at',
                    'created_at',
                ],
            ])
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'delivery_phone' => '+0987654321',
            'delivery_street' => 'Updated Street',
            'delivery_city' => 'Updated City',
            'delivery_apartment' => '456',
            'delivery_floor' => '5',
        ]);
    }

    public function test_update_validation_failure(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $updateData = [
            'delivery_floor' => str_repeat('a', 11), // Too long
        ];

        $response = $this->putJson(route('api.v1.orders.update', $order), $updateData);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'message',
                'errors' => [
                    'delivery_floor',
                ],
            ]);
    }

    public function test_update_validation_failure_floor_too_long(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer->id]);

        $updateData = [
            'delivery_floor' => str_repeat('a', 11), // More than 10 characters
        ];

        $response = $this->putJson(route('api.v1.orders.update', $order), $updateData);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'message',
                'errors' => [
                    'delivery_floor',
                ],
            ]);
    }

    public function test_update_returns_unauthorized_for_other_customer_order(): void
    {
        $customer1 = Customer::factory()->create();
        $customer2 = Customer::factory()->create();
        Sanctum::actingAs($customer1, guard: 'customers');

        $order = Order::factory()->create(['customer_id' => $customer2->id]);

        $updateData = ['notes' => 'Test'];

        $response = $this->putJson(route('api.v1.orders.update', $order), $updateData);

        $response->assertStatus(403);
    }

    public function test_update_requires_authentication(): void
    {
        $order = Order::factory()->create();

        $response = $this->putJson(route('api.v1.orders.update', $order), []);

        $response->assertStatus(401);
    }

    // Cancel tests
    public function test_cancel_cancels_order_successfully(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => 'pending',
        ]);

        $cancelData = ['reason' => 'Changed my mind'];

        $response = $this->putJson(route('api.v1.orders.cancel', $order), $cancelData);

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => OrderStatus::CANCELLED->value,
        ]);
    }

    public function test_paid_order_cannot_be_cancelled_without_refund(): void
    {
        $customer = Customer::factory()->create();

        Sanctum::actingAs($customer, guard: 'customers');

        $product = Product::factory()->create([
            'stock_quantity' => 5,
            'in_stock' => true,
            'price' => 100.00,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => 'paid',
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 100.00,
            'total_price' => 200.00,
        ]);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $response = $this->putJson(
                route('api.v1.orders.cancel', $order),
                ['reason' => 'Customer requested cancellation']
            );

            $response->assertStatus(400);

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'status' => OrderStatus::PENDING->value,
                'payment_status' => 'paid',
            ]);

            $this->assertSame(
                5,
                $product->fresh()->stock_quantity,
                'Paid order cancellation must not restore stock.'
            );
        }
    }

    public function test_order_with_active_payment_cannot_be_cancelled(): void
    {
        $customer = Customer::factory()->create();

        Sanctum::actingAs($customer, guard: 'customers');

        $product = Product::factory()->create([
            'stock_quantity' => 5,
            'in_stock' => true,
            'price' => 100.00,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => 'pending',
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 100.00,
            'total_price' => 200.00,
        ]);

        foreach ([
            TransactionStatus::PENDING,
            TransactionStatus::PROCESSING,
        ] as $transactionStatus) {
            $transaction = Transaction::factory()->create([
                'order_id' => $order->id,
                'customer_id' => $customer->id,
                'gateway' => 'tinkoff',
                'payment_method' => 'card',
                'status' => $transactionStatus,
            ]);

            $response = $this->putJson(
                route('api.v1.orders.cancel', $order),
                ['reason' => 'Customer requested cancellation']
            );

            $response->assertStatus(400);

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'status' => OrderStatus::PENDING->value,
                'payment_status' => 'pending',
            ]);

            $this->assertSame(
                5,
                $product->fresh()->stock_quantity,
                'Stock must not be restored during an active payment.'
            );

            $transaction->delete();
        }
    }

    public function test_cancel_does_not_restore_stock_twice_from_stale_order_instances(): void
    {
        $customer = Customer::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 5,
            'in_stock' => true,
            'price' => 100.00,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => PaymentStatus::PENDING->value,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 100.00,
            'total_price' => 200.00,
        ]);

        // Simulate two requests that loaded the same pending order
        // before either request completed the cancellation.
        $firstRequestOrder = Order::query()->findOrFail($order->id);
        $secondRequestOrder = Order::query()->findOrFail($order->id);

        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);

        $orderService->cancelOrder(
            $firstRequestOrder,
            'First cancellation'
        );

        $this->assertSame(
            7,
            $product->fresh()->stock_quantity
        );

        try {
            $orderService->cancelOrder(
                $secondRequestOrder,
                'Second stale cancellation'
            );

            $this->fail(
                'Expected stale second cancellation to be rejected.'
            );
        } catch (InvalidOrderStatusException) {
            // Expected.
        }

        $this->assertSame(
            7,
            $product->fresh()->stock_quantity,
            'Cancelled order stock must be restored only once.'
        );

        $this->assertSame(
            OrderStatus::CANCELLED->value,
            $order->fresh()->status
        );
    }

    public function test_cancel_validation_failure(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
        ]);

        $cancelData = ['reason' => str_repeat('a', 501)]; // Too long

        $response = $this->putJson(route('api.v1.orders.cancel', $order), $cancelData);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'message',
                'errors' => [
                    'reason',
                ],
            ]);
    }

    public function test_cancel_fails_for_completed_order(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::COMPLETED->value,
        ]);

        $cancelData = ['reason' => 'Test'];

        $response = $this->putJson(route('api.v1.orders.cancel', $order), $cancelData);

        $response->assertStatus(400);
    }

    public function test_cancel_returns_unauthorized_for_other_customer_order(): void
    {
        $customer1 = Customer::factory()->create();
        $customer2 = Customer::factory()->create();
        Sanctum::actingAs($customer1, guard: 'customers');

        $order = Order::factory()->create([
            'customer_id' => $customer2->id,
            'status' => OrderStatus::PENDING->value,
        ]);

        $cancelData = ['reason' => 'Test'];

        $response = $this->putJson(route('api.v1.orders.cancel', $order), $cancelData);

        $response->assertStatus(403);
    }

    public function test_cancel_requires_authentication(): void
    {
        $order = Order::factory()->create();

        $response = $this->putJson(route('api.v1.orders.cancel', $order), []);

        $response->assertStatus(401);
    }

    public function test_store_rejects_checkout_when_product_price_changed(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'in_stock' => true,
            'price' => 120.00,
        ]);

        $cart = Cart::factory()->forCustomer($customer)->create([
            'total_items' => 2,
            'total_amount' => 200.00,
        ]);

        $cartItem = CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 100.00,
            'total' => 200.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
        ];

        $response = $this->postJson(
            $this->storeRoute,
            $orderData
        );

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Цена товара изменилась',
            ])
            ->assertJsonStructure([
                'data' => [
                    'price_changed_items' => [
                        '*' => [
                            'product_id',
                            'product_name',
                            'old_price',
                            'new_price',
                            'quantity',
                        ],
                    ],
                ],
            ]);

        $this->assertDatabaseMissing('orders', [
            'customer_id' => $customer->id,
        ]);

        $this->assertSame(
            10,
            $product->fresh()->stock_quantity,
            'Stock must not change when checkout price is stale.'
        );

        $cartItem->refresh();
        $cart->refresh();

        $this->assertEquals(
            120.00,
            (float) $cartItem->price
        );

        $this->assertEquals(
            240.00,
            (float) $cartItem->total
        );

        $this->assertEquals(
            240.00,
            (float) $cart->total_amount
        );

        $this->assertEquals(
            2,
            $cart->total_items
        );
    }

    public function test_cancel_marks_product_in_stock_when_stock_is_restored(): void
    {
        $customer = Customer::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 0,
            'in_stock' => false,
            'price' => 100.00,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => PaymentStatus::PENDING->value,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => 2,
            'unit_price' => 100.00,
            'total_price' => 200.00,
        ]);

        /** @var OrderService $orderService */
        $orderService = app(OrderService::class);

        $orderService->cancelOrder(
            $order,
            'Restore product stock'
        );

        $product->refresh();

        $this->assertSame(
            2,
            $product->stock_quantity
        );

        $this->assertTrue(
            $product->in_stock,
            'Product must become available when cancellation restores positive stock.'
        );
    }

    public function test_store_marks_product_out_of_stock_when_last_unit_is_sold(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();
        $paymentMethod = PaymentMethod::factory()->create();

        $product = Product::factory()->create([
            'stock_quantity' => 1,
            'in_stock' => true,
            'price' => 100.00,
        ]);

        $cart = Cart::factory()->forCustomer($customer)->create([
            'total_items' => 1,
            'total_amount' => 100.00,
        ]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 100.00,
            'total' => 100.00,
        ]);

        $orderData = [
            'delivery_method' => $deliveryMethod->id,
            'payment_method' => $paymentMethod->id,
            'delivery_phone' => '+1234567890',
            'delivery_street' => 'Test Street',
            'delivery_city' => 'Test City',
        ];

        $response = $this->postJson(
            $this->storeRoute,
            $orderData
        );

        $response->assertStatus(200);

        $product->refresh();

        $this->assertSame(
            0,
            $product->stock_quantity
        );

        $this->assertFalse(
            $product->in_stock,
            'Product must be marked out of stock when the last unit is sold.'
        );
    }

    public function test_store_rejects_unavailable_online_payment_without_changing_stock(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => null,
            'terminal_key' => null,
            'secret_key' => null,
        ]);

        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();

        $acquirer = Acquirer::factory()->create([
            'code' => 'tinkoff',
            'config' => [],
            'is_active' => false,
        ]);

        $paymentMethod = PaymentMethod::factory()->online()->create([
            'name' => 'Банковская карта',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $product = Product::factory()->create([
            'price' => 50.00,
            'stock_quantity' => 10,
            'in_stock' => true,
        ]);

        $cart = Cart::factory()->create([
            'customer_id' => $customer->id,
        ]);

        $cartItem = CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50.00,
            'total' => 100.00,
        ]);

        $ordersBefore = Order::count();

        $response = $this->postJson($this->storeRoute, [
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
        ]);

        // Unavailable payment methods must be rejected.
        $response->assertStatus(422);

        // No order should be created.
        $this->assertSame($ordersBefore, Order::count());

        // Product stock must remain unchanged.
        $this->assertSame(
            10,
            (int) $product->fresh()->stock_quantity
        );

        // Customer's cart must remain intact.
        $this->assertDatabaseHas('cart_items', [
            'id' => $cartItem->id,
            'cart_id' => $cart->id,
            'quantity' => 2,
        ]);
    }

    public function test_store_reports_unknown_payment_initiation_after_timeout(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test_terminal',
            'secret_key' => 'test_secret',
        ]);

        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();

        $acquirer = Acquirer::factory()->tinkoff()->create([
            'config' => [],
            'is_active' => true,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'in_stock' => true,
            'price' => 50.00,
        ]);

        $cart = Cart::factory()->create([
            'customer_id' => $customer->id,
        ]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50.00,
            'total' => 100.00,
        ]);

        // Simulate a timeout. No real bank request is sent.
        $this->partialMock(
            PaymentManager::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('initiateOnlinePayment')
                    ->once()
                    ->andThrow(
                        new \RuntimeException('Simulated provider timeout')
                    );
            }
        );

        $ordersBefore = Order::count();

        $response = $this->postJson($this->storeRoute, [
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
        ]);

        // The order was created successfully.
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_url', null)
            ->assertJsonPath(
                'data.payment_initiation_status',
                'unknown'
            );

        $this->assertSame(
            $ordersBefore + 1,
            Order::count()
        );

        // The order retains its reserved product quantity.
        $this->assertSame(
            8,
            (int) $product->fresh()->stock_quantity
        );
    }

    public function test_store_reports_ready_when_online_payment_url_is_returned(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test_terminal',
            'secret_key' => 'test_secret',
        ]);

        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $deliveryMethod = DeliveryMethod::factory()->create();

        $acquirer = Acquirer::factory()->tinkoff()->create([
            'config' => [],
            'is_active' => true,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $product = Product::factory()->create([
            'stock_quantity' => 10,
            'in_stock' => true,
            'price' => 50.00,
        ]);

        $cart = Cart::factory()->create([
            'customer_id' => $customer->id,
        ]);

        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50.00,
            'total' => 100.00,
        ]);

        // Mock the payment manager; no bank request is sent.
        $this->partialMock(
            PaymentManager::class,
            function (MockInterface $mock): void {
                $mock->shouldReceive('initiateOnlinePayment')
                    ->once()
                    ->andReturn([
                        'payment_url' =>
                            'https://pay.example.test/mock-payment',
                        'transaction_id' => 123,
                        'payment_method_type' => 'bank_card',
                    ]);
            }
        );

        $response = $this->postJson($this->storeRoute, [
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
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.payment_initiation_status',
                'ready'
            )
            ->assertJsonPath(
                'data.payment_url',
                'https://pay.example.test/mock-payment'
            );

        $this->assertDatabaseHas('orders', [
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
        ]);
    }

    public function test_show_restores_processing_payment_without_new_bank_request(): void
    {
        $customer = Customer::factory()->create();

        Sanctum::actingAs($customer, guard: 'customers');

        $acquirer = Acquirer::factory()->tinkoff()->create([
            'config' => [],
            'is_active' => true,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => PaymentStatus::PENDING->value,
        ]);

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'gateway' => 'tinkoff',
            'gateway_order_id' => 'test-unknown-payment',
            'gateway_transaction_id' => null,
            'status' => TransactionStatus::PROCESSING,
            'gateway_response' => null,
        ]);

        // Any unexpected HTTP request is intercepted.
        \Illuminate\Support\Facades\Http::fake();

        $response = $this->getJson(
            route('api.v1.orders.show', $order)
        );

        $response->assertOk()
            ->assertJsonPath(
                'data.payment_initiation_status',
                'unknown'
            )
            ->assertJsonPath('data.payment_url', null);

        // Reading an order must never initiate another payment.
        \Illuminate\Support\Facades\Http::assertNothingSent();

        // The existing payment attempt must remain unchanged.
        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'order_id' => $order->id,
            'status' => TransactionStatus::PROCESSING->value,
            'gateway_order_id' => 'test-unknown-payment',
        ]);

        $this->assertSame(
            1,
            Transaction::where('order_id', $order->id)->count()
        );

        // The transaction was completed, but the order
        // payment status has not yet been updated.
        $transaction->update([
            'status' => TransactionStatus::COMPLETED,
        ]);

        $completedResponse = $this->getJson(
            route('api.v1.orders.show', $order)
        );

        $completedResponse->assertOk()
            ->assertJsonPath(
                'data.payment_initiation_status',
                'unknown'
            )
            ->assertJsonPath('data.payment_url', null);

        \Illuminate\Support\Facades\Http::assertNothingSent();

        $this->assertSame(
            PaymentStatus::PENDING->value,
            $order->fresh()->payment_status
        );
    }

    public function test_show_restores_pending_payment_url_without_new_bank_request(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $acquirer = Acquirer::factory()->tinkoff()->create([
            'config' => [],
            'is_active' => true,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $order = Order::factory()->create([
            'customer_id' => $customer->id,
            'payment_method_id' => $paymentMethod->id,
            'status' => OrderStatus::PENDING->value,
            'payment_status' => PaymentStatus::PENDING->value,
        ]);

        $paymentUrl = 'https://pay.example.test/checkout/123';

        $transaction = Transaction::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'amount' => $order->total_amount,
            'currency' => 'RUB',
            'gateway' => 'tinkoff',
            'payment_method' => 'card',
            'gateway_order_id' => 'test-pending-123',
            'gateway_transaction_id' => 'bank-payment-123',
            'status' => TransactionStatus::PENDING,
            'gateway_response' => [
                'PaymentURL' => $paymentUrl,
            ],
        ]);

        \Illuminate\Support\Facades\Http::fake();

        $response = $this->getJson(
            route('api.v1.orders.show', $order)
        );

        $response->assertOk()
            ->assertJsonPath(
                'data.payment_initiation_status',
                'ready'
            )
            ->assertJsonPath(
                'data.payment_url',
                $paymentUrl
            );

        \Illuminate\Support\Facades\Http::assertNothingSent();

        $this->assertSame(
            1,
            $order->transactions()->count()
        );

        $this->assertSame(
            TransactionStatus::PENDING,
            $transaction->fresh()->status
        );

        // The payment attempt has failed, but its old URL
        // is still present in the stored gateway response.
        $transaction->update([
            'status' => TransactionStatus::FAILED,
        ]);

        $failedResponse = $this->getJson(
            route('api.v1.orders.show', $order)
        );

        $failedResponse->assertOk()
            ->assertJsonPath(
                'data.payment_initiation_status',
                'failed'
            )
            ->assertJsonPath('data.payment_url', null);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_show_does_not_offer_payment_link_for_paid_or_cancelled_order(): void
    {
        $customer = Customer::factory()->create();
        Sanctum::actingAs($customer, guard: 'customers');

        $acquirer = Acquirer::factory()->tinkoff()->create([
            'config' => [],
            'is_active' => true,
        ]);

        $paymentMethod = PaymentMethod::factory()->create([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        $cases = [
            [
                'status' => OrderStatus::PENDING->value,
                'payment_status' => PaymentStatus::PAID->value,
            ],
            [
                'status' => OrderStatus::CANCELLED->value,
                'payment_status' => PaymentStatus::PENDING->value,
            ],
        ];

        \Illuminate\Support\Facades\Http::fake();

        foreach ($cases as $case) {
            $order = Order::factory()->create([
                'customer_id' => $customer->id,
                'payment_method_id' => $paymentMethod->id,
                'status' => $case['status'],
                'payment_status' => $case['payment_status'],
            ]);

            Transaction::factory()->create([
                'order_id' => $order->id,
                'customer_id' => $customer->id,
                'amount' => $order->total_amount,
                'currency' => 'RUB',
                'payment_method' => 'card',
                'gateway' => 'tinkoff',
                'gateway_order_id' => 'attempt-'.$order->id,
                'gateway_transaction_id' => 'bank-'.$order->id,
                'status' => TransactionStatus::PENDING,
                'gateway_response' => [
                    'PaymentURL' => 'https://pay.example.test/123',
                ],
            ]);

            $response = $this->getJson(
                route('api.v1.orders.show', $order)
            );

            $response->assertOk()
                ->assertJsonPath('data.payment_url', null)
                ->assertJsonPath(
                    'data.payment_initiation_status',
                    null
                );
        }

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
