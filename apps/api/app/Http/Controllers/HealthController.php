<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Unauthenticated liveness/readiness endpoint.
 *
 * Implemented as an invokable controller (not a route closure) so that
 * `php artisan route:cache` works in production — route caching cannot serialize
 * closures and aborts the whole build step otherwise.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'healthy',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Readiness: the instance can serve traffic only if the database answers. Unauthenticated and deliberately terse:
     * a failure is logged with the exception (and the request's correlation id), never returned to the caller.
     */
    public function ready(): JsonResponse
    {
        try {
            DB::select('select 1');
            $database = 'ok';
        } catch (Throwable $exception) {
            Log::error('readiness_check_failed', ['check' => 'database', 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            $database = 'failed';
        }

        $ready = $database === 'ok';

        return response()->json([
            'status' => $ready ? 'ready' : 'unavailable',
            'checks' => ['database' => $database],
            'timestamp' => now()->toIso8601String(),
        ], $ready ? 200 : 503);
    }
}
