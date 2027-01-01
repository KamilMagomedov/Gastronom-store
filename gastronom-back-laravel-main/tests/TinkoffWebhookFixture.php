<?php

namespace Tests;

final class TinkoffWebhookFixture
{
    /** Only the fields used in dynamic test payments, in the documented signing order. */
    public static function token(array $payload, string $password): string
    {
        $values = [
            $payload['Amount'], $payload['Currency'] ?? '', $payload['ErrorCode'],
            $payload['Message'] ?? '', $payload['OrderId'], $password, $payload['PaymentId'],
            $payload['Status'], $payload['Success'], $payload['TerminalKey'],
        ];

        return hash('sha256', implode('', array_map(
            static fn ($value) => is_bool($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value,
            $values
        )));
    }
}
