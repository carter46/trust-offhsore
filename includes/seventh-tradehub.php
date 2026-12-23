<?php
/**
 * 7th Trade Hub integration (Protocol v1) for an owned website.
 *
 * - Hub → site: signed health check and subscription sync (shutdown / expiry).
 * - Site → Hub: subscription poll, Auto Login token validation, admin credential sync.
 *
 * Shutdown rule: the site goes offline only when Hub explicitly sent expired, suspended,
 * cancelled or inactive, or when the expiry date Hub last sent has passed. Hub being
 * unreachable, slow, erroring or sending anything else never takes the site offline.
 */

if (defined('SEVENTH_TRADEHUB_LOADED')) {
    return;
}
define('SEVENTH_TRADEHUB_LOADED', true);

const SEVENTH_TRADEHUB_PROTOCOL = '7th-tradehub';
const SEVENTH_TRADEHUB_VERSION = 1;
const SEVENTH_TRADEHUB_CONTEXT_OWNED = 'owned_tool';
const SEVENTH_TRADEHUB_DEFAULT_HUB_URL = 'https://7th-tradehub.online';
const SEVENTH_TRADEHUB_SCHEMA_VERSION = '1';
const SEVENTH_TRADEHUB_RECONCILE_INTERVAL = 900;
// Only these Hub statuses take the site offline. Anything else Hub might send
// (pending_setup, an unknown or empty value) is ignored so a Hub glitch never shuts the site.
const SEVENTH_TRADEHUB_OFFLINE_STATUSES = ['expired', 'suspended', 'cancelled', 'inactive'];

/* -------------------------------------------------------------------------
 * Database helpers (mysqli, global $conn)
 * ---------------------------------------------------------------------- */

function seventhTradeHubDb(): ?mysqli
{
    global $conn;
    return ($conn instanceof mysqli) ? $conn : null;
}

/**
 * @return mysqli_stmt|false
 */
