# Laravel Kaspi Pay

Платежи Kaspi Pay для Laravel — динамические QR-коды, удалённые счета, частичные возвраты и автосверка. Встроенная панель подключает счёт по SMS и показывает историю операций.

Пакет обращается к Kaspi напрямую и хранит зашифрованную сессию и журнал в БД приложения. Требуются PHP 8.1+, OpenSSL и Laravel 10 версии 10.48 или новее.

## Быстрый старт

Установка из Packagist и подключение счёта из консоли Laravel.

```sh
composer require 'forsxs/laravel-kaspi-pay'
php artisan migrate
php artisan kaspi-pay:connect
php artisan kaspi-pay:check
```

Для установки напрямую из GitHub сначала добавьте репозиторий.

```sh
composer config repositories.kaspi-pay vcs https://github.com/foRsxs/laravel-kaspi-pay.git
```

Для подключения нужны телефон аккаунта Kaspi Pay и код из SMS. Повторный вход обновляет сессию того же счёта. Данные подключения, ключ устройства и телефон получателя счёта шифруются ключом Laravel — сохраняйте `APP_KEY` вместе с резервной копией БД.

### Проверка подключения

При наличии активной сохранённой сессии `KaspiPay::connectionStatus()` проверяет её запросом к Kaspi Pay.

```php
use Forsxs\KaspiPay\Facades\KaspiPay;

$status = KaspiPay::connectionStatus();
$isConnected = $status === 'active';
```

- `active` — Kaspi Pay подтвердил сессию.
- `disconnected` — счёт ещё не подключали.
- `expired` — сессия ранее подключённого счёта истекла.
- `unavailable` — проверка недоступна из-за ошибки связи, ответа банка или смены сессии во время запроса.

`KaspiPay::isConnected()` выполняет ту же проверку и возвращает `true` только для `active`.

## Панель

```dotenv
KASPI_PAY_DASHBOARD_ENABLED=true
# Необязательно, по умолчанию kaspi-pay
KASPI_PAY_DASHBOARD_PATH=admin/kaspi-pay
```

Зарегистрируйте право `manageKaspiPay` в сервис-провайдере приложения, связав его с существующим правом управления платежами.

```php
use Illuminate\Support\Facades\Gate;

Gate::define('manageKaspiPay', fn ($user): bool => $user->can('manage-payments'));
```

Откройте `/kaspi-pay` или настроенный адрес. Панель использует веб-сессию и авторизацию Laravel. Здесь доступны подключение по SMS, проверка сессии, история с поиском по началу `reference` или банковского ID, фильтр статуса и форма возврата.

Для отдельного guard опубликуйте конфигурацию и задайте `dashboard.middleware`, например `['auth:admin']`. После изменения настроек обновите кэши конфигурации и маршрутов, если они используются.

```sh
php artisan vendor:publish --tag=kaspi-pay-config
```

На скриншотах показаны демонстрационные данные.

**Управление подключением**

![Управление подключением к Kaspi Pay и параметры автосверки](docs/images/dashboard.jpg)

**История платежей**

![История платежей Kaspi Pay с поиском, фильтром статуса и возвратами](docs/images/payment-history.jpg)

## Платежи

`paymentReference` — уникальный идентификатор одной попытки оплаты, который задаёт приложение. Сохраните его связь с заказом и зафиксируйте транзакцию **до** вызова пакета. Он попадёт в `kaspi_pay_operations.reference`, а Kaspi назначит собственный `operation_id`.

```php
use Forsxs\KaspiPay\Facades\KaspiPay;
use Illuminate\Support\Str;

$paymentReference = (string) Str::uuid();
// Сохраните paymentReference рядом с заказом до обращения к Kaspi.
$qr = KaspiPay::createQr(reference: $paymentReference, amount: '1500.50');

$payment = KaspiPay::find($paymentReference);    // БД, null при отсутствии
$updated = KaspiPay::refresh($paymentReference); // Запрос статуса в Kaspi
```

Повтор создания с тем же идентификатором и теми же параметрами вернёт сохранённую попытку. Для следующей попытки после подтверждённого завершения предыдущей нужен новый идентификатор. Допускается строка UTF-8 длиной 1–191 байт без управляющих символов.

