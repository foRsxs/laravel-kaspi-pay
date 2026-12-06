<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\Protocol;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Facades\KaspiPay;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;

class DashboardStatusTest extends TestCase
{
    public function test_never_connected_and_expired_accounts_are_distinct(): void
    {
        Http::fake();
        $store = $this->app->make(ConnectionStore::class);
        $this->assertSame([
            'state' => 'disconnected', 'organization' => null, 'phone' => null,
            'verified_at' => null, 'last_poll_completed_at' => null,
        ], $store->status());
        $this->assertSame('disconnected', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());

        $store->identity(fn () => ['privateKey' => 'secret-device-key']);
        $this->assertSame('disconnected', $store->status()['state']);
        $this->assertSame('disconnected', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());
        $store->saveSession($this->bankSession());
        $store->invalidate($store->active()['generation']);
        $this->assertSame('expired', $store->status()['state']);
        $this->assertNull($store->status()['verified_at']);
        $this->assertSame('expired', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());
        Http::assertNothingSent();
    }

    public function test_connection_status_verifies_the_session_with_the_bank(): void
    {
        $store = $this->connectedStore();
        $this->assertNull($store->status()['verified_at']);
        Http::fake([Protocol::QRPAY.'/v02/history/operations' => Http::response(['StatusCode' => 0])]);

        $this->assertSame('active', KaspiPay::connectionStatus());
        $this->assertInstanceOf(Carbon::class, $store->status()['verified_at']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request->url() === Protocol::QRPAY.'/v02/history/operations');
        Http::assertSentCount(1);
    }

    public function test_is_connected_checks_the_bank_on_each_call_and_stops_after_rejection(): void
    {
        $store = $this->connectedStore();
        Http::fake([Protocol::QRPAY.'/v02/history/operations' => Http::sequence()
            ->push(['StatusCode' => 0])
            ->push(['StatusCode' => '-101001'])]);

        $this->assertTrue(KaspiPay::isConnected());
        $this->assertFalse(KaspiPay::isConnected());
        $this->assertSame('expired', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());
        $this->assertNull($store->active());
        $this->assertNull($store->status()['verified_at']);
        Http::assertSentCount(2);
    }

    public function test_bank_rejection_returns_expired_and_does_not_send_another_request(): void
    {
        $store = $this->connectedStore();
        Http::fake([Protocol::QRPAY.'/v02/history/operations' => Http::response(['StatusCode' => '-101001'])]);

        $this->assertSame('expired', KaspiPay::connectionStatus());
        $this->assertSame('expired', KaspiPay::connectionStatus());
        $this->assertNull($store->active());
        Http::assertSentCount(1);
    }

    public function test_temporary_bank_failure_preserves_the_session_and_allows_rechecking(): void
    {
        $store = $this->connectedStore();
        $before = $store->active();
        Http::fake([Protocol::QRPAY.'/v02/history/operations' => Http::sequence()
            ->push([], 503)->push([], 503)->push(['StatusCode' => 0])]);

        $this->assertSame('unavailable', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());
        $this->assertSame($before, $store->active());
        $this->assertSame('active', $store->status()['state']);
        $this->assertNull($store->status()['verified_at']);
        $this->assertSame('active', KaspiPay::connectionStatus());
        Http::assertSentCount(3);
    }

    public function test_session_replaced_during_check_is_unavailable_and_remains_unverified(): void
    {
        $store = $this->connectedStore();
        $generation = $store->active()['generation'];
        Http::fake([Protocol::QRPAY.'/v02/history/operations' => function () use ($store) {
            $store->saveSession($store->active()['session']);

            return Http::response(['StatusCode' => 0]);
        }]);

        $this->assertSame('unavailable', KaspiPay::connectionStatus());
        $this->assertFalse(KaspiPay::isConnected());
        $this->assertNotSame($generation, $store->active()['generation']);
        $this->assertNull($store->status()['verified_at']);
        Http::assertSentCount(2);
    }

