<?php

namespace App\Services\Payment;

use App\Models\PaymentMethod;
use App\Services\Payment\Exceptions\PaymentException;

class PaymentMethodAvailability
{
    public function isAvailable(PaymentMethod $method): bool
    {
        if (! $method->is_active) {
            return false;
        }

        // Offline payment, for example cash.
        if ($method->acquirer_id === null) {
            return $method->gateway === null;
        }

        $acquirer = $method->acquirer;

        if (! $acquirer || ! $acquirer->is_active) {
            return false;
        }

        try {
            return $acquirer->gateway()->isAvailable();
        } catch (PaymentException) {
            return false;
        }
    }
}
