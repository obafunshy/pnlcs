<?php

namespace Modules\Gateways\Flutterwave;

use App\Contracts\GatewayModuleInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Models\GatewaySettings;
use App\Models\Invoice;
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
                'required' => true,
                'description' => 'Use a FLWSECK_TEST- key only. Live keys are refused.',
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

    public function testKey(): ?string
    {
        $url = parse_url((string) config('app.url'));
        if (! app()->environment('local')
            || ! is_array($url)
            || ! in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || ! in_array($url['host'] ?? '', ['127.0.0.1', 'localhost'], true)
            || ! in_array(request()->getHost(), ['127.0.0.1', 'localhost'], true)) {
            return null;
        }

        $key = trim((string) GatewaySettings::where('gateway', 'flutterwave')
            ->where('setting', 'api_key')->first()?->value);

        return str_starts_with($key, 'FLWSECK_TEST-') ? $key : null;
    }

    public function isEnabled(): bool
    {
        return $this->testKey() !== null
            && in_array('flutterwave', app(ModuleRegistry::class)->usableGateways(), true);
    }

    public function isTestInvoice(Invoice $invoice): bool
    {
        return strtolower((string) $invoice->client?->email) === self::TEST_EMAIL
            && strtoupper((string) shop_currency_code()) === 'NGN'
            && strtoupper((string) ($invoice->source_currency ?: shop_currency_code())) === 'NGN'
            && strtoupper((string) ($invoice->billing_currency ?: 'NGN')) === 'NGN'
            && ! $invoice->isCreditNote()
            // Only stand-alone manual test invoices, never service/domain/add-funds invoices.
            && $invoice->items()->exists()
            && ! $invoice->items()->where(function ($query) {
                $query->whereNull('type')->orWhere('type', '!=', 'Other')
                    ->orWhere('rel_id', '>', 0);
            })->exists();
    }

    public function isPayableTestInvoice(Invoice $invoice): bool
    {
        return $this->isTestInvoice($invoice)
            && in_array(strtolower((string) $invoice->status), ['unpaid', 'overdue', 'partially_paid'], true)
            && self::minorAmount($invoice->amountDue()) !== null;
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
        if (! $this->isEnabled() || ! $this->isPayableTestInvoice($invoice)) {
            return '<p>Flutterwave is available only for the dedicated local NGN test invoice.</p>';
        }

        $action = e(route('cowebplus.flutterwave.capture', ['invoice' => $invoice->id]));
        $token = e(csrf_token());
        $display = e(number_format($invoice->amountDue(), 2, '.', ','));

        return <<<HTML
<div class="my-3">
    <p>Flutterwave sandbox — no real money.</p>
    <form method="POST" action="{$action}">
        <input type="hidden" name="_token" value="{$token}">
        <button type="submit" class="btn btn-primary w-100">Test payment: NGN {$display}</button>
    </form>
</div>
HTML;
    }

    public function capture(Invoice $invoice, float $amount, array $params = []): array
    {
        $key = $this->testKey();
        if ($key === null || ! $this->isEnabled() || ! $this->isPayableTestInvoice($invoice)
            || ($params['local_test_checkout'] ?? false) !== true) {
            return ['success' => false, 'message' => 'Flutterwave local test checkout is unavailable.'];
        }

        $minor = self::minorAmount($amount);
        if ($minor === null || $minor !== self::minorAmount($invoice->amountDue())) {
            return ['success' => false, 'message' => 'Invoice balance changed. Reload the invoice.'];
        }

        $reference = 'CWS-PNLCS-T-'.Str::uuid();
        DB::table('flutterwave_attempts')->insert([
            'reference' => $reference, 'invoice_id' => $invoice->id,
            'client_id' => $invoice->client_id, 'amount_minor' => $minor,
            'currency' => 'NGN', 'status' => 'created',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $response = Http::withToken($key)->acceptJson()->asJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15)
                ->post(self::API.'/payments', [
                    'tx_ref' => $reference,
                    'amount' => number_format($minor / 100, 2, '.', ''),
                    'currency' => 'NGN',
                    'redirect_url' => rtrim((string) config('app.url'), '/').'/gateway/flutterwave/test-return',
                    'customer' => ['email' => self::TEST_EMAIL, 'name' => 'PNLCS Test Customer'],
                    'customizations' => ['title' => 'Cowebplus PNLCS TEST'],
                ]);

            $link = $response->json('data.link');
            $parts = is_string($link) ? parse_url($link) : false;
            if ($response->successful() && $response->json('status') === 'success'
                && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
                && ($parts['host'] ?? '') === 'checkout-v2.dev-flutterwave.com'
                && ! isset($parts['user']) && ! isset($parts['pass'])
                && (! isset($parts['port']) || $parts['port'] === 443)) {
                DB::table('flutterwave_attempts')->where('reference', $reference)
                    ->update(['status' => 'checkout_created', 'updated_at' => now()]);

                return ['success' => true, 'redirect' => true, 'checkout_url' => $link];
            }
        } catch (\Throwable) {
            // Do not expose or log the secret, provider body, or customer data.
        }

        DB::table('flutterwave_attempts')->where('reference', $reference)
            ->update(['status' => 'start_uncertain', 'updated_at' => now()]);

        return ['success' => false, 'message' => 'Could not start the test checkout. No payment recorded.'];
    }

    public function verify(string $id, object $attempt): bool
    {
        $key = $this->testKey();
        if ($key === null || ! preg_match('/\A[1-9][0-9]{0,29}\z/', $id)) {
            return false;
        }

        try {
            $response = Http::withToken($key)->acceptJson()
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15)
                ->get(self::API.'/transactions/'.$id.'/verify');

            return $response->successful()
                && $response->json('status') === 'success'
                && $response->json('data.status') === 'successful'
                && (string) $response->json('data.id') === $id
                && $response->json('data.tx_ref') === $attempt->reference
                && $response->json('data.currency') === $attempt->currency
                && self::minorAmount($response->json('data.amount')) === (int) $attempt->amount_minor;
        } catch (\Throwable) {
            return false;
        }
    }

    public function refund(string $transactionId, float $amount): array
    {
        return ['success' => false, 'message' => 'Refunds are not enabled in this local test release.'];
    }

    public function processWebhook(array $data): array
    {
        return ['success' => false, 'response' => 'Webhooks disabled in local test release', 'http_status' => 503];
    }
}
