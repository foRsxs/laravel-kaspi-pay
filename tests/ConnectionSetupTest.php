<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Connections\Connection;
use Forsxs\KaspiPay\Connections\ConnectionSetup;
use Forsxs\KaspiPay\Connections\ConnectionSetupException;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;

class ConnectionSetupTest extends TestCase
{
    private function setupFlow(): array
    {
        $auth = Mockery::mock(KaspiAuthenticator::class);
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn () => ['privateKey' => 'device-secret']);
        $auth->shouldReceive('begin')->with(['privateKey' => 'device-secret'], '77001234567')->andReturn(['cookie' => 'challenge-secret']);
        return [new ConnectionSetup($store, $auth), $auth, $store];
    }

    private function bankSession(): array
    {
        return ['tokenSN' => 'bank-secret', 'vtokenSecret' => base64_encode('vtoken'), 'profileId' => 123];
    }

    public function test_challenge_is_encrypted_hidden_and_bound_to_owner(): void
    {
        [$setup] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $this->assertTrue($setup->isPending($id, 'owner'));
        $this->assertFalse($setup->isPending($id, 'other'));
        $raw = DB::table('kaspi_pay_connections')->first();
        $this->assertStringNotContainsString('challenge-secret', $raw->setup_challenge);
        $this->assertNotSame($id, $raw->setup_id);
        $this->assertNotSame('owner', $raw->setup_owner);
        $this->assertArrayNotHasKey('setup_challenge', Connection::findOrFail(1)->toArray());
        $setup->cancel($id, 'other');
        $this->assertTrue($setup->isPending($id, 'owner'));
        $this->expectException(ConnectionSetupException::class);
        $setup->confirm($id, 'other', '123456');
    }

    public function test_reserve_is_shared_by_instances_and_expires(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $old = $setup->begin('77001234567', 'owner');
        $other = new ConnectionSetup($store, $auth);
        try {
            $other->begin('77001234567', 'another');
            $this->fail('Concurrent begin must fail.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::BUSY, $exception->reason);
        }
        $this->travel(301)->seconds();
        $this->assertFalse($setup->isPending($old, 'owner'));
        $new = $other->begin('77001234567', 'another');
        $setup->cancel($old, 'owner');
        $this->assertTrue($other->isPending($new, 'another'));
    }

    public function test_unreadable_identity_fails_safely_before_reserving_flow(): void
    {
        [$setup] = $this->setupFlow();
        DB::table('kaspi_pay_connections')->where('id', 1)->update(['identity' => 'unreadable-secret']);
        try {
            $setup->begin('77001234567', 'owner');
            $this->fail('Unreadable device identity must stop setup.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::FAILED, $exception->reason);
            $this->assertStringNotContainsString('unreadable-secret', $exception->getMessage());
        }
        $this->assertNull(DB::table('kaspi_pay_connections')->value('setup_id'));
        $this->assertSame('unreadable-secret', DB::table('kaspi_pay_connections')->value('identity'));
    }

    public function test_failed_begin_releases_reserve_and_preserves_old_session(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $store->saveSession($this->bankSession());
        $generation = $store->active()['generation'];
        $auth->shouldReceive('begin')->with(['privateKey' => 'device-secret'], 'bad')->once()->andThrow(new RuntimeException('bank-secret'));
        try {
            $setup->begin('bad', 'owner');
            $this->fail('Failure must propagate safely.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::FAILED, $exception->reason);
            $this->assertStringNotContainsString('bank-secret', $exception->getMessage());
        }
        $this->assertNull(Connection::findOrFail(1)->setup_id);
        $this->assertSame($generation, $store->active()['generation']);
        $this->assertTrue($setup->isPending($setup->begin('77001234567', 'owner'), 'owner'));
    }

    public function test_late_begin_response_cannot_replace_new_flow_after_expiry(): void
    {
        [$setup, $auth] = $this->setupFlow();
        $new = null;
        $auth->shouldReceive('begin')->once()->with(['privateKey' => 'device-secret'], 'slow')
            ->andReturnUsing(function () use ($setup, &$new): array {
                try {
                    $setup->begin('77001234567', 'other');
                    $this->fail('Reserve must also protect in-flight begin.');
                } catch (ConnectionSetupException $exception) {
                    $this->assertSame(ConnectionSetupException::BUSY, $exception->reason);
                }
                $this->travel(301)->seconds();
                $new = $setup->begin('77001234567', 'other');
                return ['cookie' => 'stale-challenge'];
            });
        try {
            $setup->begin('slow', 'owner');
            $this->fail('Expired begin must not replace a newer flow.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::EXPIRED, $exception->reason);
        }
        $this->assertTrue($setup->isPending($new, 'other'));
        $this->assertSame(['cookie' => 'challenge-secret'], Connection::findOrFail(1)->setup_challenge);
    }

    public function test_rejected_sms_can_be_retried_until_success(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $auth->shouldReceive('confirm')->once()->withArgs(fn ($identity, $challenge, $code) => $code === '000000')
            ->andThrow(new KaspiException(KaspiException::AUTH_REJECTED));
        try {
            $setup->confirm($id, 'owner', '000000');
            $this->fail('Rejected SMS must propagate.');
        } catch (KaspiException $exception) {
            $this->assertSame(KaspiException::AUTH_REJECTED, $exception->reason);
        }
        $this->assertTrue($setup->isPending($id, 'owner'));
        $auth->shouldReceive('confirm')->once()->with(['privateKey' => 'device-secret'], ['cookie' => 'challenge-secret'], '123456')
            ->andReturn($this->bankSession());
        $setup->confirm($id, 'owner', '123456');
        $this->assertSame('bank-secret', $store->active()['session']['tokenSN']);
        $this->assertNull(Connection::findOrFail(1)->setup_challenge);
        $this->assertFalse($setup->isPending($id, 'owner'));
        $this->expectException(ConnectionSetupException::class);
        $setup->confirm($id, 'owner', '123456');
    }

    public function test_concurrent_confirm_is_busy_and_success_saves_only_once(): void
    {
        [$setup, $auth] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function () use ($setup, $id): array {
            try {
                $setup->confirm($id, 'owner', '123456');
                $this->fail('Concurrent confirmation must fail.');
            } catch (ConnectionSetupException $exception) {
                $this->assertSame(ConnectionSetupException::BUSY, $exception->reason);
            }
            return $this->bankSession();
        });
        $setup->confirm($id, 'owner', '123456');
        $this->assertFalse($setup->isPending($id, 'owner'));
    }

    public function test_cancel_during_confirmation_is_busy_and_keeps_reserve(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function () use ($setup, $id): array {
            try {
                $setup->cancel($id, 'owner');
                $this->fail('Cancel must not release an in-flight confirmation.');
            } catch (ConnectionSetupException $exception) {
                $this->assertSame(ConnectionSetupException::BUSY, $exception->reason);
            }
            try {
                $setup->begin('77001234567', 'other');
                $this->fail('Reserve must remain held after failed cancel.');
            } catch (ConnectionSetupException $exception) {
                $this->assertSame(ConnectionSetupException::BUSY, $exception->reason);
            }
            $this->assertTrue($setup->isPending($id, 'owner'));
            return $this->bankSession();
        });
        $setup->confirm($id, 'owner', '123456');
        $this->assertSame('bank-secret', $store->active()['session']['tokenSN']);
        $this->assertFalse($setup->isPending($id, 'owner'));
    }

    public function test_code_entered_before_deadline_can_finish_after_original_expiry(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $this->travel(299)->seconds();
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function () use ($setup, $id): array {
            $this->travel(45)->seconds();
            $this->assertTrue($setup->isPending($id, 'owner'));
            return $this->bankSession();
        });
        $setup->confirm($id, 'owner', '123456');
        $this->assertNotNull($store->active());
    }

    public function test_rejected_code_restores_original_deadline_without_extending_it(): void
    {
        [$setup, $auth] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $originalExpiry = Connection::findOrFail(1)->setup_expires_at;
        $this->travel(250)->seconds();
        $auth->shouldReceive('confirm')->once()->andThrow(new KaspiException(KaspiException::AUTH_REJECTED));
        try {
            $setup->confirm($id, 'owner', '000000');
            $this->fail('Rejected code must propagate.');
        } catch (KaspiException $exception) {
            $this->assertSame(KaspiException::AUTH_REJECTED, $exception->reason);
        }
        $this->assertEquals($originalExpiry, Connection::findOrFail(1)->setup_expires_at);
        $this->travel(51)->seconds();
        $this->assertFalse($setup->isPending($id, 'owner'));
    }

    public function test_rejected_code_after_original_deadline_releases_reserve(): void
    {
        [$setup, $auth] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $this->travel(299)->seconds();
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function (): array {
            $this->travel(2)->seconds();
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        });
        try {
            $setup->confirm($id, 'owner', '000000');
            $this->fail('Rejected code must propagate.');
        } catch (KaspiException $exception) {
            $this->assertSame(KaspiException::AUTH_REJECTED, $exception->reason);
        }
        $this->assertNull(Connection::findOrFail(1)->setup_id);
        $this->assertTrue($setup->isPending($setup->begin('77001234567', 'other'), 'other'));
    }

    public function test_expired_confirmation_lease_can_be_cancelled(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function () use ($setup, $id): array {
            $this->travel(61)->seconds();
            $setup->cancel($id, 'owner');
            return $this->bankSession();
        });
        try {
            $setup->confirm($id, 'owner', '123456');
            $this->fail('Response after confirmation lease must not save.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::EXPIRED, $exception->reason);
        }
        $this->assertNull($store->active());
        $this->assertNull(Connection::findOrFail(1)->setup_id);
    }

    public function test_expired_confirmation_cannot_overwrite_new_flow(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $id = $setup->begin('77001234567', 'owner');
        $new = null;
        $auth->shouldReceive('confirm')->once()->andReturnUsing(function () use ($setup, &$new): array {
            $this->travel(301)->seconds();
            $new = $setup->begin('77001234567', 'another');
            return $this->bankSession();
        });
        try {
            $setup->confirm($id, 'owner', '123456');
            $this->fail('Expired confirmation must not save.');
        } catch (ConnectionSetupException $exception) {
            $this->assertSame(ConnectionSetupException::EXPIRED, $exception->reason);
        }
        $this->assertNull($store->active());
        $this->assertTrue($setup->isPending($new, 'another'));
    }

    public function test_non_sms_failure_releases_flow_and_preserves_session(): void
    {
        [$setup, $auth, $store] = $this->setupFlow();
        $store->saveSession($this->bankSession());
        $generation = $store->active()['generation'];
        $id = $setup->begin('77001234567', 'owner');
        $auth->shouldReceive('confirm')->once()->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        try {
            $setup->confirm($id, 'owner', '123456');
            $this->fail('Bank failure must propagate.');
        } catch (KaspiException $exception) {
            $this->assertSame(KaspiException::UNAVAILABLE, $exception->reason);
        }
        $this->assertNull(Connection::findOrFail(1)->setup_id);
        $this->assertSame($generation, $store->active()['generation']);
    }
}
