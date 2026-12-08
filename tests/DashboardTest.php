<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Bank\Protocol;
use Forsxs\KaspiPay\Connections\Connection;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Events\PaymentStatusChanged;
use Forsxs\KaspiPay\Payments\Operation;
use Illuminate\Auth\GenericUser;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Symfony\Component\Mailer\Exception\TransportException;

final class DashboardTest extends TestCase
{
    private const PATH = '/admin/integrations/kaspi-pay';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set([
            'app.locale' => 'ru',
            'auth.guards.staff' => ['driver' => 'session', 'provider' => 'users'],
            'kaspi-pay.dashboard.enabled' => true,
            'kaspi-pay.dashboard.path' => trim(self::PATH, '/'),
            'kaspi-pay.dashboard.middleware' => ['auth:staff'],
            'kaspi-pay.poll.enabled' => true,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('manageKaspiPay', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 5);
    }

    protected function configureDashboardAccess($app): void
    {
        $app['config']->set('kaspi-pay.dashboard.access_middleware', ['can:manage-payments', 'can:access-staff-panel']);
    }

    public function testDashboardUsesTheConfiguredGuardAndProtectsEveryAction(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->actingAs(new GenericUser(['id' => 6]), 'staff');

        foreach (['', '/history', '/notifications', '/assets/dashboard.css'] as $path) {
            $this->get(self::PATH.$path)->assertForbidden();
        }

        foreach (['/connect', '/confirm', '/cancel', '/check', '/notifications', '/notifications/test'] as $path) {
            $this->post(self::PATH.$path)->assertForbidden();
        }

        $this->asAdministrator();
        $this->get(self::PATH)->assertOk()->assertSee('Kaspi Pay')->assertSee('История платежей')
            ->assertSee('name="_token"', escape: false);
        $this->get(self::PATH.'/assets/dashboard.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=UTF-8');
        Http::assertNothingSent();
    }

    #[DefineEnvironment('configureDashboardAccess')]
    public function testDashboardUsesAllConfiguredAccessMiddleware(): void
    {
        Gate::define('manage-payments', static fn (GenericUser $user): bool => in_array($user->getAuthIdentifier(), [6, 7], true));
        Gate::define('access-staff-panel', static fn (GenericUser $user): bool => in_array($user->getAuthIdentifier(), [5, 6], true));

        $this->getJson(self::PATH)->assertUnauthorized();

        $this->asAdministrator();
        $this->get(self::PATH)->assertForbidden();
        $this->get(self::PATH.'/history')->assertForbidden();

        $this->actingAs(new GenericUser(['id' => 7]), 'staff');
        $this->get(self::PATH)->assertForbidden();
        $this->get(self::PATH.'/history')->assertForbidden();
        $this->post(self::PATH.'/check')->assertForbidden();

        $this->actingAs(new GenericUser(['id' => 6]), 'staff');
        $this->get(self::PATH)->assertOk();
        $this->get(self::PATH.'/history')->assertOk();
    }

    public function testConfigDisablesAnAlreadyRegisteredDashboard(): void
    {
        $this->asAdministrator();
        config(['kaspi-pay.dashboard.enabled' => false]);
        $this->get(self::PATH)->assertNotFound();
        $this->post(self::PATH.'/connect', ['phone' => '7001234567'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function testDashboardRequiresCsrfOutsideTheTestEnvironment(): void
    {
        $this->app->instance('env', 'local');
        $this->asAdministrator();

        $this->post(self::PATH.'/connect', ['phone' => '7001234567'])->assertStatus(419);
        $this->post(self::PATH.'/notifications', ['notification_recipients' => 'ops@example.com'])->assertStatus(419);
        $this->post(self::PATH.'/notifications/test', ['test_address' => 'ops@example.com'])->assertStatus(419);
        Http::assertNothingSent();
    }

    public function testNotificationPageSavesSmtpAndRecipientsWithoutExposingThePassword(): void
    {
        $this->asAdministrator();
        $this->get(self::PATH)->assertOk()
            ->assertSee('Почтовые уведомления')->assertDontSee('name="password"', escape: false);

        $this->get(self::PATH.'/notifications')->assertOk()->assertSee('Настройки SMTP');
        $this->post(self::PATH.'/notifications', $this->smtpForm([
            'notification_recipients' => " owner@example.com, ops@example.com\nowner@example.com ",
        ]))->assertRedirect(self::PATH.'/notifications')->assertSessionHas('kaspi-pay.notifications_saved', true);

        $connections = $this->app->make(ConnectionStore::class);
        $settings = $connections->notificationSettings();
        self::assertSame(['owner@example.com', 'ops@example.com'], $settings['recipients']);
        self::assertSame('dashboard-smtp-password', $settings['smtp']['password']);
        self::assertStringNotContainsString('dashboard-smtp-password', Connection::findOrFail(1)->getRawOriginal('notification_smtp'));
        $this->get(self::PATH.'/notifications')->assertOk()->assertSee('Настройки писем сохранены.')
            ->assertSee('owner@example.com')->assertSee('ops@example.com')->assertDontSee('dashboard-smtp-password');

        $this->post(self::PATH.'/notifications', $this->smtpForm(['notification_recipients' => '', 'password' => '']))
            ->assertRedirect(self::PATH.'/notifications');
        $settings = $connections->notificationSettings();
        self::assertSame([], $settings['recipients']);
        self::assertSame('dashboard-smtp-password', $settings['smtp']['password']);
        self::assertSame('disconnected', $connections->status()['state']);
        Http::assertNothingSent();
    }

    public function testDashboardRejectsInvalidNotificationRecipientsAndRetainsTheSavedList(): void
    {
        $this->asAdministrator();
        $this->post(self::PATH.'/notifications', $this->smtpForm())->assertRedirect(self::PATH.'/notifications');

        $this->post(self::PATH.'/notifications', $this->smtpForm([
            'notification_recipients' => 'ops@example.com, invalid', 'password' => 'unsaved-smtp-secret',
        ]))->assertRedirect(self::PATH.'/notifications')
            ->assertSessionHasErrorsIn('mailSettings', ['notification_recipients'])->assertSessionMissing('_old_input.password');

        $this->get(self::PATH.'/notifications')->assertOk()
            ->assertSee('Введите корректные email-адреса', escape: false)->assertSee('ops@example.com, invalid')
            ->assertDontSee('unsaved-smtp-secret');
        self::assertSame(['owner@example.com'], $this->app->make(ConnectionStore::class)->notificationSettings()['recipients']);
        Http::assertNothingSent();
    }

    public function testChangingTheSmtpEndpointRequiresItsOwnPassword(): void
    {
        $this->asAdministrator();
        $this->post(self::PATH.'/notifications', $this->smtpForm())->assertRedirect(self::PATH.'/notifications');

        $this->post(self::PATH.'/notifications', $this->smtpForm(['host' => 'other.example.com', 'password' => '']))
            ->assertSessionHasErrorsIn('mailSettings', ['password']);

        $smtp = $this->app->make(ConnectionStore::class)->notificationSettings()['smtp'];
        self::assertSame('smtp.example.com', $smtp['host']);
        self::assertSame('dashboard-smtp-password', $smtp['password']);
    }

    public function testNotificationPageSendsATestMessageWithTheSavedSmtp(): void
    {
        $this->asAdministrator();
        config()->set('mail.default', 'array');
        $transport = new ArrayTransport;
        Mail::extend('smtp', static function (array $config) use ($transport): ArrayTransport {
            self::assertSame('smtp.example.com', $config['host']);
            self::assertSame(465, $config['port']);
            self::assertSame('smtps', $config['scheme']);
            self::assertSame('mailer@example.com', $config['username']);
            self::assertSame('dashboard-smtp-password', $config['password']);

            return $transport;
        });

        $this->post(self::PATH.'/notifications/test', ['test_address' => 'test@example.com'])
            ->assertSessionHasErrorsIn('testMail', ['test_address']);
        $this->post(self::PATH.'/notifications', $this->smtpForm())->assertRedirect(self::PATH.'/notifications');
        $this->post(self::PATH.'/notifications/test', ['test_address' => 'test@example.com'])
            ->assertRedirect(self::PATH.'/notifications#kp-mail-test-title')
            ->assertSessionHas('kaspi-pay.notifications_test_sent', true);

        self::assertCount(1, $transport->messages());
        $message = $transport->messages()->first()->getOriginalMessage();
        self::assertSame('test@example.com', $message->getTo()[0]->getAddress());
        self::assertSame('sender@example.com', $message->getFrom()[0]->getAddress());
        self::assertSame('Проверка почты Kaspi Pay', $message->getSubject());
        self::assertNull(Connection::findOrFail(1)->expiry_notified_generation);
        Http::assertNothingSent();
    }

    public function testNotificationPageReportsASafeTestDeliveryFailure(): void
    {
        $this->asAdministrator();
        Mail::extend('smtp', static function (): never {
            throw new TransportException('private-transport-response');
        });

        $this->post(self::PATH.'/notifications', $this->smtpForm())->assertRedirect(self::PATH.'/notifications');
        $this->post(self::PATH.'/notifications/test', ['test_address' => 'test@example.com'])
            ->assertSessionHasErrorsIn('testMail', ['test_address']);
        $this->get(self::PATH.'/notifications')->assertOk()->assertSee('Не удалось отправить тестовое письмо')
            ->assertDontSee('private-transport-response');
    }

    public function testBrowserConnectsBySmsWithoutFlashingTheCodeOrCredentials(): void
    {
        $this->asAdministrator();
        $auth = Mockery::mock(KaspiAuthenticator::class);
        $identity = ['privateKey' => 'dashboard-device-secret'];
        $challenge = ['userToken' => 'dashboard-challenge-secret'];
        $auth->shouldReceive('newIdentity')->once()->andReturn($identity);
        $auth->shouldReceive('begin')->once()->with($identity, '7001234567')->andReturn($challenge);
        $auth->shouldReceive('confirm')->once()->with($identity, $challenge, '918274')
            ->andThrow(new KaspiException(KaspiException::AUTH_REJECTED));
        $auth->shouldReceive('confirm')->once()->with($identity, $challenge, '123456')->andReturn($this->bankSession());
        $this->app->instance(KaspiAuthenticator::class, $auth);

        $this->post(self::PATH.'/connect', ['phone' => 'invalid'])->assertSessionHasErrors('phone');
        $this->post(self::PATH.'/connect', ['phone' => '+7 (700) 123-45-67'])
            ->assertRedirect(self::PATH)->assertSessionHas('kaspi-pay.dashboard_attempt');
        $this->keepBrowserSession();
        $this->get(self::PATH)->assertOk()->assertSee('id="kp-code"', escape: false)
            ->assertDontSee('dashboard-challenge-secret');
        $this->post(self::PATH.'/confirm', ['code' => 'not-a-code'])->assertRedirect(self::PATH)
            ->assertSessionHas('kaspi-pay.error', 'invalid_code')->assertSessionMissing('_old_input.code');
        $this->post(self::PATH.'/confirm', ['code' => '918274'])->assertRedirect(self::PATH)
            ->assertSessionHas('kaspi-pay.error', 'invalid_code')->assertSessionMissing('_old_input.code');
        $this->get(self::PATH)->assertOk()->assertDontSee('918274')->assertSee('id="kp-code"', escape: false);
        $this->post(self::PATH.'/confirm', ['code' => '123456'])->assertRedirect(self::PATH)
            ->assertSessionHas('kaspi-pay.notice', 'connected')->assertSessionMissing('kaspi-pay.dashboard_attempt');

        $this->get(self::PATH)->assertOk()->assertSee('ТОО Пример')->assertSee('+7 *** *** 45 67')
            ->assertDontSee('77001234567')->assertDontSee('dashboard-bank-secret')
            ->assertDontSee('dashboard-device-secret');
        Http::assertNothingSent();
    }

    public function testSmsCannotBeRequestedRepeatedlyAfterTransientErrors(): void
    {
        $this->asAdministrator();
        $auth = Mockery::mock(KaspiAuthenticator::class);
        $auth->shouldReceive('newIdentity')->once()->andReturn(['privateKey' => 'dashboard-device-secret']);
        $auth->shouldReceive('begin')->times(3)->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $this->app->instance(KaspiAuthenticator::class, $auth);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->post(self::PATH.'/connect', ['phone' => '7001234567'])
                ->assertSessionHas('kaspi-pay.error', 'unavailable');
        }
        $this->post(self::PATH.'/connect', ['phone' => '7001234567'])->assertTooManyRequests();
    }

    public function testConfirmedAccountCanBeCheckedAndExpiredAccountCanBeReconnected(): void
    {
        $this->asAdministrator();
        $connections = $this->app->make(ConnectionStore::class);
        $auth = $this->app->make(KaspiAuthenticator::class);
        $identity = $connections->identity(fn (): array => $auth->newIdentity());
        $connections->saveSession($this->bankSession());
        Http::fake([
            Protocol::QRPAY.'/v02/history/operations' => Http::sequence()
                ->push(['StatusCode' => 0])
                ->push([], 503)
                ->push(['StatusCode' => -101001]),
        ]);
        $this->post(self::PATH.'/check')->assertRedirect(self::PATH)
            ->assertSessionHas('kaspi-pay.notice', 'verified');
        self::assertNotNull($connections->status()['verified_at']);
        $this->post(self::PATH.'/check')->assertSessionHas('kaspi-pay.error', 'unavailable');
        self::assertSame('active', $connections->status()['state']);
        $this->post(self::PATH.'/check')->assertRedirect(self::PATH)
            ->assertSessionHas('kaspi-pay.error', 'session_expired');
        self::assertSame('expired', $connections->status()['state']);
        $this->get(self::PATH)->assertOk()->assertSee('Переподключить');

        $replacement = $this->bankSession();
        $replacement['tokenSN'] = 'new-dashboard-session';
        $auth = Mockery::mock(KaspiAuthenticator::class);
        $auth->shouldReceive('begin')->once()->with($identity, '7001234567')->andReturn(['processId' => 'test']);
        $auth->shouldReceive('confirm')->once()->andReturn($replacement);
        $this->app->instance(KaspiAuthenticator::class, $auth);
        $this->get(self::PATH.'?connect=1')->assertOk()->assertSee('id="kp-phone"', escape: false);
        $this->post(self::PATH.'/connect', ['phone' => '7001234567'])->assertRedirect(self::PATH);
        $this->keepBrowserSession();
        $this->post(self::PATH.'/confirm', ['code' => '123456'])->assertSessionHas('kaspi-pay.notice', 'connected');
        self::assertSame('new-dashboard-session', $connections->active()['session']['tokenSN']);
        Http::assertSentCount(3);
    }

    public function testReconnectRejectsAnotherAccountAndKeepsTheCurrentSession(): void
    {
        $this->asAdministrator();
        $connections = $this->app->make(ConnectionStore::class);
        $connections->identity(fn (): array => ['privateKey' => 'existing-device']);
        $connections->saveSession($this->bankSession());
        $oldGeneration = $connections->active()['generation'];
        $otherAccount = $this->bankSession();
        $otherAccount['organizationId'] = 99;
        $auth = Mockery::mock(KaspiAuthenticator::class);
        $auth->shouldReceive('begin')->once()->andReturn(['processId' => 'test']);
        $auth->shouldReceive('confirm')->once()->andReturn($otherAccount);
        $this->app->instance(KaspiAuthenticator::class, $auth);

        $this->post(self::PATH.'/connect', ['phone' => '7001234567'])->assertRedirect(self::PATH);
        $this->keepBrowserSession();
        $this->post(self::PATH.'/confirm', ['code' => '123456'])
            ->assertSessionHas('kaspi-pay.error', 'account_mismatch');
        self::assertSame($oldGeneration, $connections->active()['generation']);
    }

    public function testDashboardReportsAutoreconciliationAndRendersTheExistingPaymentJournal(): void
    {
        $this->asAdministrator();
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(9, 42));
        $this->artisan('kaspi-pay:poll')->assertSuccessful();

        $this->get(self::PATH)->assertOk()->assertSee('Автосверка')->assertSee('24.11.2026 09:42');

        Operation::create([
            'reference' => 'billing-paid-01', 'type' => 'qr', 'amount' => '1500.50', 'status' => 'paid',
            'operation_id' => '12345', 'receipt_url' => 'https://kaspi.kz/receipt/test',
            'qr_url' => 'https://qr.kaspi.kz/secret-qr-token', 'comment' => 'secret-invoice-comment',
        ]);
        Operation::create(['reference' => 'pending-02', 'type' => 'invoice', 'amount' => '500.00', 'status' => 'pending']);
        Operation::create([
            'reference' => 'billing-paid-unsafe-receipt', 'type' => 'qr', 'amount' => '20.00', 'status' => 'paid',
            'receipt_url' => 'https://example.test/unknown-receipt',
        ]);

        $this->get(self::PATH.'/history?search=billing&status=paid')->assertOk()
            ->assertSee('billing-paid-01')->assertSee('12345')->assertSee('1500.50')->assertSee('https://kaspi.kz/receipt/test')
            ->assertDontSee('pending-02')->assertDontSee('secret-qr-token')->assertDontSee('secret-invoice-comment')
            ->assertDontSee('unknown-receipt');
        self::assertSame(3, Operation::count());
        Http::assertNothingSent();
    }

    public function testHistoryNumberedPaginationKeepsSearchAndStatusFilters(): void
    {
        $this->asAdministrator();
        $this->get(self::PATH.'/history')->assertOk()
            ->assertSee('Платежи не найдены')
            ->assertDontSee('Здесь появятся платежи, созданные через это подключение.')
            ->assertDontSee('class="kp-pagination"', escape: false);
        $this->get(self::PATH.'/history?search=missing')->assertOk()
            ->assertSee(__('kaspi-pay::dashboard.history.empty_filtered'));

        for ($number = 1; $number <= 351; $number++) {
            Operation::create([
                'reference' => sprintf('billing-%03d', $number),
                'type' => 'qr', 'amount' => '20.00', 'status' => 'paid',
            ]);
        }
        Operation::create(['reference' => 'billing-pending', 'type' => 'qr', 'amount' => '20.00', 'status' => 'pending']);
        Operation::create(['reference' => 'unrelated', 'type' => 'qr', 'amount' => '20.00', 'status' => 'paid']);

        $firstPage = $this->get(self::PATH.'/history?search=billing&status=paid')->assertOk()
            ->assertSee('billing-351')->assertDontSee('billing-326')
            ->assertDontSee('billing-pending')->assertDontSee('unrelated')
            ->assertSee('aria-current="page"', escape: false)
            ->assertSee('kp-pagination-ellipsis', escape: false);
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$firstPage->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $links = (new \DOMXPath($document))->query('//nav[contains(@class, "kp-pagination")]//a[normalize-space(.)="2"]');
        self::assertCount(1, $links);
        $nextPageUrl = $links->item(0)->getAttribute('href');
        parse_str(parse_url($nextPageUrl, PHP_URL_QUERY), $query);
        self::assertSame(['search' => 'billing', 'status' => 'paid', 'page' => '2'], $query);

        $this->get($nextPageUrl)->assertOk()->assertSee('billing-326')->assertDontSee('billing-351')
            ->assertDontSee('billing-pending')->assertDontSee('unrelated')
            ->assertSee('aria-current="page">2</span>', escape: false);
        Http::assertNothingSent();
    }

    public function testUpgradeKeepsTheAlreadyConnectedAccountAndJournal(): void
    {
        $this->artisan('migrate:rollback', [
            '--realpath' => true,
            '--path' => [dirname(__DIR__).'/database/migrations/2026_11_24_000000_add_connection_setup_to_kaspi_pay_connections_table.php'],
        ])->assertSuccessful();
        self::assertFalse(Schema::hasColumn('kaspi_pay_connections', 'setup_challenge'));
        $connections = $this->app->make(ConnectionStore::class);
        $connections->identity(fn (): array => ['privateKey' => 'existing-device']);
        $connections->saveSession($this->bankSession());
        Operation::create(['reference' => 'previous-payment', 'type' => 'qr', 'amount' => '20.00', 'status' => 'paid']);

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        self::assertSame('active', $connections->status()['state']);
        self::assertSame('existing-device', $connections->active()['identity']['privateKey']);
        self::assertTrue(Operation::where('reference', 'previous-payment')->exists());
    }

    public function testHistoryRefundUsesTheEnteredAmountAndAllowsTheRemainingBalance(): void
    {
        $this->asAdministrator();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('98765', '450.49')->ordered()
            ->andReturn(['StatusCode' => 0]);
        $gateway->shouldReceive('refund')->once()->with('98765', '2000.01')->ordered()
            ->andReturn(['StatusCode' => 0]);
        $this->app->instance(KaspiGateway::class, $gateway);
        Event::fake([PaymentStatusChanged::class]);

        $payment = $this->refundPayment();
        $unpaid = Operation::create(['reference' => 'unpaid-invoice', 'type' => 'invoice', 'amount' => '90.00', 'status' => 'pending']);
        $path = self::PATH.'/history/'.$payment->id.'/refund';
        $history = self::PATH.'/history';

        $this->get($history)->assertOk()->assertSee($path, escape: false)
            ->assertSeeText('Возврат: refund-payment')->assertDontSee('kp-refund-total')
            ->assertDontSee(self::PATH.'/history/'.$unpaid->id.'/refund', escape: false);
        $form = $this->get($path)->assertOk()->assertSee('2450.50')->assertSee('refund-payment')
            ->assertSee('name="_token"', escape: false)->assertSee('name="amount"', escape: false);
        $reference = $this->refundReference($form);
        self::assertNull($payment->refresh()->refund_status);
        Event::assertNotDispatched(PaymentStatusChanged::class);

        $this->post($path, ['amount' => '450,49', 'refund_reference' => $reference, 'operation_id' => '4567'])
            ->assertRedirect($history.'?search=98765')
            ->assertSessionHas('kaspi-pay.refund_status', 'refunded');
        self::assertSame('paid', $payment->refresh()->status);
        self::assertSame('partial', $payment->refund_status);
        $this->post($path, ['amount' => '450.490', 'refund_reference' => $reference])
            ->assertSessionHas('kaspi-pay.refund_status', 'refunded');
        Event::assertDispatchedTimes(PaymentStatusChanged::class, 1);
        Event::assertDispatched(PaymentStatusChanged::class, static fn (PaymentStatusChanged $event) =>
            $event->reference === 'refund-payment' && $event->refundStatus === 'partial'
            && $event->refund['reference'] === $reference && $event->refund['amount'] === '450.49');
        $this->get($history)->assertOk()->assertSee($path, escape: false)
            ->assertSeeText('Возвращено: 450.49 KZT')->assertSeeText('Остаток: 2000.01 KZT');

        $remainderReference = $this->refundReference($this->get($path)->assertOk()->assertSee('2000.01'));
        self::assertNotSame($reference, $remainderReference);
        $this->post($path, ['amount' => '2000.02', 'refund_reference' => $remainderReference])
            ->assertRedirect($path)->assertSessionHasErrors(['amount' => __('kaspi-pay::dashboard.validation.refund_exceeds_remaining')])
            ->assertSessionHas('_old_input.amount', '2000.02');
        $this->get($path)->assertOk()->assertSee(__('kaspi-pay::dashboard.validation.refund_exceeds_remaining'))
            ->assertSee('value="2000.02"', escape: false);

        $this->post($path, ['amount' => '2000.01', 'refund_reference' => $remainderReference])
            ->assertRedirect($history.'?search=98765')->assertSessionHas('kaspi-pay.refund_status', 'refunded');
        $payment->refresh();
        self::assertSame('refunded', $payment->refund_status);
        self::assertSame('0.00', $payment->remainingRefundAmount());
        $this->get($history)->assertOk()->assertDontSee($path, escape: false)
            ->assertSeeText('Возвращено: 2450.50 KZT')->assertSeeText('Остаток: 0.00 KZT');
        Event::assertDispatchedTimes(PaymentStatusChanged::class, 2);
    }

    public function testRefundFormRequiresAValidAmountAndConfirmationReference(): void
    {
        $this->asAdministrator();
        $payment = $this->refundPayment();
        $path = self::PATH.'/history/'.$payment->id.'/refund';
        $reference = $this->refundReference($this->get($path)->assertOk());

        foreach ([null, '0', '-1', '1,2,3', ['12.00'], str_repeat('9', 33)] as $amount) {
            $this->post($path, ['amount' => $amount, 'refund_reference' => $reference])
                ->assertRedirect($path)->assertSessionHasErrors(['amount' => __('kaspi-pay::dashboard.validation.refund_amount')]);
        }
        $this->post($path, ['amount' => '10.00', 'refund_reference' => 'not-a-uuid'])
            ->assertRedirect($path)->assertSessionHasErrors(['amount' => __('kaspi-pay::dashboard.validation.refund_reference_conflict')]);
        $this->get($path)->assertOk()->assertSee(__('kaspi-pay::dashboard.validation.refund_reference_conflict'));
        self::assertNull($payment->refresh()->refund_status);
        Http::assertNothingSent();
    }

    public function testUnknownRefundOutcomeRemainsInTheJournalAndBlocksRepeatAttempts(): void
    {
        $this->asAdministrator();
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('refund')->once()->with('98765', '100.00')
            ->andThrow(new KaspiException(KaspiException::UNAVAILABLE));
        $this->app->instance(KaspiGateway::class, $gateway);

        $payment = $this->refundPayment();
        $path = self::PATH.'/history/'.$payment->id.'/refund';

        $input = ['amount' => '100.00', 'refund_reference' => $this->refundReference($this->get($path)->assertOk())];
        $this->post($path, $input)->assertSessionHas('kaspi-pay.refund_status', 'review');
        $this->get($path)->assertRedirect()->assertSessionHas('kaspi-pay.refund_status', 'review');
        $this->post($path, $input)->assertSessionHas('kaspi-pay.refund_status', 'review');
        $this->post($path, ['amount' => '50.00', 'refund_reference' => (string) Str::uuid()])
            ->assertSessionHas('kaspi-pay.refund_status', 'review');
        self::assertSame('review', $payment->refresh()->refund_status);
        $this->get(self::PATH.'/history')->assertOk()->assertSee('Требует проверки')
            ->assertDontSee($path, escape: false);
    }

    public function testRefundConfirmationAndSubmissionRequireTheDashboardPermissionAndCsrf(): void
    {
        $payment = $this->refundPayment();
        $path = self::PATH.'/history/'.$payment->id.'/refund';
        $this->getJson($path)->assertUnauthorized();

        $this->actingAs(new GenericUser(['id' => 6]), 'staff');
        $this->get($path)->assertForbidden();
        $this->post($path)->assertForbidden();

        $this->asAdministrator();
        $this->app->instance('env', 'local');
        $this->post($path)->assertStatus(419);
        self::assertNull($payment->refresh()->refund_status);
        Http::assertNothingSent();
    }

    private function refundPayment(): Operation
    {
        return Operation::create([
            'reference' => 'refund-payment', 'type' => 'qr', 'amount' => '2450.50',
            'operation_id' => '98765', 'status' => 'paid',
        ]);
    }

    private function refundReference(TestResponse $form): string
    {
        preg_match('/name="refund_reference"\s+value="([^"]+)"/', $form->getContent(), $match);
        self::assertNotEmpty($match[1] ?? null);

        return $match[1];
    }

    private function asAdministrator(): void
    {
        $this->actingAs(new GenericUser(['id' => 5]), 'staff');
    }

    private function smtpForm(array $overrides = []): array
    {
        return array_replace([
            'host' => 'smtp.example.com', 'port' => '465', 'scheme' => 'smtps',
            'username' => 'mailer@example.com', 'password' => 'dashboard-smtp-password',
            'from_address' => 'sender@example.com', 'from_name' => 'Kaspi Pay',
            'notification_recipients' => 'owner@example.com',
        ], $overrides);
    }

    private function keepBrowserSession(): void
    {
        $this->withCookie(config('session.cookie'), $this->app['session.store']->getId());
    }

    private function bankSession(): array
    {
        return [
            'tokenSN' => 'dashboard-bank-secret',
            'vtokenSecret' => base64_encode(str_repeat('b', 32)),
            'profileId' => 42,
            'organizationId' => 77,
            'orgName' => 'ТОО Пример',
            'phone' => '+7 700 123 45 67',
        ];
    }
}
