<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Http;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Bank\Protocol;
use Forsxs\KaspiPay\Connections\ConnectionException;
use Forsxs\KaspiPay\Connections\ConnectionSetup;
use Forsxs\KaspiPay\Connections\ConnectionSetupException;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Forsxs\KaspiPay\Payments\RefundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class DashboardController
{
    private const ROUTE = 'kaspi-pay.dashboard';
    private const ATTEMPT = 'kaspi-pay.dashboard_attempt';

    public function show(Request $request, ConnectionStore $connections, ConnectionSetup $setup): Response
    {
        $attempt = $request->session()->get(self::ATTEMPT);
        $awaitingCode = is_string($attempt) && $setup->isPending($attempt, $this->owner($request));
        if (is_string($attempt) && ! $awaitingCode) {
            $request->session()->forget(self::ATTEMPT);
            if (! $request->session()->has('kaspi-pay.error')) {
                $request->session()->now('kaspi-pay.error', 'expired');
            }
        }

        $connection = $connections->status();

        return $this->page('dashboard', [
            'connection' => $connection,
            'poll' => [
                'enabled' => (bool) config('kaspi-pay.poll.enabled'),
                'interval' => max(1, (int) config('kaspi-pay.poll.interval', 5)),
                'last_completed_at' => $connection['last_poll_completed_at'],
            ],
            'awaitingCode' => $awaitingCode,
            'editing' => $request->boolean('connect') || (is_string($attempt) && ! $awaitingCode),
        ]);
    }

    public function start(Request $request, ConnectionSetup $setup): RedirectResponse
    {
        $phone = $request->input('phone');
        if (! is_string($phone) || strlen($phone) > 32) {
            return $this->invalidPhone();
        }
        try {
            $phone = Protocol::phone($phone);
        } catch (InvalidArgumentException) {
            return $this->invalidPhone();
        }

        try {
            $attempt = $setup->begin($phone, $this->owner($request));
        } catch (ConnectionSetupException $exception) {
            return $this->failure($this->setupError($exception), editing: true);
        } catch (KaspiException $exception) {
            return $this->failure($this->bankError($exception), editing: true);
        } catch (ConnectionException) {
            return $this->failure('connection_failed', editing: true);
        }

        $request->session()->put(self::ATTEMPT, $attempt);

        return redirect()->route(self::ROUTE)->with('kaspi-pay.notice', 'sms_sent');
    }

    public function confirm(Request $request, ConnectionSetup $setup): RedirectResponse
    {
        $attempt = $request->session()->get(self::ATTEMPT);
        if (! is_string($attempt)) {
            return $this->failure('expired', editing: true);
        }
        $code = $request->input('code');
        if (! is_string($code) || ! Protocol::validSmsCode($code)) {
            return $this->failure('invalid_code');
        }

        try {
            $setup->confirm($attempt, $this->owner($request), $code);
        } catch (ConnectionSetupException $exception) {
            return $this->failure($this->setupError($exception), editing: true);
        } catch (KaspiException $exception) {
            return $exception->reason === KaspiException::AUTH_REJECTED
                ? $this->failure('invalid_code')
                : $this->failure($this->bankError($exception), editing: true);
        } catch (ConnectionException $exception) {
            return $this->failure(
                $exception->getCode() === ConnectionException::ACCOUNT_MISMATCH ? 'account_mismatch' : 'connection_failed',
                editing: true,
            );
        }

        $request->session()->forget(self::ATTEMPT);

        return redirect()->route(self::ROUTE)->with('kaspi-pay.notice', 'connected');
    }

    public function cancel(Request $request, ConnectionSetup $setup): RedirectResponse
    {
        $attempt = $request->session()->get(self::ATTEMPT);
        if (is_string($attempt)) {
            try {
                $setup->cancel($attempt, $this->owner($request));
            } catch (ConnectionSetupException $exception) {
                return $this->failure($this->setupError($exception));
            }
        }
        $request->session()->forget(self::ATTEMPT);

        return redirect()->route(self::ROUTE, $request->boolean('back') ? ['connect' => 1] : []);
    }

    public function check(KaspiGateway $gateway): RedirectResponse
    {
        try {
            $gateway->checkConnection();
        } catch (KaspiException $exception) {
            return $this->failure($this->bankError($exception));
        }

        return redirect()->route(self::ROUTE)->with('kaspi-pay.notice', 'verified');
    }

    public function history(Request $request, Payments $payments): Response
    {
        $search = $request->query('search', '');
        $search = is_string($search) && mb_check_encoding($search, 'UTF-8') ? mb_substr(trim($search), 0, 191) : '';
        $status = $request->query('status', 'all');
        $status = in_array($status, Payments::HISTORY_STATUSES, true) ? $status : 'all';
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $history = $payments->history($search, $status, page: $page);
        $history->appends(array_filter([
            'search' => $search !== '' ? $search : null,
            'status' => $status !== 'all' ? $status : null,
        ], static fn (?string $value): bool => $value !== null));

        return $this->page('history', [
            'payments' => $history,
            'statuses' => array_diff(Payments::HISTORY_STATUSES, ['all']),
            'search' => $search,
            'selectedStatus' => $status,
        ]);
    }

    public function confirmRefund(Operation $operation): Response|RedirectResponse
    {
        if (! $operation->canRefund()) {
            return $this->refundResult($operation);
        }

        return $this->page('refund', ['operation' => $operation, 'refundReference' => (string) Str::uuid()]);
    }

    public function refund(Request $request, Operation $operation, Payments $payments): RedirectResponse
    {
        $amount = $request->input('amount');
        $refundReference = $request->input('refund_reference');
        if (! is_string($amount) || strlen($amount) > 32) {
            return $this->refundValidationError($operation, 'refund_amount');
        }
        if (! is_string($refundReference) || ! Str::isUuid($refundReference)) {
            return $this->refundValidationError($operation, 'refund_reference_conflict', ['amount' => $amount]);
        }

        $input = ['amount' => $amount, 'refund_reference' => $refundReference];
        try {
            $refund = $payments->refund($operation->reference, str_replace(',', '.', trim($amount)), $refundReference);
        } catch (RefundException $exception) {
            return match ($exception->reason) {
                RefundException::INVALID_AMOUNT => $this->refundValidationError($operation, 'refund_amount', $input),
                RefundException::EXCEEDS_REMAINING => $this->refundValidationError($operation, 'refund_exceeds_remaining', $input),
                RefundException::REFERENCE_CONFLICT => $this->refundValidationError($operation, 'refund_reference_conflict', ['amount' => $amount]),
                default => $this->refundResult($operation->refresh()),
            };
        }

        return $this->refundResult($operation, $refund->last_error === KaspiException::NOT_CONNECTED ? 'not_connected' : $refund->status);
    }

    private function refundValidationError(Operation $operation, string $message, array $input = []): RedirectResponse
    {
        return redirect()->route(self::ROUTE.'.refund.confirm', $operation)
            ->withInput($input)->withErrors(['amount' => __('kaspi-pay::dashboard.validation.'.$message)]);
    }

    private function refundResult(Operation $operation, ?string $status = null): RedirectResponse
    {
        $status ??= $operation->refund_status === 'review' ? 'review' : 'unavailable';

        return redirect()->route(self::ROUTE.'.history', ['search' => $operation->operation_id ?? $operation->reference])
            ->with('kaspi-pay.refund_status', $status);
    }

    public function styles(): BinaryFileResponse
    {
        return response()->file(dirname(__DIR__, 2).'/resources/css/dashboard.css', [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function page(string $view, array $data): Response
    {
        return response()->view('kaspi-pay::'.$view, $data)->header('Cache-Control', 'private, no-store');
    }

    private function owner(Request $request): string
    {
        $user = $request->user();
        abort_if($user === null, 403);

        return hash('sha256', implode("\0", [$user::class, (string) $user->getAuthIdentifier(), $request->session()->getId()]));
    }

    private function invalidPhone(): RedirectResponse
    {
        return redirect()->route(self::ROUTE, ['connect' => 1])
            ->withErrors(['phone' => __('kaspi-pay::dashboard.error.invalid_phone')]);
    }

    private function failure(string $code, bool $editing = false): RedirectResponse
    {
        return redirect()->route(self::ROUTE, $editing ? ['connect' => 1] : [])
            ->with('kaspi-pay.error', $code);
    }

    private function setupError(ConnectionSetupException $exception): string
    {
        return match ($exception->reason) {
            ConnectionSetupException::BUSY => 'busy',
            ConnectionSetupException::EXPIRED => 'expired',
            default => 'connection_failed',
        };
    }

    private function bankError(KaspiException $exception): string
    {
        return match ($exception->reason) {
            KaspiException::UNAVAILABLE => 'unavailable',
            KaspiException::SESSION_EXPIRED => 'session_expired',
            KaspiException::NOT_CONNECTED => 'not_connected',
            default => 'connection_failed',
        };
    }
}
