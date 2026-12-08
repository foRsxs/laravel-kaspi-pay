<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Forsxs\KaspiPay\Facades\KaspiPay;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

final class PackageTest extends TestCase
{
    public function testPackageRegistersItsCommandsAndTables(): void
    {
        self::assertInstanceOf(Payments::class, $this->app->make(Payments::class));
        self::assertTrue(Schema::hasTable('kaspi_pay_connections'));
        self::assertTrue(Schema::hasTable('kaspi_pay_operations'));

        $commands = Artisan::all();

        foreach (['connect', 'check', 'poll', 'reconcile'] as $command) {
            self::assertArrayHasKey('kaspi-pay:'.$command, $commands);
        }
    }

    public function testDashboardRoutesAreDisabledByDefault(): void
    {
        self::assertFalse(Route::has('kaspi-pay.dashboard'));
        self::assertFalse(Route::has('kaspi-pay.dashboard.history'));
    }

    public function testPollingScheduleIsOptIn(): void
    {
        $events = $this->app->make(Schedule::class)->events();
        self::assertCount(1, $events);
        self::assertStringContainsString('kaspi-pay:check', $events[0]->command);

        $this->app['config']->set('kaspi-pay.poll.enabled', true);
        $this->app->forgetInstance(Schedule::class);
        $events = $this->app->make(Schedule::class)->events();

        self::assertCount(2, $events);
        self::assertStringContainsString('kaspi-pay:poll', $events[1]->command);
        self::assertSame(5, $events[1]->repeatSeconds);
        self::assertTrue($events[1]->withoutOverlapping);
        self::assertTrue($events[1]->runInBackground);
    }

    public function testFacadeCreatesChecksAndRefundsAPaymentWithoutAnApplicationModel(): void
    {
        $connections = $this->app->make(ConnectionStore::class);
        $connections->identity(fn () => $this->app->make(KaspiAuthenticator::class)->newIdentity());
        $connections->saveSession([
            'tokenSN' => 'test-token',
            'vtokenSecret' => base64_encode(str_repeat('t', 32)),
            'profileId' => '42',
        ]);
        Http::fakeSequence()
            ->push(['StatusCode' => 0, 'Data' => ['QrOperationId' => 321, 'QrToken' => 'https://qr.kaspi.kz/example']])
            ->push(['Data' => ['QrOperationId' => 321, 'Status' => 'Processed', 'Amount' => 1500.5]])
            ->push(['StatusCode' => 0]);
        Event::fake([PaymentStatusChanged::class]);

        $reference = 'billing:5ab45cff-043a-4f7a-88da-00c4831288f5';
        self::assertSame('pending', KaspiPay::createQr($reference, '1500.50')->status);
        self::assertSame('1500.50', KaspiPay::find($reference)->amount);
        self::assertSame('paid', KaspiPay::refresh($reference)->status);
        self::assertSame('refunded', KaspiPay::refund($reference, '500.00', 'refund-1')->status);

        $payments = $this->app->make(Payments::class);
        self::assertSame('partial', $payments->find($reference)->refund_status);
        self::assertSame('1000.50', KaspiPay::history(search: $reference)->items()[0]->remainingRefundAmount());
        Http::assertSentCount(3);
        Event::assertDispatched(PaymentStatusChanged::class, fn (PaymentStatusChanged $event): bool =>
            $event->reference === $reference && $event->status === 'paid' && $event->refund === null);
    }
}
