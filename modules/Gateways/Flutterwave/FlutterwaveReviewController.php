<?php

namespace Modules\Gateways\Flutterwave;

use Illuminate\Support\Facades\DB;

class FlutterwaveReviewController
{
    public function __invoke()
    {
        // Reviews are currently a local test-mode feature. Allow operators
        // to see held payments even if the gateway later gets disabled.
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        abort_unless(app()->environment('local')
            && in_array($host, ['localhost', '127.0.0.1'], true)
            && in_array(request()->getHost(), ['localhost', '127.0.0.1'], true), 404);

        $reviews = DB::table('flutterwave_attempts as a')
            ->leftJoin('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.status', 'review_required')
            ->where('a.reference', 'like', 'CWS-PNLCS-T-%')
            ->select('a.id', 'a.invoice_id', 'a.reference', 'a.currency', 'a.amount_minor',
                'a.review_reason', 'a.review_transaction_id', 'a.provider_transaction_id',
                'a.updated_at', 'i.invoice_num', 'i.status as invoice_status')
            ->orderByDesc('a.updated_at')
            ->orderByDesc('a.id')
            ->paginate(50);

        return view('cowebplus-flutterwave::reviews', ['reviews' => $reviews]);
    }
}
