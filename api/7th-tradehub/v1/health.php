<?php
/**
 * 7th Trade Hub → site: signed health check ("Check connection" on Hub).
 */

define('SEVENTH_TRADEHUB_SKIP_SHUTDOWN_GATE', true);
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../../includes/functions.php';

$payload = seventhTradeHubReadJsonBody('health');
$integration = seventhTradeHubVerifyInboundRequest($payload, 'health');

$shutdown = seventhTradeHubIsOwnedSiteShutdown();
seventhTradeHubLog('hub_to_site', 'health', true, 200, 'Health check OK' . ($shutdown ? ' (site offline)' : ''));

seventhTradeHubJson(200, [
    'ok' => true,
    'protocol' => SEVENTH_TRADEHUB_PROTOCOL,
    'version' => SEVENTH_TRADEHUB_VERSION,
    'integration_id' => trim((string) $integration['integration_id']),
    'context' => SEVENTH_TRADEHUB_CONTEXT_OWNED,
    'capabilities' => seventhTradeHubCapabilities(),
    'shutdown_active' => $shutdown,
    'time' => gmdate('c'),
]);
