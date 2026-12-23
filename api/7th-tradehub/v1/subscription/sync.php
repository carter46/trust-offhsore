<?php
/**
 * 7th Trade Hub → site: signed subscription push (enable, shutdown, expiry changes).
 */

define('SEVENTH_TRADEHUB_SKIP_SHUTDOWN_GATE', true);
require_once __DIR__ . '/../../../../config.php';
require_once __DIR__ . '/../../../../includes/functions.php';

$payload = seventhTradeHubReadJsonBody('subscription_sync');
$integration = seventhTradeHubVerifyInboundRequest($payload, 'subscription_sync');

$subscription = $payload['subscription'] ?? null;
if (!is_array($subscription) || trim((string) ($subscription['status'] ?? '')) === '') {
    seventhTradeHubHubError('subscription_sync', 'invalid_subscription', 422, 'subscription.status is required.');
}

$integrationId = trim((string) $integration['integration_id']);
$result = seventhTradeHubApplySubscription($integrationId, $subscription);

$hubEmail = strtolower(trim((string) ($payload['identity']['email'] ?? '')));
if ($hubEmail !== '' && filter_var($hubEmail, FILTER_VALIDATE_EMAIL)) {
    seventhTradeHubRun(
        'UPDATE seventh_tradehub_integrations SET expected_admin_email = ?, updated_at = ? WHERE context = ?',
        [$hubEmail, seventhTradeHubNowUtc(), SEVENTH_TRADEHUB_CONTEXT_OWNED]
    );
}

$status = seventhTradeHubNormalizeSubscriptionStatus((string) $subscription['status']);
seventhTradeHubLog(
    'hub_to_site',
    'subscription_sync',
    $result['applied'] || $result['reason'] === 'stale_updated_at' || $result['reason'] === 'refuse_reopen_not_newer',
    200,
    'Subscription ' . $status . ($result['applied'] ? ' applied' : ' not applied (' . $result['reason'] . ')')
);

seventhTradeHubJson(200, [
    'ok' => true,
    'applied' => $result['applied'],
    'reason' => $result['reason'],
    'shutdown_active' => (bool) $result['shutdown_active'],
]);
