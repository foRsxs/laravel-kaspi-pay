<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Connections\Connection;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Payments\Operation;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Support\Carbon;
use Mockery;
use RuntimeException;

class DashboardStatusTest extends TestCase
{
    public function test_never_connected_and_expired_accounts_are_distinct(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $this->assertSame([
            'state' => 'disconnected', 'organization' => null, 'phone' => null,
            'verified_at' => null, 'last_poll_completed_at' => null,
        ], $store->status());

        $store->identity(fn () => ['privateKey' => 'secret-device-key']);
        $this->assertSame('disconnected', $store->status()['state']);
        $store->saveSession($this->bankSession());
        $store->invalidate($store->active()['generation']);
        $this->assertSame('expired', $store->status()['state']);
        $this->assertNull($store->status()['verified_at']);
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

    private function bankSession(): array
    {
        return ['profileId' => 123, 'organizationId' => 456, 'orgName' => 'ТОО Пример',
            'phone' => '+7 (777) 123-45-67', 'tokenSN' => 'private-bank-token', 'vtokenSecret' => 'private-vtoken-secret'];
    }
}
