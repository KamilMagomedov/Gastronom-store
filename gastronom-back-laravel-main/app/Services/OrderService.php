<?php

namespace App\Services;

use App\DTO\Order\CreateOrderData;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\PriceChangedException;
use App\Exceptions\InvalidOrderStatusException;
use App\Exceptions\UnavailablePaymentMethodException;
use App\Services\Payment\PaymentMethodAvailability;
use App\Http\Resources\Api\V1\DeliveryMethodResource;
use App\Http\Resources\Api\V1\PaymentMethodResource;
use App\Models\Cart;
use App\Models\DeliveryMethod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Notifications\OrderCreatedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        private PaymentMethodAvailability $paymentAvailability
    ) {}

    public function createOrderFromCart(Cart $cart, CreateOrderData $data): Order
    {
        $result = DB::transaction(function () use ($cart, $data) {

            $paymentMethod = PaymentMethod::query()
            ->with('acquirer')
            ->find($data->paymentMethod);

            if (
                ! $paymentMethod
                || ! $this->paymentAvailability->isAvailable($paymentMethod)
            ) {
                throw new UnavailablePaymentMethodException(
                    'Выбранный способ оплаты временно недоступен'
                );
            }

            $products = $this->lockProductsForCartItems($cart->items);

            $this->validateStock($cart->items, $products);

            $priceChangedItems = $this->refreshChangedCartPrices(
                $cart,
                $cart->items,
                $products
            );

            if (! empty($priceChangedItems)) {
                return [
                    'order' => null,
                    'price_changed_items' => $priceChangedItems,
                ];
            }

            $order = Order::create([
                'customer_id' => $cart->customer_id,
                'subtotal' => $cart->total_amount,
                'total_amount' => $this->calculateTotalAmount($cart, $data),
                'delivery_method_id' => $data->deliveryMethod,
                'delivery_cost' => $this->getDeliveryCost($data->deliveryMethod),
                'delivery_phone' => $data->deliveryPhone,
                'delivery_notes' => $data->deliveryNotes,
                'delivery_street' => $data->deliveryStreet,
                'delivery_city' => $data->deliveryCity,
                'delivery_apartment' => $data->deliveryApartment,
                'delivery_postal_code' => $data->deliveryPostalCode,
                'delivery_latitude' => $data->deliveryLatitude,
                'delivery_longitude' => $data->deliveryLongitude,
                'delivery_building' => $data->deliveryBuilding,
                'delivery_entrance' => $data->deliveryEntrance,
                'delivery_floor' => $data->deliveryFloor,
                'payment_method_id' => $data->paymentMethod,
                'payment_status' => PaymentStatus::PENDING->value,
                'status' => OrderStatus::PENDING->value,
                'notes' => $data->notes,
            ]);

            $this->createOrderItems($order, $cart->items);
            $order->recalculateTotals();
            $this->decrementStock($cart->items, $products);

            $cart->items()->delete();
            $cart->update([
                'total_items' => 0,
                'total_amount' => 0,
            ]);

            $order->load([
                'orderItems',
                'paymentMethod',
                'deliveryMethod',
            ]);

            $order->customer->notify(
                new OrderCreatedNotification($order)
            );

            return [
                'order' => $order,
                'price_changed_items' => [],
            ];
        });

        if (! empty($result['price_changed_items'])) {
            throw new PriceChangedException(
                'Цена товара изменилась',
                $result['price_changed_items']
            );
        }

        return $result['order'];
    }

    public function updateOrderStatus(Order $order, OrderStatus $status): Order
    {
        return DB::transaction(function () use ($order, $status) {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status === $status->value) {
                return $lockedOrder;
            }

            $currentStatus = OrderStatus::tryFrom(
                $lockedOrder->status
            );

            if (! $currentStatus) {
                throw new InvalidOrderStatusException(
                    'Unknown current order status: '
                    .$lockedOrder->status
                );
            }

            $allowedTransitions = match ($currentStatus) {
                OrderStatus::PENDING => [
                    OrderStatus::CONFIRMED,
                ],

                OrderStatus::CONFIRMED => [
                    OrderStatus::PREPARING,
                ],

                OrderStatus::PREPARING => [
                    OrderStatus::READY,
                ],

                OrderStatus::READY => [
                    OrderStatus::DELIVERING,
                    OrderStatus::COMPLETED,
                ],

                OrderStatus::DELIVERING => [
                    OrderStatus::COMPLETED,
                ],

                OrderStatus::COMPLETED,
                OrderStatus::CANCELLED,
                OrderStatus::REFUNDED => [],
            };

            if (! in_array($status, $allowedTransitions, true)) {
                throw new InvalidOrderStatusException(
                    'Invalid order status transition: '
                    .$currentStatus->value
                    .' -> '
                    .$status->value
                );
            }

            $lockedOrder->update([
                'status' => $status->value,
            ]);

            if ($status === OrderStatus::COMPLETED) {
                $lockedOrder->update([
                    'delivered_at' => now(),
                ]);
            }

            return $lockedOrder->fresh();
        });
    }

    public function updatePaymentStatus(Order $order, PaymentStatus $status): Order
    {
        $order->update(['payment_status' => $status->value]);

        return $order;
    }

    public function cancelOrder(Order $order, ?string $reason = null): Order
    {
        return DB::transaction(function () use ($order, $reason) {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array(
                $lockedOrder->getRawOriginal('payment_status'),
                [
                    PaymentStatus::PAID->value,
                    PaymentStatus::PARTIALLY_REFUNDED->value,
                ],
                true
            )) {
                throw new InvalidOrderStatusException(
                    'Paid orders require a confirmed refund before cancellation.'
                );
            }

            $blockingStatuses = [TransactionStatus::PENDING, TransactionStatus::PROCESSING];
            if ($lockedOrder->payment_status !== PaymentStatus::REFUNDED->value) {
                $blockingStatuses[] = TransactionStatus::COMPLETED;
            }

            $blockingPayment = $lockedOrder->transactions()
                ->whereIn('status', $blockingStatuses)
                ->lockForUpdate()
                ->first(['status']);

            if ($blockingPayment?->status === TransactionStatus::COMPLETED) {
                throw new InvalidOrderStatusException(
                    'Paid orders require a confirmed refund before cancellation.'
                );
            }

            if ($blockingPayment) {
                throw new InvalidOrderStatusException(
                    'Order cannot be cancelled while payment is in progress.'
                );
            }

            if (! in_array($lockedOrder->status, [
                OrderStatus::PENDING->value,
                OrderStatus::CONFIRMED->value,
                OrderStatus::PREPARING->value,
            ], true)) {
                throw new InvalidOrderStatusException(
                    'Order cannot be cancelled at current status: '
                    .$lockedOrder->getStatusLabel()
                );
            }

            $orderItems = $lockedOrder
                ->orderItems()
                ->get();

            $productIds = $orderItems
                ->pluck('product_id')
                ->filter()
                ->unique()
                ->sort()
                ->values();

            $products = Product::query()
                ->whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedOrder->update([
                'status' => OrderStatus::CANCELLED->value,
                'notes' => ($lockedOrder->notes ? $lockedOrder->notes."\n" : '')
                    .'Отменен: '.($reason ?? 'Причина не указана'),
            ]);

            foreach ($orderItems as $item) {
                /** @var Product|null $product */
                $product = $products->get($item->product_id);

                if ($product) {
                    $product->increment(
                        'stock_quantity',
                        $item->quantity
                    );

                    if (! $product->in_stock) {
                        $product->update([
                            'in_stock' => true,
                        ]);
                    }
                }
            }

            return $lockedOrder;
        });
    }

    public function getDeliveryOptions(): array
    {
        $deliveryMethods = DeliveryMethod::active()->get();

        return DeliveryMethodResource::collection($deliveryMethods)->toArray(request());
    }

    public function getPaymentOptions(): array
    {
        $paymentMethods = PaymentMethod::active()->get();

        return PaymentMethodResource::collection($paymentMethods)->toArray(request());
    }

    private function calculateTotalAmount(Cart $cart, CreateOrderData $data): float
    {
        $subtotal = $cart->total_amount;
        $deliveryCost = $this->getDeliveryCost($data->deliveryMethod);

        return $subtotal + $deliveryCost;
    }

    private function getDeliveryCost(?int $deliveryMethodId): float
    {
        if (! $deliveryMethodId) {
            return 0.00;
        }

        return DeliveryMethod::find($deliveryMethodId)?->cost ?? 0.00;
    }

    private function lockProductsForCartItems(Collection $cartItems): Collection
    {
        $productIds = $cartItems
            ->pluck('product_id')
            ->unique()
            ->sort()
            ->values();

        return Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function validateStock(
        Collection $cartItems,
        Collection $products
    ): void {
        $insufficient = [];

        foreach ($cartItems as $cartItem) {
            /** @var Product|null $product */
            $product = $products->get($cartItem->product_id);

            if (
                ! $product
                || $product->isNotEnoughStockAvailable($cartItem->quantity)
            ) {
                $insufficient[] = [
                    'product_id' => $cartItem->product_id,
                    'product_name' => $product?->name
                        ?? $cartItem->product?->name
                        ?? 'Unknown product',
                    'requested' => $cartItem->quantity,
                    'available' => $product?->stock_quantity ?? 0,
                ];
            }
        }

        if (! empty($insufficient)) {
            throw new InsufficientStockException(
                'Недостаточно товара на складе',
                $insufficient
            );
        }
    }

    private function refreshChangedCartPrices(
        Cart $cart,
        Collection $cartItems,
        Collection $products
    ): array {
        $changedItems = [];

        foreach ($cartItems as $cartItem) {
            /** @var Product|null $product */
            $product = $products->get($cartItem->product_id);

            if (! $product) {
                continue;
            }

            $oldPrice = number_format(
                (float) $cartItem->price,
                2,
                '.',
                ''
            );

            $newPrice = number_format(
                (float) $product->price,
                2,
                '.',
                ''
            );

            if ($oldPrice === $newPrice) {
                continue;
            }

            $newTotal = round(
                (float) $newPrice * $cartItem->quantity,
                2
            );

            $cartItem->update([
                'price' => $newPrice,
                'total' => $newTotal,
            ]);

            $changedItems[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'quantity' => $cartItem->quantity,
            ];
        }

        if (! empty($changedItems)) {
            $cart->update([
                'total_items' => (int) $cart->items()->sum('quantity'),
                'total_amount' => (float) $cart->items()->sum('total'),
            ]);
        }

        return $changedItems;
    }

    private function decrementStock(
        Collection $cartItems,
        Collection $products
    ): void {
        foreach ($cartItems as $cartItem) {
            /** @var Product $product */
            $product = $products->get($cartItem->product_id);

            $product->decrement(
                'stock_quantity',
                $cartItem->quantity
            );

            $product->refresh();

            if ($product->stock_quantity <= 0 && $product->in_stock) {
                $product->update([
                    'in_stock' => false,
                ]);
            }
        }
    }

    private function createOrderItems(Order $order, Collection $cartItems): void
    {
        foreach ($cartItems as $cartItem) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => $cartItem->product_id,
                'product_name' => $cartItem->product->name,
                'product_sku' => $cartItem->product->sku,
                'quantity' => $cartItem->quantity,
                'unit_price' => $cartItem->price,
                'total_price' => $cartItem->total,
            ]);
        }
    }
}
