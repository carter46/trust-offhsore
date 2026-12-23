<?php
/**
 * CLI checks for the 7th Trade Hub module (no database needed):
 *   php tests/seventh-tradehub-protocol.php
 *
 * The fixture was signed by the Hub's own ProtocolV1Signer with secret "fixture-client-secret",
 * so a pass means this site canonicalizes and signs exactly like Hub.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Points the module at a fake Hub started below; no database is used.
$GLOBALS['__test_hub_url'] = 'http://127.0.0.1:1';
function getSetting($key, $default = '')
{
    return $key === 'seventh_tradehub_hub_url' ? $GLOBALS['__test_hub_url'] : $default;
}

require_once __DIR__ . '/../includes/seventh-tradehub.php';

$failures = 0;
function check(string $label, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

$fixtureJson = '{"integration_id":"int_fixture_123","context":"owned_tool","role":"subscription","request_id":"req-1","nonce":"nonce-1","issued_at":"2026-12-23T10:00:00+00:00","expires_at":"2099-01-01T00:00:00+00:00","identity":{"email":"admin@example.com"},"subscription":{"tool_id":42,"public_id":"pub_x","status":"expired","expires_at":null,"updated_at":"2026-12-23T10:00:00+00:00"},"note":"quote \" back\\\\ nl\n tab\t","flags":[true,false,1.5],"protocol":"7th-tradehub","version":1,"signature":"ba024d65fa82676d06e9cc76803af8ed107d8bc86bfd907c66c01a6bd416ba8e"}';
$secret = 'fixture-client-secret';
$fixture = json_decode($fixtureJson, true);

echo "Protocol v1 signatures\n";
check('fixture decodes', is_array($fixture));
check('Hub-signed fixture verifies', seventhTradeHubVerifyPayload($fixture, $secret));

$unsigned = $fixture;
unset($unsigned['signature'], $unsigned['protocol'], $unsigned['version']);
$resigned = seventhTradeHubSignPayload($unsigned, $secret);
check('site signature equals Hub signature', $resigned['signature'] === $fixture['signature']);

$tampered = $fixture;
$tampered['subscription']['status'] = 'active';
check('tampered status is rejected', !seventhTradeHubVerifyPayload($tampered, $secret));
check('wrong secret is rejected', !seventhTradeHubVerifyPayload($fixture, 'other-secret'));
$wrongProtocol = $fixture;
$wrongProtocol['protocol'] = 'other';
check('wrong protocol is rejected', !seventhTradeHubVerifyPayload($wrongProtocol, $secret));
$noSig = $fixture;
unset($noSig['signature']);
check('missing signature is rejected', !seventhTradeHubVerifyPayload($noSig, $secret));

echo "Assertion expiry\n";
check('future expires_at is valid', !seventhTradeHubAssertionExpired(['expires_at' => gmdate('c', time() + 120)]));
check('past expires_at is expired', seventhTradeHubAssertionExpired(['expires_at' => gmdate('c', time() - 1)]));
check('missing expires_at is expired', seventhTradeHubAssertionExpired([]));

echo "Subscription decision\n";
check('active with future expiry is online', !seventhTradeHubSubscriptionIsOffline(['status' => 'active', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600)]));
check('active without expiry is online', !seventhTradeHubSubscriptionIsOffline(['status' => 'active', 'expires_at' => null]));
check('active with past expiry is offline', seventhTradeHubSubscriptionIsOffline(['status' => 'active', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]));
foreach (SEVENTH_TRADEHUB_OFFLINE_STATUSES as $status) {
    check($status . ' is offline', seventhTradeHubSubscriptionIsOffline(['status' => $status, 'expires_at' => null]));
}
check('pending_setup keeps the site online', !seventhTradeHubSubscriptionIsOffline(['status' => 'pending_setup', 'expires_at' => null]));
check('empty status keeps the site online', !seventhTradeHubSubscriptionIsOffline(['status' => '', 'expires_at' => null]));
check('unknown status keeps the site online', !seventhTradeHubSubscriptionIsOffline(['status' => 'maintenance', 'expires_at' => null]));
check('unknown status is not applied', !seventhTradeHubIsKnownStatus('maintenance') && !seventhTradeHubIsKnownStatus('pending_setup') && !seventhTradeHubIsKnownStatus(''));
check('all six Hub statuses except pending_setup are applied', seventhTradeHubIsKnownStatus('active') && seventhTradeHubIsKnownStatus('expired') && seventhTradeHubIsKnownStatus('suspended') && seventhTradeHubIsKnownStatus('cancelled') && seventhTradeHubIsKnownStatus('inactive'));
check('unparseable expiry date keeps an active site online', !seventhTradeHubSubscriptionIsOffline(['status' => 'active', 'expires_at' => 'not-a-date']));
check('"Canceled" normalizes to cancelled', seventhTradeHubNormalizeSubscriptionStatus('Canceled') === 'cancelled');
check('"Pending Setup" normalizes to pending_setup', seventhTradeHubNormalizeSubscriptionStatus('Pending Setup') === 'pending_setup');
check('no database / no integration fails open (site online)', seventhTradeHubIsOwnedSiteShutdown() === false);

echo "Secrets at rest\n";
$sealed = seventhTradeHubSealSecret('s3cret-value');
check('sealed value is not plain text', strpos($sealed, 's3cret-value') === false);
check('sealed value opens', seventhTradeHubOpenSecret($sealed) === 's3cret-value');
check('garbage does not open', seventhTradeHubOpenSecret('sth1:AAAA') === '');

echo "Gate paths\n";
check('health endpoint is exempt', seventhTradeHubIsGateExemptPath('/api/7th-tradehub/v1/health'));
check('sync endpoint is exempt', seventhTradeHubIsGateExemptPath('/api/7th-tradehub/v1/subscription/sync.php'));
check('tracking API is not exempt', !seventhTradeHubIsGateExemptPath('/api/tracking.php'));
check('admin login is an auth path', seventhTradeHubIsAuthPath('/admin/login.php'));
check('admin dashboard is not an auth path', !seventhTradeHubIsAuthPath('/admin/dashboard.php'));

echo "Hub down or misbehaving (fake Hub)\n";
$integration = ['enabled' => 1, 'integration_id' => 'int_fixture_123', 'client_id' => 'cid', 'client_secret' => 'secret'];

$started = microtime(true);
check('unreachable Hub gives no snapshot', seventhTradeHubPollSubscription($integration, 2) === null);
check('unreachable Hub returns quickly', microtime(true) - $started < 4);

$router = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sth-fake-hub-' . getmypid() . '.php';
file_put_contents($router, <<<'PHP'
<?php
$segments = explode('/', trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
switch ($segments[0] ?? '') {
    case 'down503': http_response_code(503); echo '{"message":"Service Unavailable"}'; break;
    case 'html': header('Content-Type: text/html'); echo '<html>Maintenance</html>'; break;
    case 'statuspage': header('Content-Type: application/json'); echo '{"status":"inactive"}'; break;
    case 'unauthorized': http_response_code(401); echo '{"message":"Invalid client credentials."}'; break;
    case 'slow': sleep(4); echo '{"protocol":"7th-tradehub","status":"expired"}'; break;
    default: header('Content-Type: application/json'); echo '{"protocol":"7th-tradehub","version":1,"status":"active","expires_at":null,"updated_at":"2026-12-23T10:00:00+00:00"}';
}
PHP
);
$port = 18765 + (getmypid() % 1000);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
usleep(800000);

foreach ([
    'down503' => 'Hub 503 gives no snapshot',
    'html' => 'Hub maintenance HTML gives no snapshot',
    'statuspage' => 'JSON without the Hub protocol marker gives no snapshot',
    'unauthorized' => 'Hub rejecting credentials gives no snapshot',
] as $mode => $label) {
    $GLOBALS['__test_hub_url'] = 'http://127.0.0.1:' . $port . '/' . $mode;
    check($label, seventhTradeHubPollSubscription($integration, 3) === null);
}

$GLOBALS['__test_hub_url'] = 'http://127.0.0.1:' . $port . '/slow';
$started = microtime(true);
check('Hub slower than the timeout gives no snapshot', seventhTradeHubPollSubscription($integration, 2) === null);
check('slow Hub is cut off at the timeout', microtime(true) - $started < 3.5);

$GLOBALS['__test_hub_url'] = 'http://127.0.0.1:' . $port . '/ok';
$snapshot = seventhTradeHubPollSubscription($integration, 3);
check('a real Hub reply is accepted', is_array($snapshot) && $snapshot['status'] === 'active');

proc_terminate($server);
proc_close($server);
@unlink($router);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
