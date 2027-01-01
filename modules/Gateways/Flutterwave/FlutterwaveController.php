<?php

namespace Modules\Gateways\Flutterwave;

use App\Models\Invoice;
use App\Support\ClientPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FlutterwaveController
{
    private function authorise(Invoice $invoice): void
    {
        $user = auth()->user();
        $client = $user?->clients()->whereKey($invoice->client_id)->first();

        abort_if(! $client || ! ClientPermissions::allows($user, $client, 'invoices'), 403);
    }

    private function routeMode(Request $request): string
    {
        return $request->routeIs('cowebplus.flutterwave.live.*') ? FlutterwaveMode::LIVE : FlutterwaveMode::TEST;
    }

    public function capture(Request $request, Invoice $invoice, FlutterwaveModule $module)
    {
        $this->authorise($invoice);
        $mode = $this->routeMode($request);
        abort_unless($module->mode() === $mode && $module->isEnabled(), 404);

        $result = $module->capture($invoice, $invoice->amountDue(), [
            'local_test_checkout' => $mode === FlutterwaveMode::TEST,
            'live_pilot_checkout' => $mode === FlutterwaveMode::LIVE,
        ]);

        if ($result['success'] ?? false) {
            return redirect()->away($result['checkout_url']);
        }

        return redirect('/client/invoices/'.$invoice->id)->with('error', $result['message']);
    }

    public function returned(Request $request, FlutterwaveModule $module, FlutterwaveSettlement $settlement)
    {
        $mode = $this->routeMode($request);
        $live = $mode === FlutterwaveMode::LIVE;
        abort_unless($module->mode() === $mode && $module->canReconcile(), 404);
        $ref = $request->query('tx_ref');
        $id = $request->query('transaction_id');

        abort_unless(is_string($ref) && $module->acceptsReference($ref), 400);

        $attempt = DB::table('flutterwave_attempts')->where('reference', $ref)->first();
        abort_unless($attempt !== null, 404);
        $invoice = Invoice::findOrFail($attempt->invoice_id);
        $this->authorise($invoice);
        abort_unless((int) $attempt->client_id === (int) $invoice->client_id
            && ($live || $module->isTestInvoice($invoice)), 403);

        $back = '/client/invoices/'.$invoice->id;

        if (! $live && (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,29}\z/', $id))) {
            return redirect($back)->with('error', 'No verified test payment was returned.');
        }

        // The live merchant account is shared. Never query an arbitrary
        // browser-supplied provider id: look up our stored reference only.
        $result = $settlement->reconcile($ref, $live ? null : $id, true);
        $ok = in_array($result, ['recorded', 'already_recorded'], true);

        return redirect($back)->with($ok ? 'success' : 'error', $ok
            ? ($live ? 'Flutterwave live payment recorded.' : 'Flutterwave sandbox payment recorded.')
            : ($live
                ? 'Live payment not yet reconciled. Do not pay again; Cowebplus will review the checkout.'
                : 'Test payment could not be reconciled. Do not attempt another payment until reviewed.'));
    }
}
