<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Connections\ConnectionException;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ConnectCommand extends Command
{
    protected $signature = 'kaspi-pay:connect';

    protected $description = 'Подключить Kaspi Pay через телефон менеджера и SMS';

    public function handle(ConnectionStore $connections, KaspiAuthenticator $authenticator): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Для подключения требуется интерактивный терминал.');
            return self::FAILURE;
        }

        $lock = null;
        try {
            $cache = Cache::store()->getStore();
            if ($cache instanceof LockProvider) {
                $lock = $cache->lock('kaspi-pay:connect', 900);
                if (! $lock->get()) {
                    $this->error('Подключение уже выполняется. Повторите позже.');
                    return self::FAILURE;
                }
            }

            $identity = $connections->identity(fn (): array => $authenticator->newIdentity());
            $phone = (string) $this->ask('Телефон менеджера Kaspi Pay');
            $challenge = $authenticator->begin($identity, $phone);
            $smsCode = (string) $this->secret('Код из SMS', false);
            if ($smsCode === '') {
                $this->error('Код из SMS не указан.');
                return self::FAILURE;
            }
            $session = $authenticator->confirm($identity, $challenge, $smsCode);
            $connections->saveSession($session);
            $this->info('Kaspi Pay подключён.');
            return self::SUCCESS;
        } catch (ConnectionException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (Throwable $exception) {
            // Bank payloads and exception messages may contain credentials.
            $this->error('Не удалось подключить Kaspi Pay. Проверьте данные и повторите попытку.');
            return self::FAILURE;
        } finally {
            $lock?->release();
        }
    }
}
