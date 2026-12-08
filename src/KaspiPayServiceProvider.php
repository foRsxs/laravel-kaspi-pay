<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay;

use Forsxs\KaspiPay\Console\CheckConnectionCommand;
use Forsxs\KaspiPay\Console\ConnectCommand;
use Forsxs\KaspiPay\Console\PollPaymentsCommand;
use Forsxs\KaspiPay\Console\ReconcilePaymentCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class KaspiPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/kaspi-pay.php', 'kaspi-pay');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app['config']->get('kaspi-pay.dashboard.enabled')) {
            $this->loadViewsFrom(__DIR__.'/../resources/views', 'kaspi-pay');
            $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'kaspi-pay');
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/kaspi-pay.php' => config_path('kaspi-pay.php'),
        ], 'kaspi-pay-config');

        $this->commands([
            ConnectCommand::class,
            CheckConnectionCommand::class,
            PollPaymentsCommand::class,
            ReconcilePaymentCommand::class,
        ]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('kaspi-pay:check --notifications-only')
                ->everyFiveMinutes()
                ->withoutOverlapping(10)
                ->runInBackground();

            if ($this->app['config']->get('kaspi-pay.poll.enabled')) {
                $schedule->command('kaspi-pay:poll')
                    ->everyFiveSeconds()
                    ->withoutOverlapping(10)
                    ->runInBackground();
            }
        });
    }
}
