<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Payments;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Bank\Protocol;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

class Payments
{
    public const HISTORY_STATUSES = ['all', 'pending', 'review', 'paid', 'failed', 'expired', 'cancelled'];

    private const TERMINAL = ['paid', 'failed', 'expired', 'cancelled'];

    private const QR_FAILURES = [
        'CancelledByUser', 'NotConfirmedByUser', 'CancelledByExternalSource', 'ProcessingFailed',
        'Rejected', 'InsufficientFunds', 'InsufficientFundsError', 'Error',
        'IrisSrcBlockCode1', 'IrisSrcBlockCode3', 'IrisSrcBlockCode9',
        'IrisDestBlockCode3', 'IrisDestBlockCode5', 'IrisDestBlockCode7', 'IrisDestBlockCode10',
    ];

    public function __construct(private KaspiGateway $gateway) {}

    public function isConnected(): bool
    {
        return $this->connectionStatus() === 'active';
    }

    public function connectionStatus(): string
    {
        try {
            $this->gateway->checkConnection();
        } catch (KaspiException) {
            $state = app(ConnectionStore::class)->status()['state'];

            return $state === 'active' ? 'unavailable' : $state;
        }

        return 'active';
    }

    public function createQr(string $reference, string|int $amount): Operation
    {
        return $this->create($reference, Amount::normalize($amount), 'qr');
    }

    public function createInvoice(string $reference, string|int $amount, string $phone, string $comment = ''): Operation
    {
        if (!preg_match('//u', $comment)) {
            throw new InvalidArgumentException('Invoice comment must be valid UTF-8.');
        }

        return $this->create($reference, Amount::normalize($amount), 'invoice', Protocol::phone($phone), $comment);
    }

    public function find(string $reference): ?Operation
    {
        $operation = Operation::where('reference', $reference)->first();

        return $operation?->reference === $reference ? $operation : null;
    }

    /** Local journal only; payment credentials and customer details are never selected. */
    public function history(?string $search = null, ?string $status = null, int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        if ($status !== null && !in_array($status, self::HISTORY_STATUSES, true)) {
            throw new InvalidArgumentException('Unsupported payment history status.');
        }

        $query = Operation::query()->select([
            'id', 'reference', 'type', 'amount', 'currency', 'operation_id', 'status',
            'bank_status', 'refund_status', 'cancel_status', 'receipt_url', 'created_at', 'updated_at', 'write_action',
        ])->withSum(['refunds as refunded_minor' => fn ($query) => $query->where('status', 'refunded')], 'amount_minor')
            ->withExists(['refunds as refund_pending' => fn ($query) => $query->where('status', 'review')]);
        if ($status !== null && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($search !== null && $search !== '') {
            $prefix = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($query) use ($prefix): void {
                $query->whereRaw("reference LIKE ? ESCAPE '!'", [$prefix])
                    ->orWhereRaw("operation_id LIKE ? ESCAPE '!'", [$prefix]);
            });
        }

        $perPage = max(1, min(100, $perPage));
        $page = max(1, min($page ?? Paginator::resolveCurrentPage(), intdiv(PHP_INT_MAX, $perPage)));

        return $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(function (Operation $operation): Operation {
                $operation->receipt_url = $this->url($operation->receipt_url, receipt: true);

                return $operation->makeHidden(['write_action', 'refunded_minor', 'refund_pending']);
            });
    }

