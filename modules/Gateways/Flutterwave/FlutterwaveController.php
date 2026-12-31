<?php

namespace Modules\Gateways\Flutterwave;

use App\Models\Invoice;
use App\Models\Transaction;
use App\Services\PaymentService;
use App\Support\ClientPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class FlutterwaveController
{
    private function authorise(Invoice $invoice): void
    {
        $user = auth()->user();
        $client = $user?->clients()->whereKey($invoice->client_id)->first();

        abort_if(! $client || ! ClientPermissions::allows($user, $client, 'invoices'), 403);
    }

    public function capture(Invoice $invoice, FlutterwaveModule $module)
    {
        $this->authorise($invoice);
        abort_unless($module->isEnabled(), 404);

        $result = $module->capture($invoice, $invoice->amountDue(), ['local_test_checkout' => true]);

        if ($result['success'] ?? false) {
            return redirect()->away($result['checkout_url']);
        }

        return redirect('/client/invoices/'.$invoice->id)->with('error', $result['message']);
    }

    public function returned(Request $request, FlutterwaveModule $module, PaymentService $payments)
    {
        abort_unless($module->isEnabled(), 404);
        $ref = $request->query('tx_ref');
        $id = $request->query('transaction_id');

        abort_unless(is_string($ref) && preg_match('/\ACWS-PNLCS-T-[0-9a-f-]{36}\z/', $ref), 400);

        $attempt = DB::table('flutterwave_attempts')->where('reference', $ref)->first();
        abort_unless($attempt !== null, 404);
        $invoice = Invoice::findOrFail($attempt->invoice_id);
        $this->authorise($invoice);
        abort_unless((int) $attempt->client_id === (int) $invoice->client_id && $module->isTestInvoice($invoice), 403);

        $back = '/client/invoices/'.$invoice->id;

        if (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,29}\z/', $id)) {
            return redirect($back)->with('error', 'No verified test payment was returned.');
        }

        try {
            $ok = Cache::lock('flutterwave-test-'.$ref, 120)->block(5, function () use ($module, $payments, $ref, $id, $invoice) {
                $attempt = DB::table('flutterwave_attempts')->where('reference', $ref)->first();
                $invoice = $invoice->fresh();
                if (! $invoice || ! $attempt || ! $module->isTestInvoice($invoice)
                    || (int) $attempt->client_id !== (int) $invoice->client_id
                    || ! $module->verify($id, $attempt)) {
                    return false;
                }

                if ($attempt->provider_transaction_id !== null && $attempt->provider_transaction_id !== $id) {
                    return false;
                }

                $transactionId = 'test:'.$id;
                $existing = Transaction::where('gateway', 'flutterwave')
                    ->where('transaction_id', $transactionId)->first();

                if ($existing && (int) $existing->invoice_id !== (int) $invoice->id) {
                    return false;
                }

                // Unique provider id prevents the same payment being bound to two references.
                DB::table('flutterwave_attempts')->where('reference', $ref)->update([
                    'provider_transaction_id' => $id, 'status' => 'verified', 'updated_at' => now(),
                ]);

                $amount = (int) $attempt->amount_minor / 100;
                if (! $existing) {
                    if (! $module->isPayableTestInvoice($invoice)) {
                        return false;
                    }

                    // For sandbox only, stop on a changed balance rather than credit the account.
                    $result = $payments->applyPayment($invoice, 'flutterwave', $transactionId, $amount, [
                        'require_payable' => true,
                        'expected_balance' => $amount,
                        'description' => 'Flutterwave TEST payment',
                    ]);
                    if (! ($result['success'] ?? false)) {
                        return false;
                    }
                }

                $recorded = Transaction::where('gateway', 'flutterwave')
                    ->where('transaction_id', $transactionId)
                    ->where('invoice_id', $invoice->id)->exists();

                if (! $recorded) {
                    return false;
                }

                DB::table('flutterwave_attempts')->where('reference', $ref)
                    ->update(['status' => 'recorded', 'updated_at' => now()]);

                return true;
            });
        } catch (\Throwable) {
            $ok = false;
        }

        return redirect($back)->with($ok ? 'success' : 'error', $ok
            ? 'Flutterwave sandbox payment recorded.'
            : 'Test payment could not be reconciled. Do not attempt another payment until reviewed.');
    }
}
