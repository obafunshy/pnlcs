<?php

namespace Modules\Gateways\Flutterwave;

/** Fail-closed mode and pilot guards; no application, network or DB dependencies. */
final class FlutterwaveMode
{
    public const TEST = 'test';
    public const LIVE = 'live';
    public const LIVE_URL = 'https://billing.cowebplussolutions.com';
    public const PILOT_MAX_MINOR = 100000; // NGN 1,000.00 — one approved invoice.

    public static function context(string $environment, string $url, ?string $host, bool $secure, bool $debug): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if ($environment === 'local'
            && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true)
            && ($host === null || in_array($host, ['localhost', '127.0.0.1'], true))) {
            return self::TEST;
        }

        if ($environment === 'production' && ! $debug
            && rtrim($url, '/') === self::LIVE_URL
            && ($host === null || ($host === 'billing.cowebplussolutions.com' && $secure))) {
            return self::LIVE;
        }

        return null;
    }

    public static function acceptsKey(string $mode, string $key): bool
    {
        return match ($mode) {
            self::TEST => str_starts_with($key, 'FLWSECK_TEST-') && strlen($key) > strlen('FLWSECK_TEST-'),
            self::LIVE => str_starts_with($key, 'FLWSECK-') && strlen($key) > strlen('FLWSECK-'),
            default => false,
        };
    }

    public static function prefix(string $mode): string
    {
        return match ($mode) {
            self::TEST => 'CWS-PNLCS-T-',
            self::LIVE => 'CWS-PNLCS-L-',
            default => throw new \InvalidArgumentException('Unknown Flutterwave mode.'),
        };
    }

    public static function acceptsReference(string $mode, string $reference): bool
    {
        if (! in_array($mode, [self::TEST, self::LIVE], true)) {
            return false;
        }

        return preg_match('/\A'.self::prefix($mode).'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $reference) === 1;
    }

    public static function acceptsCheckoutLink(string $mode, mixed $link): bool
    {
        $parts = is_string($link) ? parse_url($link) : false;
        $hosts = match ($mode) {
            self::TEST => ['checkout-v2.dev-flutterwave.com'],
            self::LIVE => ['checkout.flutterwave.com', 'checkout-v2.flutterwave.com'],
            default => [],
        };

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array($parts['host'] ?? '', $hosts, true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && (! isset($parts['port']) || $parts['port'] === 443);
    }

    public static function approvedPilot(mixed $id, string $email, int $invoiceId, string $clientEmail, ?int $minor): bool
    {
        $approvedId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $email = strtolower(trim($email));
        $clientEmail = strtolower(trim($clientEmail));

        return $approvedId !== false && $approvedId === $invoiceId
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && $email !== 'pnlcs-test@example.com' && $email === $clientEmail
            && $minor !== null && $minor > 0 && $minor <= self::PILOT_MAX_MINOR;
    }
}
