<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;

final class ConnectionNotificationTest extends TestCase
{
    private ArrayTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('mail.default', 'array');
        $this->transport = new ArrayTransport;
        Mail::extend('smtp', fn (): ArrayTransport => $this->transport);
        $this->saveSettings(['owner@example.com', 'ops@example.com']);
    }

    public function test_expired_session_sends_one_message_to_all_recipients(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 401);

        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(1, $this->transport->messages());
        $message = $this->transport->messages()->first()->getOriginalMessage();
        self::assertSame(['owner@example.com', 'ops@example.com'], array_map(
            static fn ($address): string => $address->getAddress(),
            $message->getTo(),
        ));
        self::assertSame('kaspi@example.com', $message->getFrom()[0]->getAddress());
        self::assertNotEmpty($message->getSubject());
        self::assertStringContainsString('php artisan kaspi-pay:connect', $message->getTextBody());
        self::assertStringNotContainsString('private-bank-token', $message->toString());
        self::assertStringNotContainsString(base64_encode(str_repeat('s', 32)), $message->toString());
    }

    public function test_subsequent_checks_do_not_resend_for_the_same_generation(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 401);

        $this->artisan('kaspi-pay:check')->assertFailed();
        $this->artisan('kaspi-pay:check')->assertFailed();
        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(1, $this->transport->messages());
        Http::assertSentCount(1);
    }

    public function test_mail_failure_is_retried_after_the_session_is_already_inactive(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 401);
        $attempts = 0;
        Mail::extend('smtp', function () use (&$attempts): ArrayTransport {
            if (++$attempts === 1) {
                throw new TransportException('private-transport-password');
            }

            return $this->transport;
        });

        $this->artisan('kaspi-pay:check')
            ->doesntExpectOutput('private-transport-password')
            ->assertFailed();
        self::assertNull($this->app->make(ConnectionStore::class)->active());
        self::assertCount(0, $this->transport->messages());

        $this->artisan('kaspi-pay:check')->assertFailed();
        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(1, $this->transport->messages());
        Http::assertSentCount(1);
    }

    public function test_check_during_an_in_flight_send_does_not_duplicate_the_message(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 401);
        $sendAttempts = 0;
        Event::listen(MessageSending::class, static function () use (&$sendAttempts): void {
            $sendAttempts++;
            if ($sendAttempts === 1) {
                self::assertSame(Command::FAILURE, Artisan::call('kaspi-pay:check'));
            }
        });

        self::assertSame(Command::FAILURE, Artisan::call('kaspi-pay:check'));

        self::assertSame(1, $sendAttempts);
        self::assertCount(1, $this->transport->messages());
    }

    public function test_reconnecting_allows_a_new_expiration_notification(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 401)->push([], 401);
        $this->artisan('kaspi-pay:check')->assertFailed();

        $this->connect();
        $this->artisan('kaspi-pay:check')->assertFailed();
        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(2, $this->transport->messages());
        Http::assertSentCount(2);
    }

    public function test_bank_unavailability_does_not_send_an_expiration_notification(): void
    {
        $this->connect();
        Http::fakeSequence()->push([], 503);

        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(0, $this->transport->messages());
        self::assertNotNull($this->app->make(ConnectionStore::class)->active());
    }

    public function test_first_run_without_a_saved_session_does_not_send_mail(): void
    {
        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(0, $this->transport->messages());
        Http::assertNothingSent();
    }

    public function test_empty_recipients_disable_mail_without_consuming_the_notification(): void
    {
        $this->saveSettings([]);
        $this->connect();
        Http::fakeSequence()->push([], 401);

        $this->artisan('kaspi-pay:check')->assertFailed();
        self::assertCount(0, $this->transport->messages());

        $this->saveSettings(['owner@example.com']);
        $this->artisan('kaspi-pay:check')->assertFailed();

        self::assertCount(1, $this->transport->messages());
        Http::assertSentCount(1);
    }

    public function test_upgrade_preserves_a_saved_session_and_enables_its_notification(): void
    {
        $migration = dirname(__DIR__).'/database/migrations/2026_12_07_000000_add_expiry_notification_to_kaspi_pay_connections_table.php';
        $options = ['--realpath' => true, '--path' => [$migration]];
        $this->artisan('migrate:rollback', $options)->assertSuccessful();
        $this->connect();
        $store = $this->app->make(ConnectionStore::class);
        $generation = $store->active()['generation'];

        $this->artisan('migrate', $options)->assertSuccessful();
        self::assertSame($generation, $store->active()['generation']);

        Http::fakeSequence()->push([], 401);
        $this->artisan('kaspi-pay:check')->assertFailed();
        self::assertCount(1, $this->transport->messages());
    }

    public function test_check_schedule_is_independent_of_polling(): void
    {
        $this->app->forgetInstance(Schedule::class);
        $events = $this->app->make(Schedule::class)->events();

        self::assertCount(1, $events);
        self::assertStringEndsWith(' kaspi-pay:check --notifications-only', $events[0]->command);
        self::assertSame('*/5 * * * *', $events[0]->expression);
        self::assertTrue($events[0]->withoutOverlapping);

        config()->set('kaspi-pay.poll.enabled', true);
        $this->app->forgetInstance(Schedule::class);
        $events = $this->app->make(Schedule::class)->events();

        self::assertCount(2, $events);
        self::assertCount(1, array_filter($events, static fn ($event): bool => str_contains($event->command, 'kaspi-pay:check')));
        self::assertCount(1, array_filter($events, static fn ($event): bool => str_contains($event->command, 'kaspi-pay:poll')));
    }

    public function test_scheduled_check_uses_saved_addresses(): void
    {
        $this->saveSettings(['billing@example.com']);
        $this->connect();
        Http::fakeSequence()->push([], 401);

        $this->artisan('kaspi-pay:check', ['--notifications-only' => true])->assertFailed();

        self::assertCount(1, $this->transport->messages());
        $message = $this->transport->messages()->first()->getOriginalMessage();
        self::assertSame('billing@example.com', $message->getTo()[0]->getAddress());
    }

    public function test_scheduled_check_skips_the_bank_when_the_saved_list_is_empty(): void
    {
        $this->saveSettings([]);
        $this->connect();

        $this->artisan('kaspi-pay:check', ['--notifications-only' => true])->assertSuccessful();

        Http::assertNothingSent();
        self::assertCount(0, $this->transport->messages());
    }

    public function test_upgrade_keeps_saved_recipients_before_smtp_is_configured(): void
    {
        $migration = dirname(__DIR__).'/database/migrations/2026_12_08_000001_add_notification_smtp_to_kaspi_pay_connections_table.php';
        $options = ['--realpath' => true, '--path' => [$migration]];
        $this->artisan('migrate:rollback', $options)->assertSuccessful();
        $this->connect();
        $this->artisan('migrate', $options)->assertSuccessful();

        self::assertSame([
            'recipients' => ['owner@example.com', 'ops@example.com'],
            'smtp' => null,
        ], $this->app->make(ConnectionStore::class)->notificationSettings());

        $this->artisan('kaspi-pay:check', ['--notifications-only' => true])->assertSuccessful();
        Http::assertNothingSent();
        self::assertCount(0, $this->transport->messages());
    }

    private function saveSettings(array $recipients): void
    {
        $this->app->make(ConnectionStore::class)->saveNotificationSettings($recipients, [
            'host' => 'smtp.example.com', 'port' => 587, 'scheme' => 'smtp',
            'username' => null, 'password' => null,
            'from_address' => 'kaspi@example.com', 'from_name' => 'Kaspi Pay',
        ]);
    }

    private function connect(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn (): array => $this->app->make(KaspiAuthenticator::class)->newIdentity());
        $store->saveSession([
            'tokenSN' => 'private-bank-token',
            'vtokenSecret' => base64_encode(str_repeat('s', 32)),
            'profileId' => 42,
        ]);
    }
}
