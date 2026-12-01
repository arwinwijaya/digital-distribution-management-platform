<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B2B payment lifecycle (additive; no existing row is changed).
 *
 * `payments.status` already exists and every financial consumer filters
 * `status = 'completed'`, so that value stays the single "financially effective"
 * state. New states are `pending_verification`, `rejected` and `reversed`; they are
 * excluded from balances, credit, analytics and metrics automatically.
 *
 * Legacy rows keep status `completed` with all new metadata NULL. NULL
 * `verification_source` therefore means "applied before the lifecycle existed";
 * no verifier or verification time is fabricated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            // trusted_cash | reviewer ; NULL = legacy applied payment
            $table->string('verification_source', 16)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('verification_reference', 64)->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();

            $table->index('status');
        });

        Schema::create('payment_reversals', function (Blueprint $table): void {
            $table->id();
            // One reversal per payment, enforced by the database (duplicate reversal is impossible).
            $table->foreignId('payment_id')->unique()->constrained('payments')->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255);
            $table->decimal('amount', 14, 2);
            $table->decimal('invoice_balance_before', 14, 2)->nullable();
            $table->decimal('invoice_balance_after', 14, 2)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reversals');
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['status']);
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['verification_source', 'verified_at', 'verification_reference', 'rejected_at', 'rejection_reason']);
        });
    }
};
