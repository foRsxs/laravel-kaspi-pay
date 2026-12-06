<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use InvalidArgumentException;

final class Amount
{
    private const MAX_MINOR = 99_999_999_999_999;

    /** Positive KZT decimal, rounded once with ROUND_HALF_UP using integer digits. */
    public static function normalize(string|int $amount): string
    {
        $minor = self::toMinor($amount);
        if ($minor === 0) {
            throw new InvalidArgumentException('Amount is outside the supported KZT range.');
        }

        return self::fromMinor($minor);
    }

    /** Convert nonnegative KZT to integer tiyn, rounding HALF_UP. */
    public static function toMinor(string|int $amount): int
    {
        if (!preg_match('/^([0-9]{1,12})(?:\.([0-9]+))?$/D', (string) $amount, $match)) {
            throw new InvalidArgumentException('Amount must be a decimal string or integer.');
        }
        $fraction = $match[2] ?? '';
        $minor = (int) $match[1] * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
        if (isset($fraction[2]) && $fraction[2] >= '5') {
            ++$minor;
        }
        if ($minor > self::MAX_MINOR) {
            throw new InvalidArgumentException('Amount is outside the supported KZT range.');
        }

        return $minor;
    }

    public static function fromMinor(int $minor): string
    {
        if ($minor < 0 || $minor > self::MAX_MINOR) {
            throw new InvalidArgumentException('Amount is outside the supported KZT range.');
        }

        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Bank amounts must already be exact to the cent. A zero amount is a distinct response. */
    public static function fromBank(mixed $amount): ?string
    {
        return self::parseBankAmount($amount, false);
    }

    /** A refund display may carry an ASCII debit minus; return its unsigned magnitude. */
    public static function fromBankRefund(mixed $amount): ?string
    {
        return self::parseBankAmount($amount, true);
    }

    private static function parseBankAmount(mixed $amount, bool $refund): ?string
    {
        if (is_float($amount)) {
            $decimal = sprintf('%.2F', $amount);
            if (!is_finite($amount) || (float) $decimal !== $amount) {
                return null;
            }
            $amount = $decimal;
        }

        // Kaspi display KZT uses a currency suffix and exact decimal digits, never rounding.
        $sign = $refund ? '(?:-[ \x{00A0}\x{202F}]*)?' : '';
        if (is_string($amount) && preg_match(
            '/\A[ \x{00A0}\x{202F}]*'.$sign.'(?<whole>(?:[1-9][0-9]{0,2}(?<group>[ \x{00A0}\x{202F}])[0-9]{3}(?:\k<group>[0-9]{3})*|0|[1-9][0-9]*))(?<fraction>[.,][0-9]{1,2})?[ \x{00A0}\x{202F}]+₸[ \x{00A0}\x{202F}]*\z/u',
            $amount,
            $display,
        )) {
            $amount = str_replace([' ', "\u{00A0}", "\u{202F}"], '', $display['whole'])
                .str_replace(',', '.', $display['fraction'] ?? '');
        }

        if ((!is_int($amount) && !is_string($amount))
            || !preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2}0*)?\z/', (string) $amount)) {
            return null;
        }

        if (preg_match('/\A0+(?:\.0+)?\z/', (string) $amount)) {
            return '0.00';
        }

        return self::normalize($amount);
    }
}
