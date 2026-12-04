<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * E.2: database-level protection of the append-only audit trail.
 *
 * The application never updates or deletes an audit row (the model refuses it), but a set-based statement or a stray
 * maintenance script bypasses model events. These triggers make the table immutable for every writer:
 *  - DELETE is always refused.
 *  - UPDATE is refused, except the single change the `user_id` foreign key's ON DELETE SET NULL performs (so removing a
 *    user account still works and every other column is left untouched).
 * Archiving or purging for retention is a deliberate operation for a database administrator (drop/disable the trigger
 * in a reviewed change); it is not something an application role can do by accident.
 *
 * Additive and reversible; rows and columns are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION audit_logs_guard() RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'audit_logs rows cannot be deleted' USING ERRCODE = 'restrict_violation';
    END IF;
    IF NEW.user_id IS NULL
       AND NEW.id = OLD.id
       AND NEW.action IS NOT DISTINCT FROM OLD.action
       AND NEW.entity_type IS NOT DISTINCT FROM OLD.entity_type
       AND NEW.entity_id IS NOT DISTINCT FROM OLD.entity_id
       AND NEW.result IS NOT DISTINCT FROM OLD.result
       AND NEW.summary::text IS NOT DISTINCT FROM OLD.summary::text
       AND NEW.created_at IS NOT DISTINCT FROM OLD.created_at THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'audit_logs rows are immutable' USING ERRCODE = 'restrict_violation';
END;
$$ LANGUAGE plpgsql
SQL);
            DB::unprepared('CREATE TRIGGER audit_logs_guard_trigger BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_guard()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs BEGIN SELECT RAISE(ABORT, 'audit_logs rows cannot be deleted'); END");
            DB::unprepared(<<<'SQL'
CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
WHEN NOT (NEW.user_id IS NULL AND NEW.id = OLD.id AND NEW.action IS OLD.action AND NEW.entity_type IS OLD.entity_type
          AND NEW.entity_id IS OLD.entity_id AND NEW.result IS OLD.result AND NEW.summary IS OLD.summary AND NEW.created_at IS OLD.created_at)
BEGIN SELECT RAISE(ABORT, 'audit_logs rows are immutable'); END
SQL);
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_guard_trigger ON audit_logs');
            DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_guard()');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
        }
    }
};
