<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Connections\ConnectionException;
use Forsxs\KaspiPay\Connections\ConnectionSetup;
use Forsxs\KaspiPay\Connections\ConnectionSetupException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class ConnectCommand extends Command
{
    protected $signature = 'kaspi-pay:connect';

    protected $description = 'Подключить Kaspi Pay через телефон менеджера и SMS';

    public function handle(ConnectionSetup $setup): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Для подключения требуется интерактивный терминал.');
            return self::FAILURE;
        }

        $id = null;
        $owner = Str::random(64);
        try {
            $phone = (string) $this->ask('Телефон менеджера Kaspi Pay');
            $id = $setup->begin($phone, $owner);
            while (true) {
                $smsCode = (string) $this->secret('Код из SMS', false);
                if ($smsCode === '') {
                    $this->error('Код из SMS не указан.');
                    return self::FAILURE;
                }
                try {
                    $setup->confirm($id, $owner, $smsCode);
                    break;
                } catch (KaspiException $exception) {
                    if ($exception->reason !== KaspiException::AUTH_REJECTED || ! $setup->isPending($id, $owner)) {
                        throw $exception;
                    }
                    $this->error('Код не принят. Повторите ввод кода из SMS.');
                }
            }
            $this->info('Kaspi Pay подключён.');
            return self::SUCCESS;
        } catch (ConnectionSetupException | ConnectionException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Не удалось подключить Kaspi Pay. Проверьте данные и повторите попытку.');
            return self::FAILURE;
        } finally {
            if ($id !== null) {
                $setup->cancel($id, $owner);
            }
        }
    }
}
