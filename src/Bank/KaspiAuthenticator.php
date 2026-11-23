<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Bank;

use Throwable;

class KaspiAuthenticator
{
    public function newIdentity(): array
    {
        $keys = Protocol::keyPair();
        $pk = base64_encode(substr(base64_decode($keys['publicKey'], true), -65));

        return $keys + ['device' => [
            'deviceId' => Protocol::uuid(), 'installId' => Protocol::uuid(),
            'pinHash' => md5(random_bytes(16)), 'pk' => $pk, 'pkTag' => md5($pk), 'x509' => $keys['publicKey'],
        ]];
    }

    /** The returned challenge contains a sensitive cookie and must be kept private. */
    public function begin(array $identity, string $phone): array
    {
        $phone = Protocol::phone($phone);
        $device = $identity['device'];
        $data = [
            'auth' => '2', 'appBuild' => Protocol::app('build'), 'appVersion' => Protocol::app('version'),
            'platformVersion' => Protocol::app('platformVer'), 'platformType' => 'IOS',
            'deviceBrand' => Protocol::app('brand'), 'deviceModel' => Protocol::app('model'),
            'deviceId' => $device['deviceId'], 'installId' => $device['installId'],
            'frontCameraAvailable' => 'true', 'sf' => 'registration', 'pc' => 'KPEntrance', 'noPass' => '0',
        ];
        $challenge = ['phone' => $phone, 'createdAt' => time(), 'userToken' => null];
        $body = $this->entrance($identity, $challenge, ['data' => (object) [], 'Data' => $data, 'actType' => 'Success'],
            '/process/entrance/?'.http_build_query($data, '', '&', PHP_QUERY_RFC3986));
        if (!is_string($body['meta']['pId'] ?? null) || $body['meta']['pId'] === '') {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }
        $challenge['processId'] = $body['meta']['pId'];
        $body = $this->entrance($identity, $challenge, [
            'meta' => ['pId' => $challenge['processId'], 'sn' => 'EnterPhoneNumber'],
            'data' => ['phoneNumber' => $phone], 'actType' => 'Success',
        ], $this->phoneReferer($challenge));
        if (($body['view']['code'] ?? null) !== 'EnterOtp') {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }

        return $challenge;
    }

