<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use RuntimeException;

class ConnectionSetupException extends RuntimeException
{
    public const BUSY = 'busy';
    public const EXPIRED = 'expired';
    public const FAILED = 'failed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::BUSY => 'Подключение уже выполняется. Повторите позже.',
            self::EXPIRED => 'Время подключения истекло. Начните подключение заново.',
            default => 'Не удалось подключить Kaspi Pay. Проверьте данные и повторите попытку.',
        });
    }
}
