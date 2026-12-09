<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Payments\Amount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmountFromBankTest extends TestCase
{
    #[DataProvider('validAmounts')]
    public function test_accepts_exact_bank_amounts(mixed $input, string $expected): void
    {
        self::assertSame($expected, Amount::fromBank($input));
    }

    public static function validAmounts(): array
    {
        return [
            'grouped display amount' => ['4 275 ₸', '4275.00'],
            'display amount with leading space' => [' 4 275 ₸', '4275.00'],
            'six-digit display amount' => [' 204 560 ₸', '204560.00'],
            'zero available refund' => ['0 ₸', '0.00'],
            'plain integer display' => ['4275 ₸', '4275.00'],
            'decimal comma' => ['4 275,25 ₸', '4275.25'],
            'decimal point' => ['4 275.01 ₸', '4275.01'],
            'single decimal digit' => ['4 275,5 ₸', '4275.50'],
            'nbsp' => ["4\u{00A0}275\u{00A0}₸", '4275.00'],
            'narrow nbsp' => ["4\u{202F}275\u{202F}₸", '4275.00'],
            'multiple groups' => ['1 234 567,89 ₸', '1234567.89'],
            'outer spaces' => [" \u{00A0}4 275 ₸\u{202F} ", '4275.00'],
            'maximum display amount' => ['999 999 999 999,99 ₸', '999999999999.99'],
            'canonical integer' => [4275, '4275.00'],
            'canonical string' => ['4275.25', '4275.25'],
            'canonical exact trailing zeros' => ['4275.2500', '4275.25'],
            'canonical leading zeros' => ['0009.01', '9.01'],
            'canonical zero' => ['0.000', '0.00'],
            'exact float' => [4275.25, '4275.25'],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_rejects_ambiguous_or_inexact_bank_amounts(mixed $input): void
    {
        self::assertNull(Amount::fromBank($input));
    }

    public static function invalidAmounts(): array
    {
        return [
            ['-4 275 ₸'], ['- 12 345 ₸'], ['- 17 890 ₸'], ['+4 275 ₸'], ['(4 275 ₸)'],
            ['4 275 KZT'], ['4 275 $'], ['4 275 ₽'], ['₸ 4 275'], ['4 275 ₸ ₸'],
            ['9 29 ₸'], ['4 2750 ₸'], ['1234 567 ₸'], ['1 23 456 ₸'], ['9  290 ₸'],
            ["1 234\u{00A0}567 ₸"], ["1\u{00A0}234\u{202F}567 ₸"],
            ['04 275 ₸'], ['00 ₸'], ['1,234.56 ₸'], ['1.234,56 ₸'],
            ['4 275.001 ₸'], ['4 275.000 ₸'], ['4 275,999 ₸'], ['4 275, ₸'],
            ['1e3 ₸'], ["9\t290 ₸"], ["4 275 ₸\n"],
            ['1 000 000 000 000 ₸'],
            ['4 275'], ['9,29'], ['4275.001'], [4275.001],
            [null], [true], [[]],
        ];
    }

    #[DataProvider('validRefundAmounts')]
    public function test_refund_amounts_return_exact_unsigned_magnitudes(mixed $input, string $expected): void
    {
        self::assertSame($expected, Amount::fromBankRefund($input));
    }

    public static function validRefundAmounts(): array
    {
        return [
            'refund debit with a space' => ['- 12 345 ₸', '12345.00'],
            'refund debit in a second amount' => ['- 17 890 ₸', '17890.00'],
            'unsigned canonical' => ['12345.25', '12345.25'],
            'unsigned integer' => [12345, '12345.00'],
            'unsigned display' => ['12 345 ₸', '12345.00'],
            'decimal debit' => ['-12 345,25 ₸', '12345.25'],
            'nbsp debit' => [" -\u{00A0}12\u{00A0}345.5\u{00A0}₸ ", '12345.50'],
            'narrow nbsp debit' => ["- 17\u{202F}890\u{202F}₸", '17890.00'],
        ];
    }

    #[DataProvider('invalidRefundAmounts')]
    public function test_refund_parsing_does_not_accept_arbitrary_negative_amounts(mixed $input): void
    {
        self::assertNull(Amount::fromBankRefund($input));
    }

    public static function invalidRefundAmounts(): array
    {
        return [
            ['-12345'], ['-12345.25'], [-12345], [-12345.25],
            ['- 12 345 KZT'], ['- 12 345 $'], ['- 12 345 ₽'],
            ['-- 12 345 ₸'], ['- -12 345 ₸'], ['+ 12 345 ₸'], ['− 12 345 ₸'],
            ['12 345- ₸'], ['(12 345 ₸)'], ['- 11 91 ₸'],
            ['- 12 345,001 ₸'], ['- 12 345.000 ₸'],
            ["-\n12 345 ₸"], ["- 1 234\u{00A0}567 ₸"],
            ['- 1 000 000 000 000 ₸'], [null], [true], [[]],
        ];
    }

    public function test_display_parsing_does_not_change_user_amount_normalization(): void
    {
        self::assertSame('9.30', Amount::normalize('9.295'));
        $this->expectException(\InvalidArgumentException::class);
        Amount::normalize('4 275 ₸');
    }
}
