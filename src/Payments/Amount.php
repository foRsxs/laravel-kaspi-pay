<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use InvalidArgumentException;

final class Amount
{
    /** Positive KZT decimal, rounded once with ROUND_HALF_UP using integer digits. */
    public static function normalize(string|int $amount): string
    {
        $value = (string) $amount;
        if (!preg_match('/^([0-9]{1,12})(?:\.([0-9]+))?$/D', $value, $match)) {
            throw new InvalidArgumentException('Amount must be a positive decimal string or integer.');
        }
        $whole = ltrim($match[1], '0') ?: '0';
        $fraction = $match[2] ?? '';
        $minor = (int) ($whole.str_pad(substr($fraction, 0, 2), 2, '0'));
        if (isset($fraction[2]) && $fraction[2] >= '5') {
            ++$minor;
        }
        if ($minor <= 0 || $minor > 99999999999999) {
            throw new InvalidArgumentException('Amount is outside the supported KZT range.');
        }
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Bank amounts must already be exact to the cent. A zero amount is a distinct response. */
    public static function fromBank(mixed $amount): ?string
    {
        if (is_float($amount)) {
            $decimal = sprintf('%.2F', $amount);
            if (!is_finite($amount) || (float) $decimal !== $amount) {
                return null;
            }
            $amount = $decimal;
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
