<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Bank;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/** Wire encoding shared by entrance, organization context and payment requests. */
class Protocol
{
    public const ENTRANCE = 'https://entrance-pay.kaspi.kz';
    public const MTOKEN = 'https://mtoken.kaspi.kz';
    public const QRPAY = 'https://qrpay.kaspi.kz';

    public static function app(string $key): string
    {
        $defaults = ['version' => '26.1029', 'build' => '1128', 'platform' => 'iOS', 'platformVer' => '18.4',
            'locale' => 'ru-RU', 'model' => 'iPhone16,2', 'brand' => 'Apple', 'deviceName' => 'iPhone',
            'screenW' => '430.0', 'screenH' => '932.0', 'cfNetwork' => 'CFNetwork/3826.400.120', 'darwin' => 'Darwin/24.4.0'];

        return (string) (config('kaspi-pay.app.'.$key) ?? $defaults[$key]);
    }

    public static function uuid(): string
    {
        return strtoupper((string) Str::uuid());
    }

    public static function time(): string
    {
        return now('UTC')->format('Y-m-d\TH:i:s.vO');
    }

    public static function userAgent(): string
    {
        return 'Kaspi%20Pay/'.self::app('build').' '.self::app('cfNetwork').' '.self::app('darwin');
    }

    public static function json(array $body): string
    {
        return json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }
        $details = openssl_pkey_get_details($key);
        $public = preg_replace('/-----[^-]+-----|\s/', '', $details['key']);

        return ['privateKey' => $private, 'publicKey' => $public];
    }

    public static function publicPem(string $base64): string
    {
        if (base64_decode($base64, true) === false) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split($base64, 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public static function sign(string $data, string $privateKey): string
    {
        try {
            if (!@openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
                throw new KaspiException(KaspiException::INVALID_RESPONSE);
            }
        } catch (Throwable) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }

        return base64_encode($signature);
    }

    /** Node signs the SHA256 digest using SHA256 again; signatures are DER ECDSA. */
    public static function signature(string $url, array $headers, string $names, ?string $body, string $privateKey): string
    {
        $lines = [];
        foreach (explode(',', $names) as $name) {
            $lines[] = strtolower($name).':'.($name === 'url' ? strtolower($url) : ($headers[$name] ?? ''));
        }
        $text = implode("\n", $lines).($body !== null && $body !== '' ? "\n".$body : '');

        return self::sign(hash('sha256', $text, true), $privateKey);
    }

    public static function tokenMac(string $token, string $secret, ?int $timestamp = null): string
    {
        $question = str_pad(substr($token !== '' ? $token : '00000000', 0, 32), 128, "\0");
        $step = intdiv($timestamp ?? time(), 30);
        $data = "OCRA-1:HOTP-SHA256-6:QH64-T1M\0".$question.pack('N2', intdiv($step, 4294967296), $step % 4294967296);
        $hash = hash_hmac('sha256', $data, $secret, true);
        $offset = ord($hash[31]) & 15;
        $code = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;

        return str_pad((string) ($code % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function phone(string $phone): string
    {
        $digits = preg_replace('/[\s()+-]/', '', $phone);
        if (strlen($digits) === 11 && in_array($digits[0], ['7', '8'], true)) {
            $digits = substr($digits, 1);
        }
        if (!preg_match('/\A[0-9]{10}\z/', $digits)) {
            throw new \InvalidArgumentException('Номер телефона должен содержать 10 цифр без кода страны.');
        }

        return $digits;
    }

    public static function operationId(mixed $value): ?string
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]{0,63}\z/', (string) $value)) {
            return null;
        }

        return (string) $value;
    }

    public static function validSmsCode(string $code): bool
    {
        return preg_match('/\A[0-9]{4,8}\z/', $code) === 1;
    }

    public static function signedHeaders(string $url, array $identity, array $session, ?string $body): array
    {
        $secret = base64_decode($session['vtokenSecret'] ?? '', true);
        if ($secret === false || strlen($secret) !== 32 || empty($session['tokenSN']) || !isset($session['profileId'])) {
            throw new KaspiException(KaspiException::NOT_CONNECTED);
        }
        $headers = [
            'X-Kb-TokenSn' => $session['tokenSN'],
            'X-Kb-TokenSnMac' => self::tokenMac($session['tokenSN'], $secret),
            'X-PI' => (string) $session['profileId'],
            'X-Install-ID' => $identity['device']['installId'], 'X-Device-ID' => $identity['device']['deviceId'],
            'X-App-Ver' => self::app('version'), 'X-App-Bld' => self::app('build'),
            'X-Platform-Type' => self::app('platform'), 'X-Platform-Ver' => self::app('platformVer'),
            'X-Locale' => self::app('locale'), 'X-Time' => self::time(), 'X-Request-ID' => self::uuid(),
            'X-Call' => 'notConnected', 'X-SV' => '2', 'User-Agent' => self::userAgent(),
            'Accept' => '*/*', 'Accept-Language' => 'ru',
            'X-SH' => 'url,X-Install-ID,X-PI,X-App-Bld,X-Platform-Ver,X-Locale,X-App-Ver,X-Device-ID,X-SV,X-Time,X-Platform-Type,X-Call,X-Kb-TokenSnMac,X-Kb-TokenSn',
        ];
        $headers['X-Sign'] = self::signature($url, $headers, $headers['X-SH'], $body, $identity['privateKey']);

        return $headers;
    }

    public static function send(string $method, string $url, array $headers, ?string $body = null): Response
    {
        // All callers use literal bank origins. Never follow a redirect carrying signed headers.
        if (!in_array(parse_url($url, PHP_URL_SCHEME).'://'.parse_url($url, PHP_URL_HOST), [self::ENTRANCE, self::MTOKEN, self::QRPAY], true)) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }
        try {
            $request = Http::withHeaders($headers)
                ->timeout((int) config('kaspi-pay.http.timeout', 15))
                ->connectTimeout((int) config('kaspi-pay.http.connect_timeout', 5))
                ->withoutRedirecting();
            if ($body !== null) {
                $request = $request->withBody($body, 'application/json');
            }
            return $request->send($method, $url);
        } catch (Throwable) {
            // Do not attach the original exception: it may contain a URL, cookies or request body.
            throw new KaspiException(KaspiException::UNAVAILABLE);
        }
    }

    public static function response(Response $response, bool $auth = false): array
    {
        $body = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);
        if (in_array($response->status(), [401, 403], true) || in_array($body['StatusCode'] ?? null, [-101001, '-101001'], true)) {
            throw new KaspiException($auth ? KaspiException::AUTH_REJECTED : KaspiException::SESSION_EXPIRED);
        }
        if ($response->serverError()) {
            throw new KaspiException(KaspiException::UNAVAILABLE);
        }
        if (!$response->successful() || !is_array($body) || !str_starts_with(ltrim($response->body()), '{')) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }

        return $body;
    }
}