function seventhTradeHubStmt(string $sql, array $params = [])
{
    $db = seventhTradeHubDb();
    if (!$db) {
        return false;
    }
    // Older config.php files leave mysqli in exception mode; treat a throw like a false return.
    try {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            error_log('seventhTradeHub prepare failed: ' . $db->error);
            return false;
        }
        if ($params) {
            $types = '';
            foreach ($params as $param) {
                $types .= is_int($param) ? 'i' : (is_float($param) ? 'd' : 's');
            }
            $stmt->bind_param($types, ...$params);
        }
        if (!$stmt->execute()) {
            error_log('seventhTradeHub execute failed: ' . $stmt->error);
            $stmt->close();
            return false;
        }
        return $stmt;
    } catch (Throwable $e) {
        error_log('seventhTradeHub query failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * @return mysqli_result|bool
 */
function seventhTradeHubQuery(mysqli $db, string $sql)
{
    try {
        return $db->query($sql);
    } catch (Throwable $e) {
        error_log('seventhTradeHub query failed: ' . $e->getMessage());
        return false;
    }
}

function seventhTradeHubRun(string $sql, array $params = []): bool
{
    $stmt = seventhTradeHubStmt($sql, $params);
    if (!$stmt) {
        return false;
    }
    $stmt->close();
    return true;
}

function seventhTradeHubFetchOne(string $sql, array $params = []): ?array
{
    $stmt = seventhTradeHubStmt($sql, $params);
    if (!$stmt) {
        return null;
    }
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

function seventhTradeHubFetchAll(string $sql, array $params = []): array
{
    $stmt = seventhTradeHubStmt($sql, $params);
    if (!$stmt) {
        return [];
    }
    $result = $stmt->get_result();
    $rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function seventhTradeHubNowUtc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function seventhTradeHubTableExists(mysqli $db, string $table): bool
{
    $safe = $db->real_escape_string($table);
    $result = seventhTradeHubQuery($db, "SHOW TABLES LIKE '{$safe}'");
    $exists = $result && $result->num_rows > 0;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    return $exists;
}

function seventhTradeHubColumnExists(mysqli $db, string $table, string $column): bool
{
    $safeTable = str_replace('`', '', $table);
    $safeColumn = $db->real_escape_string($column);
    $result = seventhTradeHubQuery($db, "SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeColumn}'");
    $exists = $result && $result->num_rows > 0;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    return $exists;
}

/**
 * Creates the Hub tables and the admin_users.is_super_admin column (idempotent).
 * When no super admin exists yet, the oldest admin (lowest id) is promoted.
 */
function seventhTradeHubEnsureSchema(?mysqli $db = null, bool $force = false): bool
{
    static $done = false;
    if ($done && !$force) {
        return true;
    }
    $db = $db ?: seventhTradeHubDb();
    if (!$db) {
        return false;
    }
    if (!$force && function_exists('getSetting') && getSetting('seventh_tradehub_schema_version', '') === SEVENTH_TRADEHUB_SCHEMA_VERSION) {
        $done = true;
        return true;
    }

    $statements = [
        "CREATE TABLE IF NOT EXISTS seventh_tradehub_integrations (
            context VARCHAR(32) NOT NULL PRIMARY KEY,
            integration_id VARCHAR(64) NULL,
            client_id VARCHAR(128) NULL,
            client_secret_enc TEXT NULL,
            webhook_secret_enc TEXT NULL,
            expected_admin_email VARCHAR(255) NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NULL,
            updated_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS seventh_tradehub_subscriptions (
            integration_id VARCHAR(64) NOT NULL PRIMARY KEY,
            tool_id INT NULL,
            public_id VARCHAR(64) NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'pending_setup',
            expires_at DATETIME NULL,
            updated_at DATETIME NULL,
            last_sync_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS seventh_tradehub_nonces (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            integration_id VARCHAR(64) NOT NULL,
            nonce VARCHAR(128) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_sth_nonce (integration_id, nonce),
            KEY idx_sth_nonce_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS seventh_tradehub_credential_sync_outbox (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            integration_id VARCHAR(64) NOT NULL,
            event_id VARCHAR(64) NOT NULL,
            email VARCHAR(255) NULL,
            password_enc TEXT NULL,
            attempts INT NOT NULL DEFAULT 0,
            next_attempt_at DATETIME NOT NULL,
            last_error VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uniq_sth_outbox_event (event_id),
            KEY idx_sth_outbox_next (next_attempt_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS seventh_tradehub_connection_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            direction VARCHAR(16) NOT NULL,
            action VARCHAR(64) NOT NULL,
            ok TINYINT(1) NOT NULL DEFAULT 0,
            http_status INT NULL,
            message VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            KEY idx_sth_logs_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($statements as $sql) {
        if (!seventhTradeHubQuery($db, $sql)) {
            error_log('seventhTradeHubEnsureSchema: ' . $db->error);
            return false;
        }
    }

    $now = seventhTradeHubNowUtc();
    seventhTradeHubRun(
        'INSERT IGNORE INTO seventh_tradehub_integrations (context, enabled, created_at, updated_at) VALUES (?, 0, ?, ?)',
        [SEVENTH_TRADEHUB_CONTEXT_OWNED, $now, $now]
    );

    if (seventhTradeHubTableExists($db, 'admin_users')) {
        if (!seventhTradeHubColumnExists($db, 'admin_users', 'is_super_admin')) {
            seventhTradeHubQuery($db, 'ALTER TABLE admin_users ADD COLUMN is_super_admin TINYINT(1) NOT NULL DEFAULT 0');
            // A parallel request may have added it first; only fail if it is still missing.
            if (!seventhTradeHubColumnExists($db, 'admin_users', 'is_super_admin')) {
                error_log('seventhTradeHubEnsureSchema: could not add admin_users.is_super_admin');
                return false;
            }
        }
        seventhTradeHubEnsureOneSuperAdmin($db);
    }

    if (seventhTradeHubTableExists($db, 'settings')) {
        seventhTradeHubQuery($db, "INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('seventh_tradehub_hub_url', '" . $db->real_escape_string(SEVENTH_TRADEHUB_DEFAULT_HUB_URL) . "')");
        if (function_exists('updateSetting')) {
            try {
                updateSetting('seventh_tradehub_schema_version', SEVENTH_TRADEHUB_SCHEMA_VERSION);
            } catch (Throwable $e) {
                error_log('seventhTradeHubEnsureSchema: ' . $e->getMessage());
            }
        }
    }
    $done = true;
    return true;
}

function seventhTradeHubEnsureOneSuperAdmin(mysqli $db): void
{
    $result = seventhTradeHubQuery($db, 'SELECT COUNT(*) AS total FROM admin_users WHERE is_super_admin = 1');
    $row = $result instanceof mysqli_result ? $result->fetch_assoc() : null;
    if ($result instanceof mysqli_result) {
        $result->free();
    }
    if ($row && (int) $row['total'] === 0) {
        seventhTradeHubQuery($db, 'UPDATE admin_users SET is_super_admin = 1 ORDER BY id ASC LIMIT 1');
    }
}

/* -------------------------------------------------------------------------
 * Secrets at rest
 * ---------------------------------------------------------------------- */

function seventhTradeHubEncryptionKey(): string
{
    if (defined('SEVENTH_TRADEHUB_SECRET_KEY') && SEVENTH_TRADEHUB_SECRET_KEY !== '') {
        return hash('sha256', 'sth-key|' . SEVENTH_TRADEHUB_SECRET_KEY, true);
    }
    $material = (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . (defined('DB_USER') ? DB_USER : '');
    return hash('sha256', 'sth-key|' . $material, true);
}

function seventhTradeHubSealSecret(string $plain): string
{
    if ($plain === '') {
        return '';
    }
    if (!function_exists('openssl_encrypt')) {
        return 'sth0:' . base64_encode($plain);
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', seventhTradeHubEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        return 'sth0:' . base64_encode($plain);
    }
    return 'sth1:' . base64_encode($iv . $tag . $cipher);
}

function seventhTradeHubOpenSecret(?string $sealed): string
{
    $sealed = (string) $sealed;
    if ($sealed === '') {
        return '';
    }
    if (strncmp($sealed, 'sth0:', 5) === 0) {
        $plain = base64_decode(substr($sealed, 5), true);
        return $plain === false ? '' : $plain;
    }
    if (strncmp($sealed, 'sth1:', 5) !== 0 || !function_exists('openssl_decrypt')) {
        return '';
    }
    $raw = base64_decode(substr($sealed, 5), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', seventhTradeHubEncryptionKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

/* -------------------------------------------------------------------------
 * Integration settings
 * ---------------------------------------------------------------------- */

function seventhTradeHubHubUrl(): string
{
    $url = function_exists('getSetting') ? trim((string) getSetting('seventh_tradehub_hub_url', '')) : '';
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        $url = SEVENTH_TRADEHUB_DEFAULT_HUB_URL;
    }
    return rtrim($url, '/');
}

/**
 * Owned integration row with decrypted secrets (client_secret, webhook_secret).
 */
function seventhTradeHubGetIntegration(): ?array
{
    static $cache = null;
    static $loaded = false;
    if ($loaded) {
        return $cache;
    }
    if (!seventhTradeHubEnsureSchema()) {
        return null;
    }
    $row = seventhTradeHubFetchOne('SELECT * FROM seventh_tradehub_integrations WHERE context = ?', [SEVENTH_TRADEHUB_CONTEXT_OWNED]);
    if ($row) {
        $row['client_secret'] = seventhTradeHubOpenSecret($row['client_secret_enc'] ?? '');
        $row['webhook_secret'] = seventhTradeHubOpenSecret($row['webhook_secret_enc'] ?? '');
    }
    $cache = $row;
    $loaded = true;
    return $cache;
}

function seventhTradeHubIntegrationIsOperational(?array $row): bool
{
    return $row
        && !empty($row['enabled'])
        && trim((string) ($row['integration_id'] ?? '')) !== ''
        && trim((string) ($row['client_id'] ?? '')) !== ''
        && (string) ($row['client_secret'] ?? '') !== '';
}

/**
 * Saves the integration card. Empty secret fields keep the stored value.
 */
function seventhTradeHubSaveIntegration(array $input): bool
{
    if (!seventhTradeHubEnsureSchema()) {
        return false;
    }
    $current = seventhTradeHubFetchOne('SELECT * FROM seventh_tradehub_integrations WHERE context = ?', [SEVENTH_TRADEHUB_CONTEXT_OWNED]) ?: [];

    $integrationId = trim((string) ($input['integration_id'] ?? ''));
    $clientId = trim((string) ($input['client_id'] ?? ''));
    $email = strtolower(trim((string) ($input['expected_admin_email'] ?? '')));
    $enabled = !empty($input['enabled']) ? 1 : 0;

    $clientSecretEnc = (string) ($current['client_secret_enc'] ?? '');
    $clientSecret = trim((string) ($input['client_secret'] ?? ''));
    if ($clientSecret !== '') {
        $clientSecretEnc = seventhTradeHubSealSecret($clientSecret);
    }
    $webhookSecretEnc = (string) ($current['webhook_secret_enc'] ?? '');
    $webhookSecret = trim((string) ($input['webhook_secret'] ?? ''));
    if ($webhookSecret !== '') {
        $webhookSecretEnc = seventhTradeHubSealSecret($webhookSecret);
    }

    $now = seventhTradeHubNowUtc();
    $ok = seventhTradeHubRun(
        'INSERT INTO seventh_tradehub_integrations
            (context, integration_id, client_id, client_secret_enc, webhook_secret_enc, expected_admin_email, enabled, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            integration_id = VALUES(integration_id),
            client_id = VALUES(client_id),
            client_secret_enc = VALUES(client_secret_enc),
            webhook_secret_enc = VALUES(webhook_secret_enc),
            expected_admin_email = VALUES(expected_admin_email),
            enabled = VALUES(enabled),
            updated_at = VALUES(updated_at)',
        [
            SEVENTH_TRADEHUB_CONTEXT_OWNED,
            $integrationId !== '' ? $integrationId : null,
            $clientId !== '' ? $clientId : null,
            $clientSecretEnc !== '' ? $clientSecretEnc : null,
            $webhookSecretEnc !== '' ? $webhookSecretEnc : null,
            $email !== '' ? $email : null,
            $enabled,
            $now,
            $now,
        ]
    );

    $hubUrl = trim((string) ($input['hub_url'] ?? ''));
    if ($hubUrl !== '' && preg_match('#^https?://#i', $hubUrl) && function_exists('updateSetting')) {
        updateSetting('seventh_tradehub_hub_url', rtrim($hubUrl, '/'));
    }

    return $ok;
}

/* -------------------------------------------------------------------------
 * Protocol v1 signing
 * ---------------------------------------------------------------------- */

function seventhTradeHubIsList(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

function seventhTradeHubCanonicalize($value): string
{
    if (is_array($value)) {
        if (seventhTradeHubIsList($value)) {
            return '[' . implode(',', array_map('seventhTradeHubCanonicalize', $value)) . ']';
        }
        ksort($value);
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = seventhTradeHubCanonicalize((string) $key) . ':' . seventhTradeHubCanonicalize($item);
        }
        return '{' . implode(',', $parts) . '}';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if ($value === null) {
        return 'null';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    if (!is_string($value)) {
        throw new InvalidArgumentException('Unsupported payload type for Protocol v1 canonicalization.');
    }
    return '"' . addcslashes($value, "\\\"\n\r\t") . '"';
}

function seventhTradeHubComputeSignature(array $payload, string $secret): string
{
    unset($payload['signature']);
    ksort($payload);
    return hash_hmac('sha256', seventhTradeHubCanonicalize($payload), $secret);
}

function seventhTradeHubSignPayload(array $payload, string $secret): array
{
    $payload['protocol'] = SEVENTH_TRADEHUB_PROTOCOL;
    $payload['version'] = SEVENTH_TRADEHUB_VERSION;
    unset($payload['signature']);
    $payload['signature'] = seventhTradeHubComputeSignature($payload, $secret);
    return $payload;
}

function seventhTradeHubVerifyPayload(array $payload, string $secret): bool
{
    $signature = $payload['signature'] ?? null;
    if (!is_string($signature) || $signature === '' || $secret === '') {
        return false;
    }
    if (($payload['protocol'] ?? null) !== SEVENTH_TRADEHUB_PROTOCOL) {
        return false;
    }
    if ((int) ($payload['version'] ?? 0) !== SEVENTH_TRADEHUB_VERSION) {
        return false;
    }
    try {
        $expected = seventhTradeHubComputeSignature($payload, $secret);
    } catch (InvalidArgumentException $e) {
        return false;
    }
    return hash_equals($expected, $signature);
}

function seventhTradeHubParseUtcTimestamp(string $value): ?DateTimeImmutable
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    try {
        // Bare "Y-m-d H:i:s" values from our own tables are stored in UTC.
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        return null;
    }
}

function seventhTradeHubAssertionExpired(array $payload): bool
{
    $expires = seventhTradeHubParseUtcTimestamp((string) ($payload['expires_at'] ?? ''));
    if (!$expires) {
        return true;
    }
    return $expires < new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function seventhTradeHubHeader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if (function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $header => $value) {
            if (strcasecmp((string) $header, $name) === 0) {
                return trim((string) $value);
            }
        }
    }
    return '';
}

/* -------------------------------------------------------------------------
 * Connection log
 * ---------------------------------------------------------------------- */

function seventhTradeHubLog(string $direction, string $action, bool $ok, ?int $httpStatus, string $message): void
{
    try {
        if (!seventhTradeHubEnsureSchema()) {
            return;
        }
        $message = function_exists('mb_substr') ? mb_substr($message, 0, 480) : substr($message, 0, 480);
        seventhTradeHubRun(
            'INSERT INTO seventh_tradehub_connection_logs (direction, action, ok, http_status, message, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$direction, $action, $ok ? 1 : 0, $httpStatus, $message, seventhTradeHubNowUtc()]
        );
        if (random_int(1, 20) === 1) {
            $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
            seventhTradeHubRun('DELETE FROM seventh_tradehub_connection_logs WHERE created_at < ?', [$cutoff]);
        }
    } catch (Throwable $e) {
        error_log('seventhTradeHubLog: ' . $e->getMessage());
    }
}

function seventhTradeHubRecentLogs(int $limit = 20): array
{
    if (!seventhTradeHubEnsureSchema()) {
        return [];
    }
    return seventhTradeHubFetchAll('SELECT * FROM seventh_tradehub_connection_logs ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
}

/* -------------------------------------------------------------------------
 * Inbound requests (Hub → site)
 * ---------------------------------------------------------------------- */

function seventhTradeHubJson(int $status, array $body): void
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

function seventhTradeHubHubError(string $action, string $error, int $status, string $message): void
{
    seventhTradeHubLog('hub_to_site', $action, false, $status, $error . ': ' . $message);
    seventhTradeHubJson($status, ['ok' => false, 'error' => $error, 'message' => $message]);
}

function seventhTradeHubReadJsonBody(string $action): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        seventhTradeHubJson(405, ['ok' => false, 'error' => 'method_not_allowed', 'message' => 'Use POST.']);
    }
    $raw = file_get_contents('php://input');
    $payload = json_decode((string) $raw, true);
    if (!is_array($payload)) {
        seventhTradeHubHubError($action, 'invalid_json', 400, 'Request body must be JSON.');
    }
    return $payload;
}

/**
 * Verifies a signed Hub request. Exits with a JSON error when anything is off.
 */
function seventhTradeHubVerifyInboundRequest(array $payload, string $action): array
{
    $integration = seventhTradeHubGetIntegration();
    if (!seventhTradeHubIntegrationIsOperational($integration)) {
        seventhTradeHubHubError($action, 'integration_disabled', 401, 'Integration disabled or credentials incomplete on this site.');
    }

    $rowIntegrationId = trim((string) $integration['integration_id']);
    $payloadIntegrationId = trim((string) ($payload['integration_id'] ?? ''));
    if ($payloadIntegrationId === '' || !hash_equals($rowIntegrationId, $payloadIntegrationId)) {
        seventhTradeHubHubError($action, 'unknown_integration', 404, 'Payload integration_id does not match this site.');
    }

    $headerIntegrationId = seventhTradeHubHeader('X-7TH-Integration-Id');
    if ($headerIntegrationId === '' || !hash_equals($rowIntegrationId, $headerIntegrationId)) {
        seventhTradeHubHubError($action, 'integration_id_mismatch', 401, 'X-7TH-Integration-Id header mismatch.');
    }

    $headerClientId = seventhTradeHubHeader('X-7TH-Client-Id');
    if ($headerClientId === '' || !hash_equals(trim((string) $integration['client_id']), $headerClientId)) {
        seventhTradeHubHubError($action, 'client_id_mismatch', 401, 'X-7TH-Client-Id header mismatch.');
    }

    if (trim((string) ($payload['context'] ?? '')) !== SEVENTH_TRADEHUB_CONTEXT_OWNED) {
        seventhTradeHubHubError($action, 'context_mismatch', 401, 'Only owned_tool context is supported.');
    }

    if (seventhTradeHubAssertionExpired($payload)) {
        seventhTradeHubHubError($action, 'expired_assertion', 401, 'Assertion expired.');
    }

    if (!seventhTradeHubVerifyPayload($payload, (string) $integration['client_secret'])) {
        seventhTradeHubHubError($action, 'invalid_signature', 401, 'Invalid HMAC signature (Client Secret mismatch).');
    }

    if (!seventhTradeHubRecordNonce($rowIntegrationId, $payload)) {
        seventhTradeHubHubError($action, 'replayed_nonce', 401, 'Nonce already used.');
    }

    return $integration;
}

function seventhTradeHubRecordNonce(string $integrationId, array $payload): bool
{
    $nonce = trim((string) ($payload['nonce'] ?? ''));
    if ($nonce === '') {
        $nonce = trim((string) ($payload['request_id'] ?? ''));
    }
    if ($nonce === '') {
        return false;
    }
    $nonce = substr($nonce, 0, 128);
    if (seventhTradeHubFetchOne('SELECT id FROM seventh_tradehub_nonces WHERE integration_id = ? AND nonce = ?', [$integrationId, $nonce])) {
        return false;
    }
    seventhTradeHubRun(
        'INSERT IGNORE INTO seventh_tradehub_nonces (integration_id, nonce, created_at) VALUES (?, ?, ?)',
        [$integrationId, $nonce, seventhTradeHubNowUtc()]
    );
    if (random_int(1, 20) === 1) {
        seventhTradeHubRun('DELETE FROM seventh_tradehub_nonces WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
    }
    return true;
}

function seventhTradeHubCapabilities(): array
{
    return ['health', 'subscription_sync', 'shutdown_on_expiry', 'owned_admin_login', 'admin_credential_sync'];
}

/* -------------------------------------------------------------------------
 * Subscription state
 * ---------------------------------------------------------------------- */

function seventhTradeHubNormalizeSubscriptionStatus(?string $status): string
{
    $status = strtolower(trim((string) $status));
    $status = str_replace(['-', ' '], '_', $status);
    if ($status === 'canceled') {
        $status = 'cancelled';
    }
    return $status;
}

function seventhTradeHubGetSubscription(string $integrationId): ?array
{
    if ($integrationId === '' || !seventhTradeHubEnsureSchema()) {
        return null;
    }
    return seventhTradeHubFetchOne('SELECT * FROM seventh_tradehub_subscriptions WHERE integration_id = ?', [$integrationId]);
}

function seventhTradeHubIsKnownStatus(string $status): bool
{
    return $status === 'active' || in_array($status, SEVENTH_TRADEHUB_OFFLINE_STATUSES, true);
}

function seventhTradeHubSubscriptionIsOffline(array $subscription): bool
{
    $status = seventhTradeHubNormalizeSubscriptionStatus($subscription['status'] ?? '');
    if (in_array($status, SEVENTH_TRADEHUB_OFFLINE_STATUSES, true)) {
        return true;
    }
    if ($status !== 'active') {
        return false;
    }
    $expires = seventhTradeHubParseUtcTimestamp((string) ($subscription['expires_at'] ?? ''));
    return $expires !== null && $expires < new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

/*
 * Shutdown latch: a backup record of "Hub told us to go offline", used only when that
 * offline status could not be written to the subscriptions table. It holds the Unix time
 * it was set; any later successful sync from Hub overrides it.
 */
function seventhTradeHubLatchPath(): string
{
    return dirname(__DIR__) . '/logs/seventh-tradehub-owned-shutdown.flag';
}

function seventhTradeHubSetShutdownLatch(bool $on): void
{
    $path = seventhTradeHubLatchPath();
    if ($on) {
        if (is_dir(dirname($path))) {
            @file_put_contents($path, (string) time());
        }
    } elseif (is_file($path)) {
        @unlink($path);
    }
    if (function_exists('updateSetting')) {
        try {
            updateSetting('seventh_tradehub_shutdown_latch', $on ? (string) time() : '0');
        } catch (Throwable $e) {
            error_log('seventhTradeHubSetShutdownLatch: ' . $e->getMessage());
        }
    }
}

/**
 * Unix time the latch was set, or null when it is off.
 */
function seventhTradeHubShutdownLatchTime(): ?int
{
    $times = [];
    $path = seventhTradeHubLatchPath();
    if (is_file($path)) {
        $raw = trim((string) @file_get_contents($path));
        $times[] = ctype_digit($raw) ? (int) $raw : (int) @filemtime($path);
    }
    if (function_exists('getSetting')) {
        $raw = trim((string) getSetting('seventh_tradehub_shutdown_latch', '0'));
        if (ctype_digit($raw) && (int) $raw > 0) {
            $times[] = (int) $raw;
        }
    }
    return $times ? max($times) : null;
}

function seventhTradeHubShutdownLatchOn(): bool
{
    return seventhTradeHubShutdownLatchTime() !== null;
}

/**
 * Stores a Hub subscription snapshot. Offline always applies; an "active" snapshot
 * only reopens the site when its updated_at is strictly newer than the stored one.
 */
function seventhTradeHubApplySubscription(string $integrationId, array $subscription): array
{
    $integrationId = trim($integrationId);
    if ($integrationId === '' || !seventhTradeHubEnsureSchema()) {
        return ['applied' => false, 'shutdown_active' => false, 'reason' => 'not_ready'];
    }

    $status = seventhTradeHubNormalizeSubscriptionStatus((string) ($subscription['status'] ?? ''));
    if (!seventhTradeHubIsKnownStatus($status)) {
        error_log('seventhTradeHubApplySubscription: ignored status "' . $status . '" for ' . $integrationId);
        return ['applied' => false, 'shutdown_active' => seventhTradeHubIsOwnedSiteShutdown(), 'reason' => 'ignored_status'];
    }
    $incomingExpires = trim((string) ($subscription['expires_at'] ?? ''));
    $incomingUpdated = trim((string) ($subscription['updated_at'] ?? ''));
    $incomingOffline = seventhTradeHubSubscriptionIsOffline(['status' => $status, 'expires_at' => $incomingExpires]);

    $existing = seventhTradeHubGetSubscription($integrationId);
    if ($existing && !$incomingOffline) {
        $storedDt = seventhTradeHubParseUtcTimestamp((string) ($existing['updated_at'] ?? ''));
        $incomingDt = seventhTradeHubParseUtcTimestamp($incomingUpdated);
        if ($storedDt && $incomingDt && $incomingDt < $storedDt) {
            // Poll snapshots carry the tool's updated_at, which is older than the last push;
            // still record that Hub answered so the site does not keep re-polling.
            if (!seventhTradeHubSubscriptionIsOffline($existing)) {
                seventhTradeHubRun('UPDATE seventh_tradehub_subscriptions SET last_sync_at = ? WHERE integration_id = ?', [seventhTradeHubNowUtc(), $integrationId]);
            }
            return ['applied' => false, 'shutdown_active' => seventhTradeHubIsOwnedSiteShutdown(), 'reason' => 'stale_updated_at'];
        }
        if (seventhTradeHubSubscriptionIsOffline($existing) && seventhTradeHubNormalizeSubscriptionStatus($existing['status'] ?? '') !== 'active') {
            if (!$storedDt || !$incomingDt || $incomingDt <= $storedDt) {
                return ['applied' => false, 'shutdown_active' => true, 'reason' => 'refuse_reopen_not_newer'];
            }
        }
    }

    $expiresDt = seventhTradeHubParseUtcTimestamp($incomingExpires);
    $updatedDt = seventhTradeHubParseUtcTimestamp($incomingUpdated);
    $expiresForDb = $expiresDt ? $expiresDt->format('Y-m-d H:i:s') : null;
    $updatedForDb = $updatedDt ? $updatedDt->format('Y-m-d H:i:s') : null;
    // Keep Hub's own timestamp: comparing it with this server's clock would let clock
    // skew refuse a genuine re-enable from Hub and leave the site stuck offline.
    if ($updatedForDb === null) {
        $updatedForDb = seventhTradeHubNowUtc();
    }

    $toolId = isset($subscription['tool_id']) && $subscription['tool_id'] !== null ? (int) $subscription['tool_id'] : null;
    $publicId = trim((string) ($subscription['public_id'] ?? ''));

    $ok = seventhTradeHubRun(
        'INSERT INTO seventh_tradehub_subscriptions (integration_id, tool_id, public_id, status, expires_at, updated_at, last_sync_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            tool_id = VALUES(tool_id),
            public_id = VALUES(public_id),
            status = VALUES(status),
            expires_at = VALUES(expires_at),
            updated_at = VALUES(updated_at),
            last_sync_at = VALUES(last_sync_at)',
        [$integrationId, $toolId, $publicId !== '' ? $publicId : null, $status, $expiresForDb, $updatedForDb, seventhTradeHubNowUtc()]
    );

    if (!$ok) {
        if ($incomingOffline) {
            seventhTradeHubSetShutdownLatch(true);
        }
        return ['applied' => false, 'shutdown_active' => seventhTradeHubIsOwnedSiteShutdown(), 'reason' => 'db_write_failed'];
    }

    seventhTradeHubSetShutdownLatch($incomingOffline);
    return ['applied' => true, 'shutdown_active' => $incomingOffline, 'reason' => $incomingOffline ? 'ok_offline' : 'ok'];
}

/**
 * True when the site must be offline. Fails open when the integration is not set up
 * or Hub has never sent a snapshot; never depends on Hub being reachable.
 */
function seventhTradeHubIsOwnedSiteShutdown(): bool
{
    $integration = seventhTradeHubGetIntegration();
    if (!seventhTradeHubIntegrationIsOperational($integration)) {
        return false;
    }
    $subscription = seventhTradeHubGetSubscription(trim((string) $integration['integration_id']));
    if ($subscription !== null && seventhTradeHubSubscriptionIsOffline($subscription)) {
        return true;
    }
    $latchAt = seventhTradeHubShutdownLatchTime();
    if ($latchAt === null) {
        return false;
    }
    if ($subscription !== null) {
        $lastSync = seventhTradeHubParseUtcTimestamp((string) ($subscription['last_sync_at'] ?? ''));
        if ($lastSync && $lastSync->getTimestamp() >= $latchAt) {
            seventhTradeHubSetShutdownLatch(false);
            return false;
        }
    }
    return true;
}

/**
 * Status shown on the admin offline page.
 */
function seventhTradeHubOwnedSubscriptionStatus(): string
{
    $integration = seventhTradeHubGetIntegration();
    $subscription = $integration ? seventhTradeHubGetSubscription(trim((string) ($integration['integration_id'] ?? ''))) : null;
    if (!$subscription) {
        return seventhTradeHubShutdownLatchOn() ? 'expired' : '';
    }
    $status = seventhTradeHubNormalizeSubscriptionStatus($subscription['status'] ?? '');
    if ($status === 'active' && seventhTradeHubSubscriptionIsOffline($subscription)) {
        return 'expired';
    }
    return $status;
}

/* -------------------------------------------------------------------------
 * Outbound requests (site → Hub)
 * ---------------------------------------------------------------------- */

/**
 * @return array{http_code: int, body: string, error: string}
 */
function seventhTradeHubHttp(string $method, string $url, array $headers, ?string $body, int $timeout): array
{
    if (!function_exists('curl_init')) {
        return ['http_code' => 0, 'body' => '', 'error' => 'curl_missing'];
    }
    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = (string) $body;
    }
    curl_setopt_array($ch, $options);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    return ['http_code' => $code, 'body' => is_string($raw) ? $raw : '', 'error' => (string) $error];
}

/**
 * Fetches the subscription snapshot from Hub. Null when Hub is unreachable or refuses.
 */
function seventhTradeHubPollSubscription(?array $integration = null, int $timeout = 8): ?array
{
    $integration = $integration ?: seventhTradeHubGetIntegration();
    if (!seventhTradeHubIntegrationIsOperational($integration)) {
        return null;
    }
    $integrationId = trim((string) $integration['integration_id']);
    $url = seventhTradeHubHubUrl() . '/api/site-integrations/v1/subscription?integration_id=' . rawurlencode($integrationId);
    $response = seventhTradeHubHttp('GET', $url, [
        'Accept: application/json',
        'X-7TH-Integration-Id: ' . $integrationId,
        'X-7TH-Client-Id: ' . trim((string) $integration['client_id']),
        'X-7TH-Client-Secret: ' . (string) $integration['client_secret'],
    ], null, $timeout);

    $decoded = json_decode($response['body'], true);
    $isHubSnapshot = is_array($decoded)
        && ($decoded['protocol'] ?? null) === SEVENTH_TRADEHUB_PROTOCOL
        && isset($decoded['status']) && is_string($decoded['status']);
    if ($response['http_code'] !== 200 || !$isHubSnapshot) {
        $detail = $response['error'] !== '' ? 'network error' : 'HTTP ' . $response['http_code'] . ($response['http_code'] === 200 ? ' (not a Hub subscription reply)' : '');
        seventhTradeHubLog('site_to_hub', 'subscription_poll', false, $response['http_code'] ?: null, 'Subscription poll failed: ' . $detail);
        return null;
    }
    return $decoded;
}

/**
 * Polls Hub and applies the snapshot. Hub failures leave the stored state untouched.
 */
function seventhTradeHubPullSubscription(int $timeout = 8): array
{
    $integration = seventhTradeHubGetIntegration();
    if (!seventhTradeHubIntegrationIsOperational($integration)) {
        return ['ok' => false, 'message' => 'Integration is disabled or incomplete.'];
    }
    $snapshot = seventhTradeHubPollSubscription($integration, $timeout);
    if ($snapshot === null) {
        return ['ok' => false, 'message' => 'Could not reach 7th Trade Hub. The site keeps its current state.'];
    }
    $result = seventhTradeHubApplySubscription(trim((string) $integration['integration_id']), $snapshot);
    $status = seventhTradeHubNormalizeSubscriptionStatus((string) ($snapshot['status'] ?? ''));
    $message = 'Hub status: ' . ($status !== '' ? $status : 'unknown') . ($result['applied'] ? ' (applied)' : ' (not applied: ' . $result['reason'] . ')');
    seventhTradeHubLog('site_to_hub', 'subscription_poll', true, 200, $message);
    return ['ok' => true, 'message' => $message, 'result' => $result];
}

function seventhTradeHubReconcileStampPath(): string
{
    return dirname(__DIR__) . '/logs/seventh-tradehub-last-reconcile.stamp';
}

/**
 * Background safety net on page loads: at most once per 15 minutes, and only when the
 * stored state looks out of date. The Hub call runs after the page has been sent, so a
 * slow or unreachable Hub never delays visitors, and a failed call changes nothing.
 */
function seventhTradeHubMaybeReconcile(): void
{
    $integration = seventhTradeHubGetIntegration();
    if (!seventhTradeHubIntegrationIsOperational($integration)) {
        return;
    }
    $stampPath = seventhTradeHubReconcileStampPath();
    $last = is_file($stampPath) ? (int) @filemtime($stampPath) : 0;
    if (function_exists('getSetting')) {
        $last = max($last, (int) getSetting('seventh_tradehub_last_reconcile_at', '0'));
    }
    if ($last > 0 && (time() - $last) < SEVENTH_TRADEHUB_RECONCILE_INTERVAL) {
        return;
    }
    $subscription = seventhTradeHubGetSubscription(trim((string) $integration['integration_id']));
    $lastSync = $subscription ? seventhTradeHubParseUtcTimestamp((string) ($subscription['last_sync_at'] ?? '')) : null;
    $stale = !$subscription
        || !$lastSync
        || $lastSync->getTimestamp() < time() - 86400
        || seventhTradeHubSubscriptionIsOffline($subscription);
    if (!$stale) {
        return;
    }

    // Claim the slot before calling Hub so concurrent requests do not all poll.
    @touch($stampPath);
    if (function_exists('updateSetting')) {
        try {
            updateSetting('seventh_tradehub_last_reconcile_at', (string) time());
        } catch (Throwable $e) {
            error_log('seventhTradeHubMaybeReconcile: ' . $e->getMessage());
        }
    }

    register_shutdown_function(static function () {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            seventhTradeHubPullSubscription(5);
        } catch (Throwable $e) {
            error_log('seventhTradeHubMaybeReconcile: ' . $e->getMessage());
        }
    });
}

function seventhTradeHubSendWebhookPing(): array
{
    $integration = seventhTradeHubGetIntegration();
    if (!$integration || trim((string) ($integration['integration_id'] ?? '')) === '' || (string) ($integration['webhook_secret'] ?? '') === '') {
        return ['ok' => false, 'message' => 'Save the Integration ID and Webhook Secret first.'];
    }
    $integrationId = trim((string) $integration['integration_id']);
    $url = seventhTradeHubHubUrl() . '/webhooks/site-integrations/' . rawurlencode($integrationId);
    $body = json_encode(['event' => 'ping', 'integration_id' => $integrationId, 'sent_at' => gmdate('c')], JSON_UNESCAPED_SLASHES);
    $response = seventhTradeHubHttp('POST', $url, [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-7TH-Webhook-Secret: ' . (string) $integration['webhook_secret'],
        'X-7TH-Client-Id: ' . trim((string) ($integration['client_id'] ?? '')),
    ], $body, 10);
    $ok = $response['http_code'] >= 200 && $response['http_code'] < 300;
    $message = $ok ? 'Webhook ping accepted by Hub.' : 'Webhook ping failed: ' . ($response['error'] !== '' ? 'network error' : 'HTTP ' . $response['http_code']);
    seventhTradeHubLog('site_to_hub', 'webhook_ping', $ok, $response['http_code'] ?: null, $message);
    return ['ok' => $ok, 'message' => $message];
}

/* -------------------------------------------------------------------------
 * Shutdown pages and gate
 * ---------------------------------------------------------------------- */

function seventhTradeHubRequestPath(): string
{
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $path = is_string($path) && $path !== '' ? $path : '/';
    return '/' . ltrim(rawurldecode($path), '/');
}

function seventhTradeHubIsApiRequest(): bool
{
    $path = seventhTradeHubRequestPath();
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    return strncmp($path, '/api/', 5) === 0 || strncmp($script, '/api/', 5) === 0;
}

function seventhTradeHubSendNoStoreHeaders(string $contentType): void
{
    if (!headers_sent()) {
        header('Content-Type: ' . $contentType);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}

function seventhTradeHubRenderShutdownPage(): void
{
    http_response_code(403);
    seventhTradeHubSendNoStoreHeaders('text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex"><title>Session expired</title></head>';
    echo '<body style="margin:0;padding:0;background:#ffffff;min-height:100vh;display:flex;align-items:center;justify-content:center;">';
    echo '<p style="margin:0;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;font-size:18px;color:#cc0000;">Session expired</p>';
    echo '</body></html>';
    exit;
}

function seventhTradeHubRenderAdminOfflinePage(?string $status = null): void
{
    $status = seventhTradeHubNormalizeSubscriptionStatus($status ?: seventhTradeHubOwnedSubscriptionStatus());
    $hubUrl = seventhTradeHubHubUrl();

    $message = 'This website subscription is offline. Contact 7th Trade Hub support for help.';
    $ctaHref = $hubUrl . '/help';
    $ctaLabel = 'Open Help Center';
    switch ($status) {
        case 'expired':
            $message = 'Your website subscription has expired. Sign in to your 7th Trade Hub account to renew this website subscription.';
            $ctaHref = $hubUrl . '/login';
            $ctaLabel = 'Sign in to 7th Trade Hub';
            break;
        case 'cancelled':
            $message = 'This website subscription has been cancelled. Contact 7th Trade Hub support for help.';
            break;
        case 'suspended':
            $message = 'This website has been suspended. Contact 7th Trade Hub support for help.';
            break;
        case 'inactive':
            $message = 'This website is inactive. Contact 7th Trade Hub support for help.';
            break;
        case 'pending_setup':
            $message = 'This website subscription is not active yet. Sign in to your 7th Trade Hub account to finish setup.';
            $ctaHref = $hubUrl . '/login';
            $ctaLabel = 'Sign in to 7th Trade Hub';
            break;
    }

    http_response_code(200);
    seventhTradeHubSendNoStoreHeaders('text/html; charset=UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeHref = htmlspecialchars($ctaHref, ENT_QUOTES, 'UTF-8');
    $safeLabel = htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8');
    $safeStatus = htmlspecialchars($status !== '' ? $status : 'offline', ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex"><title>Website subscription</title></head>';
    echo '<body style="margin:0;padding:24px;background:#f8fafc;min-height:100vh;display:flex;align-items:center;justify-content:center;box-sizing:border-box;">';
    echo '<div style="max-width:560px;width:100%;background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:32px;box-shadow:0 10px 30px rgba(15,23,42,0.06);font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;text-align:center;">';
    echo '<p style="margin:0 0 8px;font-size:13px;font-weight:600;letter-spacing:0.04em;text-transform:uppercase;color:#64748b;">Admin · subscription ' . $safeStatus . '</p>';
    echo '<p style="margin:0 0 24px;font-size:18px;line-height:1.55;color:#0f172a;">' . $safeMessage . '</p>';
    echo '<a href="' . $safeHref . '" target="_blank" rel="noopener" style="display:inline-block;padding:12px 20px;background:#1e3a8a;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;">' . $safeLabel . '</a>';
    echo '<p style="margin:20px 0 0;font-size:13px;color:#64748b;">Hub Auto Login is blocked while offline. Super administrators can use <a href="/admin/login.php" style="color:#1e3a8a;">password login</a> on this site.</p>';
    if (function_exists('isAdminLoggedIn') && isAdminLoggedIn()) {
        echo '<p style="margin:12px 0 0;font-size:13px;"><a href="/admin/logout.php" style="color:#64748b;">Log out</a></p>';
    }
    echo '</div></body></html>';
    exit;
}

/**
 * Paths that always run: Hub protocol endpoints and the admin sign-in pages.
 */
function seventhTradeHubIsGateExemptPath(string $path): bool
{
    $path = strtolower(rtrim($path, '/'));
    $protocol = [
        '/api/7th-tradehub/v1/health',
        '/api/7th-tradehub/v1/health.php',
        '/api/7th-tradehub/v1/subscription/sync',
        '/api/7th-tradehub/v1/subscription/sync.php',
        '/api/mail-gateway-health.php',
    ];
    return in_array($path, $protocol, true);
}

function seventhTradeHubIsAuthPath(string $path): bool
{
    $path = strtolower(rtrim($path, '/'));
    return in_array($path, [
        '/admin',
        '/admin/index.php',
        '/admin/login.php',
        '/admin/logout.php',
        '/admin/reset-admin-password.php',
    ], true);
}

/**
 * Runs on every request (end of includes/functions.php).
 */
function seventhTradeHubMaybeEnforceShutdown(): void
{
    static $ran = false;
    if ($ran || PHP_SAPI === 'cli' || defined('SEVENTH_TRADEHUB_SKIP_SHUTDOWN_GATE') || defined('HEALTH_CHECK')) {
        return;
    }
    $ran = true;

    $path = seventhTradeHubRequestPath();
    if (seventhTradeHubIsGateExemptPath($path)) {
        return;
    }
    $authPath = seventhTradeHubIsAuthPath($path);

    if (!$authPath) {
        try {
            seventhTradeHubMaybeReconcile();
        } catch (Throwable $e) {
            error_log('seventhTradeHubMaybeReconcile: ' . $e->getMessage());
        }
    }

    try {
        if (!seventhTradeHubIsOwnedSiteShutdown()) {
            return;
        }
    } catch (Throwable $e) {
        // Could not decide (database problem): keep the site up.
        error_log('seventhTradeHubMaybeEnforceShutdown: ' . $e->getMessage());
        return;
    }

    if (!headers_sent()) {
        header('X-7TH-Site-Shutdown: 1');
    }
    if ($authPath) {
        return;
    }
    try {
        if (function_exists('isSuperAdmin') && isSuperAdmin()) {
            return;
        }
    } catch (Throwable $e) {
        error_log('seventhTradeHubMaybeEnforceShutdown: super admin check failed: ' . $e->getMessage());
    }
    if (seventhTradeHubIsApiRequest()) {
        seventhTradeHubJson(403, ['ok' => false, 'error' => 'site_shutdown', 'message' => 'This website is currently offline.']);
    }
    $isAdmin = function_exists('isAdminLoggedIn') && isAdminLoggedIn();
    if ($isAdmin || strncmp(strtolower($path), '/admin/', 7) === 0) {
        seventhTradeHubRenderAdminOfflinePage();
    }
    seventhTradeHubRenderShutdownPage();
}

/* -------------------------------------------------------------------------
 * Hub Auto Login
 * ---------------------------------------------------------------------- */

/**
 * Validates and consumes a one-time Hub launch token. Returns the Hub payload or an error code.
 *
 * @return array{ok: bool, error?: string, payload?: array}
 */
function seventhTradeHubValidateToken(string $token, array $integration): array
{
    $response = seventhTradeHubHttp('POST', seventhTradeHubHubUrl() . '/api/site-integrations/v1/demo/tokens/validate', [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-7TH-Integration-Id: ' . trim((string) $integration['integration_id']),
        'X-7TH-Client-Id: ' . trim((string) $integration['client_id']),
        'X-7TH-Client-Secret: ' . (string) $integration['client_secret'],
    ], json_encode(['token' => $token], JSON_UNESCAPED_SLASHES), 15);

    if ($response['http_code'] === 0) {
        return ['ok' => false, 'error' => 'hub_unreachable'];
    }
    $payload = json_decode($response['body'], true);
    if ($response['http_code'] !== 200 || !is_array($payload) || ($payload['valid'] ?? false) !== true) {
        return ['ok' => false, 'error' => $response['http_code'] === 401 ? 'client_credentials_rejected' : 'token_rejected'];
    }
    return ['ok' => true, 'payload' => $payload];
}

function seventhTradeHubValidatedPayloadError(array $payload, array $integration): ?string
{
    if (!hash_equals(trim((string) $integration['integration_id']), trim((string) ($payload['integration_id'] ?? '')))) {
        return 'integration_mismatch';
    }
    if (($payload['context'] ?? '') !== SEVENTH_TRADEHUB_CONTEXT_OWNED) {
        return 'context_mismatch';
    }
    if (($payload['role'] ?? '') !== 'admin') {
        return 'role_not_allowed';
    }
    if (seventhTradeHubAssertionExpired($payload)) {
        return 'expired_assertion';
    }
    $email = strtolower(trim((string) ($payload['identity']['email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'missing_email';
    }
    $expected = strtolower(trim((string) ($integration['expected_admin_email'] ?? '')));
    if ($expected !== '' && !hash_equals($expected, $email)) {
        return 'email_not_allowed';
    }
    return null;
}

/**
 * Regular (non-super) admin matching the Hub email.
 *
 * @return array{ok: bool, error?: string, admin?: array}
 */
function seventhTradeHubResolveLocalAdmin(string $email): array
{
    $admin = seventhTradeHubFetchOne('SELECT id, username, email, is_super_admin FROM admin_users WHERE LOWER(email) = ? LIMIT 1', [strtolower(trim($email))]);
    if (!$admin) {
        return ['ok' => false, 'error' => 'admin_not_found'];
    }
    if (!empty($admin['is_super_admin'])) {
        return ['ok' => false, 'error' => 'super_admin_not_allowed'];
    }
    return ['ok' => true, 'admin' => $admin];
}

/* -------------------------------------------------------------------------
 * Admin credential sync (site → Hub)
 * ---------------------------------------------------------------------- */

/**
 * @return array{ok: bool, http_code: int, retry: bool, message?: string}
 */
function seventhTradeHubPostCredentialSync(array $integration, string $email, string $password, string $eventId, bool $inlineRetry): array
{
    $integrationId = trim((string) $integration['integration_id']);
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $payload = [
        'integration_id' => $integrationId,
        'context' => SEVENTH_TRADEHUB_CONTEXT_OWNED,
        'role' => 'credential_sync',
        'event' => 'owned.admin_credentials.updated',
        'event_id' => substr($eventId, 0, 64),
        'request_id' => bin2hex(random_bytes(16)),
        'nonce' => bin2hex(random_bytes(12)),
        'issued_at' => $now->format(DateTimeInterface::ATOM),
        'expires_at' => $now->modify('+3 minutes')->format(DateTimeInterface::ATOM),
    ];
    if ($email !== '') {
        $payload['identity'] = ['email' => $email];
    }
    if ($password !== '') {
        $payload['credential'] = ['password' => $password];
    }
    $body = json_encode(seventhTradeHubSignPayload($payload, (string) $integration['client_secret']), JSON_UNESCAPED_SLASHES);
    $url = seventhTradeHubHubUrl() . '/webhooks/site-integrations/' . rawurlencode($integrationId);
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-7TH-Webhook-Secret: ' . (string) $integration['webhook_secret'],
        'X-7TH-Client-Id: ' . trim((string) $integration['client_id']),
    ];

    $attempts = $inlineRetry ? 3 : 1;
    $code = 0;
    for ($i = 0; $i < $attempts; $i++) {
        if ($i > 0) {
            usleep(250000 * $i);
        }
        $response = seventhTradeHubHttp('POST', $url, $headers, $body, 15);
        $code = $response['http_code'];
        if ($code >= 200 && $code < 300) {
            return ['ok' => true, 'http_code' => $code, 'retry' => false];
        }
        if ($code >= 400 && $code < 500 && $code !== 429) {
            return ['ok' => false, 'http_code' => $code, 'retry' => false, 'message' => 'hub_client_error'];
        }
    }
    return ['ok' => false, 'http_code' => $code, 'retry' => true, 'message' => 'hub_unreachable'];
}

function seventhTradeHubCredentialSyncReady(?array $integration): bool
{
    return seventhTradeHubIntegrationIsOperational($integration) && (string) ($integration['webhook_secret'] ?? '') !== '';
}

/**
 * Called after an admin changes their own email or password. Only the regular admin
 * linked to Hub (expected_admin_email, or the old email) is synced; super admins never are.
 * When Hub cannot be reached the update is queued for the cron job.
 */
function seventhTradeHubMaybeSyncOwnedAdminCredentials(int $adminId, string $emailBefore, string $emailAfter, string $newPassword): void
{
    try {
        $integration = seventhTradeHubGetIntegration();
        if (!seventhTradeHubCredentialSyncReady($integration)) {
            return;
        }
        $admin = seventhTradeHubFetchOne('SELECT id, email, is_super_admin FROM admin_users WHERE id = ?', [$adminId]);
        if (!$admin || !empty($admin['is_super_admin'])) {
            return;
        }
        $expected = strtolower(trim((string) ($integration['expected_admin_email'] ?? '')));
        $before = strtolower(trim($emailBefore));
        if ($before === '') {
            $before = strtolower(trim((string) ($admin['email'] ?? '')));
        }
        $after = strtolower(trim($emailAfter));
        if ($after === '') {
            $after = $before;
        }
        if ($expected !== '' && $expected !== $before && $expected !== $after) {
            return;
        }

        $emailChanged = $after !== '' && $after !== $before;
        $email = $emailChanged ? $after : '';
        if ($email === '' && $newPassword === '') {
            return;
        }

        if ($emailChanged && $expected !== '') {
            seventhTradeHubRun('UPDATE seventh_tradehub_integrations SET expected_admin_email = ?, updated_at = ? WHERE context = ?', [$after, seventhTradeHubNowUtc(), SEVENTH_TRADEHUB_CONTEXT_OWNED]);
        }

        $eventId = bin2hex(random_bytes(16));
        $result = seventhTradeHubPostCredentialSync($integration, $email, $newPassword, $eventId, true);
        if ($result['ok']) {
            seventhTradeHubLog('site_to_hub', 'credential_sync', true, $result['http_code'], 'Admin credentials synced to Hub.');
            return;
        }
        seventhTradeHubLog('site_to_hub', 'credential_sync', false, $result['http_code'] ?: null, 'Credential sync failed: ' . ($result['message'] ?? 'error'));
        if ($result['retry']) {
            seventhTradeHubCredentialSyncEnqueue(trim((string) $integration['integration_id']), $email, $newPassword, $eventId);
        }
    } catch (Throwable $e) {
        error_log('seventhTradeHubMaybeSyncOwnedAdminCredentials: ' . $e->getMessage());
    }
}

function seventhTradeHubCredentialSyncEnqueue(string $integrationId, string $email, string $password, string $eventId): void
{
    seventhTradeHubRun(
        'INSERT IGNORE INTO seventh_tradehub_credential_sync_outbox (integration_id, event_id, email, password_enc, attempts, next_attempt_at, created_at) VALUES (?, ?, ?, ?, 0, ?, ?)',
        [
            $integrationId,
            substr($eventId, 0, 64),
            $email !== '' ? $email : null,
            $password !== '' ? seventhTradeHubSealSecret($password) : null,
            gmdate('Y-m-d H:i:s', time() + 60),
            seventhTradeHubNowUtc(),
        ]
    );
}

/**
 * Retries queued credential updates (cron). Backoff doubles up to 60 minutes; rows
 * are dropped after 20 attempts or on a Hub 4xx.
 */
function seventhTradeHubDrainCredentialSyncOutbox(int $limit = 10): array
{
    $stats = ['sent' => 0, 'failed' => 0, 'dropped' => 0];
    $integration = seventhTradeHubGetIntegration();
    if (!seventhTradeHubCredentialSyncReady($integration)) {
        return $stats;
    }
    $integrationId = trim((string) $integration['integration_id']);
    $rows = seventhTradeHubFetchAll(
        'SELECT * FROM seventh_tradehub_credential_sync_outbox WHERE next_attempt_at <= ? ORDER BY id ASC LIMIT ' . max(1, min(50, $limit)),
        [seventhTradeHubNowUtc()]
    );
    foreach ($rows as $row) {
        $id = (int) $row['id'];
        if ($row['integration_id'] !== $integrationId) {
            seventhTradeHubRun('DELETE FROM seventh_tradehub_credential_sync_outbox WHERE id = ?', [$id]);
            $stats['dropped']++;
            continue;
        }
        $result = seventhTradeHubPostCredentialSync(
            $integration,
            (string) ($row['email'] ?? ''),
            seventhTradeHubOpenSecret($row['password_enc'] ?? ''),
            (string) $row['event_id'],
            false
        );
        $attempts = (int) $row['attempts'] + 1;
        if ($result['ok'] || !$result['retry'] || $attempts >= 20) {
            seventhTradeHubRun('DELETE FROM seventh_tradehub_credential_sync_outbox WHERE id = ?', [$id]);
            $stats[$result['ok'] ? 'sent' : 'dropped']++;
            seventhTradeHubLog('site_to_hub', 'credential_sync_retry', $result['ok'], $result['http_code'] ?: null, $result['ok'] ? 'Queued credential sync delivered.' : 'Queued credential sync dropped after failure.');
            continue;
        }
        $delayMinutes = min(60, 2 ** min(6, $attempts));
        seventhTradeHubRun(
            'UPDATE seventh_tradehub_credential_sync_outbox SET attempts = ?, next_attempt_at = ?, last_error = ? WHERE id = ?',
            [$attempts, gmdate('Y-m-d H:i:s', time() + $delayMinutes * 60), (string) ($result['message'] ?? 'error'), $id]
        );
        $stats['failed']++;
    }
    return $stats;
}