```php
// invoiceReference заранее сохранён для отдельной попытки оплаты.
$invoice = KaspiPay::createInvoice($invoiceReference, '1500.50', '+7 700 123 45 67', 'Оплата заказа');
$invoice = KaspiPay::cancelInvoice($invoiceReference); // Только неоплаченный счёт

$history = KaspiPay::history(search: 'invoice-', status: 'paid', perPage: 25);
```

- Передавайте сумму из сохранённого заказа целым числом тенге или десятичной строкой KZT. Пакет единообразно применяет `ROUND_HALF_UP` до двух знаков без преобразования во `float`. Из тиынов формируйте строку целочисленным делением.
- Создание, отмену и возврат вызывайте после фиксации транзакции приложения. Пакет сохраняет попытку до запроса в Kaspi.
- Для QR используйте `qr_url`, `payment_url` и `expires_at`. Оплату подтверждает только `status=paid`; результаты возврата и отмены находятся в `refund_status` и `cancel_status`.
- `find()` читает локальную запись, `refresh()` запрашивает банк при наличии `operation_id`, `history()` возвращает локальный журнал с пагинацией. Для внедрения через контейнер используйте `Forsxs\KaspiPay\Payments\Payments` — тот же сервис, что вызывает фасад.

## Справочник фасада

Методы доступны через `Forsxs\KaspiPay\Facades\KaspiPay`. `Operation` и `Refund` — модели из `Forsxs\KaspiPay\Payments`. `LengthAwarePaginator` возвращает страницы с моделями `Operation`.

