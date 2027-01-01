<?php

namespace Modules\Gateways\Flutterwave;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileFlutterwaveCommand extends Command
{
    protected $signature = 'flutterwave:reconcile
        {--invoice= : Limit to one local invoice ID}
        {--live : Explicitly permit lookup of production live attempts}
        {--commerce : Limit live recovery to hosting/domain checkout references}
        {--limit=25 : Maximum attempts to check (1-100)}
        {--include-recorded : Reverify completed attempts for a specific invoice}
        {--apply : Record exactly verified payments; default is preview}';

    protected $description = 'Reconcile Flutterwave attempts by their own mode-specific reference';

    public function handle(FlutterwaveModule $module, FlutterwaveSettlement $settlement): int
    {
        $mode = $module->mode();
        $live = $mode === FlutterwaveMode::LIVE;
        if ($mode === null || ! $module->canReconcile() || $live !== (bool) $this->option('live')) {
            $this->error('STOP: Local test configuration, or production live key and explicit --live, required.');

            return self::FAILURE;
        }

        $invoice = $this->option('invoice');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $includeRecorded = (bool) $this->option('include-recorded');
        $apply = (bool) $this->option('apply');
        $commerce = (bool) $this->option('commerce');

        if ($limit === false || ($invoice !== null && ! preg_match('/\A[1-9][0-9]*\z/', (string) $invoice))
            || ($includeRecorded && $invoice === null) || ($commerce && ! $live)
            || ($live && $apply && $invoice === null && ! $commerce)) {
            $this->error('Invalid options. --include-recorded requires --invoice; live --apply requires --invoice or --commerce.');

            return self::FAILURE;
        }

        $query = DB::table('flutterwave_attempts')->where('reference', 'like',
            ($commerce ? FlutterwaveMode::COMMERCE_PREFIX : FlutterwaveMode::prefix($mode)).'%');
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

        // Rotate unsuccessful attempts so abandoned checkouts cannot starve a
        // newer payment. A preview never changes timestamps.
        if ($commerce) {
            $query->orderBy('updated_at');
        }
        $attempts = $query->orderBy('id')->limit($limit)->get(['id', 'invoice_id', 'reference']);
        $this->info($apply ? ($live ? 'APPLY: PRODUCTION LIVE (REAL MONEY)' : 'APPLY: LOCAL SANDBOX ONLY') : 'PREVIEW: no payment data will be changed.');
        $counts = [];
        foreach ($attempts as $attempt) {
            $result = $settlement->reconcile($attempt->reference, null, $apply);
            if ($commerce && $apply && in_array($result, ['not_confirmed', 'provider_error', 'retry_required'], true)) {
                DB::table('flutterwave_attempts')->where('id', $attempt->id)
                    ->whereIn('status', ['created', 'checkout_created', 'start_uncertain', 'verified'])
                    ->update(['updated_at' => now()]);
            }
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
