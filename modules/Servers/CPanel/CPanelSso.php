<?php

namespace Modules\Servers\CPanel;

/**
 * Cowebplus's deliberately narrow first deployment. Never forward a WHM
 * session secret to a hostname or service other than the verified cPanel alias.
 */
final class CPanelSso
{
    public const SERVER_ID = 1;
    public const WHM_HOST = 'host2.smartwebng.com';
    public const PANEL_HOST = 'cpanel.cowebplussolutions.com';
    public const SERVER_LABEL = 'Cowebplus Hosting';

    public static function usernameValid(string $username): bool
    {
        return preg_match('/^[a-z][a-z0-9]{0,15}$/D', $username) === 1
            && $username !== 'root';
    }

    public static function accountMatches(array $data, string $username, string $domain, string $reseller): bool
    {
        $accounts = $data['acct'] ?? null;
        if (! is_array($accounts) || count($accounts) !== 1 || ! is_array($accounts[0] ?? null)) {
            return false;
        }

        $account = $accounts[0];

        return self::usernameValid($username)
            && self::usernameValid($reseller)
            && $username !== $reseller
            && ($account['user'] ?? null) === $username
            && strtolower(rtrim((string) ($account['domain'] ?? ''), '.')) === $domain
            && ($account['owner'] ?? null) === $reseller
            && in_array($account['suspended'] ?? null, [0, '0', false], true);
    }

    public static function brandedUrl(array $data, string $username): ?string
    {
        if (! self::usernameValid($username)
            || ($data['service'] ?? 'cpaneld') !== 'cpaneld'
            || ! is_string($data['url'] ?? null)) {
            return null;
        }

        $parts = parse_url($data['url']);
        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 443;
        if (! (($host === self::WHM_HOST && $port === 2083)
            || ($host === self::PANEL_HOST && in_array($port, [443, 2083], true)))) {
            return null;
        }

        $path = $parts['path'] ?? '';
        if (preg_match('~^/cpsess[0-9]+/login/?$~D', $path) !== 1
            || (isset($data['cp_security_token'])
                && $data['cp_security_token'] !== substr($path, 0, strpos($path, '/login')))) {
            return null;
        }

        // Keep only the single-use login credential; discard navigation/query
        // parameters. Never pass through a redirect supplied by a caller.
        parse_str($parts['query'] ?? '', $query);
        $session = $query['session'] ?? null;
        if (! is_string($session) || strlen($session) > 1024
            || ! str_starts_with($session, $username.':')
            || preg_match('/[\x00-\x20\x7f]/', $session) === 1
            || stripos($session, ':create_user_session,') === false
            || (isset($data['session']) && $data['session'] !== $session)) {
            return null;
        }

        return 'https://'.self::PANEL_HOST.$path.'?session='.rawurlencode($session);
    }
}