| Метод | Результат | Назначение |
| --- | --- | --- |
| `isConnected()` | `bool` | Проверяет сессию в Kaspi Pay и возвращает `true` при подтверждении. |
| `connectionStatus()` | `string` | Возвращает результат [проверки подключения](#проверка-подключения). |
| `createQr(string $reference, string\|int $amount)` | `Operation` | Создаёт QR-платёж в Kaspi Pay. |
| `createInvoice(string $reference, string\|int $amount, string $phone, string $comment = '')` | `Operation` | Выставляет удалённый счёт на указанный телефон. |
| `find(string $reference)` | `Operation\|null` | Ищет сохранённый платёж в БД по точному `reference`. |
| `refresh(string $reference)` | `Operation` | Обновляет статус платежа по данным Kaspi Pay при наличии банковского ID. |
| `reconcile(string $reference, string $operationId)` | `Operation` | Восстанавливает прерванное создание платежа. Проверяет статус и сумму в Kaspi Pay, привязывает банковский ID и обновляет запись. |
| `cancelInvoice(string $reference)` | `Operation` | Запрашивает отмену неоплаченного удалённого счёта. |
| `refund(string $reference, string\|int $amount, string $refundReference)` | `Refund` | Запрашивает [частичный или полный возврат](#частичный-возврат) в пределах доступного остатка. |
| `history(?string $search = null, ?string $status = null, int $perPage = 25, ?int $page = null)` | `LengthAwarePaginator` | Читает журнал из БД. Поддерживает поиск по началу `reference` или `operation_id`, фильтр по статусу и пагинацию. |
| `deliverEvents(int $limit = 20)` | `int` | Доставляет ожидающие события `PaymentStatusChanged` и возвращает число успешно доставленных событий. |

## Частичный возврат

В истории платежей можно вернуть часть оплаченной суммы или весь доступный остаток. Панель показывает оплаченную и возвращённую суммы, а также остаток. Через API передайте сохранённый идентификатор платежа, сумму и отдельный идентификатор попытки возврата.

```php
// Сохраните refundReference до вызова и используйте его при повторе этой попытки.
$refund = KaspiPay::refund($paymentReference, '500.00', $refundReference);
$remaining = KaspiPay::find($paymentReference)->remainingRefundAmount();
```

Сумма должна быть положительной и укладываться в остаток. Повтор с тем же `refundReference` и той же суммой вернёт сохранённый результат. Для следующего возврата нужен новый идентификатор.

| Состояние | Значение |
| --- | --- |
| `$refund->status = refunded` | Kaspi подтвердил эту попытку возврата. |
| `$refund->status = failed` | Попытка завершилась отказом. Причина указана в `last_error`. |
| `$refund->status = review` | Результат требует проверки в Kaspi Pay, новые возвраты по платежу заблокированы. |
| `$payment->refund_status = partial` | Возвращена часть суммы. |
| `$payment->refund_status = refunded` | Возвращена вся сумма. |

Статус оплаты при возврате остаётся `paid`. Попытки возврата хранятся отдельно в `kaspi_pay_refunds`.

## Автосверка и события

Включите `KASPI_PAY_POLL_ENABLED=true` и запустите Laravel Scheduler. Команда `kaspi-pay:poll` выполняется каждые пять секунд, проверяет подходящие активные платежи и повторяет доставку недоставленных событий. Для нескольких экземпляров приложения требуется общее хранилище кэша с блокировками. Для ручного запуска используйте `php artisan kaspi-pay:poll`.

Панель показывает, включена ли автосверка, её интервал и время последнего завершённого запуска.

Подпишитесь на `Forsxs\KaspiPay\Events\PaymentStatusChanged` и находите заказ по `reference`. Обрабатывайте события идемпотентно по `eventId` с учётом текущего статуса — после сбоя слушателя доставка повторяется. Событие возврата содержит `refund` с `id`, `reference`, `amount` и `status` отдельной попытки.

| Переменная | По умолчанию |
| --- | --- |
| `KASPI_PAY_POLL_ENABLED` | `false` |
| `KASPI_PAY_POLL_INTERVAL` | `5` секунд между проверками операции, минимум `5` |
| `KASPI_PAY_POLL_BATCH_SIZE` | `20` операций за запуск |
| `KASPI_PAY_HTTP_TIMEOUT`, `KASPI_PAY_CONNECT_TIMEOUT` | `15` и `5` секунд |
| `KASPI_PAY_QR_LATITUDE`, `KASPI_PAY_QR_LONGITUDE` | Координаты исходной интеграции. При необходимости задайте координаты точки. |
| `KASPI_PAY_APP_VERSION`, `KASPI_PAY_APP_BUILD` | Версия и сборка банковского протокола из исходной интеграции. |

## Восстановление

`review` означает, что результат операции требует сверки. При наличии банковского ID пакет продолжает сверять активный платёж. Запросить его состояние вручную можно командой ниже.

```sh
php artisan kaspi-pay:reconcile 'PAYMENT_REFERENCE'
```

Если создание прервалось до сохранения банковского ID, найдите исходную операцию в Kaspi Pay и проверьте её принадлежность. Затем привяжите ID — пакет проверит сумму и уникальность привязки.

```sh
php artisan kaspi-pay:reconcile 'PAYMENT_REFERENCE' --operation-id=123456789
```

Через фасад доступен `KaspiPay::reconcile($paymentReference, $operationId)`. Результат возврата `review` проверяйте в Kaspi Pay перед следующим запросом. При смене шлюза сохраняйте источник операций и обслуживайте ранее созданные платежи через исходный шлюз до переноса истории.

## Обновление с 0.1

В версии 0.2 метод `refund()` принимает три аргумента — идентификатор платежа, сумму и идентификатор попытки возврата. Результат возвращается как модель `Refund`. Обновите вызовы и выполните `php artisan migrate`, чтобы перенести сохранённые попытки возврата.

## Хранение и проверка

Миграции загружаются автоматически и создают таблицы в БД приложения.

| Таблица | Данные |
| --- | --- |
| `kaspi_pay_connections` | Зашифрованное подключение и состояние сессии. |
| `kaspi_pay_operations` | QR-платежи, счета, суммы, статусы и идентификаторы. |
| `kaspi_pay_refunds` | Отдельные попытки возврата и их результаты. |
| `kaspi_pay_events` | События и состояние повторной доставки. |

```sh
composer install
composer test
```

Тесты используют SQLite в памяти и HTTP fake вместо живого Kaspi. Совместимость подписей проверяется на тестовых векторах Node.js.

## Лицензия

[MIT](LICENSE). Банковский протокол адаптирован из [Kaspi POS Automation](https://github.com/tapter-dev/kaspi-pos-automation).
