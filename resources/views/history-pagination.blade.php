@if ($paginator->hasPages())
    <nav class="kp-pagination" aria-label="{{ __('kaspi-pay::dashboard.history.pagination') }}">
        <ul class="kp-pagination-list">
            @foreach ($elements as $element)
                @if (is_string($element))
                    <li><span class="kp-pagination-ellipsis" aria-hidden="true">{{ $element }}</span></li>
                @else
                    @foreach ($element as $page => $url)
                        <li>
                            @if ($page === $paginator->currentPage())
                                <span class="kp-button kp-pagination-link" aria-current="page">{{ $page }}</span>
                            @else
                                <a class="kp-button kp-secondary kp-pagination-link" href="{{ $url }}" aria-label="{{ __('kaspi-pay::dashboard.history.page', ['page' => $page]) }}">{{ $page }}</a>
                            @endif
                        </li>
                    @endforeach
                @endif
            @endforeach
        </ul>
    </nav>
@endif
