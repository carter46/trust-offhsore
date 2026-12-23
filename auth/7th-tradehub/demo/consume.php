<?php
/**
 * 7th Trade Hub Auto Login (Hub opens /auth/7th-tradehub/demo/consume?token=...&integration_id=...).
 * Signs in the regular admin whose email Hub sent. Blocked while the site is offline.
 */

define('SEVENTH_TRADEHUB_SKIP_SHUTDOWN_GATE', true);
require_once __DIR__ . '/../../../config.php';
require_once __DIR__ . '/../../../includes/functions.php';

function seventhTradeHubConsumeFail(string $code, string $message): void
{
    seventhTradeHubLog('hub_to_site', 'auto_login', false, 403, $code);
    http_response_code(403);
    seventhTradeHubSendNoStoreHeaders('text/html; charset=UTF-8');
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex"><title>Auto Login failed</title></head>';
    echo '<body style="margin:0;padding:24px;background:#f8fafc;min-height:100vh;display:flex;align-items:center;justify-content:center;box-sizing:border-box;">';
    echo '<div style="max-width:480px;width:100%;background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:32px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;text-align:center;">';
    echo '<p style="margin:0 0 16px;font-size:18px;color:#0f172a;">' . $safe . '</p>';
    echo '<a href="/admin/login.php" style="color:#1e3a8a;">Go to admin login</a>';
    echo '</div></body></html>';
    exit;
}

$integration = seventhTradeHubGetIntegration();
if (!seventhTradeHubIntegrationIsOperational($integration)) {
    seventhTradeHubConsumeFail('integration_disabled', '7th Trade Hub Auto Login is not set up on this website.');
}

if (seventhTradeHubIsOwnedSiteShutdown()) {
    seventhTradeHubLog('hub_to_site', 'auto_login', false, 200, 'site_offline');
    seventhTradeHubRenderAdminOfflinePage();
}

$token = trim((string) ($_GET['token'] ?? ''));
$queryIntegrationId = trim((string) ($_GET['integration_id'] ?? ''));
if ($token === '' || strlen($token) > 255) {
    seventhTradeHubConsumeFail('missing_token', 'This Auto Login link is invalid. Open the website again from 7th Trade Hub.');
}
if ($queryIntegrationId !== '' && !hash_equals(trim((string) $integration['integration_id']), $queryIntegrationId)) {
    seventhTradeHubConsumeFail('integration_mismatch', 'This Auto Login link belongs to a different website.');
}

$validation = seventhTradeHubValidateToken($token, $integration);
if (!$validation['ok']) {
    $message = $validation['error'] === 'hub_unreachable'
        ? 'Could not reach 7th Trade Hub. Try again in a moment.'
        : 'This Auto Login link has expired or was already used. Open the website again from 7th Trade Hub.';
    seventhTradeHubConsumeFail($validation['error'], $message);
}

$payload = $validation['payload'];
$payloadError = seventhTradeHubValidatedPayloadError($payload, $integration);
if ($payloadError !== null) {
    seventhTradeHubConsumeFail($payloadError, 'This Auto Login link is not allowed for this website.');
}

$resolved = seventhTradeHubResolveLocalAdmin((string) $payload['identity']['email']);
if (!$resolved['ok']) {
    $message = $resolved['error'] === 'super_admin_not_allowed'
        ? 'This account must sign in with its password.'
        : 'No admin account on this website matches your 7th Trade Hub email.';
    seventhTradeHubConsumeFail($resolved['error'], $message);
}
$admin = $resolved['admin'];

global $isHttps;
if (function_exists('clearStaleSessionCookies')) {
    clearStaleSessionCookies(!empty($isHttps));
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
}
$_SESSION['admin_logged_in'] = true;
$_SESSION['admin_user_id'] = (int) $admin['id'];
$_SESSION['admin_username'] = $admin['username'];
$_SESSION['admin_is_super'] = false;
if (function_exists('writeSessionCookie')) {
    writeSessionCookie(!empty($isHttps));
}

seventhTradeHubRun('UPDATE admin_users SET last_login = NOW() WHERE id = ?', [(int) $admin['id']]);
seventhTradeHubLog('hub_to_site', 'auto_login', true, 302, 'Auto Login for admin #' . (int) $admin['id']);

// Hub opened this page from another site, so a SameSite=Strict session cookie would not be
// sent on a plain redirect. Continue with a same-site navigation instead.
http_response_code(200);
seventhTradeHubSendNoStoreHeaders('text/html; charset=UTF-8');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="robots" content="noindex">';
echo '<meta http-equiv="refresh" content="0;url=/admin/dashboard.php"><title>Signing in…</title></head>';
echo '<body style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;padding:24px;">';
echo '<p>Signing you in… <a href="/admin/dashboard.php">Continue to the dashboard</a></p>';
echo '<script>window.location.replace("/admin/dashboard.php");</script>';
echo '</body></html>';
exit;
