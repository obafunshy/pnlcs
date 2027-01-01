<?php

namespace Modules\Gateways\Flutterwave;

use Illuminate\Support\Facades\DB;

class FlutterwaveReviewController
{
    public function __invoke(FlutterwaveModule $module)
    {
        // Read-only reviews remain visible even when new checkout is disabled.
        $mode = $module->mode();
        abort_unless($mode !== null, 404);
        $prefix = FlutterwaveMode::prefix($mode);

        $reviews = DB::table('flutterwave_attempts as a')
            ->leftJoin('invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.status', 'review_required')
            ->where('a.reference', 'like', $prefix.'%')
            ->select('a.id', 'a.invoice_id', 'a.reference', 'a.currency', 'a.amount_minor',
                'a.review_reason', 'a.review_transaction_id', 'a.provider_transaction_id',
                'a.updated_at', 'i.invoice_num', 'i.status as invoice_status')
            ->orderByDesc('a.updated_at')
            ->orderByDesc('a.id')
            ->paginate(50);

        return view('cowebplus-flutterwave::reviews', ['reviews' => $reviews, 'live' => $mode === FlutterwaveMode::LIVE]);
    }
}