    public function confirm(array $identity, array $challenge, string $smsCode): array
    {
        if (empty($challenge['processId']) || !isset($challenge['createdAt']) || time() - $challenge['createdAt'] > 600 || !preg_match('/^\d{4,8}$/D', $smsCode)) {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }
        $body = $this->entrance($identity, $challenge, [
            'meta' => ['pId' => $challenge['processId'], 'sn' => 'ViewEnterOtp'],
            'data' => ['userOtp' => $smsCode, 'inputType' => 'auto'], 'actType' => 'Success',
        ], $this->phoneReferer($challenge));
        if (($body['data']['type'] ?? null) !== 'kpDeviceRegistration' && ($body['view']['code'] ?? null) !== 'KPMobileCall') {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }

        $device = $identity['device'];
        $ecdh = Protocol::keyPair();
        $signed = base64_encode(Protocol::json([
            'installId' => $device['installId'], 'time' => Protocol::time(),
            'auth' => [['value' => '', 'type' => 'pincode']], 'userIdHash' => '',
        ]));
        $payload = Protocol::json([
            'signed' => ['sign' => Protocol::sign($signed, $identity['privateKey']), 'data' => $signed],
            'guard' => ['pinHash' => $device['pinHash'], 'x509' => $ecdh['publicKey']],
            'processId' => $challenge['processId'],
        ]);
        $url = Protocol::ENTRANCE.'/api/v1/kpentrance/finish';
        $headers = $this->nativeHeaders() + [
            'X-Time' => Protocol::time(), 'X-Call' => 'notConnected', 'X-Platform-Type' => Protocol::app('platform'),
            'X-PkTag' => $device['pkTag'], 'X-SU' => md5(strtolower($url)), 'X-Net-Type' => 'WIFI/ETHERNET',
            'X-Emulator' => '0', 'X-Locale' => Protocol::app('locale'), 'X-SV' => '2',
            'X-Request-ID' => Protocol::uuid(), 'X-Time-Zone' => 'GMT+05:00',
            'X-SH' => 'url,X-Time-Zone,X-Request-ID,X-Net-Type,X-Emulator,X-Call,X-Platform-Type,X-Locale,X-Time,X-SV',
        ];
        $headers['X-Sign'] = Protocol::signature($url, $headers, $headers['X-SH'], $payload, $identity['privateKey']);
        $body = Protocol::response(Protocol::send('POST', $url, $headers, $payload), true);
        if (($body['success'] ?? false) !== true || !is_string($body['data']['tokenSN'] ?? null) || $body['data']['tokenSN'] === '' || !is_string($body['data']['x509'] ?? null)) {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }
        try {
            $secret = @openssl_pkey_derive(Protocol::publicPem($body['data']['x509']), $ecdh['privateKey'], 32);
            if ($secret === false || strlen($secret) !== 32) {
                throw new KaspiException(KaspiException::INVALID_RESPONSE);
            }
        } catch (Throwable) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }
        $session = ['tokenSN' => $body['data']['tokenSN'], 'vtokenSecret' => base64_encode($secret)];
        $context = $this->context($identity, $session, $secret);
        $current = $context['Data']['Current'] ?? [];
        if (!isset($current['ProfileId']) || !is_scalar($current['ProfileId']) || in_array((string) $current['ProfileId'], ['', '0'], true)) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }
        $session['profileId'] = $current['ProfileId'];
        foreach (['OrganizationId' => 'organizationId', 'OrganizationName' => 'orgName'] as $source => $target) {
            if (isset($current[$source]) && is_scalar($current[$source])) {
                $session[$target] = $current[$source];
            }
        }
        $phone = $context['Data']['PhoneNumber'] ?? $challenge['phone'];
        $session['phone'] = is_scalar($phone) ? (string) $phone : $challenge['phone'];

        return $session;
    }

    private function entrance(array $identity, array &$challenge, array $body, string $referer): array
    {
        $device = $identity['device'];
        $cookie = 'deviceId='.$device['deviceId'].'; installId='.$device['installId'].'; is_mobile_app=true; locale='.Protocol::app('locale').
            '; ma_bld='.Protocol::app('build').'; ma_platform_type='.Protocol::app('platform').'; ma_platform_ver='.Protocol::app('platformVer').
            '; ma_ver='.Protocol::app('version').'; pk='.$device['pk'].'; pkTag='.$device['pkTag'].'; xs=R:0|E:0|RH:0|N:0';
        if (!empty($challenge['userToken'])) {
            $cookie .= '; user_token='.$challenge['userToken'];
        }
        $response = Protocol::send('POST', Protocol::ENTRANCE.'/api/v1/entrance/step', [
            'Accept' => 'application/json, text/plain, */*', 'Accept-Language' => 'ru',
            'Origin' => Protocol::ENTRANCE, 'Referer' => Protocol::ENTRANCE.$referer, 'Cookie' => $cookie,
            'Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty',
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS '.str_replace('.', '_', Protocol::app('platformVer')).' like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
        ], Protocol::json($body));
        $result = Protocol::response($response, true);
        foreach ($response->headers()['Set-Cookie'] ?? $response->headers()['set-cookie'] ?? [] as $cookieHeader) {
            if (preg_match('/(?:^|;\s*)user_token=([^;]+)/', $cookieHeader, $matches)) {
                $challenge['userToken'] = $matches[1];
            }
        }

        return $result;
    }

    private function phoneReferer(array $challenge): string
    {
        return '/process/universal-enter-phone-number?pId='.rawurlencode($challenge['processId']).'&firstPage=KPUniversalEnterPhoneNumber';
    }

    private function nativeHeaders(): array
    {
        return ['Accept' => '*/*', 'Accept-Language' => 'ru', 'User-Agent' => Protocol::userAgent()];
    }

    private function context(array $identity, array $session, string $secret): array
    {
        $device = $identity['device'];
        $url = Protocol::MTOKEN.'/v08/organizations/org-context-otp';
        $headers = $this->nativeHeaders() + [
            'X-Kb-TokenSn' => $session['tokenSN'], 'X-Kb-TokenSnMac' => Protocol::tokenMac($session['tokenSN'], $secret),
            'X-Install-ID' => $device['installId'], 'X-App-Ver' => Protocol::app('version'), 'X-App-Bld' => Protocol::app('build'),
            'X-Locale' => Protocol::app('locale'), 'X-Call' => 'notConnected', 'X-Time' => Protocol::time(),
            'X-S' => 'R:0|E:0|RH:0|N:0', 'X-SV' => '2', 'X-Kb-Client-Ip' => '192.168.1.96', 'X-PkTag' => $device['pkTag'],
            'X-SU' => md5(strtolower($url)), 'X-Request-ID' => Protocol::uuid(),
            'X-SH' => 'url,X-Kb-Client-Ip,X-Time,X-App-Ver,X-SV,X-Locale,X-App-Bld,X-Install-ID,X-Kb-TokenSn,X-S,X-Kb-TokenSnMac,X-Call',
        ];
        $payload = Protocol::json(['DeviceInformation' => [
            'SdkVersion' => 'AOTP service', 'DeviceId' => $device['deviceId'], 'ApplicationId' => 'kz.kaspi.business',
            'ScreenWidth' => Protocol::app('screenW'), 'Model' => Protocol::app('model'), 'ScreenHeight' => Protocol::app('screenH'),
            'DeviceName' => Protocol::app('deviceName'), 'VersionName' => Protocol::app('version'),
            'BuildRelease' => Protocol::app('platform').' '.Protocol::app('platformVer'), 'Brand' => Protocol::app('brand'),
            'Board' => Protocol::app('platformVer'), 'Platform' => Protocol::app('platform'), 'Product' => 'Kaspi Pay',
            'frontCameraAvailable' => true, 'VersionCode' => Protocol::app('build'), 'InstallId' => $device['installId'],
        ], 'OrganizationId' => 0]);
        $headers['X-Sign'] = Protocol::signature($url, $headers, $headers['X-SH'], $payload, $identity['privateKey']);
        $body = Protocol::response(Protocol::send('POST', $url, $headers, $payload), true);
        if (isset($body['StatusCode']) && !in_array($body['StatusCode'], [0, '0'], true)) {
            throw new KaspiException(KaspiException::AUTH_REJECTED);
        }

        return $body;
    }
}
