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
check(Mode::liveCheckoutScope(false, false, 'smtp') === null, 'disabled by default');
check(Mode::liveCheckoutScope(true, true, 'smtp') === null, 'mutually exclusive live flags');
check(Mode::liveCheckoutScope(true, false, 'log') === 'pilot', 'pilot preserved');
check(Mode::liveCheckoutScope(true, false, 'smtp') === null, 'pilot cannot send email');
check(Mode::liveCheckoutScope(false, true, 'smtp') === 'manual', 'explicit manual rollout');
check(Mode::liveCheckoutScope(false, true, 'log') === null, 'manual requires SMTP');
check(Mode::liveCheckoutScope(false, 'true', 'smtp') === null, 'ambiguous string flag rejected');
check(Mode::acceptsReference('live', Mode::MANUAL_PREFIX.$uuid), 'manual reference accepted in live');
check(Mode::isManualReference(Mode::MANUAL_PREFIX.$uuid), 'manual scope recognised');
check(!Mode::isManualReference('CWS-PNLCS-L-'.$uuid), 'pilot retains its scope');
check(!Mode::acceptsReference('test', Mode::MANUAL_PREFIX.$uuid), 'manual blocked in sandbox');
check(!Mode::isManualReference(Mode::MANUAL_PREFIX.'invalid'), 'malformed manual reference blocked');
check(Mode::approvedManual(Mode::MANUAL_APPROVAL, 10000000), 'manual approval and cap');
check(Mode::approvedManual("Billing notes\n".Mode::MANUAL_APPROVAL, 100), 'approval on own line');
check(!Mode::approvedManual('Not '.Mode::MANUAL_APPROVAL, 100), 'substring cannot approve');
check(!Mode::approvedManual('', 100), 'missing approval blocked');
check(!Mode::approvedManual(Mode::MANUAL_APPROVAL, 10000001), 'manual cap enforced');
check(!Mode::approvedManual(Mode::MANUAL_APPROVAL, 0), 'nonpositive amount rejected');
check(!Mode::approvedManual(Mode::MANUAL_APPROVAL, null), 'unknown amount rejected');
check(Mode::liveCheckoutScope(false, false, 'smtp', true) === 'commerce', 'explicit commerce rollout');
check(Mode::liveCheckoutScope(false, true, 'smtp', true) === null, 'manual and commerce conflict');
check(Mode::liveCheckoutScope(true, false, 'log', true) === null, 'pilot and commerce conflict');
check(Mode::liveCheckoutScope(false, false, 'log', true) === null, 'commerce requires SMTP');
check(Mode::liveCheckoutScope(false, false, 'smtp', 'true') === null, 'ambiguous commerce flag rejected');
check(Mode::isCommerceReference(Mode::COMMERCE_PREFIX.$uuid), 'commerce reference recognised');
check(!Mode::isCommerceReference(Mode::MANUAL_PREFIX.$uuid), 'manual scope unaffected');
check(!Mode::isCommerceReference(Mode::COMMERCE_PREFIX.'invalid'), 'malformed commerce reference blocked');
check(!Mode::acceptsReference('test', Mode::COMMERCE_PREFIX.$uuid), 'commerce blocked in sandbox');
check(Mode::commerceAmount(10000000), 'commerce cap');
check(!Mode::commerceAmount(10000001), 'commerce cap enforced');
check(!Mode::commerceAmount(0), 'zero blocked');
check(!Mode::commerceAmount(null), 'unknown amount blocked');
echo "PASS: $checks offline Flutterwave mode and checkout guard checks.\n";
