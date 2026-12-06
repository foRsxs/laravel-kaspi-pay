<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Facades;

use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Forsxs\KaspiPay\Payments\Refund;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Facade;

/**
 * @method static bool isConnected()
 * @method static string connectionStatus()
 * @method static Operation createQr(string $reference, string|int $amount)
 * @method static Operation createInvoice(string $reference, string|int $amount, string $phone, string $comment = '')
 * @method static Operation|null find(string $reference)
 * @method static Operation refresh(string $reference)
 * @method static Operation reconcile(string $reference, string $operationId)
 * @method static Operation cancelInvoice(string $reference)
 * @method static Refund refund(string $reference, string|int $amount, string $refundReference)
 * @method static LengthAwarePaginator history(?string $search = null, ?string $status = null, int $perPage = 25, ?int $page = null)
 * @method static int deliverEvents(int $limit = 20)
 *
 * @see Payments
 */
final class KaspiPay extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Payments::class;
    }
}
