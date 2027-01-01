<?php

// Standalone offline checks: no Laravel boot, database, credentials or HTTP.
require_once dirname(__DIR__).'/CPanelSso.php';

use Modules\Servers\CPanel\CPanelSso;

$count = 0;
function check(bool $passes, string $name): void
{
    global $count;
    if (! $passes) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
    $count++;
}

$acct = ['user' => 'coweb', 'domain' => 'cowebplus.com', 'owner' => 'cowebplu', 'suspended' => 0];
$matches = fn (array $row): bool => CPanelSso::accountMatches(['acct' => [$row]], 'coweb', 'cowebplus.com', 'cowebplu');

check($matches($acct), 'correct account');
check($matches(array_replace($acct, ['suspended' => '0'])), 'string suspension flag');
check($matches(array_replace($acct, ['suspended' => false])), 'boolean suspension flag');
check(! $matches(array_replace($acct, ['user' => 'someoneelse'])), 'wrong account username');
check(! $matches(array_replace($acct, ['domain' => 'other.example'])), 'wrong domain');
check(! $matches(array_replace($acct, ['owner' => 'otherowner'])), 'wrong reseller');
check(! $matches(array_replace($acct, ['suspended' => 1])), 'suspended account');
check(! $matches(array_replace($acct, ['suspended' => '1'])), 'suspended account string');
check(! $matches(array_diff_key($acct, ['suspended' => true])), 'missing suspension flag');
check(! $matches(array_diff_key($acct, ['owner' => true])), 'missing reseller');
check(! CPanelSso::accountMatches(['acct' => [$acct, $acct]], 'coweb', 'cowebplus.com', 'cowebplu'), 'ambiguous account');
check(! CPanelSso::accountMatches([], 'coweb', 'cowebplus.com', 'cowebplu'), 'empty result');
check(! CPanelSso::accountMatches(['acct' => [$acct]], 'cowebplu', 'cowebplus.com', 'cowebplu'), 'reseller account');
check(! CPanelSso::usernameValid('root'), 'root blocked');
check(! CPanelSso::usernameValid('coweb@server'), 'email login blocked');
check(! CPanelSso::usernameValid('coweb/other'), 'path in username blocked');
check(! CPanelSso::usernameValid(''), 'empty username blocked');

$session = 'coweb:fake-secret:create_user_session,fake-checksum';
$path = '/cpsess1234567890/login/';
$url = 'https://'.CPanelSso::WHM_HOST.':2083'.$path.'?session='.rawurlencode($session);
$data = ['url' => $url, 'service' => 'cpaneld', 'session' => $session, 'cp_security_token' => '/cpsess1234567890'];
$expected = 'https://'.CPanelSso::PANEL_HOST.$path.'?session='.rawurlencode($session);
$branded = fn (array $overrides): ?string => CPanelSso::brandedUrl(array_replace($data, $overrides), 'coweb');

check($branded([]) === $expected, 'valid WHM URL rewritten');
check($branded(['url' => $expected]) === $expected, 'already branded URL');
check($branded(['url' => $url.'&goto_uri=https%3A%2F%2Fevil.example']) === $expected, 'untrusted navigation ignored');
check($branded(['service' => 'whostmgrd']) === null, 'WHM session rejected');
check($branded(['service' => 'webmaild']) === null, 'webmail session rejected');
check($branded(['url' => str_replace('https:', 'http:', $url)]) === null, 'HTTP rejected');
check($branded(['url' => str_replace(CPanelSso::WHM_HOST, 'evil.example', $url)]) === null, 'foreign hostname rejected');
check($branded(['url' => str_replace(CPanelSso::WHM_HOST, CPanelSso::WHM_HOST.'.evil.example', $url)]) === null, 'hostname suffix rejected');
check($branded(['url' => str_replace(':2083', ':2087', $url)]) === null, 'WHM port rejected');
check($branded(['url' => str_replace(':2083', ':2096', $url)]) === null, 'webmail port rejected');
check($branded(['url' => str_replace('https://', 'https://user:pass@', $url)]) === null, 'URL credentials rejected');
check($branded(['url' => $url.'#fragment']) === null, 'fragment rejected');
check($branded(['url' => str_replace('/login/', '/logout/', $url)]) === null, 'wrong path rejected');
check($branded(['url' => str_replace('/login/', '/login/../other', $url)]) === null, 'path traversal rejected');
check($branded(['url' => explode('?', $url)[0]]) === null, 'missing session rejected');
check($branded(['url' => str_replace(rawurlencode($session), rawurlencode('other:fake:create_user_session,check'), $url)]) === null, 'other username rejected');
check($branded(['session' => 'different']) === null, 'inconsistent session rejected');
check($branded(['cp_security_token' => '/cpsess0000']) === null, 'inconsistent security token rejected');
check($branded(['url' => $url.'&session[]=bad']) === null, 'array session rejected');

echo "PASS: {$count} offline cPanel SSO guard checks.\n";
