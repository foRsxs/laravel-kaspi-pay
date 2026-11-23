<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Tests;

use Forsxs\KaspiPay\Bank\KaspiAuthenticator;
use Forsxs\KaspiPay\Bank\KaspiException;
use Forsxs\KaspiPay\Bank\KaspiGateway;
use Forsxs\KaspiPay\Bank\Protocol;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;

class BankHttpTest extends TestCase
{
    public function test_complete_authorization_preserves_cookie_and_derives_shared_secret(): void
    {
        $auth = new KaspiAuthenticator();
        $identity = $auth->newIdentity();
        $server = Protocol::keyPair();
        $secret = null;
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls, &$secret, $server, $identity) {
            $calls++;
            $payload = json_decode($request->body(), true);
            if ($calls === 1) {
                self::assertSame('2', $payload['Data']['auth']);
                return Http::response(['meta' => ['pId' => 'process-1']], 200, ['Set-Cookie' => 'user_token=private-cookie; Path=/']);
            }
            if ($calls === 2) {
                self::assertStringContainsString('user_token=private-cookie', $request->header('Cookie')[0]);
                self::assertSame('7001234567', $payload['data']['phoneNumber']);
                return Http::response(['view' => ['code' => 'EnterOtp']]);
            }
            if ($calls === 3) {
                self::assertSame('123456', $payload['data']['userOtp']);
                return Http::response(['data' => ['type' => 'kpDeviceRegistration']]);
            }
            if ($calls === 4) {
                self::assertSame(Protocol::ENTRANCE.'/api/v1/kpentrance/finish', $request->url());
                self::assertSame(1, openssl_verify($payload['signed']['data'], base64_decode($payload['signed']['sign']), Protocol::publicPem($identity['publicKey']), OPENSSL_ALGO_SHA256));
                $secret = openssl_pkey_derive(Protocol::publicPem($payload['guard']['x509']), $server['privateKey'], 32);
                return Http::response(['success' => true, 'data' => ['tokenSN' => 'secret-token', 'x509' => $server['publicKey']]]);
            }
            self::assertSame(Protocol::MTOKEN.'/v08/organizations/org-context-otp', $request->url());
            self::assertSame(Protocol::tokenMac('secret-token', $secret), $request->header('X-Kb-TokenSnMac')[0]);
            return Http::response(['Data' => ['Current' => ['ProfileId' => 42, 'OrganizationId' => 7, 'OrganizationName' => 'Shop']]]);
        });
        $challenge = $auth->begin($identity, '+7 (700) 123-45-67');
        $session = $auth->confirm($identity, $challenge, '123456');
        self::assertSame(base64_encode($secret), $session['vtokenSecret']);
        self::assertSame(42, $session['profileId']);
        self::assertSame('Shop', $session['orgName']);
        self::assertSame('7001234567', $session['phone']);
        Http::assertSentCount(5);
    }

    public function test_auth_rejection_does_not_expose_raw_bank_response(): void
    {
        Http::fakeSequence()->push(['meta' => ['pId' => 'id']])->push(['view' => ['onOpenAlarm' => ['error' => ['label' => 'private-data']]]]);
        $auth = new KaspiAuthenticator();
        try {
            $auth->begin($auth->newIdentity(), '7001234567');
            self::fail('Expected rejection');
        } catch (KaspiException $exception) {
            self::assertSame(KaspiException::AUTH_REJECTED, $exception->reason);
            self::assertStringNotContainsString('private-data', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    public function test_qr_sends_exact_amount_bytes_and_valid_signature_and_returns_raw_response(): void
    {
        $identity = (new KaspiAuthenticator())->newIdentity();
        $store = $this->store($identity);
        $bank = ['StatusCode' => 0, 'Data' => ['QrToken' => 'https://qr.kaspi.kz/token', 'QrOperationId' => 123]];
        Http::fake(function (Request $request, array $options) use ($identity, $bank) {
            self::assertStringContainsString('"PaymentAmount":123456789012345678.90', $request->body());
            self::assertFalse($options['allow_redirects']);
            $lines = [];
            foreach (explode(',', $request->header('X-SH')[0]) as $name) {
                $lines[] = strtolower($name).':'.($name === 'url' ? strtolower($request->url()) : $request->header($name)[0]);
            }
            $digest = hash('sha256', implode("\n", $lines)."\n".$request->body(), true);
            self::assertSame(1, openssl_verify($digest, base64_decode($request->header('X-Sign')[0]), Protocol::publicPem($identity['publicKey']), OPENSSL_ALGO_SHA256));
            return Http::response($bank);
        });
        self::assertSame($bank, (new KaspiGateway($store))->createQr('123456789012345678.90'));
        Http::assertSentCount(1);
    }

    public function test_expired_session_invalidates_only_its_generation(): void
    {
        $store = $this->store((new KaspiAuthenticator())->newIdentity());
        $store->shouldReceive('invalidate')->once()->with('generation');
        Http::fakeSequence()->push(['StatusCode' => '-101001']);
        $this->expectException(KaspiException::class);
        $this->expectExceptionMessage('Сессия Kaspi Pay истекла');
        (new KaspiGateway($store))->createQr('1.00');
    }

    public function test_no_connection_stops_before_http(): void
    {
        $store = Mockery::mock(ConnectionStore::class);
        $store->shouldReceive('active')->once()->andReturnNull();
        try {
            (new KaspiGateway($store))->createQr('1.00');
            self::fail('Expected missing connection');
        } catch (KaspiException $exception) {
            self::assertSame(KaspiException::NOT_CONNECTED, $exception->reason);
        }
        Http::assertNothingSent();
    }

    public function test_transport_error_has_no_sensitive_cause_and_is_not_retried(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('private-token private-url');
        });
        try {
            (new KaspiGateway($this->store((new KaspiAuthenticator())->newIdentity())))->createQr('1.00');
            self::fail('Expected unavailable');
        } catch (KaspiException $exception) {
            self::assertSame(KaspiException::UNAVAILABLE, $exception->reason);
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('private-', $exception->getMessage());
        }
        self::assertSame(1, $calls);
    }

    public function test_check_returns_safe_summary_after_generation_is_verified(): void
    {
        $store = $this->store((new KaspiAuthenticator())->newIdentity());
        $store->shouldReceive('markVerified')->once()->with('generation')->andReturnTrue();
        Http::fakeSequence()->push(['StatusCode' => 0, 'Data' => ['private-history']]);
        self::assertSame(['active' => true, 'profileId' => 42], (new KaspiGateway($store))->checkConnection());
    }

    public function test_check_does_not_verify_replaced_connection(): void
    {
        $store = $this->store((new KaspiAuthenticator())->newIdentity());
        $store->shouldReceive('markVerified')->once()->with('generation')->andReturnFalse();
        Http::fakeSequence()->push(['StatusCode' => 0]);
        $this->expectException(KaspiException::class);
        $this->expectExceptionMessage('Сессия Kaspi Pay изменилась.');
        (new KaspiGateway($store))->checkConnection();
    }

    public function test_gateway_rejects_redirect_and_malformed_json_without_retries(): void
    {
        $cases = [[302, '{"Data":"private"}'], [200, 'not-json'], [200, '[]'], [503, 'private']];
        $sequence = Http::fakeSequence();
        foreach ($cases as [$status, $body]) {
            $sequence->push($body, $status, ['Location' => 'https://example.com/private']);
        }
        foreach ($cases as [$status, $body]) {
            try {
                (new KaspiGateway($this->store((new KaspiAuthenticator())->newIdentity())))->createQr('1.00');
                self::fail('Expected bank error');
            } catch (KaspiException $exception) {
                self::assertSame($status === 503 ? KaspiException::UNAVAILABLE : KaspiException::INVALID_RESPONSE, $exception->reason);
                self::assertNull($exception->getPrevious());
            }
        }
    }

    public function test_invoice_status_cancel_and_refund_use_upstream_routes_and_numeric_ids(): void
    {
        $identity = (new KaspiAuthenticator())->newIdentity();
        $session = ['tokenSN' => 'token', 'vtokenSecret' => base64_encode(str_repeat('s', 32)), 'profileId' => 42];
        $store = Mockery::mock(ConnectionStore::class);
        $store->shouldReceive('active')->times(5)->andReturn(['identity' => $identity, 'session' => $session, 'generation' => 'generation']);
        Http::fakeSequence()->push(['StatusCode' => 0])->push(['StatusCode' => 0])->push(['StatusCode' => 0])->push(['StatusCode' => 0])->push(['StatusCode' => 0]);
        $gateway = new KaspiGateway($store);
        $gateway->createInvoice('12.30', '77001234567', 'comment');
        $gateway->status('invoice', '123');
        $gateway->status('qr', '123');
        $gateway->cancelInvoice('123');
        $gateway->refund('123', '1.20');
        Http::assertSent(fn (Request $request) => $request->url() === Protocol::QRPAY.'/v01/remote/create'
            && $request->body() === '{"Amount":12.30,"PhoneNumber":"77001234567","Comment":"comment"}');
        Http::assertSent(fn (Request $request) => $request->url() === Protocol::QRPAY.'/v02/remote/details?operationId=123' && $request->method() === 'GET');
        Http::assertSent(fn (Request $request) => $request->url() === Protocol::QRPAY.'/v02/kaspi-qr/status?qrOperationId=123' && $request->method() === 'GET');
        Http::assertSent(fn (Request $request) => $request->url() === Protocol::QRPAY.'/v01/remote/cancel' && $request->body() === '{"qrOperationId":123}');
        Http::assertSent(fn (Request $request) => $request->url() === Protocol::QRPAY.'/v01/kaspi-qr/history-pos-return'
            && $request->body() === '{"ReturnAmount":1.20,"DeviceInterface":"Pos","QrOperationId":123}');
        Http::assertSentCount(5);
    }

    private function store(array $identity): ConnectionStore
    {
        $store = Mockery::mock(ConnectionStore::class);
        $store->shouldReceive('active')->once()->andReturn([
            'identity' => $identity, 'session' => ['tokenSN' => 'token', 'vtokenSecret' => base64_encode(str_repeat('s', 32)), 'profileId' => 42],
            'generation' => 'generation',
        ]);

        return $store;
    }
}
