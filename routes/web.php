<?php

declare(strict_types=1);

use Forsxs\KaspiPay\Http\DashboardController;
use Forsxs\KaspiPay\Http\DashboardEnabled;
use Forsxs\KaspiPay\Http\NotificationSettingsController;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

Route::prefix(config('kaspi-pay.dashboard.path', 'kaspi-pay'))
    ->middleware([
        DashboardEnabled::class,
        'web',
        ...config('kaspi-pay.dashboard.middleware', ['auth']),
        ...(config('kaspi-pay.dashboard.access_middleware') ?: [Authorize::using('manageKaspiPay')]),
    ])
    ->name('kaspi-pay.dashboard')
    ->controller(DashboardController::class)
    ->group(function (): void {
        Route::get('/', 'show')->name('');
        Route::get('assets/dashboard.css', 'styles')->name('.styles');
        Route::get('history', 'history')->name('.history');
        Route::get('history/{operation}/refund', 'confirmRefund')
            ->whereNumber('operation')
            ->name('.refund.confirm');
        Route::post('history/{operation}/refund', 'refund')
            ->whereNumber('operation')
            ->name('.refund.submit');
        Route::post('connect', 'start')
            ->middleware(ThrottleRequests::class.':3,1,kaspi-pay-start:')
            ->name('.start');
        Route::post('confirm', 'confirm')
            ->middleware(ThrottleRequests::class.':8,1,kaspi-pay-confirm:')
            ->name('.confirm');
        Route::post('cancel', 'cancel')->name('.cancel');
        Route::post('check', 'check')
            ->middleware(ThrottleRequests::class.':10,1,kaspi-pay-check:')
            ->name('.check');
        Route::get('notifications', [NotificationSettingsController::class, 'show'])->name('.notifications');
        Route::post('notifications', [NotificationSettingsController::class, 'update'])->name('.notifications.save');
        Route::post('notifications/test', [NotificationSettingsController::class, 'test'])
            ->middleware(ThrottleRequests::class.':5,1,kaspi-pay-notification-test:')
            ->name('.notifications.test');
    });
