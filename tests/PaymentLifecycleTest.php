<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Forsxs\KaspiPay\Payments\Amount;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Refund;
use Forsxs\KaspiPay\Payments\RefundException;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

class PaymentLifecycleTest extends TestCase
{
    public function test_decimal_rounding_is_exact_and_half_up(): void
    {
        $this->assertSame('1.01', Amount::normalize('1.005'));
        $this->assertSame('10.00', Amount::normalize('9.999'));
        $this->assertSame('123456789012.35', Amount::normalize('123456789012.345'));
    }

    public function test_reservation_exists_before_http_and_reference_is_idempotent(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('createQr')->once()->with('1.01')->andReturnUsing(function () {
            $this->assertSame('review', Operation::where('reference', 'order:1')->firstOrFail()->status);
            return ['StatusCode' => 0, 'Data' => ['QrOperationId' => '12345678901234567890', 'QrToken' => 'https://qr.kaspi.kz/abc']];
        });
        $payments = new Payments($gateway);
        $operation = $payments->createQr('order:1', '1.005');
        $this->assertSame('pending', $operation->status);
        $this->assertSame('12345678901234567890', $operation->operation_id);
        $this->assertSame('https://pay.kaspi.kz/pay/abc', $operation->payment_url);
        $this->assertSame($operation->id, $payments->createQr('order:1', '1.01')->id);
    }

    public function test_create_timeout_never_repeats_bank_write(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('createQr')->once()->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $payments = new Payments($gateway);
        $this->assertSame('review', $payments->createQr('timeout', 100)->status);
        $this->assertSame('create', $payments->createQr('timeout', 100)->write_action);
    }

    public function test_paid_is_monotonic_and_status_failures_are_review(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->with('qr', '123')->andReturn(
            ['Data' => ['Status' => 'Processed']], ['Data' => ['Status' => 'Rejected']]
        );
        $payments = new Payments($gateway);
        $this->assertSame('paid', $payments->refresh($operation->reference)->status);
        $this->assertSame('paid', $payments->refresh($operation->reference)->status);
    }

    public function test_transient_status_failure_is_not_final_and_can_recover(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->andThrow(new KaspiException(KaspiException::SESSION_EXPIRED));
        $payments = new Payments($gateway);
        $result = $payments->refresh($operation->reference);
        $this->assertSame('review', $result->status);
        $this->assertSame(1, $result->poll_failures);
        $this->assertTrue($result->next_poll_at->isFuture());
    }

