<?php

namespace Modules\Gateways\Flutterwave;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileFlutterwaveCommand extends Command
{
    protected $signature = 'flutterwave:reconcile
        {--invoice= : Limit to one local invoice ID}
        {--limit=25 : Maximum attempts to check (1-100)}
        {--include-recorded : Reverify completed attempts for a specific invoice}
        {--apply : Record exactly verified test payments; default is preview}';

    protected $description = 'Reconcile local Flutterwave sandbox attempts by their own reference';

    public function handle(FlutterwaveModule $module, FlutterwaveSettlement $settlement): int
    {
        if (! $module->isEnabled()) {
            $this->error('STOP: Enabled local Flutterwave test configuration required.');

            return self::FAILURE;
        }

        $invoice = $this->option('invoice');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $includeRecorded = (bool) $this->option('include-recorded');
        $apply = (bool) $this->option('apply');

        if ($limit === false || ($invoice !== null && ! preg_match('/\A[1-9][0-9]*\z/', (string) $invoice))
            || ($includeRecorded && $invoice === null)) {
            $this->error('Invalid options. --include-recorded requires --invoice.');

            return self::FAILURE;
        }

        $query = DB::table('flutterwave_attempts')->where('reference', 'like', 'CWS-PNLCS-T-%');
        if ($invoice !== null) {
            $query->where('invoice_id', $invoice);
        }
        $heldQuery = (clone $query)->where('status', 'review_required');
        // Held attempts remain visible, but are not sent back to the
        // provider or automatically settled by a later reconciliation.
        if (! $includeRecorded) {
            $query->whereIn('status', ['created', 'checkout_created', 'start_uncertain', 'verified']);
        } else {
            $query->where('status', '!=', 'review_required');
        }

        $attempts = $query->orderBy('id')->limit($limit)->get(['id', 'invoice_id', 'reference']);
        $this->info($apply ? 'APPLY: LOCAL SANDBOX ONLY' : 'PREVIEW: no payment data will be changed.');
        $counts = [];
        foreach ($attempts as $attempt) {
            $result = $settlement->reconcile($attempt->reference, null, $apply);
            $counts[$result] = ($counts[$result] ?? 0) + 1;
            $this->line("Attempt #{$attempt->id}, invoice #{$attempt->invoice_id}: {$result}");
        }

        $this->line('Checked: '.$attempts->count());
        foreach ($counts as $status => $count) {
            $this->line("{$status}: {$count}");
        }
        if ($attempts->count() === $limit) {
            $this->warn('Check remaining attempts with an explicit invoice filter or a higher limit.');
        }

        $held = $heldQuery->count();
        $this->line("Held for manual review: {$held}");
        if ($held > 0) {
            $this->warn('Open '.rtrim((string) config('app.url'), '/').'/admin/config/flutterwave/reviews');
        }

        return $held > 0 || isset($counts['review_required']) || isset($counts['provider_error'])
            || isset($counts['blocked']) || isset($counts['retry_required'])
            ? self::FAILURE : self::SUCCESS;
    }
}
