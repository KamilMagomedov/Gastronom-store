<?php

namespace Tests\Unit;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Models\Order;
use ReflectionMethod;
use Tests\TestCase;

class OrderAdminWriteProtectionTest extends TestCase
{
    public function test_orders_cannot_be_created_or_deleted_manually(): void
    {
        $order = new Order();

        $this->assertFalse(OrderResource::canCreate());
        $this->assertFalse(OrderResource::canDelete($order));
        $this->assertFalse(OrderResource::canDeleteAny());

        $pages = OrderResource::getPages();

        $this->assertArrayHasKey('index', $pages);
        $this->assertArrayHasKey('edit', $pages);
        $this->assertArrayNotHasKey('create', $pages);
    }

    public function test_order_edit_rejects_financial_fields(): void
    {
        $method = new ReflectionMethod(
            EditOrder::class,
            'mutateFormDataBeforeSave'
        );

        $result = $method->invoke(new EditOrder(), [
            'customer_id' => 999,
            'status' => 'cancelled',
            'payment_status' => 'paid',
            'payment_method_id' => 999,
            'subtotal' => '1.00',
            'shipping_amount' => '1.00',
            'total_amount' => '1.00',
            'delivery_cost' => '1.00',
            'delivery_method_id' => 999,
            'delivery_phone' => '+79990000000',
            'notes' => 'Позвонить перед доставкой',
        ]);

        $this->assertSame([
            'delivery_phone' => '+79990000000',
            'notes' => 'Позвонить перед доставкой',
        ], $result);
    }
}
