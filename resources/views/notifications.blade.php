<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ __('kaspi-pay::dashboard.notifications.title') }} — Kaspi Pay</title>
    <link rel="stylesheet" href="{{ route('kaspi-pay.dashboard.styles') }}">
</head>
<body>
<main class="kp-page">
    <section class="kp-shell kp-mail-shell" aria-labelledby="kp-title">
        <header class="kp-header kp-header-with-back">
            <a class="kp-button kp-secondary kp-back-button" href="{{ route('kaspi-pay.dashboard') }}"><span aria-hidden="true">←</span> {{ __('kaspi-pay::dashboard.notifications.back') }}</a>
            <div class="kp-heading">
                <h1 id="kp-title">{{ __('kaspi-pay::dashboard.notifications.title') }}</h1>
                <p>{{ __('kaspi-pay::dashboard.notifications.description') }}</p>
            </div>
        </header>
        <section id="kp-notifications" class="kp-mail-section" aria-labelledby="kp-smtp-title">
            <h2 id="kp-smtp-title">{{ __('kaspi-pay::dashboard.notifications.smtp_title') }}</h2>
            @if (session('kaspi-pay.notifications_saved'))
                <p class="kp-message kp-success" role="status">{{ __('kaspi-pay::dashboard.notifications.saved') }}</p>
            @endif
            @if ($errors->mailSettings->any())
                <div id="kp-mail-errors" class="kp-message kp-error" role="alert">
                    <ul class="kp-errors">
                        @foreach ($errors->mailSettings->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <form class="kp-mail-form" method="post" action="{{ route('kaspi-pay.dashboard.notifications.save') }}">
                @csrf
                <div class="kp-mail-grid">
                    <div class="kp-mail-host">
                        <label for="kp-mail-host">{{ __('kaspi-pay::dashboard.notifications.host') }}</label>
                        <input id="kp-mail-host" name="host" type="text" value="{{ old('host', $smtp['host']) }}" maxlength="253" required autocomplete="off" autocapitalize="none" spellcheck="false" @if ($errors->mailSettings->has('host')) aria-invalid="true" aria-describedby="kp-mail-errors" @endif>
                    </div>
                    <div class="kp-mail-port">
                        <label for="kp-mail-port">{{ __('kaspi-pay::dashboard.notifications.port') }}</label>
                        <input id="kp-mail-port" name="port" type="number" value="{{ old('port', $smtp['port']) }}" min="1" max="65535" required inputmode="numeric" @if ($errors->mailSettings->has('port')) aria-invalid="true" aria-describedby="kp-mail-errors" @endif>
                    </div>
                    <div class="kp-mail-wide">
                        <label for="kp-mail-scheme">{{ __('kaspi-pay::dashboard.notifications.scheme') }}</label>
                        <select id="kp-mail-scheme" name="scheme" aria-describedby="kp-mail-scheme-hint{{ $errors->mailSettings->has('scheme') ? ' kp-mail-errors' : '' }}" @if ($errors->mailSettings->has('scheme')) aria-invalid="true" @endif>
                            <option value="smtp" @selected(old('scheme', $smtp['scheme']) === 'smtp')>SMTP</option>
                            <option value="smtps" @selected(old('scheme', $smtp['scheme']) === 'smtps')>SMTPS / TLS</option>
                        </select>
                        <p id="kp-mail-scheme-hint" class="kp-note">{{ __('kaspi-pay::dashboard.notifications.scheme_hint') }}</p>
                    </div>
                    <div>
                        <label for="kp-mail-username">{{ __('kaspi-pay::dashboard.notifications.username') }}</label>
                        <input id="kp-mail-username" name="username" type="text" value="{{ old('username', $smtp['username']) }}" maxlength="255" autocomplete="username" @if ($errors->mailSettings->has('username')) aria-invalid="true" aria-describedby="kp-mail-errors" @endif>
                    </div>
                    <div>
                        <label for="kp-mail-password">{{ __('kaspi-pay::dashboard.notifications.password') }}</label>
                        <input id="kp-mail-password" name="password" type="password" maxlength="4096" autocomplete="new-password" aria-describedby="kp-mail-password-hint{{ $errors->mailSettings->has('password') ? ' kp-mail-errors' : '' }}" @if ($errors->mailSettings->has('password')) aria-invalid="true" @endif>
                        <p id="kp-mail-password-hint" class="kp-note">{{ __('kaspi-pay::dashboard.notifications.'.($hasPassword ? 'password_saved' : 'password_hint')) }}</p>
                    </div>
                    <div>
                        <label for="kp-mail-from_address">{{ __('kaspi-pay::dashboard.notifications.from_address') }}</label>
                        <input id="kp-mail-from_address" name="from_address" type="email" value="{{ old('from_address', $smtp['from_address']) }}" maxlength="254" required autocomplete="email" @if ($errors->mailSettings->has('from_address')) aria-invalid="true" aria-describedby="kp-mail-errors" @endif>
                    </div>
                    <div>
                        <label for="kp-mail-from_name">{{ __('kaspi-pay::dashboard.notifications.from_name') }}</label>
                        <input id="kp-mail-from_name" name="from_name" type="text" value="{{ old('from_name', $smtp['from_name']) }}" maxlength="255" autocomplete="off" @if ($errors->mailSettings->has('from_name')) aria-invalid="true" aria-describedby="kp-mail-errors" @endif>
                    </div>
                    <div class="kp-mail-wide">
                        <label for="kp-notification-recipients">{{ __('kaspi-pay::dashboard.notifications.recipients') }}</label>
                        <textarea id="kp-notification-recipients" name="notification_recipients" rows="3" maxlength="{{ \Forsxs\KaspiPay\Connections\NotificationRecipients::MAX_LENGTH }}" inputmode="email" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="kp-notification-recipients-hint{{ $errors->mailSettings->has('notification_recipients') ? ' kp-mail-errors' : '' }}" @if ($errors->mailSettings->has('notification_recipients')) aria-invalid="true" @endif>{{ old('notification_recipients', $notificationRecipients) }}</textarea>
                        <p class="kp-note" id="kp-notification-recipients-hint">{{ __('kaspi-pay::dashboard.notifications.hint') }}</p>
                    </div>
                </div>
                <div class="kp-actions">
                    <button class="kp-button kp-primary" type="submit">{{ __('kaspi-pay::dashboard.notifications.save') }}</button>
                </div>
            </form>
        </section>
        <section class="kp-mail-section kp-mail-test" aria-labelledby="kp-mail-test-title">
            <h2 id="kp-mail-test-title">{{ __('kaspi-pay::dashboard.notifications.test_title') }}</h2>
            <p class="kp-note">{{ __('kaspi-pay::dashboard.notifications.test_hint') }}</p>
            @if (session('kaspi-pay.notifications_test_sent'))
                <p class="kp-message kp-success" role="status">{{ __('kaspi-pay::dashboard.notifications.test_sent') }}</p>
            @endif
            @if ($errors->testMail->any())
                <div id="kp-test-mail-errors" class="kp-message kp-error" role="alert">
                    <ul class="kp-errors">
                        @foreach ($errors->testMail->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @if ($smtpConfigured)
                <form class="kp-mail-form" method="post" action="{{ route('kaspi-pay.dashboard.notifications.test') }}">
                    @csrf
                    <label for="kp-test-address">{{ __('kaspi-pay::dashboard.notifications.test_address') }}</label>
                    <input id="kp-test-address" name="test_address" type="email" maxlength="254" required autocomplete="email" value="{{ old('test_address', $testAddress) }}" @if ($errors->testMail->has('test_address')) aria-invalid="true" aria-describedby="kp-test-mail-errors" @endif>
                    <div class="kp-actions">
                        <button class="kp-button kp-secondary" type="submit">{{ __('kaspi-pay::dashboard.notifications.test_send') }}</button>
                    </div>
                </form>
            @else
                <p class="kp-note">{{ __('kaspi-pay::dashboard.notifications.setup_required') }}</p>
            @endif
        </section>
    </section>
</main>
</body>
</html>
