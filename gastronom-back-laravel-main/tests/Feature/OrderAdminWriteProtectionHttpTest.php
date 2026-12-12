<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderAdminWriteProtectionHttpTest extends TestCase
{
    use RefreshDatabase;

    private function signInAsAdmin(): void
    {
        config()->set('admin.allowed_emails', [
            'admin@example.test',
        ]);

        $admin = User::factory()->create([
            'email' => 'admin@example.test',
        ]);

        $this->actingAs($admin);
    }

    public function test_admin_cannot_open_order_creation_page(): void
    {
        $this->signInAsAdmin();

        $this->get('/admin/orders/create')
            ->assertNotFound();
    }

    public function test_order_edit_preserves_financial_fields(): void
    {
        $this->signInAsAdmin();

        $order = Order::factory()->create();

        // Set deterministic financial values without model events.
        Order::query()
            ->whereKey($order->id)
            ->update([
                'subtotal' => '1500.00',
                'shipping_amount' => '150.00',
                'delivery_cost' => '50.00',
                'total_amount' => '1700.00',
                'status' => OrderStatus::PENDING->value,
                'payment_status' => PaymentStatus::PENDING->value,
            ]);

        $before = $order->fresh();

        $this->get("/admin/orders/{$order->id}/edit")
            ->assertOk();

        Livewire::test(EditOrder::class, [
            'record' => $order->getRouteKey(),
        ])
            ->fillForm([
                'delivery_phone' => '+79990000000',
                'notes' => 'Позвонить перед доставкой',
            ])
            // Simulate manipulated Livewire form state.
            ->set('data.subtotal', '1.00')
            ->set('data.shipping_amount', '1.00')
            ->set('data.delivery_cost', '1.00')
            ->set('data.total_amount', '1.00')
            ->set('data.payment_status', PaymentStatus::PAID->value)
            ->set('data.status', OrderStatus::CANCELLED->value)
            ->call('save')
            ->assertHasNoFormErrors();

        $after = $order->fresh();

        $this->assertSame($before->subtotal, $after->subtotal);
        $this->assertSame($before->shipping_amount, $after->shipping_amount);
        $this->assertSame($before->delivery_cost, $after->delivery_cost);
        $this->assertSame($before->total_amount, $after->total_amount);
        $this->assertSame($before->payment_status, $after->payment_status);
        $this->assertSame($before->status, $after->status);

        $this->assertSame('+79990000000', $after->delivery_phone);
        $this->assertSame(
            'Позвонить перед доставкой',
            $after->notes
        );
    }
}
