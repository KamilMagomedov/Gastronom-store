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
}
