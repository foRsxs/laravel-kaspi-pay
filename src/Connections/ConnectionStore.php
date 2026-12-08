<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Illuminate\Support\Str;

class ConnectionStore
{
    /** Dashboard summary; never return encrypted account, session or device values. */
    public function status(): array
    {
        $connection = Connection::query()->find(1);
        $session = $connection?->session;
        $connectedBefore = $connection && ($session !== null || $connection->generation !== null
            || $connection->getRawOriginal('account') !== null);
        $phone = is_array($session) ? ($session['phone'] ?? null) : null;
        $digits = is_string($phone) || is_int($phone) ? preg_replace('/[^0-9]/', '', (string) $phone) : '';
        $maskedPhone = strlen($digits) >= 10
            ? '+7 *** *** '.substr($digits, -4, 2).' '.substr($digits, -2)
            : null;
        $organization = is_array($session) && is_string($session['orgName'] ?? null)
            ? $session['orgName'] : null;

        return [
            'state' => $connection?->is_active && is_array($session) ? 'active' : ($connectedBefore ? 'expired' : 'disconnected'),
            'organization' => $organization,
            'phone' => $maskedPhone,
            'verified_at' => $connection?->verified_at,
            'last_poll_completed_at' => $connection?->last_poll_completed_at,
        ];
    }

    public function markPollCompleted(): void
    {
        $this->ensureRow();
        Connection::query()->whereKey(1)->update(['last_poll_completed_at' => now()]);
    }

    public function notificationSettings(): array
    {
        $connection = Connection::query()->useWritePdo()->find(1, ['notification_recipients', 'notification_smtp']);

        return [
            'recipients' => $connection?->notification_recipients ?? [],
            'smtp' => $connection?->notification_smtp,
        ];
    }

    public function saveNotificationSettings(array $recipients, #[\SensitiveParameter] array $smtp): void
    {
        $this->ensureRow();

        Connection::query()->getConnection()->transaction(function () use ($recipients, $smtp): void {
            $connection = Connection::query()->lockForUpdate()->findOrFail(1);
            if ($smtp['username'] === null) {
                $smtp['password'] = null;
            } elseif ($smtp['password'] === null) {
                $previous = $connection->notification_smtp ?? [];
                $endpoint = array_flip(['host', 'port', 'scheme', 'username']);
                if (array_intersect_key($smtp, $endpoint) != array_intersect_key($previous, $endpoint) || ($previous['password'] ?? null) === null) {
                    throw new ConnectionException('Введите пароль SMTP.', ConnectionException::SMTP_PASSWORD_REQUIRED);
                }
                $smtp['password'] = $previous['password'];
            }

            $connection->notification_recipients = $recipients;
            $connection->notification_smtp = $smtp;
            $connection->save();
        });
    }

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
                throw new ConnectionException('Подключение другого банковского счёта запрещено.', ConnectionException::ACCOUNT_MISMATCH);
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
