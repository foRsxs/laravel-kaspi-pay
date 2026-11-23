<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Bank;

use Forsxs\KaspiPay\Connections\ConnectionStore;
use InvalidArgumentException;

class KaspiGateway
{
    public function __construct(private readonly ConnectionStore $connections)
    {
    }

    public function createQr(string $amount): array
    {
        $payload = $this->amountPayload('PaymentAmount', $amount, [
            'DeviceInterface' => 'Pos',
            'Latitude' => (float) (config('kaspi-pay.qr.latitude') ?? 43.204643483375889),
            'Longitude' => (float) (config('kaspi-pay.qr.longitude') ?? 76.891962364115912),
        ]);

        return $this->request('POST', '/v01/qr-token/create', $payload);
    }

    public function createInvoice(string $amount, string $phone, string $comment): array
    {
        return $this->request('POST', '/v01/remote/create', $this->amountPayload('Amount', $amount, [
            'PhoneNumber' => $phone, 'Comment' => $comment,
        ]));
    }

    public function status(string $type, string $operationId): array
    {
        $path = match ($type) {
            'qr' => '/v02/kaspi-qr/status?qrOperationId=',
            'invoice' => '/v02/remote/details?operationId=',
            default => throw new InvalidArgumentException('Неизвестный тип платежа.'),
        };

        return $this->request('GET', $path.$this->operationId($operationId));
    }

    public function cancelInvoice(string $operationId): array
    {
        return $this->request('POST', '/v01/remote/cancel', '{"qrOperationId":'.$this->operationId($operationId).'}');
    }

    public function refund(string $operationId, string $amount): array
    {
        $payload = $this->amountPayload('ReturnAmount', $amount, ['DeviceInterface' => 'Pos']);
        $payload = substr($payload, 0, -1).',"QrOperationId":'.$this->operationId($operationId).'}';

        return $this->request('POST', '/v01/kaspi-qr/history-pos-return', $payload);
    }

    public function checkConnection(): array
    {
        $connection = $this->connection();
        $body = $this->request('POST', '/v02/history/operations', Protocol::json([
            'EndDate' => gmdate('Y-m-d'), 'LastTransactionDate' => '', 'StatementPeriodCode' => 0,
        ]), $connection);
        if (isset($body['StatusCode']) && !in_array($body['StatusCode'], [0, '0'], true)) {
            throw new KaspiException(KaspiException::INVALID_RESPONSE);
        }
        if (!$this->connections->markVerified($connection['generation'])) {
            throw new KaspiException(KaspiException::SESSION_CHANGED);
        }
        $summary = ['active' => true];
        foreach (['profileId', 'organizationId', 'orgName', 'phone'] as $key) {
            if (isset($connection['session'][$key])) {
                $summary[$key] = $connection['session'][$key];
            }
        }

        return $summary;
    }

    private function connection(): array
    {
        $connection = $this->connections->active();
        if ($connection === null) {
            throw new KaspiException(KaspiException::NOT_CONNECTED);
        }

        return $connection;
    }

    private function request(string $method, string $path, ?string $body = null, ?array $connection = null): array
    {
        $connection ??= $this->connection();
        $url = Protocol::QRPAY.$path;
        $headers = Protocol::signedHeaders($url, $connection['identity'], $connection['session'], $body);
        try {
            return Protocol::response(Protocol::send($method, $url, $headers, $body));
        } catch (KaspiException $exception) {
            if ($exception->reason === KaspiException::SESSION_EXPIRED) {
                $this->connections->invalidate($connection['generation']);
            }
            throw $exception;
        }
    }

    /** Insert the validated decimal as a JSON number, retaining exact decimal bytes. No rounding here. */
    private function amountPayload(string $key, string $amount, array $fields): string
    {
        if (!preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/D', $amount)) {
            throw new InvalidArgumentException('Сумма должна быть нормализованной десятичной строкой.');
        }
        $tail = Protocol::json($fields);

        return '{'.json_encode($key, JSON_THROW_ON_ERROR).':'.$amount.($fields !== [] ? ','.substr($tail, 1) : '}');
    }

    private function operationId(string $operationId): string
    {
        return Protocol::operationId($operationId)
            ?? throw new InvalidArgumentException('Некорректный идентификатор операции.');
    }
}
