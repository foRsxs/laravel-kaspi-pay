<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Events;

/** At-least-once delivery: consumers must deduplicate by eventId. */
final class PaymentStatusChanged
{
    public function __construct(
        public readonly string $eventId,
        public readonly string $reference,
        public readonly string $previousStatus,
        public readonly string $status,
        public readonly ?string $refundStatus,
        public readonly ?string $cancelStatus,
        public readonly int $version,
        public readonly ?array $refund = null,
    ) {}
}
