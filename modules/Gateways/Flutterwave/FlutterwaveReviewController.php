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

        $fulfilment = collect();
        if ($mode === FlutterwaveMode::LIVE) {
            $fulfilment = DB::table('flutterwave_attempts as a')
                ->join('invoices as i', 'i.id', '=', 'a.invoice_id')
                ->where('a.reference', 'like', FlutterwaveMode::COMMERCE_PREFIX.'%')
                ->where('a.status', 'recorded')
                ->where('i.status', 'paid')
                ->where(function ($q) {
                    $q->whereExists(function ($orders) {
                        $orders->selectRaw('1')->from('orders as o')
                            ->whereColumn('o.invoice_id', 'i.id')->where('o.status', '!=', 'active');
                    })->orWhereExists(function ($lines) {
                        $lines->selectRaw('1')->from('invoice_items as it')
                            ->leftJoin('services as s', 's.id', '=', 'it.rel_id')
                            ->whereColumn('it.invoice_id', 'i.id')->where('it.type', 'Hosting')
                            ->where(function ($open) {
                                $open->whereNull('s.id')->orWhere('s.status', '!=', 'active')
                                    ->orWhere(function ($renewal) {
                                        $renewal->whereNotNull('it.due_date')->where(function ($date) {
                                            $date->whereNull('s.next_due_date')->orWhereColumn('s.next_due_date', '<=', 'it.due_date');
                                        });
                                    });
                            });
                    })->orWhereExists(function ($lines) {
                        $lines->selectRaw('1')->from('invoice_items as it')
                            ->leftJoin('domains as d', 'd.id', '=', 'it.rel_id')
                            ->whereColumn('it.invoice_id', 'i.id')->where('it.type', 'Domain')
                            ->where(function ($open) {
                                $open->whereNull('d.id')->orWhere('d.status', '!=', 'active')
                                    ->orWhere(function ($renewal) {
                                        $renewal->whereNotNull('it.due_date')->where(function ($date) {
                                            $date->whereNull('d.next_due_date')->orWhereColumn('d.next_due_date', '<=', 'it.due_date')
                                                ->orWhereNull('d.expiry_date')->orWhereColumn('d.expiry_date', '<=', 'it.due_date');
                                        });
                                    });
                            });
                    });
                })
                ->select('a.invoice_id', 'a.amount_minor', 'a.provider_transaction_id', 'i.invoice_num', 'i.date_paid')
                ->orderBy('i.date_paid')->paginate(50, ['*'], 'fulfilment_page');
        }

        return view('cowebplus-flutterwave::reviews', [
            'reviews' => $reviews, 'live' => $mode === FlutterwaveMode::LIVE, 'fulfilment' => $fulfilment,
        ]);
    }
}
