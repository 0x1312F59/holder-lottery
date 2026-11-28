<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Hides the local demo helpers unless DEMO_MODE is on. */
class EnsureDemoMode
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('lottery.demo'), 404);

        return $next($request);
    }
}
