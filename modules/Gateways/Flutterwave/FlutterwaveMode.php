<?php

namespace Modules\Gateways\Flutterwave;

/** Fail-closed mode and pilot guards; no application, network or DB dependencies. */
final class FlutterwaveMode
{
    public const TEST = 'test';
    public const LIVE = 'live';
    public const LIVE_URL = 'https://billing.cowebplussolutions.com';
    public const PILOT_MAX_MINOR = 100000; // NGN 1,000.00 — one approved invoice.
    public const MANUAL_MAX_MINOR = 10000000; // NGN 100,000.00 per manual invoice.
    public const MANUAL_APPROVAL = 'Flutterwave payment approved';
    public const MANUAL_PREFIX = 'CWS-PNLCS-L-M-';
    public const COMMERCE_PREFIX = 'CWS-PNLCS-L-C-';
    public const COMMERCE_MAX_MINOR = 10000000; // NGN 100,000.00 per invoice.

    /** Flags are intentionally mutually exclusive and default to off. */
    public static function liveCheckoutScope(mixed $pilot, mixed $manual, string $mailer, mixed $commerce = false): ?string
    {
        if ($commerce === true && $pilot === false && $manual === false && $mailer === 'smtp') {
            return 'commerce';
        }
        if ($commerce !== false) {
            return null;
        }
        if ($pilot === true && $manual === false && $mailer === 'log') {
            return 'pilot';
        }
        if ($manual === true && $pilot === false && $mailer === 'smtp') {
            return 'manual';
        }
        return null;
    }

    /** A standalone line in admin-authored invoice notes is the explicit approval. */
    public static function hasManualApproval(string $notes): bool
    {
        $lines = preg_split('/\R/u', $notes);
        return is_array($lines) && in_array(self::MANUAL_APPROVAL, array_map('trim', $lines), true);
    }

    public static function approvedManual(string $notes, ?int $minor): bool
    {
        return self::hasManualApproval($notes) && $minor !== null
            && $minor > 0 && $minor <= self::MANUAL_MAX_MINOR;
    }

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

        // All live references retain the live base prefix so existing
        // reconciliation and review queries include every live scope.
        $suffix = $mode === self::LIVE ? '(?:M-|C-)?' : '';
        return preg_match('/\A'.self::prefix($mode).$suffix.'[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $reference) === 1;
    }

    public static function isManualReference(string $reference): bool
    {
        return str_starts_with($reference, self::MANUAL_PREFIX) && self::acceptsReference(self::LIVE, $reference);
    }

    public static function isCommerceReference(string $reference): bool
    {
        return str_starts_with($reference, self::COMMERCE_PREFIX) && self::acceptsReference(self::LIVE, $reference);
    }

    public static function commerceAmount(?int $minor): bool
    {
        return $minor !== null && $minor > 0 && $minor <= self::COMMERCE_MAX_MINOR;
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
