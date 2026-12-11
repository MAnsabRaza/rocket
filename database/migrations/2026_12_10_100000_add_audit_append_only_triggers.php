<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M15.2 A4 — make the ISO audit trails append-only.
 *
 * The Eloquent models also guard updating/deleting. These triggers close the
 * raw-SQL hole so an UPDATE/DELETE cannot rewrite workflow history even when a
 * caller bypasses the models. INSERT is deliberately untouched.
 */
return new class extends Migration
{
    /** @var array<int, array{0:string,1:string,2:string,3:string}> [trigger, table, timing, operation] */
    private array $guards = [
        ['iso_audit_log_prevent_update', 'iso_audit_log', 'UPDATE', 'ISO audit log entries are append-only and cannot be updated.'],
        ['iso_audit_log_prevent_delete', 'iso_audit_log', 'DELETE', 'ISO audit log entries are append-only and cannot be deleted.'],
        ['iso_record_audit_log_prevent_update', 'iso_record_audit_log', 'UPDATE', 'ISO record audit log entries are append-only and cannot be updated.'],
        ['iso_record_audit_log_prevent_delete', 'iso_record_audit_log', 'DELETE', 'ISO record audit log entries are append-only and cannot be deleted.'],
    ];

    public function up(): void
    {
        if (!$this->supportsTriggers()) {
            return;
        }

        foreach ($this->guards as [$trigger, $table, $operation, $message]) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            DB::unprepared(
                "CREATE TRIGGER {$trigger} BEFORE {$operation} ON {$table} "
                . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'"
            );
        }
    }

    public function down(): void
    {
        if (!$this->supportsTriggers()) {
            return;
        }

        foreach ($this->guards as [$trigger]) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }

    private function supportsTriggers(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
