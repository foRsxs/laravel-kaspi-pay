<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Illuminate\Console\Command;
use Throwable;

class CheckConnectionCommand extends Command
{
    protected $signature = 'kaspi-pay:check';

    protected $description = 'Проверить подключение Kaspi Pay';

    public function handle(KaspiGateway $gateway): int
    {
        try {
            $gateway->checkConnection();
            $this->info('Подключение Kaspi Pay активно.');
            return self::SUCCESS;
        } catch (KaspiException $exception) {
            $message = in_array($exception->reason, [KaspiException::NOT_CONNECTED, KaspiException::SESSION_EXPIRED], true)
                ? 'Подключение Kaspi Pay недоступно. Выполните kaspi-pay:connect для повторного входа.'
                : $exception->getMessage();
            $this->error($message);
            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Не удалось проверить подключение Kaspi Pay.');
            return self::FAILURE;
        }
    }
}
