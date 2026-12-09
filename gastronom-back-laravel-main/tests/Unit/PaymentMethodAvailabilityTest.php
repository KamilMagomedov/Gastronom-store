<?php

namespace Tests\Unit;

use App\Models\PaymentMethod;
use App\Services\Payment\PaymentMethodAvailability;
use Tests\TestCase;

class PaymentMethodAvailabilityTest extends TestCase
{
    public function test_online_payment_without_acquirer_is_unavailable(): void
    {
        $method = new PaymentMethod([
            'name' => 'Банковская карта',
            'gateway' => 'tinkoff_card',
            'acquirer_id' => null,
            'is_active' => true,
        ]);

        $this->assertFalse(
            app(PaymentMethodAvailability::class)->isAvailable($method)
        );
    }

    public function test_cash_payment_without_acquirer_is_available(): void
    {
        $method = new PaymentMethod([
            'name' => 'Наличные',
            'gateway' => null,
            'acquirer_id' => null,
            'is_active' => true,
        ]);

        $this->assertTrue(
            app(PaymentMethodAvailability::class)->isAvailable($method)
        );
    }
}
