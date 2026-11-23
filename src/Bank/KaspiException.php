<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Bank;

use RuntimeException;

class KaspiException extends RuntimeException
{
    public const NOT_CONNECTED = 'not_connected';
    public const SESSION_EXPIRED = 'session_expired';
    public const SESSION_CHANGED = 'session_changed';
    public const UNAVAILABLE = 'unavailable';
    public const INVALID_RESPONSE = 'invalid_response';
    public const AUTH_REJECTED = 'auth_rejected';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(match ($reason) {
            self::NOT_CONNECTED => 'Kaspi Pay не подключен.',
            self::SESSION_EXPIRED => 'Сессия Kaspi Pay истекла. Подключитесь повторно.',
            self::SESSION_CHANGED => 'Сессия Kaspi Pay изменилась. Повторите проверку.',
            self::UNAVAILABLE => 'Kaspi Pay временно недоступен. Проверьте статус операции перед повтором.',
            self::AUTH_REJECTED => 'Kaspi Pay отклонил авторизацию.',
            default => 'Kaspi Pay вернул некорректный ответ.',
        });
    }
}
