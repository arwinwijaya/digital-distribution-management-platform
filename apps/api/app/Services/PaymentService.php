<?php

namespace App\Services;

use App\Exceptions\MakerCheckerViolationException;
use App\Exceptions\PosOrderNotB2bException;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentReversal;
use App\Models\User;
use App\Support\ConcurrencyTestBarrier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PaymentService
{
    public function __construct(
        private readonly ReceiptService $receiptService,
        private readonly FinanceAuthorizationService $authorization,
    ) {
    }

    /**
     * Record one completed payment while serializing all balance changes for an order.
     * The idempotency key is unique in the database and replayed requests are safe.
     *
     * @return array{payment: Payment, created: bool}
     */
    public function record(array $data, User $user): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return DB::transaction(fn () => $this->recordInTransaction($data, $user));
            } catch (QueryException $exception) {
                $existing = $this->findCommittedPayment($data['idempotency_key']);
                if ($existing) {
                    return $this->replayExistingPayment($existing, $data, $user);
                }

                if ($attempt === 2) {
                    throw $exception;
                }
                usleep(10000 * ($attempt + 1));
            }
        }

        throw new \LogicException('Unable to record payment.');
    }

    /**
     * Execute the payment workflow inside the caller's transaction.
     *
     * Lock order is deliberate: outlet first, then order. The idempotency
     * lookup remains after both locks so a waiting request replays the winner.
     *
     * @return array{payment: Payment, created: bool}
     */
    private function recordInTransaction(array $data, User $user): array
    {
        if (config('orders.concurrency_barrier_enabled', false)) {
            ConcurrencyTestBarrier::await('payment');
        }
        $order = $this->lockOrderForPayment($data['order_id']);
        $existing = $this->findPaymentForUpdate($data['idempotency_key']);

        if ($existing) {
            return $this->replayExistingPayment($existing, $data, $user);
        }

        return $this->createPaymentForOrder($order, $data, $user);
    }

    private function lockOrderForPayment(int|string $orderId): Order
    {
        // Serialize payment updates with credit-consuming order submissions.
        $unlocked = Order::whereKey($orderId)->firstOrFail();
        // Reject POS before the outlet or order lock, idempotency lookup or any write.
        PosOrderNotB2bException::assertB2b($unlocked);
        Outlet::whereKey($unlocked->outlet_id)->lockForUpdate()->firstOrFail();

        // The order lock makes the paid/remaining calculation safe for races.
        $order = Order::lockForUpdate()->findOrFail($orderId);
        PosOrderNotB2bException::assertB2b($order);

        return $order;
    }

    private function findPaymentForUpdate(string $idempotencyKey): ?Payment
    {
        return Payment::where('idempotency_key', $idempotencyKey)
            ->lockForUpdate()
            ->first();
    }

    private function findCommittedPayment(string $idempotencyKey): ?Payment
    {
        // A unique-key conflict may occur after another transaction wins between
        // our lookup and insert. Read back that committed winner when available.
        try {
            return Payment::where('idempotency_key', $idempotencyKey)->first();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * @return array{payment: Payment, created: bool}
     */
    private function createPaymentForOrder(Order $order, array $data, User $user): array
    {
        $invoice = Invoice::query()
            ->where('order_id', $order->id)
            ->lockForUpdate()
            ->first();
        $this->validatePayableOrder($order, $user, $invoice);
        [$paidCents, $totalCents, $amountCents] = $this->paymentBalances($order, $invoice, $data['amount']);

        if ($amountCents > $totalCents - $paidCents) {
            throw ValidationException::withMessages([
                'amount' => 'Payment cannot exceed the outstanding balance.',
            ]);
        }

        $immediate = $this->isTrustedCashRecording($user, (string) $data['payment_method']);
        $payment = $this->createPaymentRecord($order, $data, $amountCents, $user, $immediate);
        if ($immediate) {
            $this->settle($order, $invoice, 'Payment recorded');
        }

        app(AuditLogService::class)->record('payment.recorded', 'payment', $payment->id, [
            'order_id' => $payment->order_id, 'amount' => (string) $payment->amount, 'method' => $payment->payment_method,
            'status' => $payment->status, 'classification' => $immediate ? Payment::SOURCE_TRUSTED_CASH : Payment::STATUS_PENDING,
        ], 'success', $user->id);

        return ['payment' => $payment->load('order'), 'created' => true];
    }

    private function validatePayableOrder(Order $order, User $user, ?Invoice $invoice = null): void
    {
        $this->authorizeOrder($order, $user);
        if (!in_array($order->status, ['Delivered', 'Partially Paid'], true)) {
            throw ValidationException::withMessages([
                'order_id' => "Payments can only be recorded for delivered orders. Current status: {$order->status}.",
            ]);
        }
        if ($invoice && in_array($invoice->status, [Invoice::PAID, Invoice::CANCELLED], true)) {
            throw ValidationException::withMessages([
                'order_id' => "Payments cannot be recorded for a {$invoice->status} invoice.",
            ]);
        }
    }

    /** @return array{int, int, int} */
    private function paymentBalances(Order $order, ?Invoice $invoice, mixed $amount): array
    {
        $paidCents = $this->validCompletedPaymentCents($order->id);
        $totalCents = $this->moneyToCents($invoice?->total_amount ?? $order->total_amount);

        return [$paidCents, $totalCents, $this->moneyToCents($amount)];
    }

    private function validCompletedPaymentCents(int $orderId): int
    {
        return $this->moneyToCents(
            Payment::query()
                ->where('order_id', $orderId)
                ->completedPositive()
                ->sum('amount')
        );
    }

    private function createPaymentRecord(Order $order, array $data, int $amountCents, User $recorder, bool $immediate): Payment
    {
        $payment = Payment::create([
            'order_id' => $order->id,
            'outlet_id' => $order->outlet_id,
            'amount' => number_format($amountCents / 100, 2, '.', ''),
            'payment_method' => $data['payment_method'],
            'status' => $immediate ? Payment::STATUS_VERIFIED : Payment::STATUS_PENDING,
            'idempotency_key' => $data['idempotency_key'],
            'receipt_reference' => null,
            'recorded_by' => $recorder->id,
            // Trusted cash is a recording path, NOT an independent verification: no verifier is claimed.
            'verification_source' => $immediate ? Payment::SOURCE_TRUSTED_CASH : null,
            'verified_at' => $immediate ? now() : null,
        ]);
        if ($immediate) {
            $payment->receipt_reference = $this->receiptService->generate($payment);
            $payment->save();
        }

        return $payment;
    }

    /** Approved P1: only a Finance user recording a cash payment is applied without a reviewer. */
    private function isTrustedCashRecording(User $user, string $method): bool
    {
        return $this->authorization->isFinance($user)
            && PaymentMethod::query()->where('code', $method)->where('type', 'cash')->exists();
    }

    /**
     * Validate and replay a payment already committed for this request identity.
     *
     * @return array{payment: Payment, created: bool}
     */
    private function replayExistingPayment(Payment $payment, array $data, User $user): array
    {
        $payment->load('order');
        $order = $payment->order;
        if (!$order) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This payment request identity is not associated with a valid order.',
            ]);
        }

        $this->authorizeOrder($order, $user);
        if ((int) $payment->order_id !== (int) $data['order_id']) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This payment request identity was already used for another order.',
            ]);
        }
        if ($this->moneyToCents($payment->amount) !== $this->moneyToCents($data['amount'])) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This payment request identity was already used with a different amount.',
            ]);
        }
        if ((string) $payment->payment_method !== (string) $data['payment_method']) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This payment request identity was already used with a different payment method.',
            ]);
        }

        return ['payment' => $payment, 'created' => false];
    }

    private function authorizeOrder(Order $order, User $user): void
    {
        if ($this->authorization->isAdmin($user) || $this->authorization->isFinance($user)) {
            return;
        }

        if (!$this->authorization->hasCurrentRole($user, 'outlet')
            || !$user->outlet
            || (int) $user->outlet->id !== (int) $order->outlet_id) {
            abort(403, 'You are not authorized to record payment for this order.');
        }
    }

    /**
     * Single source of settlement truth: derive the order and invoice paid state from the
     * financially effective payments (status `completed`) inside the caller's locked transaction.
     * Used by recording, verification and reversal so they can never disagree.
     *
     * A reversal never rewrites fulfillment: an order that was Paid/Partially Paid returns to
     * `Delivered` (still fulfilled, balance outstanding) when nothing effective remains.
     */
    public function settle(Order $order, ?Invoice $invoice, string $note): void
    {
        $paidCents = $this->validCompletedPaymentCents($order->id);
        $totalCents = $this->moneyToCents($invoice?->total_amount ?? $order->total_amount);
        if ($paidCents > $totalCents) {
            throw ValidationException::withMessages(['amount' => 'Payment cannot exceed the invoice outstanding balance.']);
        }

        $previous = $order->status;
        $order->paid_amount = number_format($paidCents / 100, 2, '.', '');
        if ($paidCents === $totalCents) {
            $order->status = 'Paid';
        } elseif ($paidCents > 0) {
            $order->status = 'Partially Paid';
        } elseif (in_array($previous, ['Paid', 'Partially Paid'], true)) {
            $order->status = 'Delivered';
        }
        $order->save();
        $order->recordStatus($order->status, $note);

        if ($invoice && $invoice->status !== Invoice::CANCELLED) {
            $invoice->update([
                'paid_amount' => number_format($paidCents / 100, 2, '.', ''),
                'balance_amount' => number_format(($totalCents - $paidCents) / 100, 2, '.', ''),
                'status' => $paidCents === $totalCents ? Invoice::PAID : ($paidCents > 0 ? Invoice::PARTIALLY_PAID : Invoice::UNPAID),
            ]);
        }
    }

    /**
     * Verify a pending payment (approved P1/P5). Idempotent for the same reviewer; any other
     * non-pending state is a 409. Lock order matches recording: outlet, order, invoice, payment.
     *
     * @return array{payment: Payment, replayed: bool}
     */
    private function runVerify(int $paymentId, User $reviewer, ?string $reference): array
    {
        return DB::transaction(function () use ($paymentId, $reviewer, $reference): array {
            [$order, $invoice, $payment] = $this->lockForTransition($paymentId);
            // Authorization before state: the recorder is refused whatever the payment's current state.
            $this->assertIndependent($payment, $reviewer, 'verify', false);

            if ($payment->status === Payment::STATUS_VERIFIED
                && $payment->verification_source === Payment::SOURCE_REVIEWER
                && (int) $payment->verified_by === (int) $reviewer->id) {
                return ['payment' => $payment, 'replayed' => true];
            }
            $this->assertState($payment, [Payment::STATUS_PENDING], 'verified');

            if (! in_array($order->status, ['Delivered', 'Partially Paid'], true)) {
                throw ValidationException::withMessages(['order_id' => "Payments can only be verified for delivered orders. Current status: {$order->status}."]);
            }
            if ($invoice && in_array($invoice->status, [Invoice::PAID, Invoice::CANCELLED], true)) {
                throw ValidationException::withMessages(['order_id' => "Payments cannot be verified for a {$invoice->status} invoice."]);
            }
            $totalCents = $this->moneyToCents($invoice?->total_amount ?? $order->total_amount);
            if ($this->moneyToCents($payment->amount) > $totalCents - $this->validCompletedPaymentCents($order->id)) {
                throw ValidationException::withMessages(['amount' => 'Payment cannot exceed the outstanding balance.']);
            }

            $payment->forceFill([
                'status' => Payment::STATUS_VERIFIED,
                'verification_source' => Payment::SOURCE_REVIEWER,
                'verified_by' => $reviewer->id,
                'verified_at' => now(),
                'verification_reference' => $reference,
                'receipt_reference' => $payment->receipt_reference ?? $this->receiptService->generate($payment),
            ])->save();
            $this->settle($order, $invoice, 'Payment verified');

            app(AuditLogService::class)->record('payment.verified', 'payment', $payment->id, [
                'order_id' => $payment->order_id, 'amount' => (string) $payment->amount, 'recorded_by' => $payment->recorded_by,
                'verification_reference' => $reference,
            ], 'success', $reviewer->id);

            return ['payment' => $payment, 'replayed' => false];
        });
    }

    /**
     * Reject a pending payment. The record stays in history and never touches balances.
     *
     * @return array{payment: Payment, replayed: bool}
     */
    private function runReject(int $paymentId, User $reviewer, string $reason): array
    {
        return DB::transaction(function () use ($paymentId, $reviewer, $reason): array {
            [, , $payment] = $this->lockForTransition($paymentId);
            $this->assertIndependent($payment, $reviewer, 'reject', false);

            if ($payment->status === Payment::STATUS_REJECTED
                && (int) $payment->rejected_by === (int) $reviewer->id && $payment->rejection_reason === $reason) {
                return ['payment' => $payment, 'replayed' => true];
            }
            $this->assertState($payment, [Payment::STATUS_PENDING], 'rejected');

            $payment->forceFill([
                'status' => Payment::STATUS_REJECTED,
                'rejected_by' => $reviewer->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ])->save();

            app(AuditLogService::class)->record('payment.rejected', 'payment', $payment->id, [
                'order_id' => $payment->order_id, 'amount' => (string) $payment->amount, 'recorded_by' => $payment->recorded_by, 'reason' => $reason,
            ], 'success', $reviewer->id);

            return ['payment' => $payment, 'replayed' => false];
        });
    }

    /**
     * Reverse a financially effective payment (approved P2/P4/P5): an immutable reversal record,
     * the payment marked `reversed`, and balances recomputed from what remains effective. It does not
     * refund money, cancel the order, restore stock or undo delivery.
     *
     * @return array{payment: Payment, reversal: PaymentReversal, replayed: bool}
     */
    private function runReverse(int $paymentId, User $actor, string $reason, ?string $idempotencyKey): array
    {
        return DB::transaction(function () use ($paymentId, $actor, $reason, $idempotencyKey): array {
            [$order, $invoice, $payment] = $this->lockForTransition($paymentId);
            $this->assertIndependent($payment, $actor, 'reverse', true);

            $existing = PaymentReversal::where('payment_id', $payment->id)->first();
            if ($existing) {
                if ((int) $existing->reversed_by === (int) $actor->id
                    && ($idempotencyKey !== null ? $existing->idempotency_key === $idempotencyKey : $existing->reason === $reason)) {
                    return ['payment' => $payment, 'reversal' => $existing, 'replayed' => true];
                }
                throw new ConflictHttpException('This payment has already been reversed.');
            }
            $this->assertState($payment, [Payment::STATUS_VERIFIED], 'reversed');

            if ($order->status === 'Cancelled' || ($invoice && $invoice->status === Invoice::CANCELLED)) {
                throw new ConflictHttpException('A payment on a cancelled order or invoice cannot be reversed.');
            }

            $totalCents = $this->moneyToCents($invoice?->total_amount ?? $order->total_amount);
            $paidBefore = $this->validCompletedPaymentCents($order->id);
            $amountCents = $this->moneyToCents($payment->amount);
            $reversal = PaymentReversal::create([
                'payment_id' => $payment->id,
                'reversed_by' => $actor->id,
                'reason' => $reason,
                'amount' => $payment->amount,
                'invoice_balance_before' => number_format(($totalCents - $paidBefore) / 100, 2, '.', ''),
                'invoice_balance_after' => number_format(($totalCents - ($paidBefore - $amountCents)) / 100, 2, '.', ''),
                'idempotency_key' => $idempotencyKey,
            ]);
            $payment->forceFill(['status' => Payment::STATUS_REVERSED])->save();
            $this->settle($order, $invoice, 'Payment reversed');

            app(AuditLogService::class)->record('payment.reversed', 'payment', $payment->id, [
                'order_id' => $payment->order_id, 'amount' => (string) $payment->amount, 'reason' => $reason,
                'balance_before' => (string) $reversal->invoice_balance_before, 'balance_after' => (string) $reversal->invoice_balance_after,
                'recorded_by' => $payment->recorded_by, 'verified_by' => $payment->verified_by,
                'origin' => $payment->recorded_by === null && $payment->verified_by === null ? 'legacy' : ($payment->verification_source ?? 'unknown'),
            ], 'success', $actor->id);

            return ['payment' => $payment, 'reversal' => $reversal, 'replayed' => false];
        });
    }

    /** @return array{payment: Payment, replayed: bool} */
    public function verify(int $paymentId, User $reviewer, ?string $reference): array
    {
        return $this->guarded($reviewer, fn () => $this->runVerify($paymentId, $reviewer, $reference));
    }

    /** @return array{payment: Payment, replayed: bool} */
    public function reject(int $paymentId, User $reviewer, string $reason): array
    {
        return $this->guarded($reviewer, fn () => $this->runReject($paymentId, $reviewer, $reason));
    }

    /** @return array{payment: Payment, reversal: PaymentReversal, replayed: bool} */
    public function reverse(int $paymentId, User $actor, string $reason, ?string $idempotencyKey): array
    {
        return $this->guarded($actor, fn () => $this->runReverse($paymentId, $actor, $reason, $idempotencyKey));
    }

    /**
     * Run a transition; if a maker-checker rule blocks it, the transaction has already rolled back,
     * so the denial is audited here (outside it) and the 403 is rethrown.
     *
     * @template T
     *
     * @param  \Closure(): T  $transition
     * @return T
     */
    private function guarded(User $actor, \Closure $transition): array
    {
        try {
            return $transition();
        } catch (MakerCheckerViolationException $violation) {
            app(AuditLogService::class)->record('payment.'.$violation->action.'_denied', 'payment', $violation->paymentId, [
                'reason' => $violation->rule,
            ], 'failure', $actor->id);

            throw $violation;
        }
    }

    /**
     * Lock in the same order recording uses (outlet, order), then invoice, then the payment row,
     * and return them fresh. A consistent order prevents deadlocks between verify/reject/reverse/record.
     *
     * @return array{0: Order, 1: ?Invoice, 2: Payment}
     */
    private function lockForTransition(int $paymentId): array
    {
        // Test-only barrier: both racing requests are inside their transaction before either locks.
        // Gated so production never pauses here.
        if (config('orders.concurrency_barrier_enabled', false)) {
            ConcurrencyTestBarrier::await('payment');
        }
        $probe = Payment::findOrFail($paymentId);
        $order = $this->lockOrderForPayment($probe->order_id);
        $invoice = Invoice::query()->where('order_id', $order->id)->lockForUpdate()->first();
        $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();

        return [$order, $invoice, $payment];
    }

    /** @param list<string> $allowed */
    private function assertState(Payment $payment, array $allowed, string $verb): void
    {
        if (! in_array($payment->status, $allowed, true)) {
            throw new ConflictHttpException("Payment is {$payment->status}; only a ".implode('/', $allowed)." payment can be {$verb}.");
        }
    }

    /**
     * Maker-checker (approved P5). The recorder can never verify/reject/reverse their own payment;
     * a reversal must also be independent of the verifier. Legacy payments carry no maker/verifier
     * identity: that is documented, not fabricated, and no one is blocked by an unknown identity.
     */
    private function assertIndependent(Payment $payment, User $actor, string $action, bool $alsoVerifier): void
    {
        $blocked = $payment->recorded_by !== null && (int) $payment->recorded_by === (int) $actor->id;
        $blockedVerifier = $alsoVerifier && $payment->verified_by !== null && (int) $payment->verified_by === (int) $actor->id;
        if ($blocked || $blockedVerifier) {
            throw new MakerCheckerViolationException(
                (int) $payment->id,
                $action,
                $blocked ? 'maker_checker_recorder' : 'maker_checker_verifier',
                'Maker-checker: you '.($blocked ? 'recorded' : 'verified').' this payment and cannot '.$action.' it.',
            );
        }
    }

    private function moneyToCents(mixed $amount): int
    {
        $normalized = trim((string) $amount);
        if (! preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $normalized, $matches)) {
            throw new \InvalidArgumentException('Money values must contain at most two decimal places.');
        }

        $wholeCents = ((int) $matches[1]) * 100;
        $fractionCents = (int) str_pad($matches[2] ?? '', 2, '0');

        return $wholeCents + $fractionCents;
    }
}
