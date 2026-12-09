<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Connections\Connection;
use Forsxs\KaspiPay\Connections\ConnectionException;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class ConnectionStoreTest extends TestCase
{
    private function store(): ConnectionStore
    {
        return $this->app->make(ConnectionStore::class);
    }

    private function bankSession(array $overrides = []): array
    {
        return array_replace([
            'tokenSN' => 'private-bank-token',
            'vtokenSecret' => base64_encode('private-vtoken-secret'),
            'profileId' => 123,
            'organizationId' => 456,
        ], $overrides);
    }

    public function test_identity_and_session_are_encrypted_and_hidden(): void
    {
        $identity = ['privateKey' => 'private-device-key'];
        $this->store()->identity(fn () => $identity);
        $this->store()->saveSession($this->bankSession());

        $row = DB::table('kaspi_pay_connections')->first();
        $this->assertStringNotContainsString('private-device-key', $row->identity);
        $this->assertStringNotContainsString('private-bank-token', $row->session);
        $this->assertStringNotContainsString('profileId', $row->account);
        $this->assertSame($identity, $this->store()->active()['identity']);
        $this->assertSame($this->bankSession(), $this->store()->active()['session']);
        $serialized = Connection::query()->findOrFail(1)->toArray();
        foreach (['identity', 'session', 'account'] as $secret) {
            $this->assertArrayNotHasKey($secret, $serialized);
        }
    }

    public function test_identity_is_reused_by_another_store_instance(): void
    {
        $identity = $this->store()->identity(fn () => ['privateKey' => 'original']);
        $this->assertSame($identity, (new ConnectionStore())->identity(function () {
            $this->fail('Existing device identity must not be regenerated.');
        }));
        $this->assertSame(1, Connection::query()->count());
    }

    public function test_unreadable_identity_is_never_automatically_replaced(): void
    {
        $this->store()->identity(fn () => ['privateKey' => 'original']);
        DB::table('kaspi_pay_connections')->where('id', 1)->update(['identity' => 'unreadable-ciphertext']);
        try {
            $this->store()->identity(function () {
                $this->fail('Unreadable identity must not be regenerated.');
            });
            $this->fail('Unreadable identity must fail closed.');
        } catch (DecryptException $exception) {
            $this->assertSame('unreadable-ciphertext', DB::table('kaspi_pay_connections')->value('identity'));
        }
    }

    public function test_old_generation_cannot_invalidate_or_verify_new_session(): void
    {
        $this->store()->identity(fn () => ['privateKey' => 'original']);
        $this->store()->saveSession($this->bankSession());
        $old = $this->store()->active()['generation'];
        $this->store()->saveSession($this->bankSession(['tokenSN' => 'new-token']));
        $new = $this->store()->active()['generation'];

        $this->assertNotSame($old, $new);
        $this->store()->invalidate($old);
        $this->assertSame($new, $this->store()->active()['generation']);
        $this->assertFalse($this->store()->markVerified($old));
        $this->assertTrue($this->store()->markVerified($new));
        $this->store()->invalidate($new);
        $this->assertNull($this->store()->active());
        $this->assertFalse($this->store()->markVerified($new));
        $this->assertSame(['privateKey' => 'original'], $this->store()->identity(fn () => []));
    }

    public function test_reconnecting_same_account_replaces_session_and_preserves_identity(): void
    {
        $identity = $this->store()->identity(fn () => ['privateKey' => 'original']);
        $this->store()->saveSession($this->bankSession());
        $this->store()->invalidate($this->store()->active()['generation']);
        $this->store()->saveSession($this->bankSession(['profileId' => '123', 'organizationId' => '456', 'tokenSN' => 'new-token']));
        $this->assertSame($identity, $this->store()->active()['identity']);
        $this->assertSame('new-token', $this->store()->active()['session']['tokenSN']);
    }

    #[DataProvider('changedAccounts')]
    public function test_other_account_is_rejected_even_after_invalidation(array $changes): void
    {
        $this->store()->identity(fn () => ['privateKey' => 'original']);
        $this->store()->saveSession($this->bankSession());
        $generation = $this->store()->active()['generation'];
        $this->store()->invalidate($generation);
        try {
            $this->store()->saveSession($this->bankSession($changes));
            $this->fail('Another account must not replace the original binding.');
        } catch (ConnectionException $exception) {
            $this->assertStringNotContainsString('123', $exception->getMessage());
            $this->assertStringNotContainsString('private-bank-token', $exception->getMessage());
        }
        $this->assertNull($this->store()->active());
        $this->assertSame($generation, Connection::query()->findOrFail(1)->generation);
    }

    public static function changedAccounts(): array
    {
        return [
            'profile changed' => [['profileId' => 999]],
            'organization changed' => [['organizationId' => 999]],
            'organization missing' => [['organizationId' => null]],
        ];
    }
}
