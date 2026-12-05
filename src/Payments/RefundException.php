<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use RuntimeException;

class RefundException extends RuntimeException
{
    public const INVALID_AMOUNT = 'invalid_amount';
    public const EXCEEDS_REMAINING = 'exceeds_remaining';
    public const UNAVAILABLE = 'unavailable';
    public const REFERENCE_CONFLICT = 'reference_conflict';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::INVALID_AMOUNT => 'Укажите положительную сумму возврата в тенге.',
            self::EXCEEDS_REMAINING => 'Сумма возврата превышает доступный остаток.',
            self::REFERENCE_CONFLICT => 'Идентификатор возврата уже использован с другими параметрами.',
            default => 'Возврат сейчас недоступен. Проверьте статус платежа и предыдущих возвратов.',
        });
    }
}
