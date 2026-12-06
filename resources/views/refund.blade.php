<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ __('kaspi-pay::dashboard.refund.title') }} — Kaspi Pay</title>
    <link rel="stylesheet" href="{{ route('kaspi-pay.dashboard.styles') }}">
</head>
<body>
<main class="kp-page">
    <section class="kp-shell" aria-labelledby="kp-title">
        <header class="kp-header kp-header-with-back">
            <a class="kp-button kp-secondary kp-back-button" href="{{ route('kaspi-pay.dashboard.history') }}">
                <span aria-hidden="true">←</span>
                {{ __('kaspi-pay::dashboard.back') }}
            </a>
            <div class="kp-heading">
                <h1 id="kp-title">{{ __('kaspi-pay::dashboard.refund.title') }}</h1>
            </div>
        </header>
        <div class="kp-body">
            <dl class="kp-details kp-refund-details">
                <div>
                    <dt>{{ __('kaspi-pay::dashboard.history.reference') }}</dt>
                    <dd>{{ $operation->reference }}</dd>
                </div>
                <div>
                    <dt>{{ __('kaspi-pay::dashboard.history.operation_id') }}</dt>
                    <dd>{{ $operation->operation_id }}</dd>
                </div>
                <div class="kp-detail-wide">
                    <dt>{{ __('kaspi-pay::dashboard.refund.paid_amount') }}</dt>
                    <dd>{{ $operation->amount }} {{ $operation->currency }}</dd>
                </div>
                <div>
                    <dt>{{ __('kaspi-pay::dashboard.refund.refunded_amount') }}</dt>
                    <dd>{{ $operation->refundedAmount() }} {{ $operation->currency }}</dd>
                </div>
                <div>
                    <dt>{{ __('kaspi-pay::dashboard.refund.remaining_amount') }}</dt>
                    <dd>{{ $operation->remainingRefundAmount() }} {{ $operation->currency }}</dd>
                </div>
            </dl>
            <p class="kp-refund-description" id="kp-refund-description">{{ __('kaspi-pay::dashboard.refund.description') }}</p>
            <form class="kp-refund-form" id="kp-refund-form" method="post" action="{{ route('kaspi-pay.dashboard.refund.submit', ['operation' => $operation]) }}" aria-describedby="kp-refund-description">
                @csrf
                <input type="hidden" name="refund_reference" value="{{ old('refund_reference', $refundReference) }}">
                <label for="kp-refund-amount">{{ __('kaspi-pay::dashboard.refund.amount') }} ({{ $operation->currency }})</label>
                <input id="kp-refund-amount" name="amount" type="text" inputmode="decimal" autocomplete="off" value="{{ old('amount', '') }}" maxlength="32" required aria-describedby="kp-refund-amount-hint @error('amount') kp-refund-amount-error @enderror" @error('amount') aria-invalid="true" @enderror>
                <p class="kp-note" id="kp-refund-amount-hint">{{ __('kaspi-pay::dashboard.refund.amount_hint') }}</p>
                @error('amount')
                    <p class="kp-message kp-error" id="kp-refund-amount-error" role="alert">{{ $message }}</p>
                @enderror
            </form>
            <div class="kp-actions">
                <button class="kp-button kp-refund-confirm" form="kp-refund-form" type="submit">{{ __('kaspi-pay::dashboard.refund.confirm') }}</button>
                <a class="kp-button kp-secondary" href="{{ route('kaspi-pay.dashboard.history') }}">{{ __('kaspi-pay::dashboard.cancel') }}</a>
            </div>
        </div>
    </section>
</main>
</body>
</html>
