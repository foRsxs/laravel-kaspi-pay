<?php

declare(strict_types=1);

namespace Forsxs\KaspiPay\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DashboardEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('kaspi-pay.dashboard.enabled'), 404);

        return $next($request);
    }
}
