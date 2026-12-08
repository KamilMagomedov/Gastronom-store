<?php

namespace Tests\Unit;

use App\Models\Acquirer;
use Tests\TestCase;

class AcquirerTest extends TestCase
{
    public function test_acquirer_does_not_expose_payment_secrets(): void
    {
        $acquirer = new Acquirer([
            'name' => 'Test Bank',
            'code' => 'tinkoff',
            'config' => [
                'terminal_key' => 'test_terminal',
                'secret_key' => 'test_secret',
                'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            ],
        ]);

        $this->assertArrayNotHasKey(
            'config',
            $acquirer->toArray()
        );

        $this->assertStringNotContainsString(
            'test_secret',
            json_encode($acquirer, JSON_THROW_ON_ERROR)
        );

        // Internal gateway configuration must remain accessible.
        $this->assertSame(
            'test_secret',
            $acquirer->config['secret_key']
        );
    }

    public function test_tinkoff_uses_server_configuration(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test_terminal',
            'secret_key' => 'test_secret',
        ]);

        $acquirer = new Acquirer([
            'name' => 'T-Bank',
            'code' => 'tinkoff',
            'config' => [],
        ]);

        $gateway = $acquirer->gateway();

        $this->assertTrue(
            $gateway->isAvailable(),
            'Tinkoff must use server configuration'
        );
    }

    public function test_tinkoff_does_not_fall_back_to_database_credentials(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => null,
            'terminal_key' => null,
            'secret_key' => null,
        ]);

        $acquirer = new Acquirer([
            'name' => 'T-Bank',
            'code' => 'tinkoff',
            'config' => [
                'api_url' => 'https://securepay.tinkoff.ru/v2',
                'terminal_key' => 'old_test_terminal',
                'secret_key' => 'old_test_secret',
            ],
        ]);

        $gateway = $acquirer->gateway();

        $this->assertFalse(
            $gateway->isAvailable(),
            'Tinkoff must not fall back to database credentials'
        );
    }
}
