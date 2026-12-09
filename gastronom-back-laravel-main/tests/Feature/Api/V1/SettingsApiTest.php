<?php

namespace Tests\Feature\Api\V1;

use App\Models\Acquirer;
use App\Models\PaymentMethod;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_api_returns_correct_structure()
    {
        // Создаем тестовые настройки
        Setting::factory()->create([
            'key' => 'app_name',
            'value' => 'Test App',
            'type' => 'text',
            'group' => 'app',
            'is_public' => true,
        ]);

        Setting::factory()->create([
            'key' => 'currency',
            'value' => 'USD',
            'type' => 'text',
            'group' => 'app',
            'is_public' => true,
        ]);

        Setting::factory()->create([
            'key' => 'social_links',
            'value' => json_encode([
                'facebook' => 'https://facebook.com/test',
                'twitter' => 'https://twitter.com/test',
            ]),
            'type' => 'json',
            'group' => 'social',
            'is_public' => true,
        ]);

        Setting::factory()->create([
            'key' => 'min_order_amount',
            'value' => '100.50',
            'type' => 'number',
            'group' => 'delivery',
            'is_public' => true,
        ]);

        $response = $this->getJson('/api/v1/settings');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'app_name',
                    'app_version',
                    'currency',
                    'contact_email',
                    'contact_phone',
                    'social_links',
                    'delivery_settings' => [
                        'min_order_amount',
                        'free_delivery_threshold',
                        'delivery_fee',
                    ],
                    'delivery_methods',
                    'payment_methods',
                    'order_statuses',
                    'payment_statuses',
                ],
                'success',
            ]);

        $response->assertJson([
            'data' => [
                'app_name' => 'Test App',
                'currency' => 'USD',
                'social_links' => [
                    'facebook' => 'https://facebook.com/test',
                    'twitter' => 'https://twitter.com/test',
                ],
                'delivery_settings' => [
                    'min_order_amount' => '100.50',
                ],
            ],
        ]);

        $this->assertIsArray($response->json('data.social_links'));
    }

    public function test_settings_returns_payment_methods_with_gateway(): void
    {
        // Fake server credentials. No real bank requests.
        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test_terminal',
            'secret_key' => 'test_secret',
        ]);

        $acquirer = Acquirer::factory()->create([
            'code' => 'tinkoff',
            'config' => [],
            'is_active' => true,
        ]);

        PaymentMethod::factory()->online()->create([
            'name' => 'Банковская карта',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        PaymentMethod::factory()->sbp()->create([
            'name' => 'СБП',
            'acquirer_id' => $acquirer->id,
            'is_active' => true,
        ]);

        PaymentMethod::factory()->cash()->create([
            'name' => 'Наличные',
            'acquirer_id' => null,
            'gateway' => null,
            'is_active' => true,
        ]);

        $response = $this->getJson('/api/v1/settings');

        $response->assertOk();

        $methods = collect(
            $response->json('data.payment_methods')
        );

        $this->assertCount(3, $methods);

        foreach (['Банковская карта', 'СБП', 'Наличные'] as $name) {
            $this->assertNotNull($methods->firstWhere('name', $name));
        }

        $card = $methods->firstWhere('name', 'Банковская карта');

        $this->assertSame('tinkoff', $card['acquirer']['code']);
        $this->assertArrayNotHasKey('config', $card['acquirer']);
    }

    public function test_settings_api_returns_default_values_when_no_settings_exist()
    {
        $response = $this->getJson('/api/v1/settings');

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'app_name' => 'Home Delivery App',
                    'currency' => 'RUB',
                    'social_links' => [],
                ],
            ]);
    }

    public function test_settings_api_only_returns_public_settings()
    {
        Setting::factory()->create([
            'key' => 'public_setting',
            'value' => 'public_value',
            'type' => 'text',
            'group' => 'general',
            'is_public' => true,
        ]);

        Setting::factory()->create([
            'key' => 'private_setting',
            'value' => 'private_value',
            'type' => 'text',
            'group' => 'general',
            'is_public' => false,
        ]);

        $response = $this->getJson('/api/v1/settings');

        $response->assertStatus(200)
            ->assertJsonMissing(['data' => ['private_setting' => 'private_value']]);
    }

    public function test_boolean_setting_conversion()
    {
        Setting::factory()->create([
            'key' => 'test_boolean',
            'value' => '1',
            'type' => 'boolean',
            'group' => 'general',
            'is_public' => true,
        ]);

        $setting = Setting::where('key', 'test_boolean')->first();

        $this->assertTrue($setting->value);

        $setting->value = '0';
        $this->assertFalse($setting->value);
    }

    public function test_json_setting_conversion()
    {
        $jsonData = ['key' => 'value', 'number' => 123];

        Setting::factory()->create([
            'key' => 'test_json',
            'value' => json_encode($jsonData),
            'type' => 'json',
            'group' => 'general',
            'is_public' => true,
        ]);

        $setting = Setting::where('key', 'test_json')->first();

        $this->assertIsArray($setting->value);
        $this->assertEquals($jsonData, $setting->value);
    }

    public function test_settings_hides_unavailable_tinkoff_payment_methods(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => null,
            'terminal_key' => null,
            'secret_key' => null,
        ]);

        $acquirer = Acquirer::factory()->create([
            'code' => 'tinkoff',
            'config' => [],
            'is_active' => true,
        ]);

        PaymentMethod::factory()->online()->create([
            'name' => 'Банковская карта',
            'acquirer_id' => $acquirer->id,
        ]);

        PaymentMethod::factory()->sbp()->create([
            'name' => 'СБП',
            'acquirer_id' => $acquirer->id,
        ]);

        PaymentMethod::factory()->cash()->create([
            'name' => 'Наличные',
            'acquirer_id' => null,
            'gateway' => null,
        ]);

        $response = $this->getJson('/api/v1/settings');

        $response->assertOk();

        $names = collect($response->json('data.payment_methods'))
            ->pluck('name')
            ->values()
            ->all();

        $this->assertSame(['Наличные'], $names);
    }

    public function test_settings_hides_disabled_tinkoff_payment_methods(): void
    {
        config()->set('services.tinkoff', [
            'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
            'terminal_key' => 'test_terminal',
            'secret_key' => 'test_secret',
        ]);

        $acquirer = Acquirer::factory()->create([
            'code' => 'tinkoff',
            'config' => [],
            'is_active' => false,
        ]);

        PaymentMethod::factory()->online()->create([
            'name' => 'Банковская карта',
            'acquirer_id' => $acquirer->id,
        ]);

        PaymentMethod::factory()->cash()->create([
            'name' => 'Наличные',
            'acquirer_id' => null,
            'gateway' => null,
        ]);

        $response = $this->getJson('/api/v1/settings');

        $response->assertOk();

        $names = collect($response->json('data.payment_methods'))
            ->pluck('name')
            ->all();

        $this->assertSame(['Наличные'], $names);
    }
}
