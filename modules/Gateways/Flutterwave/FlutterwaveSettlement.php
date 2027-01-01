<?php

namespace Modules\Gateways\Flutterwave;

use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The browser and the recovery command use one lock and one settlement path.
 * This class never accepts an amount or invoice id from a redirect.
 */
class FlutterwaveSettlement
{
    public function __construct(
        private readonly FlutterwaveModule $module,
        private readonly PaymentService $payments,
    ) {}

    /**
     * When the browser supplies an id, verify it; otherwise look up the
     * stored reference directly. Preview mode never writes invoice,
     * transaction, credit or attempt records.
     */
    public function reconcile(string $ref, ?string $id = null, bool $apply = false): string
    {
        $mode = $this->module->mode();
        $live = $mode === FlutterwaveMode::LIVE;
        if (! $this->module->canReconcile() || ! $this->module->acceptsReference($ref)
            || ($live && $id !== null)) {
            return 'blocked';
        }

        try {
            return Cache::lock('flutterwave-'.$mode.'-'.$ref, 120)->block(5, function () use ($ref, $id, $apply, $mode, $live) {
                $attempt = DB::table('flutterwave_attempts')->where('reference', $ref)->first();
                $invoice = $attempt ? Invoice::find($attempt->invoice_id) : null;

                if (! $attempt || $attempt->currency !== 'NGN' || (int) $attempt->amount_minor <= 0) {
                    return 'blocked';
                }

                if (! $live && (! $invoice || ! $this->module->isTestInvoice($invoice)
                    || (int) $attempt->client_id !== (int) $invoice->client_id)) {
                    return 'blocked';
                }

                // Once held, never auto-apply this payment later, even if
                // somebody reopens or changes the invoice.
                if ($attempt->status === 'review_required') {
                    return 'review_required';
                }

                if ($id === null) {
                    $verification = $this->module->verifyByReference($attempt);
                    if ($verification['status'] === 'review_required') {
                        return $this->hold($ref, null, 'provider_response_mismatch', $apply);
                    }
                    if ($verification['status'] !== 'verified') {
                        return $verification['status'];
                    }
                    $id = $verification['id'];
                } elseif (! $this->module->verify($id, $attempt)) {
                    return 'not_confirmed';
                }

                // A successful live payment on a deleted/changed invoice is
                // held, not lost and never turned into automatic credit.
                if (! $invoice || (int) $attempt->client_id !== (int) $invoice->client_id) {
                    return $this->hold($ref, $id, 'invoice_no_longer_eligible', $apply);
                }

                // Verify against the same local reference even on retries.
                if ($attempt->provider_transaction_id !== null && (string) $attempt->provider_transaction_id !== $id) {
                    return $this->hold($ref, $id, 'provider_id_conflict', $apply);
                }
                if (DB::table('flutterwave_attempts')->where('provider_transaction_id', $id)
                    ->where('reference', '!=', $ref)->exists()) {
                    return $this->hold($ref, $id, 'provider_id_conflict', $apply);
                }

                $transactionId = $mode.':'.$id;
                $existing = Transaction::where('gateway', 'flutterwave')
                    ->where('transaction_id', $transactionId)->first();

                if ($existing) {
                    if ((int) $existing->invoice_id !== (int) $invoice->id
                        || (int) $existing->client_id !== (int) $invoice->client_id
                        || FlutterwaveModule::minorAmount($existing->amount_in) !== (int) $attempt->amount_minor
                        || (float) $existing->amount_out !== 0.0) {
                        return $this->hold($ref, $id, 'ledger_mismatch', $apply);
                    }

                    if ($apply && $attempt->status !== 'recorded') {
                        DB::table('flutterwave_attempts')->where('reference', $ref)->update([
                            'provider_transaction_id' => $id, 'status' => 'recorded', 'updated_at' => now(),
                        ]);
                    }

                    return 'already_recorded';
                }

                // Never silently turn a changed/closed invoice into credit.
                if ($attempt->status === 'recorded') {
                    return $this->hold($ref, $id, 'recorded_ledger_missing', $apply);
                }
                // Guard the original checkout scope even if checkout is now off.
                // Recognise an existing ledger row first; subsequent changes
                // to a paid customer's services must not invalidate history.
                if (! $this->module->isEligibleInvoice($invoice, $ref)) {
                    return $this->hold($ref, $id, 'invoice_no_longer_eligible', $apply);
                }
                if (! $this->module->isPayableInvoice($invoice, $ref)
                    || FlutterwaveModule::minorAmount($invoice->amountDue()) !== (int) $attempt->amount_minor) {
                    return $this->hold($ref, $id, 'invoice_balance_changed', $apply);
                }

                if (! $apply) {
                    return 'would_record';
                }

                // Database unique index prevents one remote id being associated
                // with two attempts. Retain the binding if recording fails.
                DB::table('flutterwave_attempts')->where('reference', $ref)->update([
                    'provider_transaction_id' => $id, 'status' => 'verified', 'updated_at' => now(),
                ]);

                $amount = (int) $attempt->amount_minor / 100;
                $commerce = FlutterwaveMode::isCommerceReference($ref);
                $result = $this->payments->applyPayment($invoice, 'flutterwave', $transactionId, $amount, [
                    'require_payable' => true,
                    'expected_balance' => $amount,
                    'defer_flutterwave_fulfilment' => $commerce,
                    'validate_invoice' => $commerce
                        ? fn (Invoice $locked) => $this->module->isPayableInvoice($locked, $ref)
                        : null,
                    'description' => $live ? 'Flutterwave LIVE payment (gross; provider fees pending review)' : 'Flutterwave TEST payment',
                ]);

                if (! ($result['success'] ?? false)) {
                    return $this->hold($ref, $id, 'payment_apply_rejected', $apply);
                }

                $recorded = Transaction::where('gateway', 'flutterwave')
                    ->where('transaction_id', $transactionId)
                    ->where('invoice_id', $invoice->id)
                    ->where('client_id', $invoice->client_id)
                    ->where('amount_in', $amount)->where('amount_out', 0)->exists();

                if (! $recorded) {
                    return $this->hold($ref, $id, 'ledger_not_confirmed', $apply);
                }

                DB::table('flutterwave_attempts')->where('reference', $ref)->update([
                    'status' => 'recorded', 'updated_at' => now(),
                ]);

                return 'recorded';
            });
        } catch (\Throwable) {
            // A timeout or database error is retryable; do not invent proof
            // of payment or move an unknown attempt to a permanent hold.
            // An already-written ledger row is recognised on the next pass.
            return 'retry_required';
        }
    }

    /** Persist a manual-review hold only on an explicit apply/callback. */
    private function hold(string $ref, ?string $providerId, string $reason, bool $apply): string
    {
        if ($apply) {
            DB::table('flutterwave_attempts')->where('reference', $ref)->update([
                'status' => 'review_required',
                'review_reason' => $reason,
                'review_transaction_id' => $providerId,
                'updated_at' => now(),
            ]);
        }

        return 'review_required';
    }
}
