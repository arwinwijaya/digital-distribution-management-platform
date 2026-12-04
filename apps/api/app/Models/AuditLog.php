<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only business event record. Never updated or deleted by the app. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'action', 'entity_type', 'entity_id', 'result', 'summary'];

    /**
     * The audit trail is immutable for the application: a persisted record can be neither changed nor removed through
     * the model. (Set-based `query()->delete()` bypasses model events; the database-level guard is tracked under the
     * production-hardening checkpoint.)
     */
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Audit log records are immutable.'));
        static::deleting(fn () => throw new \LogicException('Audit log records cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['summary' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
