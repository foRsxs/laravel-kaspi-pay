<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Forsxs\KaspiPay\Payments\Refund;
use Forsxs\KaspiPay\Payments\RefundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class PartialRefundTest extends TestCase
{
    public function test_confirmed_partials_sum_exactly_and_full_balance_blocks_more(): void
    {
        $operation = $this->operation(['amount' => '1.01']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '0.51')->andReturn(['StatusCode' => 0]);
        $gateway->shouldReceive('refund')->once()->with('123', '0.50')->andReturn(['StatusCode' => '0']);
        $payments = new Payments($gateway);

        $first = $payments->refund('payment', '0.505', 'first');
        $this->assertInstanceOf(Refund::class, $first);
        $this->assertSame('0.51', $first->amount);
        $this->assertSame(51, $first->amount_minor);
        $this->assertSame('refunded', $first->status);
        $operation->refresh();
        $this->assertSame('0.51', $operation->refundedAmount());
        $this->assertSame('0.50', $operation->remainingRefundAmount());
        $this->assertSame('partial', $operation->refund_status);
        $this->assertSame('paid', $operation->status);
        $this->assertTrue($operation->canRefund());

        $payments->refund('payment', '0.50', 'second');
        $operation->refresh();
        $this->assertSame('1.01', $operation->refundedAmount());
        $this->assertSame('0.00', $operation->remainingRefundAmount());
        $this->assertSame('refunded', $operation->refund_status);
        $this->assertFalse($operation->canRefund());
        $this->expectRefundError(RefundException::UNAVAILABLE, fn () => $payments->refund('payment', '0.01', 'third'));
    }

    public function test_large_partial_totals_remain_exact_without_floats(): void
    {
        $operation = $this->operation(['amount' => '999999999999.99']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '499999999999.99')->andReturn(['StatusCode' => 0]);
        $gateway->shouldReceive('refund')->once()->with('123', '500000000000.00')->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        $payments->refund('payment', '499999999999.99', 'large-first');
        $this->assertSame('500000000000.00', $operation->remainingRefundAmount());
        $payments->refund('payment', '500000000000.00', 'large-second');
        $this->assertSame('999999999999.99', $operation->refundedAmount());
        $this->assertSame('0.00', $operation->remainingRefundAmount());
    }

    public function test_refund_serialization_has_one_decimal_amount_derived_from_minor_units(): void
    {
        $operation = $this->operation();
        $refund = Refund::create(['operation_id' => $operation->id, 'reference' => 'serialization',
            'amount_minor' => 2001, 'status' => 'refunded']);
        $serialized = $refund->toArray();
        $this->assertSame('20.01', $serialized['amount']);
        $this->assertArrayNotHasKey('amount_minor', $serialized);
        $this->assertArrayNotHasKey('amount', $refund->getAttributes());
    }

    public function test_same_request_replays_without_http_and_changed_amount_conflicts(): void
    {
        $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '20.01')->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        $first = $payments->refund('payment', '20.005', 'same-request');
        $this->assertSame($first->id, $payments->refund('payment', '20.01', 'same-request')->id);
        $this->expectRefundError(RefundException::REFERENCE_CONFLICT,
            fn () => $payments->refund('payment', '20.02', 'same-request'));
        $this->assertSame(1, Refund::count());
    }

    public function test_same_key_is_scoped_to_payment(): void
    {
        $this->operation();
        $this->operation(['reference' => 'another-payment', 'operation_id' => '456']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '10.00')->andReturn(['StatusCode' => 0]);
        $gateway->shouldReceive('refund')->once()->with('456', '10.00')->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        $this->assertNotSame($payments->refund('payment', 10, 'same-key')->id,
            $payments->refund('another-payment', 10, 'same-key')->id);
    }

    public function test_unknown_response_blocks_new_attempt_and_replays_old_attempt(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $payments = new Payments($gateway);
        $refund = $payments->refund('payment', 20, 'uncertain');
        $this->assertSame('review', $refund->status);
        $this->assertSame(KaspiException::UNAVAILABLE, $refund->last_error);
        $this->assertSame($refund->id, $payments->refund('payment', '20.00', 'uncertain')->id);
        $this->assertFalse($operation->fresh()->canRefund());
        $this->expectRefundError(RefundException::UNAVAILABLE, fn () => $payments->refund('payment', 10, 'new-request'));
        $this->assertSame('0.00', $operation->refundedAmount());
    }

    public function test_definite_refusal_releases_balance_but_requires_new_request_key(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '20.00')->andReturn(['StatusCode' => 123]);
        $gateway->shouldReceive('refund')->once()->with('123', '30.00')->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        $failed = $payments->refund('payment', 20, 'refused');
        $this->assertSame('failed', $failed->status);
        $this->assertSame($failed->id, $payments->refund('payment', 20, 'refused')->id);
        $this->assertTrue($operation->fresh()->canRefund());
        $this->assertSame('100.00', $operation->remainingRefundAmount());
        $this->assertSame('refunded', $payments->refund('payment', 30, 'intentional-new-request')->status);
        $this->assertSame('30.00', $operation->refundedAmount());
    }

    public function test_disconnected_before_http_is_definite_failure_and_allows_new_intent(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andThrow(new KaspiException(KaspiException::NOT_CONNECTED));
        $payments = new Payments($gateway);
        $refund = $payments->refund('payment', 10, 'not-connected');
        $this->assertSame('failed', $refund->status);
        $this->assertSame(KaspiException::NOT_CONNECTED, $refund->last_error);
        $this->assertTrue($operation->fresh()->canRefund());
        $this->assertSame($refund->id, $payments->refund('payment', 10, 'not-connected')->id);
    }

    public function test_reservation_is_committed_before_http_and_reentrant_write_is_blocked(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $payments = new Payments($gateway);
        $gateway->shouldReceive('refund')->once()->andReturnUsing(function () use ($payments, $operation): array {
            $this->assertSame(0, DB::transactionLevel());
            $attempt = Refund::firstOrFail();
            $this->assertSame('review', $attempt->status);
            $this->assertSame('20.00', $attempt->amount);
            $this->assertSame('refund', $operation->fresh()->write_action);
            $this->assertSame($attempt->id, $payments->refund('payment', 20, 'first')->id);
            $this->expectRefundError(RefundException::UNAVAILABLE,
                fn () => $payments->refund('payment', 10, 'concurrent-request'));

            return ['StatusCode' => 0];
        });
        $this->assertSame('refunded', $payments->refund('payment', 20, 'first')->status);
        $this->assertSame(1, Refund::count());
    }

    public function test_unexpected_process_failure_leaves_durable_review_without_repeat(): void
    {
        $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andThrow(new RuntimeException('Process stopped'));
        $payments = new Payments($gateway);
        try {
            $payments->refund('payment', 20, 'crash');
            $this->fail('Expected the process failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Process stopped', $exception->getMessage());
        }
        $this->assertSame('review', $payments->refund('payment', 20, 'crash')->status);
        $this->expectRefundError(RefundException::UNAVAILABLE, fn () => $payments->refund('payment', 10, 'new-request'));
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_amount_is_rejected_before_reservation(string|int $amount): void
    {
        $this->operation();
        $payments = new Payments(Mockery::mock(KaspiGateway::class));
        $this->expectRefundError(RefundException::INVALID_AMOUNT, fn () => $payments->refund('payment', $amount, 'invalid'));
        $this->assertSame(0, Refund::count());
    }

    public static function invalidAmounts(): array
    {
        return [[0], [-1], ['0.004'], ['1e2'], ['NaN'], ['1000000000000'], ['-0.50']];
    }

    public function test_excess_is_rejected_after_half_up_rounding_without_reservation(): void
    {
        $this->operation(['amount' => '10.00']);
        $payments = new Payments(Mockery::mock(KaspiGateway::class));
        $this->expectRefundError(RefundException::EXCEEDS_REMAINING, fn () => $payments->refund('payment', '10.005', 'excess'));
        $this->assertSame(0, Refund::count());
    }

    public function test_refunds_are_unavailable_for_unpaid_or_unidentified_payments(): void
    {
        $this->operation(['status' => 'pending']);
        $this->operation(['reference' => 'unidentified', 'operation_id' => null]);
        $payments = new Payments(Mockery::mock(KaspiGateway::class));
        $this->expectRefundError(RefundException::UNAVAILABLE, fn () => $payments->refund('payment', 1, 'unpaid'));
        $this->expectRefundError(RefundException::UNAVAILABLE, fn () => $payments->refund('unidentified', 1, 'no-id'));
    }

    public function test_write_in_an_outer_transaction_is_rejected_before_reservation(): void
    {
        $this->operation();
        DB::beginTransaction();
        try {
            (new Payments(Mockery::mock(KaspiGateway::class)))->refund('payment', 10, 'outer-transaction');
            $this->fail('Expected outer transaction rejection.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('outside a database transaction', $exception->getMessage());
            $this->assertSame(0, Refund::count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_refund_event_snapshot_is_committed_with_attempt_and_legacy_payload_still_delivers(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andReturn(['StatusCode' => 0]);
        $received = [];
        Event::listen(PaymentStatusChanged::class, function (PaymentStatusChanged $event) use (&$received): void {
            $this->assertSame(0, DB::transactionLevel());
            if ($event->refund !== null) {
                $this->assertSame('refunded', Refund::findOrFail($event->refund['id'])->status);
            }
            $received[] = $event;
        });
        $payments = new Payments($gateway);
        $refund = $payments->refund('payment', 20, 'event-attempt');
        $this->assertSame(['id' => $refund->id, 'reference' => 'event-attempt', 'amount' => '20.00', 'status' => 'refunded'], $received[0]->refund);
        $this->assertSame('partial', $received[0]->refundStatus);
        DB::table('kaspi_pay_events')->insert(['id' => (string) \Illuminate\Support\Str::uuid(),
            'operation_id' => $operation->id, 'version' => 100, 'available_at' => now(),
            'payload' => json_encode(['reference' => 'payment', 'previousStatus' => 'pending', 'status' => 'paid',
                'refundStatus' => null, 'cancelStatus' => null, 'version' => 100], JSON_THROW_ON_ERROR)]);
        $this->assertSame(1, $payments->deliverEvents());
        $this->assertNull($received[1]->refund);
    }

    public function test_failure_to_persist_outbox_rolls_back_confirmation_and_blocks_replay(): void
    {
        $operation = $this->operation();
        DB::unprepared("CREATE TRIGGER reject_payment_event BEFORE INSERT ON kaspi_pay_events BEGIN SELECT RAISE(ABORT, 'event insert failed'); END");
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        try {
            $payments->refund('payment', 20, 'outbox-failure');
            $this->fail('Expected persistence failure.');
        } catch (QueryException) {
            $this->assertSame('review', Refund::firstOrFail()->status);
        }
        $this->assertSame('refund', $operation->fresh()->write_action);
        $this->assertSame('review', $payments->refund('payment', 20, 'outbox-failure')->status);
        $this->assertSame('0.00', $operation->refundedAmount());
    }

    public function test_upgrade_backfills_old_full_refunds_failures_and_uncertain_writes(): void
    {
        $migration = require __DIR__.'/../database/migrations/2026_12_02_000000_create_kaspi_pay_refunds_table.php';
        $migration->down();
        $confirmed = $this->operation(['refund_status' => 'refunded']);
        $uncertain = $this->operation(['reference' => 'unknown', 'operation_id' => '456', 'refund_status' => 'review']);
        $interrupted = $this->operation(['reference' => 'interrupted', 'operation_id' => '789', 'write_action' => 'refund']);
        $failed = $this->operation(['reference' => 'failed', 'operation_id' => '999', 'refund_status' => 'failed']);
        $integer = $this->operation(['reference' => 'integer', 'operation_id' => '1000', 'amount' => '20', 'refund_status' => 'refunded']);
        $migration->up();

        $this->assertSame(5, Refund::count());
        $this->assertSame('20.00', $integer->refunds()->firstOrFail()->amount);
        $this->assertSame('0.00', $integer->fresh()->remainingRefundAmount());
        $this->assertSame('100.00', $confirmed->refundedAmount());
        $this->assertSame('0.00', $confirmed->remainingRefundAmount());
        $this->assertFalse($confirmed->canRefund());
        $this->assertFalse($uncertain->canRefund());
        $this->assertFalse($interrupted->canRefund());
        $this->assertTrue($failed->canRefund());
        $this->assertSame('review', $interrupted->refunds()->firstOrFail()->status);
    }

    public function test_rollback_blocks_legacy_full_refund_after_confirmed_partial(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->andReturn(['StatusCode' => 0]);
        (new Payments($gateway))->refund('payment', 20, 'partial');
        $migration = require __DIR__.'/../database/migrations/2026_12_02_000000_create_kaspi_pay_refunds_table.php';
        $migration->down();
        $this->assertSame('review', $operation->fresh()->refund_status);
        $this->assertSame('refund', $operation->fresh()->write_action);
    }

    private function operation(array $attributes = []): Operation
    {
        return Operation::create($attributes + ['reference' => 'payment', 'type' => 'qr', 'amount' => '100.00',
            'currency' => 'KZT', 'operation_id' => '123', 'status' => 'paid']);
    }

    private function expectRefundError(string $reason, callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected refund error '.$reason);
        } catch (RefundException $exception) {
            $this->assertSame($reason, $exception->reason);
        }
    }
}
