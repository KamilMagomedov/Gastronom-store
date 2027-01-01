<?php

namespace Tests\Unit;

use App\Services\Payment\Gateways\TinkoffGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class TinkoffSignatureContractTest extends TestCase
{
    /** Public DEMO values from https://developer.tbank.ru/eacq/intro/developer/notification */
    private const DEMO = [
        'TerminalKey' => '1234567890DEMO', 'OrderId' => '000000', 'Success' => true,
        'Status' => 'AUTHORIZED', 'PaymentId' => '0000000', 'ErrorCode' => '0',
        'Amount' => '1111', 'CardId' => '000000', 'Pan' => '200000******0000',
        'ExpDate' => '1111', 'RebillId' => '000000',
        'Token' => '1c0964277d0213349243065a0d5b838b8e90d2d25f740d0f2767836e710e80c8',
    ];

    private const REQUEST_CONFIG = [
        'terminal_key' => 'MerchantTerminalKey',
        'secret_key' => '11111111111111',
        'api_url' => 'https://rest-api-test.tinkoff.ru/v2',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function verifies(array $notification): bool
    {
        $gateway = new TinkoffGateway(['terminal_key' => '1234567890DEMO', 'secret_key' => '11111111111']);

        return (new ReflectionMethod($gateway, 'isValidNotificationToken'))->invoke($gateway, $notification);
    }

    public function test_bank_digest_matches_the_published_string(): void
    {
        $this->assertSame(self::DEMO['Token'], hash('sha256',
            '111100000001111000000200000******0000111111111110000000000000AUTHORIZEDtrue1234567890DEMO'
        ));
    }

    public function test_bank_json_boolean_matches_the_published_notification_token(): void
    {
        $this->assertTrue($this->verifies(self::DEMO));
    }

    public function test_order_of_fields_integer_amount_and_nested_values_do_not_change_the_demo_token(): void
    {
        $notification = [
            'Amount' => 1111, 'Data' => ['Success' => false], 'Receipt' => (object) ['Amount' => 19],
            'Optional' => null,
        ] + array_reverse(self::DEMO);
        $this->assertTrue($this->verifies($notification));
    }

    public static function changedFields(): iterable
    {
        yield 'amount' => [['Amount' => '1112']];
        yield 'payment id without leading zeros' => [['PaymentId' => 0]];
        yield 'terminal' => [['TerminalKey' => 'another-terminal']];
        yield 'added signed value' => [['Extra' => 'value']];
        yield 'added false must not disappear' => [['Extra' => false]];
        yield 'missing value' => [['RebillId' => null]];
        yield 'empty token' => [['Token' => '']];
        yield 'array token' => [['Token' => [self::DEMO['Token']]]];
    }

    #[DataProvider('changedFields')]
    public function test_invalid_notification_is_rejected(array $changes): void
    {
        $this->assertFalse($this->verifies($changes + self::DEMO));
    }

    /** https://developer.tbank.ru/eacq/intro/developer/token uses 00000 in the signing steps. */
    public function test_outgoing_init_still_matches_the_published_utf8_example(): void
    {
        $gateway = new TinkoffGateway(self::REQUEST_CONFIG);
        $payload = [
            'TerminalKey' => 'MerchantTerminalKey', 'Amount' => 19200, 'OrderId' => '00000',
            'Description' => 'Подарочная карта на 1000 рублей', 'DATA' => ['Nested' => true],
            'Receipt' => ['Items' => []],
        ];
        $token = (new ReflectionMethod($gateway, 'generateToken'))->invoke($gateway, $payload);
        $this->assertSame('72dd466f8ace0a37a1f740ce5fb78101712bc0665d91a8108c7c8a0ccd426db2', $token);
    }

    /** Locally precomputed SHA-256 of OrderId + Password + TerminalKey, independent of Init. */
    public function test_check_order_sends_the_exact_signed_payload(): void
    {
        $url = self::REQUEST_CONFIG['api_url'].'/CheckOrder';
        Http::fake([$url => Http::response(['Success' => true, 'OrderId' => '00000', 'Payments' => []])]);

        (new TinkoffGateway(self::REQUEST_CONFIG))->checkOrderStatus('00000');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $url && $request->data() === [
                'TerminalKey' => 'MerchantTerminalKey',
                'OrderId' => '00000',
                'Token' => '7cd53e3e5425b6fff75ff6d7254630c4e07f2c3ad11230892c886dde87620a26',
            ]);
    }
}
