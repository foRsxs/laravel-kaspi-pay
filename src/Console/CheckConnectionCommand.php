<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Console;

use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Connections\Connection;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Connections\NotificationMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CheckConnectionCommand extends Command
{
    protected $signature = 'kaspi-pay:check {--notifications-only : Проверить сессию при включённых почтовых уведомлениях}';

    protected $description = 'Проверить подключение Kaspi Pay';

    public function handle(KaspiGateway $gateway, ConnectionStore $connections, NotificationMailer $mail): int
    {
        try {
            if ($this->option('notifications-only')) {
                $settings = $connections->notificationSettings();
                if ($settings['smtp'] === null || $settings['recipients'] === []) {
                    return self::SUCCESS;
                }
            }

            $gateway->checkConnection();
            $this->info('Подключение Kaspi Pay активно.');
            return self::SUCCESS;
        } catch (KaspiException $exception) {
            $requiresReconnect = in_array($exception->reason, [KaspiException::NOT_CONNECTED, KaspiException::SESSION_EXPIRED], true);
            $message = $requiresReconnect
                ? 'Подключение Kaspi Pay недоступно. Выполните kaspi-pay:connect для повторного входа.'
                : $exception->getMessage();
            $this->error($message);
            if ($requiresReconnect) {
                $this->notifyExpiredSession($connections, $mail);
            }
            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Не удалось проверить подключение Kaspi Pay.');
            return self::FAILURE;
        }
    }

    private function notifyExpiredSession(ConnectionStore $connections, NotificationMailer $mail): void
    {
        try {
            $settings = $connections->notificationSettings();
            if ($settings['smtp'] === null || $settings['recipients'] === []) {
                return;
            }

            Cache::lock('kaspi-pay:session-expiry-notification', 600)->get(function () use ($settings, $mail): void {
                $connection = Connection::query()->useWritePdo()
                    ->where('is_active', false)->whereNotNull('generation')
                    ->find(1, ['generation', 'expiry_notified_generation']);
                if ($connection === null || $connection->generation === $connection->expiry_notified_generation) {
                    return;
                }

                if (! $mail->send(
                    $settings['smtp'],
                    $settings['recipients'],
                    'Сессия Kaspi Pay истекла',
                    "Kaspi Pay отклонил сохранённую сессию.\n\n"
                        ."Переподключите счёт в панели Kaspi Pay или командой ниже. Для входа потребуется код из SMS.\n\n"
                        ."php artisan kaspi-pay:connect\n",
                )) {
                    $this->warn('Не удалось отправить уведомление об истечении сессии Kaspi Pay.');
                    return;
                }

                Connection::query()->whereKey(1)->where('generation', $connection->generation)
                    ->update(['expiry_notified_generation' => $connection->generation]);
            });
        } catch (Throwable) {
            $this->warn('Не удалось отправить уведомление об истечении сессии Kaspi Pay.');
        }
    }
}
