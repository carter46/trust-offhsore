<?php
/**
 * 7th Trade Hub cron (CLI only). Run every 10 minutes, for example:
 *   /usr/bin/php /home/USER/public_html/cron/seventh-tradehub-subscription-poll.php
 *
 * - Pulls the subscription from Hub (catches missed pushes and renewals).
 * - Retries queued admin credential updates.
 * Hub being unreachable leaves the site exactly as it was.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

$integration = seventhTradeHubGetIntegration();
if (!seventhTradeHubIntegrationIsOperational($integration)) {
    echo "7th Trade Hub integration is disabled or incomplete; nothing to do.\n";
    exit(0);
}

$pull = seventhTradeHubPullSubscription(15);
echo 'Subscription: ' . $pull['message'] . "\n";

$outbox = seventhTradeHubDrainCredentialSyncOutbox();
echo 'Credential sync queue: sent ' . $outbox['sent'] . ', retry later ' . $outbox['failed'] . ', dropped ' . $outbox['dropped'] . "\n";

echo 'Site is ' . (seventhTradeHubIsOwnedSiteShutdown() ? 'OFFLINE' : 'online') . "\n";
exit(0);
