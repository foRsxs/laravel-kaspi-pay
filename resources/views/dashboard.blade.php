<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ __('kaspi-pay::dashboard.title') }}</title>
    <link rel="stylesheet" href="{{ route('kaspi-pay.dashboard.styles') }}">
</head>
<body>
<main class="kp-page">
    <section class="kp-shell" aria-labelledby="kp-title">
        <header class="kp-header kp-dashboard-header">
            <span class="kp-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 8V5a2 2 0 0 0-2-2H6a3 3 0 0 0 0 6h14v11H6a3 3 0 0 1-3-3V6"/><path d="M20 12h-5a2 2 0 0 0 0 4h5"/><path d="M16 14h.01"/></svg>
            </span>
            <div class="kp-heading">
                <h1 id="kp-title">Kaspi Pay</h1>
                <p>{{ __('kaspi-pay::dashboard.subtitle') }}</p>
            </div>
            <nav class="kp-dashboard-nav" aria-label="{{ __('kaspi-pay::dashboard.navigation') }}">
                <a class="kp-button kp-secondary" href="{{ route('kaspi-pay.dashboard.history') }}">{{ __('kaspi-pay::dashboard.history.title') }}</a>
            </nav>
        </header>

        <div class="kp-body">
            <div class="kp-status {{ $connection['state'] === 'active' ? 'is-connected' : '' }} {{ $connection['state'] === 'expired' ? 'is-expired' : '' }}" role="status">
                <span class="kp-dot" aria-hidden="true"></span>
                <span>{{ __('kaspi-pay::dashboard.state.'.$connection['state']) }}</span>
            </div>

            @if (session('kaspi-pay.notice') && \Illuminate\Support\Facades\Lang::has('kaspi-pay::dashboard.notice.'.session('kaspi-pay.notice')))
                <p class="kp-message kp-success" role="status">{{ __('kaspi-pay::dashboard.notice.'.session('kaspi-pay.notice')) }}</p>
            @endif
            @if (session('kaspi-pay.error') && \Illuminate\Support\Facades\Lang::has('kaspi-pay::dashboard.error.'.session('kaspi-pay.error')))
                <p class="kp-message kp-error" role="alert">{{ __('kaspi-pay::dashboard.error.'.session('kaspi-pay.error')) }}</p>
            @endif
            @if ($errors->any())
                <div class="kp-message kp-error" role="alert">
                    <ul class="kp-errors">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($awaitingCode || $editing || $connection['state'] === 'disconnected')
                @if ($awaitingCode)
                    <form id="kp-confirm" class="kp-connect-form" method="post" action="{{ route('kaspi-pay.dashboard.confirm') }}">
                        @csrf
                        <label for="kp-code">{{ __('kaspi-pay::dashboard.code_label') }}</label>
                        <input id="kp-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{4,8}" minlength="4" maxlength="8" required autofocus aria-describedby="kp-code-hint" @if (session('kaspi-pay.error') === 'invalid_code') aria-invalid="true" @endif>
                        <p class="kp-note" id="kp-code-hint">{{ __('kaspi-pay::dashboard.code_hint') }}</p>
                    </form>
                    <div class="kp-actions">
                        <button class="kp-button kp-primary" form="kp-confirm" type="submit">{{ __('kaspi-pay::dashboard.connect') }}</button>
                        <form method="post" action="{{ route('kaspi-pay.dashboard.cancel') }}">
                            @csrf
                            <input type="hidden" name="back" value="1">
                            <button class="kp-button kp-secondary" type="submit">{{ __('kaspi-pay::dashboard.back') }}</button>
                        </form>
                    </div>
                @else
                    <form id="kp-start" class="kp-connect-form" method="post" action="{{ route('kaspi-pay.dashboard.start') }}">
                        @csrf
                        <label for="kp-phone">{{ __('kaspi-pay::dashboard.phone_label') }}</label>
                        <input id="kp-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="32" required aria-describedby="kp-phone-hint" @if ($errors->has('phone')) aria-invalid="true" @endif>
                        <p class="kp-note" id="kp-phone-hint">{{ __('kaspi-pay::dashboard.phone_hint') }}</p>
                    </form>
                    <div class="kp-actions">
                        <button class="kp-button kp-primary" form="kp-start" type="submit">{{ __('kaspi-pay::dashboard.send_code') }}</button>
                        @if ($editing && $connection['state'] !== 'disconnected')
                            <form method="post" action="{{ route('kaspi-pay.dashboard.cancel') }}">
                                @csrf
                                <button class="kp-button kp-secondary" type="submit">{{ __('kaspi-pay::dashboard.cancel') }}</button>
                            </form>
                        @endif
                    </div>
                @endif
            @else
                <dl class="kp-details">
                    <div>
                        <dt>{{ __('kaspi-pay::dashboard.organization') }}</dt>
                        <dd>{{ $connection['organization'] ?? __('kaspi-pay::dashboard.not_available') }}</dd>
                    </div>
                    <div>
                        <dt>{{ __('kaspi-pay::dashboard.phone') }}</dt>
                        <dd>{{ $connection['phone'] ?? __('kaspi-pay::dashboard.not_available') }}</dd>
                    </div>
                    <div class="kp-detail-wide">
                        <dt>{{ __('kaspi-pay::dashboard.last_check') }}</dt>
                        <dd>
                            @if ($connection['verified_at'])
                                <time datetime="{{ $connection['verified_at']->toIso8601String() }}">{{ $connection['verified_at']->format(__('kaspi-pay::dashboard.date_format')) }}</time>
                            @else
                                {{ __('kaspi-pay::dashboard.awaiting_check') }}
                            @endif
                        </dd>
                    </div>
                </dl>
                <div class="kp-actions">
                    @if ($connection['state'] === 'active')
                        <form method="post" action="{{ route('kaspi-pay.dashboard.check') }}">
                            @csrf
                            <button class="kp-button kp-primary" type="submit">{{ __('kaspi-pay::dashboard.check') }}</button>
                        </form>
                    @endif
                    <a class="kp-button {{ $connection['state'] === 'expired' ? 'kp-primary' : 'kp-secondary' }}" href="{{ route('kaspi-pay.dashboard', ['connect' => 1]) }}">{{ __('kaspi-pay::dashboard.reconnect') }}</a>
                </div>
            @endif
        </div>

        <nav class="kp-notifications-link" aria-label="{{ __('kaspi-pay::dashboard.notifications.title') }}">
            <a href="{{ route('kaspi-pay.dashboard.notifications') }}">{{ __('kaspi-pay::dashboard.notifications.title') }}</a>
        </nav>

        <footer class="kp-footer" aria-labelledby="kp-poll-title">
            <h2 class="kp-footer-label" id="kp-poll-title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>
                {{ __('kaspi-pay::dashboard.poll.title') }}
            </h2>
            <dl class="kp-poll-details">
                <div><dt>{{ __('kaspi-pay::dashboard.poll.configuration') }}</dt><dd>{{ __('kaspi-pay::dashboard.poll.'.($poll['enabled'] ? 'enabled' : 'disabled')) }}</dd></div>
                <div><dt>{{ __('kaspi-pay::dashboard.poll.interval') }}</dt><dd>{{ __('kaspi-pay::dashboard.poll.seconds', ['count' => $poll['interval']]) }}</dd></div>
                <div><dt>{{ __('kaspi-pay::dashboard.poll.last_completed') }}</dt><dd>
                    @if ($poll['last_completed_at'])
                        <time datetime="{{ $poll['last_completed_at']->toIso8601String() }}">{{ $poll['last_completed_at']->format(__('kaspi-pay::dashboard.date_format')) }}</time>
                    @else
                        {{ __('kaspi-pay::dashboard.poll.never_completed') }}
                    @endif
                </dd></div>
            </dl>
            <details class="kp-poll-help">
                <summary>
                    <span class="kp-help-icon" aria-hidden="true">?</span>
                    {{ __('kaspi-pay::dashboard.poll.help_label') }}
                </summary>
                <p class="kp-note">{{ __('kaspi-pay::dashboard.poll.help') }}</p>
            </details>
        </footer>
    </section>
</main>
</body>
</html>
