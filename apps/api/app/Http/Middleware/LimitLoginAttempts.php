<?php

namespace App\Http\Middleware;

use App\Services\AuditLogService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brute-force protection for POST /auth/login (approved SEC-1).
 *
 * Three independent counters, all stored in the shared cache (Redis in production):
 *  - account + IP : 10 attempts / minute   (stops a single client hammering one account)
 *  - IP           : 30 attempts / minute   (stops one client spraying many accounts)
 *  - account only : 60 attempts / 15 min   (stops a distributed attack on one account; it does NOT depend on
 *                   the client IP, which behind a proxy that forwards a client-supplied X-Forwarded-For is spoofable)
 *
 * The 429 body is identical whether or not the account exists (no enumeration). A successful login clears the
 * account+IP counter only. One `auth.login_throttled` audit event is written per lockout window, so a flood is
 * visible without growing the audit table per request. The raw email is never stored, only a hash.
 */
class LimitLoginAttempts
{
    private const ACCOUNT_IP = ['max' => 10, 'decay' => 60];

    private const IP = ['max' => 30, 'decay' => 60];

    private const ACCOUNT = ['max' => 60, 'decay' => 900];

    public function handle(Request $request, Closure $next): Response
    {
        $email = strtolower(trim((string) $request->input('email')));
        $ip = (string) $request->ip();
        $accountHash = hash('sha256', $email);
        $limits = [
            'account_ip' => ['key' => 'login:ai:'.hash('sha256', $email.'|'.$ip)] + self::ACCOUNT_IP,
            'ip' => ['key' => 'login:ip:'.$ip] + self::IP,
            'account' => ['key' => 'login:acct:'.$accountHash] + self::ACCOUNT,
        ];

        foreach ($limits as $scope => $limit) {
            if (RateLimiter::tooManyAttempts($limit['key'], $limit['max'])) {
                $retryAfter = RateLimiter::availableIn($limit['key']);
                $this->auditOncePerWindow($scope, $limit['key'], $retryAfter, $ip, $accountHash);

                return response()->json([
                    'status' => 'error',
                    'message' => 'Too many login attempts. Please try again later.',
                    'retry_after' => $retryAfter,
                ], 429, ['Retry-After' => (string) $retryAfter]);
            }
        }

        foreach ($limits as $limit) {
            RateLimiter::hit($limit['key'], $limit['decay']);
        }

        $response = $next($request);

        if ($response->getStatusCode() === 200) {
            RateLimiter::clear($limits['account_ip']['key']);
        }

        return $response;
    }

    private function auditOncePerWindow(string $scope, string $key, int $retryAfter, string $ip, string $accountHash): void
    {
        RateLimiter::attempt('login:audit:'.$key, 1, function () use ($scope, $ip, $accountHash): void {
            app(AuditLogService::class)->record('auth.login_throttled', 'auth', null, [
                'scope' => $scope, 'ip' => $ip, 'email_hash' => substr($accountHash, 0, 16),
            ], 'failure');
        }, max(1, $retryAfter));
    }
}
