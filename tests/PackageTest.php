<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Forsxs\KaspiPay\Payments\Payments;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

    public function testPollingScheduleIsOptIn(): void
    {
        self::assertSame([], $this->app->make(Schedule::class)->events());

        $this->app['config']->set('kaspi-pay.poll.enabled', true);
        $this->app->forgetInstance(Schedule::class);
        $events = $this->app->make(Schedule::class)->events();

        self::assertCount(1, $events);
        self::assertStringContainsString('kaspi-pay:poll', $events[0]->command);
        self::assertSame(5, $events[0]->repeatSeconds);
        self::assertTrue($events[0]->withoutOverlapping);
        self::assertTrue($events[0]->runInBackground);
    }

    public function testContainerBoundPackageReconcilesAPaymentWithoutAnApplicationModel(): void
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
            ->push(['Data' => ['QrOperationId' => 321, 'Status' => 'Processed', 'Amount' => 1500.5]]);
        Event::fake([PaymentStatusChanged::class]);

        $reference = 'billing:5ab45cff-043a-4f7a-88da-00c4831288f5';
        $payments = $this->app->make(Payments::class);
        self::assertSame('pending', $payments->createQr($reference, '1500.50')->status);
        self::assertSame('1500.50', $payments->find($reference)->amount);
        self::assertSame('paid', $payments->refresh($reference)->status);
        Http::assertSentCount(2);
        Event::assertDispatched(PaymentStatusChanged::class, fn (PaymentStatusChanged $event): bool =>
            $event->reference === $reference && $event->status === 'paid');
    }
}
