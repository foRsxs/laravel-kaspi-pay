<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

final class NotificationRecipients
{
    public const MAX_LENGTH = 4096;

    public static function parse(string $input): array
    {
        $addresses = array_map('trim', preg_split('/[,\r\n]+/', $input));

        return array_values(array_unique(array_filter($addresses, static fn (string $address): bool => $address !== '')));
    }

    public static function isValid(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }
}
