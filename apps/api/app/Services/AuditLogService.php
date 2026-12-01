<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Appends business events to the central audit log.
 *
 * Auditing must never break the business write it describes, so failures are
 * logged and swallowed. Summaries hold small scalar facts only; anything that
 * looks like a credential is dropped.
 */
class AuditLogService
{
    private const FORBIDDEN_KEY = '/pass|token|secret|authorization|api[_-]?key/i';

    /** @param array<string, mixed> $summary */
    public function record(string $action, string $entityType, int|string|null $entityId, array $summary = [], string $result = 'success', ?int $userId = null): ?AuditLog
    {
        try {
            // Nested transaction = savepoint: a failed insert cannot poison the caller's
            // (PostgreSQL) transaction when auditing is called from inside one.
            return DB::transaction(fn () => AuditLog::create([
                'user_id' => $userId ?? Auth::id(),
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId === null ? null : (string) $entityId,
                'result' => $result,
                'summary' => $this->sanitize($summary) ?: null,
            ]));
        } catch (Throwable $exception) {
            Log::warning('audit_log_write_failed', ['action' => $action, 'entity_type' => $entityType, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, scalar|null>
     */
    private function sanitize(array $summary): array
    {
        $clean = [];
        foreach ($summary as $key => $value) {
            if (preg_match(self::FORBIDDEN_KEY, (string) $key) || (! is_scalar($value) && $value !== null)) {
                continue;
            }
            $clean[$key] = is_string($value) ? mb_substr($value, 0, 255) : $value;
        }

        return $clean;
    }
}
