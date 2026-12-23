<?php

namespace Tests\Unit;

use App\Services\Payment\Exceptions\PaymentException;
use App\Services\Payment\RubleAmountConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RubleAmountConverterTest extends TestCase
{
    public function test_exact_values_and_storage_limits(): void
    {
        $this->assertSame(1, RubleAmountConverter::toKopecks('0.01'));
        $this->assertSame(100, RubleAmountConverter::toKopecks('1.00'));
        $this->assertSame(1999, RubleAmountConverter::toKopecks('19.99'));
        $this->assertSame(2147483647, RubleAmountConverter::toKopecks('21474836.47'));

        if (PHP_INT_SIZE === 4) {
            $this->expectException(PaymentException::class);
        }
        $this->assertSame(9_999_999_999, RubleAmountConverter::toKopecks('99999999.99'));
    }

    public static function invalidAmounts(): array
    {
        return [
            'zero' => ['0.00'],
            'negative' => ['-0.01'],
            'plus sign' => ['+1.00'],
            'leading zero' => ['01.00'],
            'no rubles' => ['.29'],
            'no decimals' => ['19'],
            'missing kopeck' => ['19.9'],
            'too many decimals' => ['19.999'],
            'comma' => ['19,99'],
            'whitespace' => [' 19.99'],
            'trailing newline' => ["19.99\n"],
            'exponent' => ['1e2'],
            'empty' => [''],
            'float' => [19.99],
            'integer' => [19],
            'null' => [null],
            'storage overflow' => ['100000000.00'],
            'integer overflow' => ['92233720368547758.08'],
            'oversized input' => [str_repeat('9', 1000).'.99'],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amount_is_never_coerced_or_rounded(mixed $amount): void
    {
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Invalid transaction amount');
        RubleAmountConverter::toKopecks($amount);
    }
}
