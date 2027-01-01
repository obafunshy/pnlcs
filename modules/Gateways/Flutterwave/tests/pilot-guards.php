<?php

// Standalone guard tests: no Laravel bootstrap, credentials, DB or HTTP.
use Modules\Gateways\Flutterwave\FlutterwaveMode as Mode;

require dirname(__DIR__).'/FlutterwaveMode.php';

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

$url = Mode::LIVE_URL;
check(Mode::context('local','http://localhost:8000','localhost',false,true) === 'test','local sandbox');
check(Mode::context('production',$url,'billing.cowebplussolutions.com',true,false) === 'live','exact live context');
check(Mode::context('production',$url,null,false,false) === 'live','production CLI recovery');
check(Mode::context('production',$url,'billing.cowebplussolutions.com',false,false) === null,'HTTP blocked');
check(Mode::context('production',$url,'other.example',true,false) === null,'wrong host blocked');
check(Mode::context('production','https://other.example',null,false,false) === null,'wrong APP_URL blocked');
check(Mode::context('production',$url,null,false,true) === null,'debug production blocked');
check(Mode::context('local',$url,null,false,false) === null,'local cannot go live');
check(Mode::context('testing',$url,null,false,false) === null,'test suite cannot go live');
check(Mode::acceptsKey('test','FLWSECK_TEST-example'),'test key');
check(!Mode::acceptsKey('test','FLWSECK-example'),'live key rejected in test mode');
check(Mode::acceptsKey('live','FLWSECK-example'),'live key format');
check(!Mode::acceptsKey('live','FLWSECK_TEST-example'),'test key rejected in live mode');
check(!Mode::acceptsKey('live','FLWSECK-'),'empty live key rejected');
$uuid = '12345678-abcd-1234-abcd-123456789abc';
check(Mode::acceptsReference('test','CWS-PNLCS-T-'.$uuid),'test reference');
check(Mode::acceptsReference('live','CWS-PNLCS-L-'.$uuid),'live reference');
check(!Mode::acceptsReference('live','CWS-PNLCS-T-'.$uuid),'reject cross-mode reference');
check(!Mode::acceptsReference('live','soundenn-'.$uuid),'reject other business reference');
check(!Mode::acceptsReference('live','CWS-PNLCS-L-'.str_repeat('-',36)),'reject malformed uuid');
check(Mode::acceptsCheckoutLink('live','https://checkout.flutterwave.com/v3/hosted/pay/example'),'documented live checkout');
check(Mode::acceptsCheckoutLink('live','https://checkout-v2.flutterwave.com/v3/hosted/pay/example'),'live v2 host');
check(!Mode::acceptsCheckoutLink('live','https://checkout-v2.dev-flutterwave.com/example'),'reject sandbox checkout in live');
check(!Mode::acceptsCheckoutLink('test','https://checkout.flutterwave.com/example'),'reject live checkout in sandbox');
check(!Mode::acceptsCheckoutLink('live','http://checkout.flutterwave.com/example'),'require TLS');
check(!Mode::acceptsCheckoutLink('live','https://checkout.flutterwave.com.evil.example/example'),'reject lookalike host');
check(!Mode::acceptsCheckoutLink('live','https://user@checkout.flutterwave.com/example'),'reject userinfo');
check(!Mode::acceptsCheckoutLink('live','https://checkout.flutterwave.com:444/example'),'reject port');
check(Mode::approvedPilot('42','pilot@example.com',42,'PILOT@example.com',100000),'approved exact pilot');
check(!Mode::approvedPilot('42','pilot@example.com',43,'pilot@example.com',100000),'wrong invoice blocked');
check(!Mode::approvedPilot('42','pilot@example.com',42,'other@example.com',100000),'wrong client blocked');
check(!Mode::approvedPilot('42','pilot@example.com',42,'pilot@example.com',100001),'cap enforced');
check(!Mode::approvedPilot('42','pnlcs-test@example.com',42,'pnlcs-test@example.com',100000),'sandbox email blocked');
check(!Mode::approvedPilot('', 'pilot@example.com',42,'pilot@example.com',100000),'missing configuration blocked');
echo "PASS: $checks offline Flutterwave mode and pilot guard checks.\n";
