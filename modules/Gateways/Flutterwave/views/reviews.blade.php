@extends('admin.layouts.app')
@section('title', 'Flutterwave Payment Reviews')

@section('content')
<div class="page-header" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <h1>Flutterwave Payment Reviews</h1>
    <a class="btn btn-default" href="{{ route('admin.config.gateways') }}">Payment Gateways</a>
</div>

<div class="alert alert-warning">
    {{ $live ? 'LIVE payments — real money.' : 'Sandbox only.' }} Held payments will not be applied automatically. Review them in the matching Flutterwave dashboard; refunds and credit adjustments are not enabled here.
</div>

<div class="card">
    <div style="padding:12px 16px;font-weight:600;">{{ $reviews->total() }} payment(s) awaiting review</div>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead>
                <tr>
                    <th>Attempt</th>
                    <th>Invoice</th>
                    <th>Expected amount</th>
                    <th>Flutterwave reference</th>
                    <th>Provider transaction</th>
                    <th>Reason</th>
                    <th>Flagged at</th>
                </tr>
            </thead>
            <tbody>
                @forelse($reviews as $review)
                    <tr>
                        <td>#{{ $review->id }}</td>
                        <td>
                            @if($review->invoice_num)
                                <a href="{{ route('admin.invoices.show', $review->invoice_id) }}">{{ $review->invoice_num }}</a>
                                <div style="font-size:12px;">{{ ucfirst($review->invoice_status) }}</div>
                            @else
                                #{{ $review->invoice_id }} (missing)
                            @endif
                        </td>
                        <td>{{ $review->currency }} {{ number_format($review->amount_minor / 100, 2) }}</td>
                        <td style="font-size:12px;overflow-wrap:anywhere;">{{ $review->reference }}</td>
                        <td>{{ $review->review_transaction_id ?? $review->provider_transaction_id ?? 'Not verified' }}</td>
                        <td>
                            {{ match($review->review_reason) {
                                'invoice_balance_changed' => 'Invoice already paid, closed or balance changed',
                                'invoice_no_longer_eligible' => 'Invoice missing or its ownership, lines or currency changed',
                                'provider_id_conflict' => 'Conflicting provider transaction ID',
                                'provider_response_mismatch' => 'Provider payment details do not match',
                                'ledger_mismatch' => 'Existing ledger row does not match',
                                'recorded_ledger_missing' => 'Previously recorded ledger row missing',
                                'payment_apply_rejected' => 'Invoice changed during settlement',
                                'ledger_not_confirmed' => 'Ledger recording could not be confirmed',
                                default => 'Manual review required',
                            } }}
                        </td>
                        <td>{{ $review->updated_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" style="padding:24px;text-align:center;">No held payments.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($reviews->hasPages())
        <div style="padding:12px;">{{ $reviews->links() }}</div>
    @endif
</div>
@endsection
