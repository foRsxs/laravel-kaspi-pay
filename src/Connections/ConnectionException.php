<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use RuntimeException;

class ConnectionException extends RuntimeException
{
    public const ACCOUNT_MISMATCH = 1;
    public const SMTP_PASSWORD_REQUIRED = 2;
}
