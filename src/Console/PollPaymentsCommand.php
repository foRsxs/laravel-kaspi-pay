<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Console\Command;
use Throwable;

class PollPaymentsCommand extends Command
{
    protected $signature = 'kaspi-pay:poll';
    protected $description = 'Refresh due payment statuses and redeliver pending status events';

    public function handle(Payments $payments, ConnectionStore $connections): int
    {
        $limit = max(1, min(1000, (int) config('kaspi-pay.poll.batch_size', 20)));
        $operations = Operation::whereNotNull('operation_id')->whereIn('status', ['pending', 'review'])
            ->where(function ($query) { $query->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', now()); })
            ->orderBy('next_poll_at')->orderBy('id')->limit($limit)->get();
        $completed = true;
        foreach ($operations as $operation) {
            // CAS lease prevents concurrent scheduler runs from polling the same snapshot.
            $claim = Operation::whereKey($operation->id)->where('version', $operation->version)
                ->update(['next_poll_at' => now()->addSeconds(max(60, (int) config('kaspi-pay.http.timeout', 15) * 2)),
                    'version' => \Illuminate\Support\Facades\DB::raw('version + 1')]);
            if (!$claim) { continue; }
            try {
                $payments->refresh($operation->reference);
            } catch (Throwable $exception) {
                $completed = false;
                report($exception);
            }
        }
        $payments->deliverEvents($limit);
        if ($completed) {
            $connections->markPollCompleted();
        }
        return self::SUCCESS;
    }
}
