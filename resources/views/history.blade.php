<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{{ __('kaspi-pay::dashboard.history.title') }} — Kaspi Pay</title>
    <link rel="stylesheet" href="{{ route('kaspi-pay.dashboard.styles') }}">
</head>
<body>
<main class="kp-page">
    <section class="kp-shell kp-history-shell" aria-labelledby="kp-title">
        <header class="kp-header kp-history-header">
            <div class="kp-heading">
                <h1 id="kp-title">{{ __('kaspi-pay::dashboard.history.title') }}</h1>
                <p>{{ __('kaspi-pay::dashboard.history.subtitle') }}</p>
            </div>
            <a class="kp-back" href="{{ route('kaspi-pay.dashboard') }}">{{ __('kaspi-pay::dashboard.history.back') }}</a>
        </header>
        <div class="kp-history-body">
            @if (in_array(session('kaspi-pay.refund_status'), ['refunded', 'review', 'failed', 'not_connected', 'unavailable'], true))
                <p class="kp-message kp-refund-notice {{ session('kaspi-pay.refund_status') === 'refunded' ? 'kp-success' : 'kp-error' }}" role="{{ session('kaspi-pay.refund_status') === 'refunded' ? 'status' : 'alert' }}">{{ __('kaspi-pay::dashboard.refund.status.'.session('kaspi-pay.refund_status')) }}</p>
            @endif
            <form class="kp-filters" method="get" action="{{ route('kaspi-pay.dashboard.history') }}" role="search">
                <div class="kp-search-field">
                    <label for="kp-search">{{ __('kaspi-pay::dashboard.history.search_label') }}</label>
                    <input id="kp-search" name="search" type="search" maxlength="191" value="{{ $search }}" aria-describedby="kp-search-hint">
                    <p class="kp-note" id="kp-search-hint">{{ __('kaspi-pay::dashboard.history.search_hint') }}</p>
                </div>
                <div>
                    <label for="kp-status-filter">{{ __('kaspi-pay::dashboard.history.status') }}</label>
                    <select id="kp-status-filter" name="status">
                        <option value="all" @selected($selectedStatus === 'all')>{{ __('kaspi-pay::dashboard.history.all_statuses') }}</option>
                        @foreach ($statuses as $status)
                            <option value="{{ $status }}" @selected($selectedStatus === $status)>{{ __('kaspi-pay::dashboard.history.states.'.$status) }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="kp-button kp-primary" type="submit">{{ __('kaspi-pay::dashboard.history.filter') }}</button>
                @if ($search !== '' || $selectedStatus !== 'all')
                    <a class="kp-filter-reset" href="{{ route('kaspi-pay.dashboard.history') }}">{{ __('kaspi-pay::dashboard.history.reset') }}</a>
                @endif
            </form>

            @if ($payments->isEmpty())
                <div class="kp-empty" role="status">
                    <h2>{{ __('kaspi-pay::dashboard.history.empty_title') }}</h2>
                    <p>{{ __('kaspi-pay::dashboard.history.'.($search !== '' || $selectedStatus !== 'all' ? 'empty_filtered' : 'empty_hint')) }}</p>
                </div>
            @else
                <div class="kp-table-scroll" role="region" aria-label="{{ __('kaspi-pay::dashboard.history.table_label') }}" tabindex="0">
                    <table class="kp-table">
                        <caption class="kp-visually-hidden">{{ __('kaspi-pay::dashboard.history.table_label') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ __('kaspi-pay::dashboard.history.time') }}</th>
                                <th scope="col">{{ __('kaspi-pay::dashboard.history.reference') }}</th>
                                <th scope="col">{{ __('kaspi-pay::dashboard.history.type') }}</th>
                                <th class="kp-money" scope="col">{{ __('kaspi-pay::dashboard.history.amount') }}</th>
                                <th scope="col">{{ __('kaspi-pay::dashboard.history.status') }}</th>
                                <th scope="col">{{ __('kaspi-pay::dashboard.history.receipt') }}</th>
                                <th scope="col">{{ __('kaspi-pay::dashboard.refund.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($payments as $payment)
                                <tr>
                                    <td class="kp-time-cell">
                                        @if ($payment->created_at)
                                            <time datetime="{{ $payment->created_at->toIso8601String() }}">{{ $payment->created_at->format(__('kaspi-pay::dashboard.date_format')) }}</time>
                                        @else
                                            {{ __('kaspi-pay::dashboard.not_available') }}
                                        @endif
                                    </td>
                                    <th scope="row" class="kp-reference">
                                        {{ $payment->reference }}
                                        <span class="kp-operation-id">{{ __('kaspi-pay::dashboard.history.operation_id') }}: {{ $payment->operation_id ?? __('kaspi-pay::dashboard.not_available') }}</span>
                                    </th>
                                    <td>{{ __('kaspi-pay::dashboard.history.types.'.$payment->type) }}</td>
                                    <td class="kp-money">
                                        {{ $payment->amount }} <span class="kp-currency">{{ $payment->currency }}</span>
                                        @if ($payment->status === 'paid')
                                            <span class="kp-refund-total">{{ __('kaspi-pay::dashboard.refund.refunded_amount') }}: {{ $payment->refundedAmount() }} {{ $payment->currency }}</span>
                                            <span class="kp-refund-total">{{ __('kaspi-pay::dashboard.history.refund_balance') }}: {{ $payment->remainingRefundAmount() }} {{ $payment->currency }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="kp-payment-state {{ $payment->status === 'paid' ? 'is-paid' : '' }}">{{ __('kaspi-pay::dashboard.history.states.'.$payment->status) }}</span>
                                        @if ($payment->refund_status)
                                            <span class="kp-refund">{{ __('kaspi-pay::dashboard.history.refund') }}: {{ __('kaspi-pay::dashboard.history.refund_states.'.$payment->refund_status) }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($payment->receipt_url)
                                            <a href="{{ $payment->receipt_url }}" rel="noreferrer">{{ __('kaspi-pay::dashboard.history.open_receipt') }}<span class="kp-visually-hidden">: {{ $payment->reference }}</span></a>
                                        @else
                                            <span class="kp-muted">{{ __('kaspi-pay::dashboard.history.no_receipt') }}</span>
                                        @endif
                                    </td>
                                    <td class="kp-row-actions">
                                        @if ($payment->canRefund())
                                            <a href="{{ route('kaspi-pay.dashboard.refund.confirm', ['operation' => $payment]) }}">{{ __('kaspi-pay::dashboard.refund.action') }}<span class="kp-visually-hidden">: {{ $payment->reference }}</span></a>
                                        @else
                                            <span class="kp-muted" aria-label="{{ __('kaspi-pay::dashboard.refund.no_actions') }}">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <nav class="kp-pagination" aria-label="{{ __('kaspi-pay::dashboard.history.pagination') }}">
                @if ($payments->previousPageUrl())
                    <a class="kp-button kp-secondary" href="{{ $payments->previousPageUrl() }}" rel="prev">{{ __('kaspi-pay::dashboard.history.previous') }}</a>
                @else
                    <span class="kp-button kp-secondary" aria-disabled="true">{{ __('kaspi-pay::dashboard.history.previous') }}</span>
                @endif
                <span class="kp-page-number">{{ __('kaspi-pay::dashboard.history.page', ['page' => $payments->currentPage()]) }}</span>
                @if ($payments->nextPageUrl())
                    <a class="kp-button kp-secondary" href="{{ $payments->nextPageUrl() }}" rel="next">{{ __('kaspi-pay::dashboard.history.next') }}</a>
                @else
                    <span class="kp-button kp-secondary" aria-disabled="true">{{ __('kaspi-pay::dashboard.history.next') }}</span>
                @endif
            </nav>
        </div>
    </section>
</main>
</body>
</html>
