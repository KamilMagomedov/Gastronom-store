<?php

namespace App\Services\Payment\Exceptions;

use RuntimeException;

final class WebhookConflictException extends RuntimeException
{
    public function __construct(public readonly int $orderId)
    {
        parent::__construct('Payment webhook requires reconciliation');
    }
}
