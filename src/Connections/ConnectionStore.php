<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Illuminate\Support\Str;

class ConnectionStore
{
    public function identity(callable $generate): array
    {
        $this->ensureRow();

        return Connection::query()->getConnection()->transaction(function () use ($generate): array {
            $connection = Connection::query()->lockForUpdate()->findOrFail(1);
            if ($connection->identity === null) {
                $connection->identity = $generate();
                $connection->save();
            }

            return $connection->identity;
        });
    }

    public function active(): ?array
    {
        $connection = Connection::query()->find(1);
        if (! $connection || ! $connection->is_active || $connection->session === null) {
            return null;
        }

        return [
            'identity' => $connection->identity,
            'session' => $connection->session,
            'generation' => $connection->generation,
        ];
    }

    public function saveSession(array $session): void
    {
        $profileId = $session['profileId'] ?? null;
        if ((! is_string($profileId) && ! is_int($profileId)) || (string) $profileId === '' || (string) $profileId === '0'
            || empty($session['tokenSN']) || empty($session['vtokenSecret'])) {
            throw new ConnectionException('Банк не предоставил полные данные подключения.');
        }

        $this->ensureRow();
        Connection::query()->getConnection()->transaction(function () use ($session, $profileId): void {
            $connection = Connection::query()->lockForUpdate()->findOrFail(1);
            if ($connection->identity === null) {
                throw new ConnectionException('Сначала создайте идентичность устройства.');
            }

            $account = $connection->account;
            $organizationId = isset($session['organizationId']) ? (string) $session['organizationId'] : null;
            if ($account !== null && (
                $account['profileId'] !== (string) $profileId
                || (isset($account['organizationId']) && $account['organizationId'] !== $organizationId)
            )) {
                throw new ConnectionException('Подключение другого банковского счёта запрещено.');
            }

            $connection->account = [
                'profileId' => (string) $profileId,
                'organizationId' => $account['organizationId'] ?? $organizationId,
            ];
            $connection->session = $session;
            $connection->generation = (string) Str::uuid();
            $connection->is_active = true;
            $connection->verified_at = null;
            $connection->save();
        });
    }

    public function invalidate(string $generation): void
    {
        Connection::query()->whereKey(1)->where('generation', $generation)->update([
            'is_active' => false,
            'verified_at' => null,
        ]);
    }

    public function markVerified(string $generation): bool
    {
        return Connection::query()->getConnection()->transaction(function () use ($generation): bool {
            $connection = Connection::query()->lockForUpdate()->find(1);
            if (! $connection || ! $connection->is_active || $connection->generation !== $generation) {
                return false;
            }

            $connection->verified_at = now();
            $connection->save();

            return true;
        });
    }

    private function ensureRow(): void
    {
        // A fixed primary key serializes initialization across all application workers.
        Connection::query()->insertOrIgnore([
            'id' => 1,
            'is_active' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
