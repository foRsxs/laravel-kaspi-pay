<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Connections;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\KaspiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;

class ConnectionSetup
{
    private const TTL_SECONDS = 300;

    public function __construct(private ConnectionStore $connections, private KaspiAuthenticator $authenticator)
    {
    }

    public function begin(string $phone, string $owner): string
    {
        if ($owner === '') {
            throw new ConnectionSetupException(ConnectionSetupException::EXPIRED);
        }
        $id = Str::random(64);
        try {
            $identity = $this->connections->identity(fn (): array => $this->authenticator->newIdentity());
        } catch (Throwable $exception) {
            $this->rethrowSafe($exception);
        }
        $reserved = Connection::query()->whereKey(1)
            ->where(fn (Builder $query) => $query->whereNull('setup_expires_at')->orWhere('setup_expires_at', '<=', now()))
            ->update([
                'setup_id' => hash('sha256', $id),
                'setup_owner' => hash('sha256', $owner),
                'setup_state' => 'starting',
                'setup_challenge' => null,
                'setup_expires_at' => now()->addSeconds(self::TTL_SECONDS),
            ]);
        if (! $reserved) {
            throw new ConnectionSetupException(ConnectionSetupException::BUSY);
        }

        try {
            $challenge = $this->authenticator->begin($identity, $phone);
            // Builder updates bypass model casts, so encrypt explicitly through the model cast.
            $attributes = new Connection();
            $attributes->setup_challenge = $challenge;
            if (! $this->owned($id, $owner)->where('setup_state', 'starting')->where('setup_expires_at', '>', now())
                ->update(['setup_challenge' => $attributes->getAttributes()['setup_challenge'], 'setup_state' => 'pending'])) {
                throw new ConnectionSetupException(ConnectionSetupException::EXPIRED);
            }

            return $id;
        } catch (Throwable $exception) {
            $this->clear($id, $owner);
            $this->rethrowSafe($exception);
        }
    }

    public function isPending(string $id, string $owner): bool
    {
        return $this->owned($id, $owner)->whereIn('setup_state', ['pending', 'confirming'])
            ->where('setup_expires_at', '>', now())->exists();
    }

    public function confirm(string $id, string $owner, string $code): void
    {
        try {
            [$connection, $originalExpiry] = Connection::query()->getConnection()->transaction(function () use ($id, $owner): array {
                $connection = $this->owned($id, $owner)->lockForUpdate()->first();
                if (! $connection || $connection->setup_expires_at->lte(now())) {
                    throw new ConnectionSetupException(ConnectionSetupException::EXPIRED);
                }
                if ($connection->setup_state !== 'pending') {
                    throw new ConnectionSetupException(ConnectionSetupException::BUSY);
                }
                $originalExpiry = $connection->setup_expires_at;
                $connection->setup_state = 'confirming';
                // OTP verification, finish, and organization context each make one HTTP request.
                $connection->setup_expires_at = now()->addSeconds(3 * max(1, (int) config('kaspi-pay.http.timeout', 15)) + 15);
                $connection->save();
                return [$connection, $originalExpiry];
            });
        } catch (Throwable $exception) {
            $this->rethrowSafe($exception);
        }

        try {
            $session = $this->authenticator->confirm($connection->identity, $connection->setup_challenge, $code);
            Connection::query()->getConnection()->transaction(function () use ($id, $owner, $session): void {
                $connection = $this->owned($id, $owner)->lockForUpdate()->first();
                if (! $connection || $connection->setup_state !== 'confirming' || $connection->setup_expires_at->lte(now())) {
                    throw new ConnectionSetupException(ConnectionSetupException::EXPIRED);
                }
                $this->connections->saveSession($session);
                $this->clear($id, $owner);
            });
        } catch (Throwable $exception) {
            if ($exception instanceof KaspiException && $exception->reason === KaspiException::AUTH_REJECTED
                && $originalExpiry->gt(now())) {
                $this->owned($id, $owner)->where('setup_state', 'confirming')->where('setup_expires_at', '>', now())
                    ->update(['setup_state' => 'pending', 'setup_expires_at' => $originalExpiry]);
            } else {
                $this->clear($id, $owner);
            }
            $this->rethrowSafe($exception);
        }
    }

    public function cancel(string $id, string $owner): void
    {
        Connection::query()->getConnection()->transaction(function () use ($id, $owner): void {
            $connection = $this->owned($id, $owner)->lockForUpdate()->first();
            if ($connection && $connection->setup_state === 'confirming' && $connection->setup_expires_at->gt(now())) {
                throw new ConnectionSetupException(ConnectionSetupException::BUSY);
            }
            $this->clear($id, $owner);
        });
    }

    private function clear(string $id, string $owner): void
    {
        $this->owned($id, $owner)->update([
            'setup_id' => null,
            'setup_owner' => null,
            'setup_state' => null,
            'setup_challenge' => null,
            'setup_expires_at' => null,
        ]);
    }

    private function owned(string $id, string $owner): Builder
    {
        return Connection::query()->whereKey(1)->where('setup_id', hash('sha256', $id))->where('setup_owner', hash('sha256', $owner));
    }

    private function rethrowSafe(Throwable $exception): never
    {
        if ($exception instanceof KaspiException || $exception instanceof ConnectionSetupException || $exception instanceof ConnectionException) {
            throw $exception;
        }
        throw new ConnectionSetupException(ConnectionSetupException::FAILED);
    }
}