    private function create(string $reference, string $amount, string $type, ?string $phone = null, string $comment = ''): Operation
    {
        if (strlen($reference) > 191 || !preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $reference)) {
            throw new InvalidArgumentException('Reference must contain 1–191 bytes of valid UTF-8 without control characters.');
        }
        $this->assertDurableWrite();
        $values = compact('reference', 'amount', 'type', 'phone', 'comment');
        try {
            // The reservation is durable before any request. A process crash requires review.
            $operation = Operation::create($values + ['status' => 'review', 'write_action' => 'create']);
        } catch (UniqueConstraintViolationException) {
            $operation = $this->find($reference);
            if (!$operation) {
                throw new LogicException('Reference conflicts with an existing payment.');
            }
            foreach ($values as $key => $value) {
                if ($operation->$key !== $value) {
                    throw new LogicException('Reference already belongs to different payment parameters.');
                }
            }
            return $operation;
        }
        try {
            $result = $type === 'qr'
                ? $this->gateway->createQr($amount)
                : $this->gateway->createInvoice($amount, $phone, $comment);
            $data = is_array($result['Data'] ?? null) ? $result['Data'] : [];
            $outcome = $this->bankOutcome($result);
            if ($outcome === 'refused' && !isset($data['QrOperationId'])) {
                return $this->change($operation->id, [
                    'status' => 'failed',
                    'write_action' => null,
                    'last_error' => KaspiException::INVALID_RESPONSE,
                ], 'create');
            }
            $id = Protocol::operationId($data['QrOperationId'] ?? null);
            if ($id === null || (array_key_exists('StatusCode', $result) && $outcome !== 'success')
                || ($data['Currency'] ?? 'KZT') !== 'KZT' || !$this->matchesRequestedAmount($data, $amount)) {
                return $this->change($operation->id, ['last_error' => KaspiException::INVALID_RESPONSE], 'create');
            }
            $token = $this->url($data['QrToken'] ?? null);
            $ready = $type === 'invoice' || $token !== null;
            $changes = [
                'operation_id' => $id,
                'write_action' => null,
                'status' => $ready ? 'pending' : 'review',
                'last_error' => $ready ? null : KaspiException::INVALID_RESPONSE,
                'next_poll_at' => now()->addSeconds($this->interval()),
                'bank_status' => $type === 'qr' ? 'QrTokenCreated' : 'RemotePaymentCreated',
                'receipt_url' => $this->url($data['ReceiptUrl'] ?? null, receipt: true),
                'qr_url' => $token,
                'payment_url' => $token !== null && str_starts_with($token, 'https://qr.kaspi.kz/')
                    ? 'https://pay.kaspi.kz/pay/'.substr($token, strlen('https://qr.kaspi.kz/')) : $token,
            ];
            if (isset($data['ExpireDate']) && is_string($data['ExpireDate'])) {
                try {
                    $changes['expires_at'] = \Illuminate\Support\Carbon::parse($data['ExpireDate']);
                } catch (Throwable) {
                    // Some responses omit a usable expiry. The bank status remains authoritative.
                }
            }
            return $this->change($operation->id, $changes, 'create');
        } catch (KaspiException $exception) {
            return $this->writeFailure($operation, $exception, 'create');
        } catch (UniqueConstraintViolationException) {
            return $this->change($operation->id, ['last_error' => KaspiException::INVALID_RESPONSE], 'create');
        }
    }

    public function refresh(string $reference): Operation
    {
        $operation = $this->required($reference);
        if (!$operation->operation_id) {
            return $operation;
        }
        try {
            $result = $this->gateway->status($operation->type, $operation->operation_id);
        } catch (KaspiException $exception) {
            return $this->pollFailure($operation, $exception->reason);
        }

        $data = $this->statusData($result, $operation->operation_id);

        return $data === null ? $this->pollFailure($operation, KaspiException::INVALID_RESPONSE) : $this->applyStatus($operation, $data);
    }

    private function applyStatus(Operation $operation, array $data): Operation
    {
        $status = $this->mapStatus($operation->type, $data['Status']);
        if ($status === 'paid' && !$this->matchesRequestedAmount($data, $operation->amount)) {
            return $this->pollFailure($operation, 'amount_mismatch');
        }

        $changes = [
            'status' => $status,
            'bank_status' => $data['Status'],
            'poll_failures' => 0,
            'last_error' => null,
            'next_poll_at' => now()->addSeconds($this->interval()),
        ];
        $receipt = $this->url($data['ReceiptUrl'] ?? null, receipt: true);
        if ($receipt !== null) {
            $changes['receipt_url'] = $receipt;
        }

        return $this->change($operation->id, $changes);
    }

    /** Explicit operator recovery; no bank writes and no reference guessing. */
    public function reconcile(string $reference, string $operationId): Operation
    {
        $operation = $this->required($reference);
        if (Protocol::operationId($operationId) === null) {
            throw new InvalidArgumentException('Invalid bank operation ID.');
        }
        if ($operation->operation_id !== null) {
            if ($operation->operation_id !== $operationId) {
                throw new LogicException('A bound operation ID cannot be replaced.');
            }
            return $this->refresh($reference);
        }
        if ($operation->status !== 'review' || $operation->write_action !== 'create') {
            throw new LogicException('Only an interrupted creation can be bound to a bank ID.');
        }
        if ($operation->last_error === null && $operation->updated_at->gt(now()->subSeconds((int) config('kaspi-pay.http.timeout', 15) + 5))) {
            throw new LogicException('Creation may still be running. Recheck after the request timeout.');
        }
        $result = $this->gateway->status($operation->type, $operationId);
        $data = $this->statusData($result, $operationId);
        if ($data === null || Amount::fromBank($data['Amount'] ?? null) !== $operation->amount) {
            throw new LogicException('Bank status must contain a matching exact amount and a status.');
        }
        // An ID can belong to only one local attempt, even during concurrent recovery.
        try {
            $updated = Operation::whereKey($operation->id)->where('version', $operation->version)->whereNull('operation_id')
                ->update(['operation_id' => $operationId, 'write_action' => null, 'version' => DB::raw('version + 1')]);
        } catch (UniqueConstraintViolationException) {
            throw new LogicException('Bank operation ID is already bound.');
        }

        $operation->refresh();

        return $updated ? $this->applyStatus($operation, $data) : $operation;
    }

    public function cancelInvoice(string $reference): Operation
    {
        $operation = $this->required($reference);
        if ($operation->type !== 'invoice') {
            throw new LogicException('Only remote invoices can be cancelled.');
        }
        if ($operation->cancel_status !== null) {
            return $operation;
        }
        if (!$operation->operation_id || $operation->status !== 'pending' || $operation->write_action !== null) {
            throw new LogicException('Invoice must be pending and have a bank operation ID.');
        }
        $this->assertDurableWrite();
        if (!$this->claimWrite($operation, 'cancel', 'cancel_status')) {
            return $this->required($reference);
        }
        try {
            $result = $this->gateway->cancelInvoice($operation->operation_id);
            $outcome = $this->bankOutcome($result);
            if ($outcome !== 'success') {
                return $this->change($operation->id, ['cancel_status' => $outcome === 'refused' ? 'failed' : 'review',
                    'write_action' => $outcome === 'refused' ? null : 'cancel', 'last_error' => KaspiException::INVALID_RESPONSE], 'cancel');
            }
            // Even successful cancellation requests are confirmed via remote/details.
            return $this->refresh($reference);
        } catch (KaspiException $exception) {
            return $this->writeFailure($operation, $exception, 'cancel');
        }
    }

    public function refund(string $reference, string|int $amount, string $refundReference): Refund
    {
        try {
            $amount = Amount::normalize($amount);
        } catch (InvalidArgumentException) {
            throw new RefundException(RefundException::INVALID_AMOUNT);
        }
        $amountMinor = Amount::toMinor($amount);
        if (strlen($refundReference) > 191 || !preg_match('/\A[^\x00-\x1F\x7F]+\z/u', $refundReference)) {
            throw new RefundException(RefundException::REFERENCE_CONFLICT);
        }
        $operation = $this->required($reference);
        if ($existing = $this->existingRefund($operation->id, $refundReference, $amount)) {
            return $existing;
        }
        $this->assertDurableWrite();
        try {
            [$refund, $send, $bankOperationId] = DB::transaction(function () use ($operation, $amount, $amountMinor, $refundReference): array {
                $operation = Operation::whereKey($operation->id)->lockForUpdate()->firstOrFail();
                if ($existing = $this->existingRefund($operation->id, $refundReference, $amount)) {
                    return [$existing, false, null];
                }
                if (!$operation->canRefund()) {
                    throw new RefundException(RefundException::UNAVAILABLE);
                }
                if ($amountMinor > Amount::toMinor($operation->remainingRefundAmount())) {
                    throw new RefundException(RefundException::EXCEEDS_REMAINING);
                }
                $claimed = Operation::whereKey($operation->id)->where('version', $operation->version)->whereNull('write_action')
                    ->update(['refund_status' => 'review', 'write_action' => 'refund',
                        'version' => DB::raw('version + 1'), 'updated_at' => now()]);
                if ($claimed !== 1) {
                    throw new RefundException(RefundException::UNAVAILABLE);
                }
                $refund = Refund::create(['operation_id' => $operation->id, 'reference' => $refundReference,
                    'amount_minor' => $amountMinor, 'status' => 'review']);

                return [$refund, true, $operation->operation_id];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // A database collation can also consider distinct reference bytes equal.
            return $this->existingRefund($operation->id, $refundReference, $amount)
                ?? throw new RefundException(RefundException::REFERENCE_CONFLICT);
        }
        if (!$send) {
            return $refund;
        }
        try {
            $result = $this->gateway->refund($bankOperationId, $refund->amount);
            $outcome = $this->bankOutcome($result);

            return $this->finishRefund($refund, match ($outcome) {
                'success' => 'refunded', 'refused' => 'failed', default => 'review',
            }, $outcome === 'success' ? null : KaspiException::INVALID_RESPONSE);
        } catch (KaspiException $exception) {
            return $this->finishRefund($refund,
                $exception->reason === KaspiException::NOT_CONNECTED ? 'failed' : 'review', $exception->reason);
        }
    }

    private function existingRefund(int $operationId, string $reference, string $amount): ?Refund
    {
        $refund = Refund::where('operation_id', $operationId)->where('reference', $reference)->first();
        if ($refund !== null && ($refund->reference !== $reference || $refund->amount !== $amount)) {
            throw new RefundException(RefundException::REFERENCE_CONFLICT);
        }

        return $refund;
    }

    private function finishRefund(Refund $refund, string $status, ?string $error): Refund
    {
        return DB::transaction(function () use ($refund, $status, $error): Refund {
            $operation = Operation::whereKey($refund->operation_id)->lockForUpdate()->firstOrFail();
            $refund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'review' || $operation->write_action !== 'refund') {
                return $refund;
            }
            $refund->fill(['status' => $status, 'last_error' => $error])->save();
            $refunded = Amount::toMinor($operation->refundedAmount());
            $pending = $operation->refunds()->where('status', 'review')->exists();
            $aggregate = match (true) {
                $pending => 'review',
                $refunded >= Amount::toMinor($operation->amount) => 'refunded',
                $refunded > 0 => 'partial',
                default => 'failed',
            };
            $this->change($operation->id, ['refund_status' => $aggregate,
                'write_action' => $pending ? 'refund' : null, 'last_error' => $error], 'refund', $refund);

            return $refund;
        }, 3);
    }

    private function claimWrite(Operation $operation, string $action, string $field): bool
    {
        return Operation::whereKey($operation->id)->where('version', $operation->version)
            ->whereNull('write_action')->whereNull($field)
            ->update([$field => 'review', 'write_action' => $action, 'version' => DB::raw('version + 1'), 'updated_at' => now()]) === 1;
    }

    private function writeFailure(Operation $operation, KaspiException $exception, string $action): Operation
    {
        $changes = ['last_error' => $exception->reason];
        // NOT_CONNECTED is guaranteed by Gateway to occur before the HTTP request.
        if ($exception->reason === KaspiException::NOT_CONNECTED) {
            $changes['write_action'] = null;
            if ($action === 'create') {
                $changes['status'] = 'failed';
            } else {
                $changes[$action.'_status'] = null;
            }
        }
        return $this->change($operation->id, $changes, $action);
    }

    private function pollFailure(Operation $operation, string $reason): Operation
    {
        $failures = min($operation->poll_failures + 1, 16);
        return $this->change($operation->id, [
            'last_error' => $reason, 'poll_failures' => $failures,
            'next_poll_at' => now()->addSeconds(min(3600, $this->interval() * (2 ** min($failures, 10)))),
            'status' => 'review',
        ]);
    }

    private function change(int $id, array $changes, ?string $expectedAction = null, ?Refund $refund = null): Operation
    {
        return DB::transaction(function () use ($id, $changes, $expectedAction, $refund): Operation {
            $operation = Operation::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($expectedAction !== null && $operation->write_action !== $expectedAction) {
                return $operation;
            }
            $previous = $operation->status;
            $observed = $changes['status'] ?? null;
            if ($observed !== null && $observed !== $previous && in_array($previous, self::TERMINAL, true)
                && ($previous === 'paid' || $observed !== 'paid')) {
                unset($changes['status'], $changes['bank_status'], $changes['receipt_url']);
            } elseif ($observed === 'cancelled') {
                $changes['cancel_status'] = 'cancelled';
                $changes['write_action'] = null;
            } elseif ($observed !== null && in_array($observed, self::TERMINAL, true) && $operation->write_action === 'cancel') {
                // A terminal invoice status resolves an in-flight cancellation.
                $changes['cancel_status'] = 'failed';
                $changes['write_action'] = null;
            }
            $before = [$operation->status, $operation->refund_status, $operation->cancel_status];
            $operation->fill($changes);
            ++$operation->version;
            $operation->save();
            $after = [$operation->status, $operation->refund_status, $operation->cancel_status];
            if (($before !== $after || $refund !== null) && ($operation->status !== 'review' || $operation->refund_status === 'refunded')) {
                $id = (string) Str::uuid();
                $payload = ['reference' => $operation->reference, 'previousStatus' => $previous, 'status' => $operation->status,
                    'refundStatus' => $operation->refund_status, 'cancelStatus' => $operation->cancel_status, 'version' => $operation->version];
                if ($refund !== null) {
                    $payload['refund'] = ['id' => $refund->id, 'reference' => $refund->reference, 'amount' => $refund->amount, 'status' => $refund->status];
                }
                DB::table('kaspi_pay_events')->insert(['id' => $id, 'operation_id' => $operation->id,
                    'version' => $operation->version, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'available_at' => now()]);
                DB::afterCommit(fn () => $this->deliverEvents());
            }
            return $operation;
        });
    }

    /** Durable at-least-once dispatch; failed/interrupted listeners retry after a lease. */
    public function deliverEvents(int $limit = 20): int
    {
        $events = DB::table('kaspi_pay_events')->whereNull('delivered_at')->where('available_at', '<=', now())
            ->orderBy('available_at')->orderBy('operation_id')->orderBy('version')->limit($limit)->get();
        $delivered = 0;
        foreach ($events as $event) {
            $lease = now()->addMinutes(5);
            $claimed = DB::table('kaspi_pay_events')->where('id', $event->id)->whereNull('delivered_at')
                ->where('available_at', $event->available_at)->update(['available_at' => $lease]);
            if (!$claimed) {
                continue;
            }
            try {
                $data = json_decode($event->payload, true, 512, JSON_THROW_ON_ERROR);
                event(new PaymentStatusChanged($event->id, ...$data));
                DB::table('kaspi_pay_events')->where('id', $event->id)->update(['delivered_at' => now()]);
                ++$delivered;
            } catch (Throwable $exception) {
                Log::warning('Kaspi Pay could not deliver a payment event.', [
                    'event_id' => $event->id,
                    'exception_type' => $exception::class,
                ]);
            }
        }
        return $delivered;
    }

    private function required(string $reference): Operation
    {
        return $this->find($reference) ?? throw (new ModelNotFoundException)->setModel(Operation::class);
    }

    private function statusData(array $result, string $operationId): ?array
    {
        $data = $result['Data'] ?? null;
        if ((array_key_exists('StatusCode', $result) && $this->bankOutcome($result) !== 'success')
            || !is_array($data) || !is_string($data['Status'] ?? null)
            || !preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $data['Status'])
            || ($data['Currency'] ?? 'KZT') !== 'KZT') {
            return null;
        }
        foreach (['QrOperationId', 'OperationId'] as $key) {
            if (isset($data[$key]) && Protocol::operationId($data[$key]) !== $operationId) {
                return null;
            }
        }

        return $data;
    }

    private function matchesRequestedAmount(array $data, string $amount): bool
    {
        // A missing or zero status amount can use the amount bound to this operation when it was created or reconciled.
        return !isset($data['Amount']) || in_array(Amount::fromBank($data['Amount']), ['0.00', $amount], true);
    }

    private function mapStatus(string $type, string $status): string
    {
        return match (true) {
            $status === 'Processed' => 'paid',
            $status === 'Expired', $type === 'qr' && $status === 'QrTokenDiscarded' => 'expired',
            $type === 'invoice' && $status === 'RemotePaymentCanceled' => 'cancelled',
            $type === 'invoice' && $status === 'RemotePaymentRejected',
            $type === 'qr' && in_array($status, self::QR_FAILURES, true) => 'failed',
            in_array($status, ['QrTokenCreated', 'Wait', 'RemotePaymentCreated', 'Processing', 'WaitForPayment', 'PaymentInProgress'], true) => 'pending',
            default => 'review',
        };
    }

    private function bankOutcome(array $result): string
    {
        $code = $result['StatusCode'] ?? null;
        if ($code === 0 || $code === '0') {
            return 'success';
        }
        if ((is_int($code) || is_string($code)) && preg_match('/\A-?[1-9][0-9]*\z/', (string) $code)) {
            return 'refused';
        }
        return 'unknown';
    }

    private function assertDurableWrite(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Bank writes must be called outside a database transaction so reservations commit before HTTP.');
        }
    }

    private function interval(): int
    {
        return max(1, (int) config('kaspi-pay.poll.interval', 5));
    }

    private function url(mixed $value, bool $receipt = false): ?string
    {
        if (!is_string($value) || strlen($value) > 4096 || preg_match('/[\x00-\x20\x7F\\\\]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $allowed = $receipt
            ? $host === 'kaspi.kz' || str_ends_with($host, '.kaspi.kz')
            : in_array($host, ['qr.kaspi.kz', 'pay.kaspi.kz'], true);

        return $allowed ? $value : null;
    }
}
