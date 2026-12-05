<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Connections\ConnectionSetup;
use Mockery;
use RuntimeException;

class ConnectionCommandsTest extends TestCase
{
    public function test_connect_uses_persisted_identity_and_hidden_sms(): void
    {
        $identity = ['privateKey' => 'original'];
        $this->app->make(ConnectionStore::class)->identity(fn () => $identity);
        $authenticator = Mockery::mock(KaspiAuthenticator::class);
        $authenticator->shouldNotReceive('newIdentity');
        $authenticator->shouldReceive('begin')->once()->with($identity, '77001234567')->andReturn(['challenge' => 'secret']);
        $authenticator->shouldReceive('confirm')->once()->with($identity, ['challenge' => 'secret'], '123456')->andReturn([
            'tokenSN' => 'private-bank-token',
            'vtokenSecret' => base64_encode('secret'),
            'profileId' => 123,
        ]);
        $this->app->instance(KaspiAuthenticator::class, $authenticator);

        $this->artisan('kaspi-pay:connect')
            ->expectsQuestion('Телефон менеджера Kaspi Pay', '77001234567')
            ->expectsQuestion('Код из SMS', '123456')
            ->expectsOutput('Kaspi Pay подключён.')
            ->doesntExpectOutput('private-bank-token')
            ->assertSuccessful();

        $this->assertSame('private-bank-token', $this->app->make(ConnectionStore::class)->active()['session']['tokenSN']);
    }

    public function test_bank_failure_does_not_expose_exception_or_replace_session(): void
    {
        $store = $this->app->make(ConnectionStore::class);
        $store->identity(fn () => ['privateKey' => 'original']);
        $session = ['tokenSN' => 'old-token', 'vtokenSecret' => base64_encode('secret'), 'profileId' => 123];
        $store->saveSession($session);
        $generation = $store->active()['generation'];
        $authenticator = Mockery::mock(KaspiAuthenticator::class);
        $authenticator->shouldReceive('begin')->once()->andThrow(new RuntimeException('private-bank-token 123456'));
        $this->app->instance(KaspiAuthenticator::class, $authenticator);

        $this->artisan('kaspi-pay:connect')
            ->expectsQuestion('Телефон менеджера Kaspi Pay', '77001234567')
            ->expectsOutput('Не удалось подключить Kaspi Pay. Проверьте данные и повторите попытку.')
            ->doesntExpectOutput('private-bank-token 123456')
            ->assertFailed();

        $this->assertSame($generation, $store->active()['generation']);
    }

    public function test_parallel_connect_is_rejected_before_authentication(): void
    {
        $authenticator = Mockery::mock(KaspiAuthenticator::class);
        $authenticator->shouldReceive('newIdentity')->once()->andReturn(['privateKey' => 'original']);
        $authenticator->shouldReceive('begin')->once()->andReturn(['challenge' => 'secret']);
        $this->app->instance(KaspiAuthenticator::class, $authenticator);
        $setup = $this->app->make(ConnectionSetup::class);
        $id = $setup->begin('77001234567', 'web-owner');
        $this->artisan('kaspi-pay:connect')
            ->expectsQuestion('Телефон менеджера Kaspi Pay', '77001234567')
            ->expectsOutput('Подключение уже выполняется. Повторите позже.')
            ->assertFailed();
        $this->assertTrue($setup->isPending($id, 'web-owner'));
    }

    public function test_connect_retries_rejected_sms_without_starting_another_flow(): void
    {
        $authenticator = Mockery::mock(KaspiAuthenticator::class);
        $authenticator->shouldReceive('newIdentity')->once()->andReturn(['privateKey' => 'original']);
        $authenticator->shouldReceive('begin')->once()->andReturn(['challenge' => 'secret']);
        $authenticator->shouldReceive('confirm')->once()->withArgs(fn ($identity, $challenge, $code) => $code === '000000')
            ->andThrow(new KaspiException(KaspiException::AUTH_REJECTED));
        $authenticator->shouldReceive('confirm')->once()->withArgs(fn ($identity, $challenge, $code) => $code === '123456')
            ->andReturn(['tokenSN' => 'bank-token', 'vtokenSecret' => base64_encode('secret'), 'profileId' => 123]);
        $this->app->instance(KaspiAuthenticator::class, $authenticator);

        $this->artisan('kaspi-pay:connect')
            ->expectsQuestion('Телефон менеджера Kaspi Pay', '77001234567')
            ->expectsQuestion('Код из SMS', '000000')
            ->expectsOutput('Код не принят. Повторите ввод кода из SMS.')
            ->expectsQuestion('Код из SMS', '123456')
            ->expectsOutput('Kaspi Pay подключён.')
            ->assertSuccessful();
    }

    public function test_empty_sms_cancels_the_flow(): void
    {
        $authenticator = Mockery::mock(KaspiAuthenticator::class);
        $authenticator->shouldReceive('newIdentity')->once()->andReturn(['privateKey' => 'original']);
        $authenticator->shouldReceive('begin')->once()->andReturn(['challenge' => 'secret']);
        $authenticator->shouldNotReceive('confirm');
        $this->app->instance(KaspiAuthenticator::class, $authenticator);

        $this->artisan('kaspi-pay:connect')
            ->expectsQuestion('Телефон менеджера Kaspi Pay', '77001234567')
            ->expectsQuestion('Код из SMS', '')
            ->expectsOutput('Код из SMS не указан.')
            ->assertFailed();
        $this->assertNull(\Forsxs\KaspiPay\Connections\Connection::findOrFail(1)->setup_id);
    }

    public function test_check_reports_safe_success(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('checkConnection')->once()->andReturn(['active' => true, 'tokenSN' => 'private-bank-token']);
        $this->app->instance(KaspiGateway::class, $gateway);

        $this->artisan('kaspi-pay:check')
            ->expectsOutput('Подключение Kaspi Pay активно.')
            ->doesntExpectOutput('private-bank-token')
            ->assertSuccessful();
    }

    public function test_check_reports_safe_failure(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('checkConnection')->once()->andThrow(new RuntimeException('private-bank-token'));
        $this->app->instance(KaspiGateway::class, $gateway);

        $this->artisan('kaspi-pay:check')
            ->expectsOutput('Не удалось проверить подключение Kaspi Pay.')
            ->doesntExpectOutput('private-bank-token')
            ->assertFailed();
    }

    public function test_expired_connection_prompts_for_new_authorization(): void
    {
        $gateway = Mockery::mock(KaspiGateway::class);
        $gateway->shouldReceive('checkConnection')->once()->andThrow(new KaspiException(KaspiException::SESSION_EXPIRED));
        $this->app->instance(KaspiGateway::class, $gateway);

        $this->artisan('kaspi-pay:check')
            ->expectsOutput('Подключение Kaspi Pay недоступно. Выполните kaspi-pay:connect для повторного входа.')
            ->assertFailed();
    }
}
