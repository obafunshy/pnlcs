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
            || (! app()->runningInConsole() && ! in_array(request()->getHost(), ['127.0.0.1', 'localhost'], true))) {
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

    /**
     * Confirm the same invariant for both verification endpoints. Return the
     * canonical provider id only for an exact, successful sandbox payment.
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
        if ($key === null || ! preg_match('/\A[1-9][0-9]{0,29}\z/', $id)) {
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
        $key = $this->testKey();
        if ($key === null || ! preg_match('/\ACWS-PNLCS-T-[0-9a-f-]{36}\z/', $attempt->reference)) {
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
        return ['success' => false, 'message' => 'Refunds are not enabled in this local test release.'];
    }

    public function processWebhook(array $data): array
    {
        return ['success' => false, 'response' => 'Webhooks disabled in local test release', 'http_status' => 503];
    }
}
