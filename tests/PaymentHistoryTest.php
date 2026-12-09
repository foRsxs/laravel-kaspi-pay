<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Forsxs\KaspiPay\Payments\Refund;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

class PaymentHistoryTest extends TestCase
{
    public function test_history_paginates_all_attempts_in_stable_newest_first_order(): void
    {
        $older = $this->operation('older', ['created_at' => now()->subDay()]);
        $first = $this->operation('first', ['created_at' => now(), 'status' => 'paid']);
        $second = $this->operation('second', ['created_at' => $first->created_at, 'status' => 'failed']);
        $payments = $this->payments();
        $pageOne = $payments->history(perPage: 2, page: 1);
        $pageTwo = $payments->history(perPage: 2, page: 2);

        $this->assertInstanceOf(LengthAwarePaginator::class, $pageOne);
        $this->assertSame(3, $pageOne->total());
        $this->assertSame(2, $pageOne->lastPage());
        $this->assertSame([$second->id, $first->id], $pageOne->getCollection()->pluck('id')->all());
        $this->assertSame([$older->id], $pageTwo->getCollection()->pluck('id')->all());
        $this->assertSame(2, $pageTwo->currentPage());
        $this->assertTrue($payments->history(page: 10)->isEmpty());
    }

    public function test_history_selects_only_public_journal_fields(): void
    {
        $this->operation('private', ['phone' => '7771234567', 'comment' => 'Customer secret',
            'payment_url' => 'https://pay.kaspi.kz/pay/secret-token', 'qr_url' => 'https://qr.kaspi.kz/secret-token',
            'receipt_url' => 'https://kaspi.kz/receipt/123']);
        $operation = $this->payments()->history()->items()[0];
        $this->assertSame([
            'id', 'reference', 'type', 'amount', 'currency', 'operation_id', 'status',
            'bank_status', 'refund_status', 'cancel_status', 'receipt_url', 'created_at', 'updated_at', 'write_action', 'refunded_minor', 'refund_pending',
        ], array_keys($operation->getAttributes()));
        $this->assertArrayNotHasKey('write_action', $operation->toArray());
        $this->assertArrayNotHasKey('refunded_minor', $operation->toArray());
        $this->assertArrayNotHasKey('refund_pending', $operation->toArray());
        $json = $operation->toJson();
        foreach (['7771234567', 'Customer secret', 'secret-token', 'phone', 'comment', 'payment_url', 'qr_url'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
        $this->assertSame('https://kaspi.kz/receipt/123', $operation->receipt_url);
    }

    public function test_search_matches_reference_or_operation_id_prefix_and_respects_status(): void
    {
        $this->operation('order:100', ['status' => 'paid']);
        $this->operation('other', ['operation_id' => '100123', 'status' => 'cancelled']);
        $this->operation('prefix:order:100');
        $this->operation('order:101', ['status' => 'pending']);
        $payments = $this->payments();

        $this->assertSame(2, $payments->history('order:10')->total());
        $this->assertSame(['other'], $payments->history('100')->getCollection()->pluck('reference')->all());
        $this->assertSame(['order:100'], $payments->history('order:10', 'paid')->getCollection()->pluck('reference')->all());
        $this->assertSame(['other'], $payments->history(status: 'cancelled')->getCollection()->pluck('reference')->all());
        $this->assertSame(4, $payments->history(status: 'all')->total());
        $this->assertSame(4, $payments->history('')->total());
    }

    #[DataProvider('literalPrefixes')]
    public function test_search_treats_like_metacharacters_and_sql_as_literals(string $prefix): void
    {
        $literal = $this->operation($prefix.'matching');
        $this->operation('unrelated');
        $decoy = str_replace(['%', '_', '!'], 'x', $prefix);
        $this->operation(($decoy === $prefix ? 'x'.$decoy : $decoy).'different');

        $result = $this->payments()->history($prefix);
        $this->assertSame([$literal->id], $result->getCollection()->pluck('id')->all());
    }

    public static function literalPrefixes(): array
    {
        return [['%'], ['_'], ['!'], ['!_%'], ["' OR 1=1 --"]];
    }

    #[DataProvider('supportedStatuses')]
    public function test_each_supported_state_can_be_filtered(string $status): void
    {
        $this->operation('match', ['status' => $status]);
        $this->operation('other', ['status' => $status === 'paid' ? 'pending' : 'paid']);
        $this->assertSame(['match'], $this->payments()->history(status: $status)->getCollection()->pluck('reference')->all());
    }

    public static function supportedStatuses(): array
    {
        return array_map(fn (string $status): array => [$status], array_values(array_diff(Payments::HISTORY_STATUSES, ['all'])));
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->payments()->history(status: 'unknown');
    }

    public function test_page_size_and_page_number_are_bounded(): void
    {
        $payments = $this->payments();
        $this->assertSame(25, $payments->history()->perPage());
        $this->assertSame(1, $payments->history(perPage: 0)->perPage());
        $this->assertSame(100, $payments->history(perPage: 101)->perPage());
        $this->assertSame(1, $payments->history(page: -1)->currentPage());
    }

    public function test_reading_history_does_not_change_operations_or_emit_status_events(): void
    {
        $this->operation('unchanged', ['status' => 'paid', 'refund_status' => 'review']);
        $before = DB::table('kaspi_pay_operations')->first();
        $this->payments()->history();
        $this->assertEquals($before, DB::table('kaspi_pay_operations')->first());
        $this->assertSame(0, DB::table('kaspi_pay_events')->count());
    }

    public function test_history_uses_internal_write_action_to_determine_refund_availability(): void
    {
        $available = $this->operation('available', ['status' => 'paid', 'operation_id' => '123']);
        $busy = $this->operation('busy', ['status' => 'paid', 'operation_id' => '456', 'write_action' => 'cancel']);
        $history = $this->payments()->history()->getCollection()->keyBy('id');

        $this->assertTrue($history[$available->id]->canRefund());
        $this->assertFalse($history[$busy->id]->canRefund());
        $this->assertSame('cancel', $history[$busy->id]->write_action);
        $this->assertArrayNotHasKey('write_action', $history[$busy->id]->toArray());
        // Hiding is local to journal objects and preserves the normal model contract.
        $this->assertSame('cancel', $busy->fresh()->toArray()['write_action']);
    }

    public function test_history_refund_totals_are_aggregated_without_n_plus_one_queries(): void
    {
        $first = $this->operation('partial', ['status' => 'paid', 'operation_id' => '123', 'refund_status' => 'partial']);
        $second = $this->operation('review', ['status' => 'paid', 'operation_id' => '456', 'refund_status' => 'review']);
        Refund::create(['operation_id' => $first->id, 'reference' => 'confirmed', 'amount_minor' => 2001, 'status' => 'refunded']);
        Refund::create(['operation_id' => $first->id, 'reference' => 'failed', 'amount_minor' => 1000, 'status' => 'failed']);
        Refund::create(['operation_id' => $second->id, 'reference' => 'unknown', 'amount_minor' => 1000, 'status' => 'review']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $history = $this->payments()->history()->getCollection()->keyBy('reference');
        $queryCount = count(DB::getQueryLog());
        $this->assertSame('20.01', $history['partial']->refundedAmount());
        $this->assertSame('79.99', $history['partial']->remainingRefundAmount());
        $this->assertTrue($history['partial']->canRefund());
        $this->assertSame('0.00', $history['review']->refundedAmount());
        $this->assertSame('100.00', $history['review']->remainingRefundAmount());
        $this->assertFalse($history['review']->canRefund());
        $this->assertSame($queryCount, count(DB::getQueryLog()));
        $this->assertSame(2, $queryCount);
        DB::disableQueryLog();
    }

    private function payments(): Payments
    {
        // No gateway methods are expected; unexpected calls fail the test.
        return new Payments(Mockery::mock(KaspiGateway::class));
    }

    private function operation(string $reference, array $attributes = []): Operation
    {
        return Operation::create($attributes + ['reference' => $reference, 'type' => 'qr',
            'amount' => '100.00', 'currency' => 'KZT', 'status' => 'pending']);
    }
}
