<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePosWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('pos.writes_enabled', false)) {
            return response()->json([
                'status' => 'error',
                'code' => 'pos_writes_disabled',
            ], 503);
        }

        return $next($request);
    }
}
