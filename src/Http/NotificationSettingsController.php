<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Http;

use Forsxs\KaspiPay\Connections\ConnectionException;
use Forsxs\KaspiPay\Connections\ConnectionStore;
use Forsxs\KaspiPay\Connections\NotificationMailer;
use Forsxs\KaspiPay\Connections\NotificationRecipients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as SettingsValidator;
use Throwable;

final class NotificationSettingsController
{
    private const ROUTE = 'kaspi-pay.dashboard.notifications';

    public function show(ConnectionStore $connections): Response
    {
        $settings = $connections->notificationSettings();
        $smtp = $settings['smtp'] ?? [
            'host' => '', 'port' => 587, 'scheme' => 'smtp',
            'username' => null, 'from_address' => '', 'from_name' => null,
        ];
        $hasPassword = isset($smtp['password']);
        unset($smtp['password']);

        return response()->view('kaspi-pay::notifications', [
            'smtp' => $smtp,
            'hasPassword' => $hasPassword,
            'smtpConfigured' => $settings['smtp'] !== null,
            'notificationRecipients' => implode("\n", $settings['recipients']),
            'testAddress' => $settings['recipients'][0] ?? '',
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, ConnectionStore $connections): RedirectResponse
    {
        $rules = [
            'host' => ['bail', 'required', 'string', 'max:253', static function (string $attribute, string $host, callable $fail): void {
                if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false && filter_var($host, FILTER_VALIDATE_IP) === false) {
                    $fail(__('kaspi-pay::dashboard.notifications.invalid_host'));
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'scheme' => ['required', 'in:smtp,smtps'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:4096'],
            'from_address' => ['bail', 'required', 'string', 'max:254', 'email:rfc'],
            'from_name' => ['nullable', 'string', 'max:255'],
            'notification_recipients' => ['present', 'nullable', 'string', 'max:'.NotificationRecipients::MAX_LENGTH],
        ];
        $input = $request->only(array_keys($rules));
        $labels = __('kaspi-pay::dashboard.notifications');
        $labels['notification_recipients'] = $labels['recipients'];
        $validator = Validator::make($input, $rules, [], $labels);
        if ($validator->fails()) {
            return $this->invalidSettings($validator, $input);
        }

        $data = $validator->validated();
        $recipients = NotificationRecipients::parse($data['notification_recipients'] ?? '');
        if (array_filter($recipients, static fn (string $address): bool => ! NotificationRecipients::isValid($address))) {
            $validator->errors()->add('notification_recipients', __('kaspi-pay::dashboard.notifications.invalid'));

            return $this->invalidSettings($validator, $input);
        }

        try {
            $connections->saveNotificationSettings($recipients, [
                'host' => strtolower($data['host']),
                'port' => (int) $data['port'],
                'scheme' => $data['scheme'],
                'username' => $data['username'] ?? null,
                'password' => $data['password'] ?? null,
                'from_address' => $data['from_address'],
                'from_name' => $data['from_name'] ?? null,
            ]);
        } catch (ConnectionException $exception) {
            if ($exception->getCode() !== ConnectionException::SMTP_PASSWORD_REQUIRED) {
                throw $exception;
            }

            $validator->errors()->add('password', __('kaspi-pay::dashboard.notifications.password_required'));

            return $this->invalidSettings($validator, $input);
        }

        return redirect()->route(self::ROUTE)->with('kaspi-pay.notifications_saved', true);
    }

    public function test(Request $request, ConnectionStore $connections, NotificationMailer $mail): RedirectResponse
    {
        $settings = $connections->notificationSettings();
        $redirect = redirect()->route(self::ROUTE)->withFragment('kp-mail-test-title');
        if ($settings['smtp'] === null) {
            return $redirect->withErrors(['test_address' => __('kaspi-pay::dashboard.notifications.setup_required')], 'testMail');
        }

        $address = $request->input('test_address');
        if (! is_string($address) || ! NotificationRecipients::isValid($address)) {
            return $redirect->withErrors(['test_address' => __('kaspi-pay::dashboard.notifications.invalid_address')], 'testMail');
        }

        try {
            $sent = $mail->send(
                $settings['smtp'],
                [$address],
                __('kaspi-pay::dashboard.notifications.test_subject'),
                __('kaspi-pay::dashboard.notifications.test_body'),
            );
        } catch (Throwable) {
            $sent = false;
        }

        if (! $sent) {
            return $redirect->withErrors(['test_address' => __('kaspi-pay::dashboard.notifications.test_failed')], 'testMail')
                ->withInput(['test_address' => $address]);
        }

        return $redirect->with('kaspi-pay.notifications_test_sent', true)->withInput(['test_address' => $address]);
    }

    private function invalidSettings(SettingsValidator $validator, #[\SensitiveParameter] array $input): RedirectResponse
    {
        unset($input['password']);
        $oldInput = array_filter($input, static fn (mixed $value): bool => $value === null || is_int($value)
            || (is_string($value) && mb_strlen($value) <= NotificationRecipients::MAX_LENGTH));

        return redirect()->route(self::ROUTE)->withErrors($validator, 'mailSettings')->withInput($oldInput);
    }
}