    public function test_processed_status_requires_a_consistent_amount_currency_and_bank_id(): void
    {
        $operation = $this->operation(['amount' => '100.50']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->with('qr', '123')->andReturn(
            ['StatusCode' => 17, 'Data' => ['Status' => 'Processed', 'Amount' => 100.50]],
            ['Data' => ['Status' => 'Processed', 'Amount' => 99.99]],
            ['Data' => ['Status' => 'Processed', 'Amount' => '100.501']],
            ['Data' => ['Status' => 'Processed', 'Amount' => 100.50, 'Currency' => 'USD']],
            ['Data' => ['Status' => 'Processed', 'Amount' => 100.50, 'QrOperationId' => '456']],
            ['Data' => ['Status' => 'Processed', 'Amount' => 100.50, 'QrOperationId' => '123', 'Currency' => 'KZT']],
        );
        $payments = new Payments($gateway);
        Event::fake([PaymentStatusChanged::class]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertSame('review', $payments->refresh($operation->reference)->status);
        }
        Event::assertNotDispatched(PaymentStatusChanged::class);

        $this->assertSame('paid', $payments->refresh($operation->reference)->status);
        Event::assertDispatchedTimes(PaymentStatusChanged::class, 1);
    }

    public function test_terminal_status_survives_poll_failure_and_can_record_late_payment(): void
    {
        $operation = $this->operation(['status' => 'expired', 'bank_status' => 'Expired']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $gateway->shouldReceive('status')->once()->andReturn(['Data' => ['Status' => 'Processed', 'Amount' => 0]]);
        $payments = new Payments($gateway);

        $this->assertSame('expired', $payments->refresh($operation->reference)->status);
        $this->assertSame('paid', $payments->refresh($operation->reference)->status);
    }

    public function test_refund_timeout_blocks_duplicates_and_paid_remains_paid(): void
    {
        $operation = $this->operation(['status' => 'paid']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('123', '100.00')->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $payments = new Payments($gateway);
        $this->assertSame('review', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
        $this->assertSame('paid', $operation->fresh()->status);
    }

    public function test_cancel_requires_bank_confirmation_and_phone_is_hidden(): void
    {
        $operation = $this->operation(['type' => 'invoice', 'phone' => '7771234567']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('cancelInvoice')->once()->with('123')->andReturn(['StatusCode' => 0]);
        $gateway->shouldReceive('status')->once()->andReturn(['Data' => ['Status' => 'RemotePaymentCanceled']]);
        $result = (new Payments($gateway))->cancelInvoice($operation->reference);
        $this->assertSame('cancelled', $result->status);
        $this->assertSame('cancelled', $result->cancel_status);
        $this->assertArrayNotHasKey('phone', $result->toArray());
        $this->assertNotSame('7771234567', DB::table('kaspi_pay_operations')->where('id', $result->id)->value('phone'));
    }

    public function test_confirmed_payment_resolves_uncertain_cancellation_and_can_be_refunded(): void
    {
        $operation = $this->operation(['type' => 'invoice', 'cancel_status' => 'review', 'write_action' => 'cancel']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->andReturn(['Data' => ['Status' => 'Processed']]);
        $gateway->shouldReceive('refund')->once()->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);

        $paid = $payments->refresh($operation->reference);
        $this->assertSame('paid', $paid->status);
        $this->assertSame('failed', $paid->cancel_status);
        $this->assertNull($paid->write_action);
        $this->assertSame('refunded', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
    }

    public function test_untrusted_urls_are_discarded(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('createQr')->andReturn(['StatusCode' => 0, 'Data' => ['QrOperationId' => 1,
            'QrToken' => 'https://qr.kaspi.kz.evil.test/pay', 'ReceiptUrl' => 'javascript:alert(1)']]);
        $operation = (new Payments($gateway))->createQr('url', 100);
        $this->assertNull($operation->payment_url);
        $this->assertNull($operation->receipt_url);
    }

    public function test_failed_event_listener_is_durably_retried(): void
    {
        $operation = $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->andReturn(['Data' => ['Status' => 'Processed']]);
        $payments = new Payments($gateway);
        $calls = 0;
        Event::listen(PaymentStatusChanged::class, function ($event) use (&$calls) {
            ++$calls;
            if ($calls === 1) { throw new \RuntimeException('listener failed'); }
            $this->assertSame('paid', $event->status);
            $this->assertSame('paid', Operation::where('reference', $event->reference)->firstOrFail()->status);
        });
        $payments->refresh($operation->reference);
        $this->assertSame(1, DB::table('kaspi_pay_events')->whereNull('delivered_at')->count());
        $this->travel(6)->minutes();
        $this->assertSame(1, $payments->deliverEvents());
        $this->assertSame(2, $calls);
    }

    public function test_poll_skips_undue_and_missing_bank_ids(): void
    {
        $this->operation(['reference' => 'due']);
        $this->operation(['reference' => 'later', 'operation_id' => '456', 'next_poll_at' => now()->addHour()]);
        $this->operation(['reference' => 'missing', 'operation_id' => null, 'status' => 'review']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->with('qr', '123')->andReturn(['Data' => ['Status' => 'Wait']]);
        $this->app->instance(Payments::class, new Payments($gateway));
        $this->artisan('kaspi-pay:poll')->assertSuccessful();
    }

    public function test_write_inside_outer_transaction_is_rejected_before_request(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('createQr');
        $payments = new Payments($gateway);
        DB::beginTransaction();
        try {
            $payments->createQr('transaction', 100);
            $this->fail('Expected the uncommitted reservation to be rejected.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('outside a database transaction', $exception->getMessage());
            $this->assertSame(0, Operation::count());
        } finally {
            DB::rollBack();
        }
    }

    public function test_reference_cannot_be_reused_with_changed_amount(): void
    {
        $this->operation();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('createQr');
        $this->expectException(\LogicException::class);
        (new Payments($gateway))->createQr('attempt', 101);
    }

    public function test_successful_refund_happens_once(): void
    {
        $operation = $this->operation(['status' => 'paid']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andReturn(['StatusCode' => 0]);
        $payments = new Payments($gateway);
        $this->assertSame('refunded', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
        $this->assertSame('refunded', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
    }

    public function test_refund_business_refusal_is_failed_and_never_repeated(): void
    {
        $operation = $this->operation(['status' => 'paid']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andReturn(['StatusCode' => 123, 'Message' => 'Rejected']);
        $payments = new Payments($gateway);
        $this->assertSame('failed', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
        $this->assertSame('paid', $operation->fresh()->status);
    }

    public function test_refund_without_bank_success_code_requires_review(): void
    {
        $operation = $this->operation(['status' => 'paid']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->andReturn(['Data' => []]);
        $payments = new Payments($gateway);
        $this->assertSame('review', $payments->refund($operation->reference, '100.00', 'refund-request')->status);
        $this->assertSame('refund', $operation->fresh()->write_action);
    }

    public function test_interrupted_creation_can_be_explicitly_bound_after_amount_check(): void
    {
        $operation = $this->operation(['operation_id' => null, 'status' => 'review', 'write_action' => 'create', 'last_error' => 'unavailable']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->with('qr', '789')->andReturn([
            'Data' => ['Status' => 'Processed', 'Amount' => '100.00'],
        ]);
        $result = (new Payments($gateway))->reconcile($operation->reference, '789');
        $this->assertSame('789', $result->operation_id);
        $this->assertSame('paid', $result->status);
        $this->assertNull($result->write_action);
    }

    public function test_recovery_refuses_a_mismatching_amount(): void
    {
        $operation = $this->operation(['operation_id' => null, 'status' => 'review', 'write_action' => 'create', 'last_error' => 'unavailable']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('status')->once()->andReturn(['Data' => ['Status' => 'Processed', 'Amount' => '99.00']]);
        $this->expectException(\LogicException::class);
        (new Payments($gateway))->reconcile($operation->reference, '789');
    }

    public function test_recovery_refuses_to_attach_an_id_during_a_creation_request(): void
    {
        $operation = $this->operation(['operation_id' => null, 'status' => 'review', 'write_action' => 'create']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('status');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Creation may still be running.');
        (new Payments($gateway))->reconcile($operation->reference, '789');
    }

    public function test_interrupted_refund_and_cancel_never_repeat_a_bank_write(): void
    {
        $refund = $this->operation(['reference' => 'refund-crash', 'status' => 'paid', 'write_action' => 'refund', 'refund_status' => 'review']);
        $cancel = $this->operation(['reference' => 'cancel-crash', 'operation_id' => '456', 'type' => 'invoice', 'write_action' => 'cancel', 'cancel_status' => 'review']);
        Refund::create(['operation_id' => $refund->id, 'reference' => 'refund-request', 'amount_minor' => 10000, 'status' => 'review']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('refund');
        $gateway->shouldNotReceive('cancelInvoice');
        $payments = new Payments($gateway);
        $this->assertSame('review', $payments->refund($refund->reference, '100.00', 'refund-request')->status);
        $this->assertSame('review', $payments->cancelInvoice($cancel->reference)->cancel_status);
    }

    #[DataProvider('refundAvailability')]
    public function test_can_refund_preserves_existing_eligibility(array $attributes, bool $expected): void
    {
        $operation = new Operation($attributes + ['amount' => '100.00', 'status' => 'paid', 'operation_id' => '123',
            'refund_status' => null, 'write_action' => null]);
        $this->assertSame($expected, $operation->canRefund());
    }

    public static function refundAvailability(): array
    {
        return [
            'paid and available' => [[], true],
            'pending' => [['status' => 'pending'], false],
            'review' => [['status' => 'review'], false],
            'failed' => [['status' => 'failed'], false],
            'expired' => [['status' => 'expired'], false],
            'cancelled' => [['status' => 'cancelled'], false],
            'missing bank ID' => [['operation_id' => null], false],
            'empty bank ID' => [['operation_id' => ''], false],
            'zero bank ID' => [['operation_id' => '0'], false],
            'refund under review' => [['refund_status' => 'review'], false],
            'refund completed' => [['refund_status' => 'refunded'], false],
            'refund failed' => [['refund_status' => 'failed'], true],
            'bank write reserved' => [['write_action' => 'cancel'], false],
        ];
    }

    public function test_refund_rejects_an_unavailable_operation_without_a_bank_write(): void
    {
        $operation = $this->operation(['status' => 'paid', 'write_action' => 'cancel']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('refund');
        $this->expectException(RefundException::class);
        (new Payments($gateway))->refund($operation->reference, '100.00', 'refund-request');
    }

    public function test_existing_refund_attempt_returns_before_other_eligibility_checks(): void
    {
        $operation = $this->operation(['status' => 'review', 'operation_id' => null, 'refund_status' => 'review']);
        $refund = Refund::create(['operation_id' => $operation->id, 'reference' => 'refund-request',
            'amount_minor' => 10000, 'status' => 'review']);
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldNotReceive('refund');
        $this->assertSame($refund->id, (new Payments($gateway))->refund($operation->reference, '100.00', 'refund-request')->id);
    }

    private function operation(array $attributes = []): Operation
    {
        return Operation::create($attributes + ['reference' => 'attempt', 'type' => 'qr', 'amount' => '100.00',
            'operation_id' => '123', 'status' => 'pending']);
    }
}