    public function test_summary_contains_only_safe_fields_and_masks_phone(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn () => ['privateKey' => 'secret-device-key']);
        $store->saveSession($this->bankSession());
        $store->markVerified($store->active()['generation']);
        $summary = $store->status();

        $this->assertSame(['state', 'organization', 'phone', 'verified_at', 'last_poll_completed_at'], array_keys($summary));
        $this->assertSame('active', $summary['state']);
        $this->assertSame('ТОО Пример', $summary['organization']);
        $this->assertSame('+7 *** *** 45 67', $summary['phone']);
        $this->assertInstanceOf(Carbon::class, $summary['verified_at']);
        $json = json_encode($summary, JSON_THROW_ON_ERROR);
        foreach (['secret-device-key', 'private-bank-token', 'private-vtoken-secret', '77771234567', 'tokenSN', 'session', 'account', 'identity'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_poll_records_completion_even_without_operations_or_connection(): void
    {
        $this->freezeTime();
        $this->artisan('kaspi-pay:poll')->assertSuccessful();
        $summary = $this->app->make(ConnectionStore::class)->status();
        $this->assertSame('disconnected', $summary['state']);
        $this->assertInstanceOf(Carbon::class, $summary['last_poll_completed_at']);
        $this->assertSame(now()->timestamp, $summary['last_poll_completed_at']->timestamp);
    }

    public function test_poll_updates_existing_row_without_changing_bank_session(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn () => ['privateKey' => 'secret-device-key']);
        $store->saveSession($this->bankSession());
        $before = $store->active();
        $this->freezeTime();
        $this->artisan('kaspi-pay:poll')->assertSuccessful();
        $this->assertSame($before, $store->active());
        $this->assertSame(now()->timestamp, $store->status()['last_poll_completed_at']->timestamp);
    }

    public function test_unexpected_refresh_error_preserves_previous_heartbeat_and_exit_status(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $this->freezeTime();
        $store->markPollCompleted();
        $completedAt = $store->status()['last_poll_completed_at'];
        $this->travel(10)->minutes();
        Operation::create(['reference' => 'broken-refresh', 'type' => 'qr', 'amount' => '100.00',
            'operation_id' => '123', 'status' => 'pending']);
        $payments = Mockery::mock(Payments::class);
        $payments->shouldReceive('refresh')->once()->with('broken-refresh')->andThrow(new RuntimeException('Refresh failed'));
        $payments->shouldReceive('deliverEvents')->once()->andReturn(0);
        $this->app->instance(Payments::class, $payments);

        $this->artisan('kaspi-pay:poll')->assertSuccessful();
        $this->assertTrue($completedAt->equalTo($store->status()['last_poll_completed_at']));
    }

    public function test_unhandled_delivery_error_does_not_record_completion(): void
    {
        $payments = Mockery::mock(Payments::class);
        $payments->shouldReceive('deliverEvents')->once()->andThrow(new RuntimeException('Delivery failed'));
        $this->app->instance(Payments::class, $payments);
        try {
            $this->artisan('kaspi-pay:poll')->run();
            $this->fail('Expected delivery error.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Delivery failed', $exception->getMessage());
        }
        $this->assertNull($this->app->make(ConnectionStore::class)->status()['last_poll_completed_at']);
    }

    private function connectedStore(): ConnectionStore
    {
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn () => (new KaspiAuthenticator())->newIdentity());
        $store->saveSession(array_replace($this->bankSession(), [
            'vtokenSecret' => base64_encode(str_repeat('s', 32)),
        ]));

        return $store;
    }

    private function bankSession(): array
    {
        return ['profileId' => 123, 'organizationId' => 456, 'orgName' => 'ТОО Пример',
            'phone' => '+7 (777) 123-45-67', 'tokenSN' => 'private-bank-token', 'vtokenSecret' => 'private-vtoken-secret'];
    }
}
