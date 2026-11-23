<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Console\Command;

class ReconcilePaymentCommand extends Command
{
    protected $signature = 'kaspi-pay:reconcile {reference} {--operation-id= : Verified bank operation ID for an interrupted creation}';
    protected $description = 'Reconcile an existing payment; never repeat a bank write';

    public function handle(Payments $payments): int
    {
        $reference = (string) $this->argument('reference');
        $operation = $this->option('operation-id') !== null
            ? $payments->reconcile($reference, (string) $this->option('operation-id'))
            : $payments->refresh($reference);
        $this->line(json_encode($operation->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        return $operation->status === 'review' || $operation->refund_status === 'review' || $operation->cancel_status === 'review'
            ? self::FAILURE : self::SUCCESS;
    }
}
