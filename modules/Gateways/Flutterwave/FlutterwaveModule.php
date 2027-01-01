<?php

namespace Modules\Gateways\Flutterwave;

use App\Contracts\GatewayModuleInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Models\Currency;
use App\Models\Domain;
use App\Models\Product;
use App\Models\Setting;
use App\Services\PaymentFeeService;
use App\Models\GatewaySettings;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Service;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class FlutterwaveModule implements GatewayModuleInterface, ModuleConfigProviderInterface
{
    public const TEST_EMAIL = 'pnlcs-test@example.com';
    private const API = 'https://api.flutterwave.com/v3';

    public function getModuleName(): string
    {
        return 'Flutterwave';
    }

    public function isTokenised(): bool
    {
        return false;
    }

    public function getConfigFields(): array
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'Flutterwave V3 TEST secret key',
                'type' => 'password',
                'required' => app()->environment('local'),
                'description' => 'Local sandbox only: FLWSECK_TEST-. Never enter a live key here.',
            ],
            [
                'name' => 'live_api_key',
                'label' => 'Flutterwave V3 LIVE secret key (production)',
                'type' => 'password',
                'required' => app()->environment('production'),
                'description' => 'Separate FLWSECK- key. Live checkout is disabled unless the operator explicitly enables pilot, approved manual invoices or controlled hosting/domain checkout in server configuration.',
            ],
        ];
    }

    public function configSchema(string $scope): array
    {
        return $scope === 'gateway' ? $this->getConfigFields() : [];
    }

    public function credentialRequirement(): array
    {
        return ['kind' => 'none', 'required' => false, 'fields' => []];
    }

    public function mode(): ?string
    {
        $console = app()->runningInConsole();

        return FlutterwaveMode::context(
            app()->environment(), (string) config('app.url'),
            $console ? null : request()->getHost(),
            ! $console && request()->isSecure(), (bool) config('app.debug')
        );
    }

    public function testKey(): ?string
    {
        return $this->mode() === FlutterwaveMode::TEST ? $this->readKey(FlutterwaveMode::TEST, 'api_key') : null;
    }

    public function liveKey(): ?string
    {
        return $this->mode() === FlutterwaveMode::LIVE ? $this->readKey(FlutterwaveMode::LIVE, 'live_api_key') : null;
    }

    private function readKey(string $mode, string $setting): ?string
    {
        $key = trim((string) GatewaySettings::where('gateway', 'flutterwave')
            ->where('setting', $setting)->first()?->value);

        return FlutterwaveMode::acceptsKey($mode, $key) ? $key : null;
    }

    private function currentKey(): ?string
    {
        return match ($this->mode()) {
            FlutterwaveMode::TEST => $this->testKey(),
            FlutterwaveMode::LIVE => $this->liveKey(),
            default => null,
        };
    }

    public function referencePrefix(): ?string
    {
        $mode = $this->mode();

        return $mode !== null ? FlutterwaveMode::prefix($mode) : null;
    }

    public function acceptsReference(string $ref): bool
    {
        $mode = $this->mode();

        return $mode !== null && FlutterwaveMode::acceptsReference($mode, $ref);
    }

    public function liveScope(): ?string
    {
        return $this->mode() === FlutterwaveMode::LIVE ? FlutterwaveMode::liveCheckoutScope(
            config('cowebplus_flutterwave.enabled', false),
            config('cowebplus_flutterwave.manual_enabled', false),
            (string) config('mail.default'),
            config('cowebplus_flutterwave.commerce_enabled', false)
        ) : null;
    }

    public function isEnabled(): bool
    {
        $mode = $this->mode();
        if ($mode === FlutterwaveMode::LIVE) {
            $scope = $this->liveScope();
            if ($scope === null || ($scope === 'pilot'
                && (! filter_var(config('cowebplus_flutterwave.invoice_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                    || ! filter_var(config('cowebplus_flutterwave.client_email'), FILTER_VALIDATE_EMAIL)))) {
                return false;
            }
        }

        return $this->currentKey() !== null
            && in_array('flutterwave', app(ModuleRegistry::class)->usableGateways(), true);
    }

    /** Stopping new live checkouts must not prevent recovering a received payment. */
    public function canReconcile(): bool
    {
        return $this->mode() === FlutterwaveMode::LIVE ? $this->liveKey() !== null : $this->isEnabled();
    }

    private function manualNgnInvoice(Invoice $invoice): bool
    {
        return strtoupper((string) shop_currency_code()) === 'NGN'
            && strtoupper((string) ($invoice->source_currency ?: shop_currency_code())) === 'NGN'
            && strtoupper((string) ($invoice->billing_currency ?: 'NGN')) === 'NGN'
            && ! $invoice->isCreditNote()
            && $invoice->items()->exists()
            && ! $invoice->items()->where(function ($query) {
                $query->whereNull('type')->orWhere('type', '!=', 'Other')
                    ->orWhere('rel_id', '>', 0);
            })->exists();
    }

    public function isTestInvoice(Invoice $invoice): bool
    {
        return strtolower((string) $invoice->client?->email) === self::TEST_EMAIL
            && $this->manualNgnInvoice($invoice);
    }

    public function isPayableTestInvoice(Invoice $invoice): bool
    {
        return $this->isTestInvoice($invoice)
            && in_array(strtolower((string) $invoice->status), ['unpaid', 'overdue', 'partially_paid'], true)
            && self::minorAmount($invoice->amountDue()) !== null;
    }

    public function isLiveInvoice(Invoice $invoice): bool
    {
        $client = $invoice->client;
        $email = strtolower(trim((string) $client?->email));

        return $client !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $email !== self::TEST_EMAIL
            && Currency::whereKey($client->currency_id)->value('code') === 'NGN'
            && $this->manualNgnInvoice($invoice)
            && empty($invoice->import_ref)
            && strtolower((string) $invoice->payment_method) === 'flutterwave'
            && (float) $invoice->credit === 0.0;
    }

    /** Manual payments cannot activate an order, renewal, or a suspended service. */
    public function isManualInvoice(Invoice $invoice): bool
    {
        return $this->isLiveInvoice($invoice)
            && $invoice->client?->status === \App\Enums\ClientStatus::Active
            && ! $invoice->isProforma()
            && empty($invoice->source_invoice_id)
            && FlutterwaveMode::hasManualApproval((string) $invoice->notes)
            && ! $invoice->items()->whereNotNull('rel_id')->where('rel_id', '!=', 0)->exists()
            && ! Order::where('invoice_id', $invoice->id)->exists()
            // InvoicePaid checks every suspended service of this client, not
            // just the services listed on the invoice. Fail closed here.
            && ! Service::where('client_id', $invoice->client_id)->where('status', 'suspended')->exists();
    }

    public function commerceCheckoutEnabled(): bool
    {
        return $this->liveScope() === 'commerce' && $this->isEnabled()
            && ! app(PaymentFeeService::class)->anyConfigured()
            && trim((string) Setting::get('AutoApproveOrderEmails')) === ''
            && (string) Setting::get('ProformaEnabled', '0') !== '1';
    }

    private function isSupportedProduct(?Product $product, bool $newOrder): bool
    {
        return $product !== null
            && in_array((int) $product->id, $newOrder ? [1, 6] : [1, 6, 7], true)
            && strtolower((string) $product->auto_setup) === 'manual';
    }

    private function isSupportedDomain(string $domain): bool
    {
        return preg_match('/\A[a-z0-9-]+\.(?:com|net|org)\z/i', $domain) === 1;
    }

    // Hide the option before an unsupported basket creates an unpaid order.
    public function canCommerceCart(array $totals): bool
    {
        if (! $this->commerceCheckoutEnabled()
            || ! FlutterwaveMode::commerceAmount(self::minorAmount($totals['total'] ?? null))
            || (float) ($totals['discount'] ?? 0) !== 0.0
            || empty($totals['items'])) {
            return false;
        }

        foreach ($totals['items'] as $item) {
            if (self::minorAmount($item['price'] ?? null) === null
                || ! empty($item['addons']) || (float) ($item['setup_fee'] ?? 0) !== 0.0) {
                return false;
            }
            if (($item['type'] ?? 'product') === 'domain') {
                if (! $this->isSupportedDomain((string) ($item['domain'] ?? ''))
                    || (int) ($item['years'] ?? 1) !== 1
                    || strtolower((string) ($item['action'] ?? 'register')) !== 'register'
                    || ! empty($item['privacy']) || ! empty($item['free_with'])) {
                    return false;
                }
            } elseif (($item['type'] ?? 'product') !== 'product'
                || ! $this->isSupportedProduct(Product::find($item['product_id'] ?? null), true)
                || ! in_array(strtolower((string) ($item['billing_cycle'] ?? '')), ['monthly', 'annually'], true)
                || ! empty($item['config_options']) || ! empty($item['app_slug'])) {
                return false;
            }
        }

        return true;
    }

    private function isCommerceScope(?string $reference): bool
    {
        return $reference !== null ? FlutterwaveMode::isCommerceReference($reference) : $this->liveScope() === 'commerce';
    }

    /** Exact, full-price NGN invoices for manually fulfilled new orders or renewals. */
    public function isCommerceInvoice(Invoice $invoice): bool
    {
        $client = $invoice->client;
        $email = strtolower(trim((string) $client?->email));
        if ($client?->status !== \App\Enums\ClientStatus::Active
            || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $email === self::TEST_EMAIL
            || Currency::whereKey($client->currency_id)->value('code') !== 'NGN'
            || strtoupper((string) shop_currency_code()) !== 'NGN'
            || strtoupper((string) ($invoice->source_currency ?: shop_currency_code())) !== 'NGN'
            || strtoupper((string) ($invoice->billing_currency ?: 'NGN')) !== 'NGN'
            || ! in_array(strtolower((string) $invoice->payment_method), ['flutterwave', 'banktransfer'], true)
            || $invoice->isCreditNote() || $invoice->isProforma() || ! empty($invoice->source_invoice_id)
            || ! empty($invoice->import_ref) || (float) $invoice->credit !== 0.0
            || app(PaymentFeeService::class)->anyConfigured()) {
            return false;
        }

        $orders = Order::where('invoice_id', $invoice->id)->get();
        if ($orders->count() > 1) {
            return false;
        }
        $order = $orders->first();
        if ($order && ((int) $order->client_id !== (int) $invoice->client_id
            || strtolower((string) $order->status) !== 'pending' || $order->addons()->exists())) {
            return false;
        }

        $items = $invoice->items()->get();
        $seen = ['Hosting' => [], 'Domain' => []];
        if ($items->isEmpty()) {
            return false;
        }

        foreach ($items as $item) {
            $type = (string) $item->type;
            $id = (int) $item->rel_id;
            $minor = self::minorAmount($item->amount);
            if (! isset($seen[$type]) || $id <= 0 || in_array($id, $seen[$type], true)
                || $minor === null || (int) ($item->qty ?? 1) !== 1) {
                return false;
            }
            $seen[$type][] = $id;

            $record = $type === 'Hosting' ? Service::find($id) : Domain::find($id);
            if (! $record || (int) $record->client_id !== (int) $invoice->client_id
                || strtolower((string) $record->status) !== ($order ? 'pending' : 'active')
                || ($order && (int) $record->order_id !== (int) $order->id)) {
                return false;
            }
            if ($type === 'Hosting') {
                if (! $this->isSupportedProduct($record->product, $order !== null)
                    || ! in_array(strtolower((string) $record->billing_cycle), ['monthly', 'annually'], true)
                    || (! $order && ! $record->auto_renew)
                    || $minor !== self::minorAmount($order ? $record->first_payment_amount : $record->amount)) {
                    return false;
                }
            } else {
                if (! $this->isSupportedDomain((string) $record->domain)
                    || (int) $record->registration_period !== 1 || $record->included_with_service_id
                    || ($order && (strtolower((string) $record->registrar) !== 'manual'
                        || strtolower((string) $record->type) !== 'register' || $record->id_protection))
                    || (! $order && (strtolower((string) $record->payment_method) === 'none'
                        || $record->expiry_date?->toDateString() !== $record->next_due_date?->toDateString()))
                    || $minor !== self::minorAmount($order ? $record->first_payment_amount : $record->recurring_amount)) {
                    return false;
                }
            }

            // An ordinary renewal is tied to exactly one current billing period.
            if (! $order && (! $item->due_date || ! $record->next_due_date
                || $item->due_date->toDateString() !== $record->next_due_date->toDateString())) {
                return false;
            }
        }

        return ! $order || ($order->services()->count() === count($seen['Hosting'])
            && $order->domains()->count() === count($seen['Domain']));
    }

    private function isManualScope(?string $reference): bool
    {
        // Settlement follows the issued reference, not today's checkout flag.
        // Disabling checkout does not discard a successfully received payment.
        return $reference !== null ? FlutterwaveMode::isManualReference($reference) : $this->liveScope() === 'manual';
    }

    public function isEligibleInvoice(Invoice $invoice, ?string $reference = null): bool
    {
        return match ($this->mode()) {
            FlutterwaveMode::TEST => $this->isTestInvoice($invoice),
            FlutterwaveMode::LIVE => ($reference === null || $this->acceptsReference($reference))
                && ($this->isCommerceScope($reference) ? $this->isCommerceInvoice($invoice)
                    : ($this->isManualScope($reference) ? $this->isManualInvoice($invoice) : $this->isLiveInvoice($invoice))),
            default => false,
        };
    }

    public function isPayableInvoice(Invoice $invoice, ?string $reference = null): bool
    {
        if ($this->mode() === FlutterwaveMode::TEST) {
            return $this->isPayableTestInvoice($invoice);
        }

        $minor = self::minorAmount($invoice->amountDue());
        if ($this->mode() !== FlutterwaveMode::LIVE || ! $this->isEligibleInvoice($invoice, $reference)) {
            return false;
        }
        if ($this->isCommerceScope($reference)) {
            return in_array(strtolower((string) $invoice->status), ['unpaid', 'overdue'], true)
                && ! $invoice->transactions()->exists()
                && $minor === self::minorAmount($invoice->total)
                && FlutterwaveMode::commerceAmount($minor);
        }
        if ($this->isManualScope($reference)) {
            return in_array(strtolower((string) $invoice->status), ['unpaid', 'overdue'], true)
                && ! $invoice->transactions()->exists()
                && $minor === self::minorAmount($invoice->total)
                && FlutterwaveMode::approvedManual((string) $invoice->notes, $minor);
        }

        return in_array(strtolower((string) $invoice->status), ['unpaid', 'overdue', 'partially_paid'], true)
            && $minor !== null && $minor <= FlutterwaveMode::PILOT_MAX_MINOR;
    }

    public function isCheckoutInvoice(Invoice $invoice): bool
    {
        if (! $this->isPayableInvoice($invoice)) {
            return false;
        }
        if ($this->mode() === FlutterwaveMode::TEST) {
            return true;
        }
        if ($this->liveScope() === 'commerce') {
            return $this->commerceCheckoutEnabled();
        }
        if ($this->liveScope() === 'manual') {
            return true;
        }
        if ($this->liveScope() !== 'pilot') {
            return false;
        }

        // Pilot is a new manual invoice with no prior payment or credit.
        $minor = self::minorAmount($invoice->amountDue());

        return ! $invoice->transactions()->exists()
            && $minor === self::minorAmount($invoice->total)
            && FlutterwaveMode::approvedPilot(
                config('cowebplus_flutterwave.invoice_id'),
                (string) config('cowebplus_flutterwave.client_email'),
                (int) $invoice->id, (string) $invoice->client?->email, $minor
            );
    }

    /** Converts an exact, positive two-decimal NGN amount to kobo. */
    public static function minorAmount(mixed $amount): ?int
    {
        if (! is_numeric($amount)) {
            return null;
        }

        $number = (float) $amount;
        if (! is_finite($number) || $number <= 0 || $number > 10000000) {
            return null;
        }

        $minor = (int) round($number * 100);

        return $minor > 0 && abs($number - $minor / 100) < 0.000001 ? $minor : null;
    }

    public function getPaymentForm(Invoice $invoice): string
    {
        if (! $this->isEnabled() || ! $this->isCheckoutInvoice($invoice)) {
            return '<p>Flutterwave checkout is not available for this invoice.</p>';
        }

        $live = $this->mode() === FlutterwaveMode::LIVE;
        if ($live && DB::table('flutterwave_attempts')->where('invoice_id', $invoice->id)
            ->where('reference', 'like', FlutterwaveMode::prefix(FlutterwaveMode::LIVE).'%')->exists()) {
            return '<p>A checkout has already been started. Contact Cowebplus to reconcile it before paying again.</p>';
        }
        $action = e(route($live ? 'cowebplus.flutterwave.live.capture' : 'cowebplus.flutterwave.capture', ['invoice' => $invoice->id]));
        $token = e(csrf_token());
        $display = e(number_format($invoice->amountDue(), 2, '.', ','));
        $commerce = $live && $this->liveScope() === 'commerce';
        $notice = $commerce ? 'Secure Flutterwave checkout. Your order or renewal will be fulfilled after payment is confirmed.'
            : ($live ? 'Secure Flutterwave checkout — real money will be charged.' : 'Flutterwave sandbox — no real money.');
        $button = $commerce ? 'Pay with Flutterwave' : ($live ? 'Pay live' : 'Test payment');

        return <<<HTML
<div class="my-3">
    <p>{$notice}</p>
    <form method="POST" action="{$action}">
        <input type="hidden" name="_token" value="{$token}">
        <button type="submit" class="btn btn-primary w-100">{$button}: NGN {$display}</button>
    </form>
</div>
HTML;
    }

    public function capture(Invoice $invoice, float $amount, array $params = []): array
    {
        $mode = $this->mode();
        $key = $this->currentKey();
        $allowedRoute = match ($mode) {
            FlutterwaveMode::TEST => ($params['local_test_checkout'] ?? false) === true,
            FlutterwaveMode::LIVE => ($params['live_pilot_checkout'] ?? false) === true,
            default => false,
        };
        if ($key === null || ! $this->isEnabled() || ! $this->isCheckoutInvoice($invoice) || ! $allowedRoute) {
            return ['success' => false, 'message' => 'Flutterwave checkout is unavailable for this invoice.'];
        }

        $minor = self::minorAmount($amount);
        if ($minor === null || $minor !== self::minorAmount($invoice->amountDue())) {
            return ['success' => false, 'message' => 'Invoice balance changed. Reload the invoice.'];
        }

        if ($mode === FlutterwaveMode::TEST) {
            return $this->startCheckout($invoice, $minor, $key, $mode);
        }

        // One live checkout per approved invoice, including uncertain starts.
        // Do not create a replacement link while money could still arrive.
        try {
            // Serialize reservation on the invoice row; do not rely on an
            // in-memory cache lock or hold a DB transaction over an HTTP call.
            $reserved = DB::transaction(function () use ($invoice, $minor, $mode) {
                $fresh = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
                if (! $fresh || ! $this->isEnabled() || ! $this->isCheckoutInvoice($fresh)
                    || self::minorAmount($fresh->amountDue()) !== $minor) {
                    return ['success' => false, 'message' => 'Invoice eligibility or balance changed. Checkout was not started.'];
                }
                if (DB::table('flutterwave_attempts')->where('invoice_id', $fresh->id)
                    ->where('reference', 'like', FlutterwaveMode::prefix(FlutterwaveMode::LIVE).'%')->exists()) {
                    return ['success' => false, 'message' => 'A live checkout already exists. Ask Cowebplus to reconcile it before paying again.'];
                }

                return ['success' => true, 'invoice' => $fresh, 'ref' => $this->reserveAttempt($fresh, $minor, $mode)];
            });

            return $reserved['success']
                ? $this->startCheckout($reserved['invoice'], $minor, $key, $mode, $reserved['ref'])
                : $reserved;
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Checkout could not be confirmed. Do not retry until Cowebplus has reviewed it.'];
        }
    }

    private function reserveAttempt(Invoice $invoice, int $minor, string $mode): string
    {
        $prefix = $mode === FlutterwaveMode::LIVE ? match ($this->liveScope()) {
            'manual' => FlutterwaveMode::MANUAL_PREFIX,
            'commerce' => FlutterwaveMode::COMMERCE_PREFIX,
            default => FlutterwaveMode::prefix($mode),
        } : FlutterwaveMode::prefix($mode);
        $reference = $prefix.Str::uuid();
        DB::table('flutterwave_attempts')->insert([
            'reference' => $reference, 'invoice_id' => $invoice->id,
            'client_id' => $invoice->client_id, 'amount_minor' => $minor,
            'currency' => 'NGN', 'status' => 'created',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $reference;
    }

    private function startCheckout(Invoice $invoice, int $minor, string $key, string $mode, ?string $reservedRef = null): array
    {
        $live = $mode === FlutterwaveMode::LIVE;
        $reference = $reservedRef ?? $this->reserveAttempt($invoice, $minor, $mode);

        try {
            $payload = [
                'tx_ref' => $reference,
                'amount' => number_format($minor / 100, 2, '.', ''),
                'currency' => 'NGN',
                'redirect_url' => rtrim((string) config('app.url'), '/').($live ? '/gateway/flutterwave/live-return' : '/gateway/flutterwave/test-return'),
                'customer' => $live
                    ? ['email' => (string) $invoice->client->email, 'name' => trim($invoice->client->first_name.' '.$invoice->client->last_name)]
                    : ['email' => self::TEST_EMAIL, 'name' => 'PNLCS Test Customer'],
                'customizations' => ['title' => $live ? 'Cowebplus Solutions' : 'Cowebplus PNLCS TEST'],
            ];
            if ($live) {
                $payload['configuration'] = ['session_duration' => 30, 'max_retry_attempt' => 1];
            }
            $response = Http::withToken($key)->acceptJson()->asJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15)
                ->post(self::API.'/payments', $payload);

            $link = $response->json('data.link');
            if ($response->successful() && $response->json('status') === 'success'
                && FlutterwaveMode::acceptsCheckoutLink($mode, $link)) {
                DB::table('flutterwave_attempts')->where('reference', $reference)
                    ->update(['status' => 'checkout_created', 'updated_at' => now()]);

                return ['success' => true, 'redirect' => true, 'checkout_url' => $link];
            }
        } catch (\Throwable) {
            // Do not expose or log the secret, provider body, or customer data.
        }

        DB::table('flutterwave_attempts')->where('reference', $reference)
            ->update(['status' => 'start_uncertain', 'updated_at' => now()]);

        return ['success' => false, 'message' => $live
            ? 'Live checkout could not be confirmed. Do not pay again until Cowebplus reviews it.'
            : 'Could not start the test checkout. No payment recorded.'];
    }

    /**
     * Confirm the same invariant for both verification endpoints. Return the
     * canonical provider id only for an exact, successful payment.
     */
    private function confirmedId(array $payload, object $attempt): ?string
    {
        $data = $payload['data'] ?? null;
        if (! is_array($data)) {
            return null;
        }
        $rawId = $data['id'] ?? null;
        $id = is_int($rawId) || is_string($rawId) ? (string) $rawId : '';
        $minor = (int) $attempt->amount_minor;

        return ($payload['status'] ?? null) === 'success'
            && ($data['status'] ?? null) === 'successful'
            && preg_match('/\A[1-9][0-9]{0,29}\z/', $id)
            && ($data['tx_ref'] ?? null) === $attempt->reference
            && ($data['currency'] ?? null) === 'NGN'
            && $attempt->currency === 'NGN'
            && $minor > 0
            && self::minorAmount($data['amount'] ?? null) === $minor
            ? $id : null;
    }

    public function verify(string $id, object $attempt): bool
    {
        $key = $this->testKey();
        if ($key === null || ! $this->acceptsReference((string) $attempt->reference) || ! preg_match('/\A[1-9][0-9]{0,29}\z/', $id)) {
            return false;
        }

        try {
            $response = Http::withToken($key)->acceptJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15)
                ->get(self::API.'/transactions/'.$id.'/verify');
            $payload = $response->json();

            return $response->successful() && is_array($payload)
                && $this->confirmedId($payload, $attempt) === $id;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Look up only an attempt we originally created, not a list of the
     * merchant's payments. Unknown, cancelled, pending and failed are never
     * proof of payment. An ambiguous successful response requires review.
     *
     * @return array{status: string, id?: string}
     */
    public function verifyByReference(object $attempt): array
    {
        $key = $this->currentKey();
        if ($key === null || ! $this->acceptsReference((string) $attempt->reference)) {
            return ['status' => 'blocked'];
        }

        try {
            $response = Http::withToken($key)->acceptJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15)
                ->get(self::API.'/transactions/verify_by_reference', ['tx_ref' => $attempt->reference]);
            $payload = $response->json();

            $message = is_array($payload) && is_string($payload['message'] ?? null)
                ? strtolower($payload['message']) : '';
            // Flutterwave may report a missing transaction as an API error
            // rather than a 404. Neither is evidence of a completed payment.
            if ($response->status() === 404
                || (in_array($response->status(), [200, 400, 404], true)
                    && ($payload['status'] ?? null) === 'error'
                    && preg_match('/(?:no transaction|transaction.*not found|transaction.*was not found)/', $message))) {
                return ['status' => 'not_confirmed'];
            }

            if (! $response->successful() || ! is_array($payload) || ($payload['status'] ?? null) !== 'success') {
                return ['status' => 'provider_error'];
            }

            if (($payload['data']['status'] ?? null) !== 'successful') {
                return ['status' => 'not_confirmed'];
            }

            $id = $this->confirmedId($payload, $attempt);

            return $id === null
                ? ['status' => 'review_required']
                : ['status' => 'verified', 'id' => $id];
        } catch (\Throwable) {
            return ['status' => 'provider_error'];
        }
    }

    public function refund(string $transactionId, float $amount): array
    {
        return ['success' => false, 'message' => 'Automatic Flutterwave refunds are not enabled. Review the transaction with Cowebplus.'];
    }

    public function processWebhook(array $data): array
    {
        return ['success' => false, 'response' => 'Flutterwave webhooks disabled; verify by stored checkout reference', 'http_status' => 503];
    }
}
