<?php
/**
 * Helper Functions
 * Courier Tracking Site
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../PHPMailer/SMTP.php';
require_once __DIR__ . '/../PHPMailer/Exception.php';
require_once __DIR__ . '/mail-gateway.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

/**
 * Generate a unique tracking number
 * Supports: 10, 12, 15, 20, 22, or 24-28 digits (no letters)
 * Default: 12 digits (most common format)
 */
function generateTrackingNumber($length = 12) {
    global $conn;
    
    // Validate length - must be one of supported lengths
    $validLengths = [10, 12, 15, 20, 22, 24, 25, 26, 27, 28];
    if (!in_array($length, $validLengths)) {
        $length = 12; // Default to 12 digits
    }
    
    do {
        $number = '';
        for ($i = 0; $i < $length; $i++) {
            $number .= rand(0, 9);
        }
        
        // Format with spaces for readability (every 4 digits, except last group)
        $formatted = '';
        for ($i = 0; $i < $length; $i += 4) {
            if ($i > 0) {
                $formatted .= ' ';
            }
            $remaining = $length - $i;
            $groupLength = min(4, $remaining);
            $formatted .= substr($number, $i, $groupLength);
        }
        
        // Check if exists (check both formatted and unformatted)
        $stmt = $conn->prepare("SELECT id FROM shipments WHERE tracking_number = ? OR REPLACE(tracking_number, ' ', '') = ?");
        $cleanNumber = str_replace(' ', '', $formatted);
        $stmt->bind_param("ss", $formatted, $cleanNumber);
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result->num_rows > 0;
        $stmt->close();
    } while ($exists);
    
    return $formatted;
}

/**
 * Generate a unique reference number
 * Format: REF-YYYYMMDD-XXXXX (date + 5 random digits)
 */
function generateReferenceNumber() {
    global $conn;
    
    do {
        $datePart = date('Ymd');
        $randomPart = '';
        for ($i = 0; $i < 5; $i++) {
            $randomPart .= rand(0, 9);
        }
        $referenceNumber = 'REF-' . $datePart . '-' . $randomPart;
        
        // Check if exists
        $stmt = $conn->prepare("SELECT id FROM shipments WHERE reference_number = ?");
        $stmt->bind_param("s", $referenceNumber);
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result->num_rows > 0;
        $stmt->close();
    } while ($exists);
    
    return $referenceNumber;
}

/**
 * Check if tracking number exists
 */
function checkTrackingExists($trackingNumber) {
    global $conn;
    
    // Remove spaces for search
    $cleanNumber = str_replace(' ', '', $trackingNumber);
    
    $stmt = $conn->prepare("SELECT id FROM shipments WHERE REPLACE(tracking_number, ' ', '') = ?");
    $stmt->bind_param("s", $cleanNumber);
    $stmt->execute();
    $result = $stmt->get_result();
    $exists = $result->num_rows > 0;
    $stmt->close();
    
    return $exists;
}

/**
 * Sanitize input data
 */
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

/**
 * Plain text from stored or submitted input (undoes older sanitizeInput escaping, strips tags).
 */
function cleanTextInput($data) {
    $text = html_entity_decode((string) $data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(strip_tags($text));
}

/**
 * Format date for display
 */
function formatDate($date, $format = 'F j, Y') {
    if (empty($date)) return '';
    $timestamp = strtotime($date);
    return date($format, $timestamp);
}

/**
 * Format datetime for display
 */
function formatDateTime($datetime, $format = 'F j, Y g:i A') {
    if (empty($datetime)) return '';
    $timestamp = strtotime($datetime);
    return date($format, $timestamp);
}

/**
 * Get setting value (cached per request to avoid repeated DB hits on admin pages).
 */
function getSetting($key, $default = '') {
    global $conn;

    if (!isset($GLOBALS['__settings_cache']) || !is_array($GLOBALS['__settings_cache'])) {
        $GLOBALS['__settings_cache'] = [];
    }

    $cacheKey = (string) $key;
    if (array_key_exists($cacheKey, $GLOBALS['__settings_cache'])) {
        $cached = $GLOBALS['__settings_cache'][$cacheKey];
        return ($cached === null || $cached === '') ? $default : $cached;
    }

    if (!$conn) {
        return $default;
    }

    $stmt = $conn->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    if (!$stmt) {
        error_log('getSetting prepare failed: ' . $conn->error);
        return $default;
    }
    $stmt->bind_param('s', $key);
    if (!$stmt->execute()) {
        $stmt->close();
        return $default;
    }
    $result = $stmt->get_result();

    if ($row = $result->fetch_assoc()) {
        $stmt->close();
        $value = $row['setting_value'];
        if ($value === null || trim((string) $value) === '') {
            $GLOBALS['__settings_cache'][$cacheKey] = null;
            return $default;
        }
        $GLOBALS['__settings_cache'][$cacheKey] = $value;
        return $value;
    }

    $stmt->close();
    $GLOBALS['__settings_cache'][$cacheKey] = null;
    return $default;
}

/**
 * Drop cached setting values (call after updateSetting).
 */
function clearSettingCache($key = null) {
    if (!isset($GLOBALS['__settings_cache']) || !is_array($GLOBALS['__settings_cache'])) {
        $GLOBALS['__settings_cache'] = [];
        return;
    }
    if ($key === null) {
        $GLOBALS['__settings_cache'] = [];
    } else {
        unset($GLOBALS['__settings_cache'][(string) $key]);
    }
}

/**
 * Configured company name as plain text, or a neutral fallback when none is set.
 */
function getCompanyName() {
    $name = cleanTextInput(getSetting('company_name', ''));
    return $name !== '' ? $name : 'Shipping Company';
}

/**
 * CSS class for active/inactive nav links (used in header).
 */
function navLinkClass($href, $currentPage, $cleanUri, $cleanScript, $homepageNav = false) {
    $active = false;
    if ($href === '/' && ($currentPage === 'homepage' || $cleanUri === '' || $cleanUri === '/')) {
        $active = true;
    } elseif ($href === '/track' && in_array($currentPage, ['track', 'track-result'], true)) {
        $active = true;
    } elseif ($href !== '/' && strpos($cleanUri, $href) !== false) {
        $active = true;
    }
    $base = 'nav-link text-sm font-bold uppercase tracking-wider transition-colors ';
    if ($homepageNav) {
        return $base . 'text-white hover:text-yellow-200';
    }
    if ($active) {
        return $base . 'text-yellow-500';
    }
    return $base . 'text-gray-700 hover:text-yellow-500';
}

/**
 * Resolve an uploaded asset path, returning '' when unset, outside /asset/, or missing on disk.
 */
function resolveUploadedAsset($settingKey) {
    $path = trim((string) getSetting($settingKey, ''));
    if ($path === '' || strpos($path, '/asset/') !== 0 || strpos($path, '..') !== false) {
        return '';
    }
    $fullPath = __DIR__ . '/..' . $path;
    return is_file($fullPath) ? $path : '';
}

/**
 * A direct http(s) image link, or '' when the value is not one.
 */
function remoteImageUrl($url, array $extensions) {
    $url = trim((string) $url);
    if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    $path = (string) parse_url($url, PHP_URL_PATH);
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, $extensions, true) ? $url : '';
}

/**
 * Stored brand image: a local /asset/ file, or a direct image link from another site.
 */
function resolveBrandImage($settingKey, array $extensions) {
    $value = trim((string) getSetting($settingKey, ''));
    if (preg_match('#^https?://#i', $value)) {
        return remoteImageUrl($value, $extensions);
    }
    return resolveUploadedAsset($settingKey);
}

/**
 * Logo for the given background: uploaded file or pasted link, else the bundled default.
 * @param string $backgroundType 'dark' for dark backgrounds, 'light' for light backgrounds
 */
function getLogo($backgroundType = 'light') {
    $customLogo = resolveBrandImage('company_logo', ['png', 'jpg', 'jpeg', 'gif', 'webp']);
    if ($customLogo !== '') {
        return $customLogo;
    }
    // Fallback when no logo uploaded or linked in admin
    return $backgroundType === 'dark' ? '/asset/logo2.png' : '/asset/logo1.png';
}

/**
 * Admin-uploaded favicon, or a favicon link from another site.
 */
function getFavicon() {
    $favicon = resolveBrandImage('site_favicon', ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico']);
    return $favicon !== '' ? $favicon : '/asset/logo1.png';
}

/**
 * Logo src that survives browser print (prefer base64 data URI for local files).
 */
function getPrintableLogoSrc($backgroundType = 'light') {
    $path = getLogo($backgroundType);
    if (preg_match('#^https?://#i', (string) $path)) {
        return $path;
    }
    $path = '/' . ltrim(str_replace('\\', '/', (string) $path), '/');
    $localPath = dirname(__DIR__) . $path;

    if (is_file($localPath) && is_readable($localPath)) {
        $mime = 'image/png';
        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($localPath);
            if ($detected) {
                $mime = $detected;
            }
        } else {
            $ext = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
            $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml'];
            if (isset($map[$ext])) {
                $mime = $map[$ext];
            }
        }
        $data = @file_get_contents($localPath);
        if ($data !== false) {
            return 'data:' . $mime . ';base64,' . base64_encode($data);
        }
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

/**
 * Public print-receipt URL for a tracking number.
 */
function shipmentReceiptUrl($trackingNumber, $autoprint = false) {
    $url = '/api/generate-pdf.php?id=' . rawurlencode(trim((string) $trackingNumber));
    if ($autoprint) {
        $url .= '&autoprint=1';
    }
    return $url;
}

/**
 * Update setting value
 */
function updateSetting($key, $value) {
    global $conn;
    
    $stmt = $conn->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?");
    $stmt->bind_param("sss", $key, $value, $value);
    $result = $stmt->execute();
    $stmt->close();

    if (function_exists('clearSettingCache')) {
        clearSettingCache($key);
    }
    
    return $result;
}

/**
 * Per-session CSRF token for admin forms and admin JSON endpoints.
 */
function csrfToken() {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}

/**
 * Checks the token from the form field or the X-CSRF-Token header.
 */
function csrfValid($token = null) {
    if ($token === null) {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    $expected = $_SESSION['csrf_token'] ?? '';
    return is_string($token) && is_string($expected) && $expected !== '' && hash_equals($expected, $token);
}

/**
 * Get page content by slug
 * @param string $slug Page slug
 * @return array|null Page data with content as array, or null if not found
 */
function getPageContent($slug) {
    global $conn;
    
    $stmt = $conn->prepare("SELECT * FROM pages WHERE page_slug = ?");
    $stmt->bind_param("s", $slug);
    $stmt->execute();
    $result = $stmt->get_result();
    $page = $result->fetch_assoc();
    $stmt->close();
    
    if ($page) {
        // Decode JSON content
        $decodedContent = json_decode($page['content'], true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $page['content'] = $decodedContent;
        } else {
            // If JSON decode fails, return null to indicate error
            return null;
        }
        return $page;
    }
    
    return null;
}

/**
 * Update page content
 * @param string $slug Page slug
 * @param string $title Page title
 * @param array $content Content array (will be encoded as JSON)
 * @return bool Success
 */
function updatePageContent($slug, $title, $content) {
    global $conn;
    
    $jsonContent = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    
    $stmt = $conn->prepare("INSERT INTO pages (page_slug, page_title, content) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE page_title = ?, content = ?");
    $stmt->bind_param("sssss", $slug, $title, $jsonContent, $title, $jsonContent);
    $result = $stmt->execute();
    $stmt->close();
    
    return $result;
}

/**
 * Replace placeholders in text (e.g., {company}, {date})
 * @param string $text Text with placeholders
 * @return string Text with placeholders replaced
 */
function replacePlaceholders($text) {
    $companyName = getSetting('company_name', 'FedEx');
    $text = str_replace('{company}', $companyName, $text);
    $text = str_replace('{date}', date('m/d/Y'), $text);
    return $text;
}

/**
 * Darken a hex color by a percentage
 * @param string $hexColor Hex color code (e.g., "#4D148C")
 * @param int $percent Percentage to darken (0-100, default 30)
 * @return string Darkened hex color
 */
function darkenColor($hexColor, $percent = 30) {
    // Remove # if present
    $hexColor = ltrim($hexColor, '#');
    
    // Validate hex color
    if (!preg_match('/^[0-9A-Fa-f]{6}$/', $hexColor)) {
        return $hexColor; // Return original if invalid
    }
    
    // Convert to RGB
    $r = hexdec(substr($hexColor, 0, 2));
    $g = hexdec(substr($hexColor, 2, 2));
    $b = hexdec(substr($hexColor, 4, 2));
    
    // Darken each component
    $r = max(0, min(255, round($r * (1 - $percent / 100))));
    $g = max(0, min(255, round($g * (1 - $percent / 100))));
    $b = max(0, min(255, round($b * (1 - $percent / 100))));
    
    // Convert back to hex
    return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT) . 
                 str_pad(dechex($g), 2, '0', STR_PAD_LEFT) . 
                 str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
}

/**
 * Get shipment by tracking number
 */
function getShipmentByTracking($trackingNumber) {
    global $conn;

    $cleanNumber = str_replace(' ', '', $trackingNumber);

    $stmt = $conn->prepare("SELECT * FROM shipments WHERE REPLACE(tracking_number, ' ', '') = ?");
    $stmt->bind_param("s", $cleanNumber);
    $stmt->execute();
    $result = $stmt->get_result();
    $shipment = $result->fetch_assoc();
    $stmt->close();

    return $shipment;
}

/**
 * Get tracking events for a shipment
 */
function getTrackingEvents($shipmentId) {
    global $conn;

    $stmt = $conn->prepare("SELECT * FROM tracking_events WHERE shipment_id = ? ORDER BY event_date DESC");
    $stmt->bind_param("i", $shipmentId);
    $stmt->execute();
    $result = $stmt->get_result();
    $events = [];

    while ($row = $result->fetch_assoc()) {
        $events[] = $row;
    }

    $stmt->close();
    return $events;
}

/**
 * Check if user is logged in as admin
 */
function isAdminLoggedIn() {
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

/**
 * Admin password reset page (/admin/reset-admin-password.php), switched by ADMIN_PASSWORD_RESET_ENABLED in config.php.
 * true = the page works and the login page shows the "Reset admin password" link; false (or not set) = both are off.
 */
function adminPasswordResetEnabled() {
    return defined('ADMIN_PASSWORD_RESET_ENABLED') && ADMIN_PASSWORD_RESET_ENABLED === true;
}

/**
 * Require admin login (redirect if not logged in)
 */
function requireAdminLogin() {
    if (!isAdminLoggedIn()) {
        header('Location: /admin/login.php');
        exit;
    }
}

/**
 * Super admins keep access while 7th Trade Hub has the site offline and manage other admins.
 * Re-read from the database once per request so a revoked flag applies immediately.
 */
function isSuperAdmin() {
    static $cache = [];
    global $conn;

    if (!isAdminLoggedIn()) {
        return false;
    }
    $adminId = (int) ($_SESSION['admin_user_id'] ?? 0);
    if ($adminId <= 0) {
        return false;
    }
    if (array_key_exists($adminId, $cache)) {
        return $cache[$adminId];
    }

    $isSuper = false;
    if ($conn instanceof mysqli) {
        if (function_exists('seventhTradeHubEnsureSchema')) {
            seventhTradeHubEnsureSchema();
        }
        try {
            $stmt = $conn->prepare('SELECT is_super_admin FROM admin_users WHERE id = ?');
            if ($stmt) {
                $stmt->bind_param('i', $adminId);
                if ($stmt->execute()) {
                    $row = $stmt->get_result()->fetch_assoc();
                    $isSuper = !empty($row['is_super_admin']);
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('isSuperAdmin: ' . $e->getMessage());
        }
    }

    $_SESSION['admin_is_super'] = $isSuper;
    $cache[$adminId] = $isSuper;
    return $isSuper;
}

function requireSuperAdmin() {
    requireAdminLogin();
    if (!isSuperAdmin()) {
        $_SESSION['flash_error'] = 'Only a super administrator can open that page.';
        header('Location: /admin/dashboard.php');
        exit;
    }
}

/**
 * Public tracking page URLs (clean paths, no .php — avoids double-encoding redirects).
 */
function trackingResultUrl($trackingNumber) {
    return '/track-result?id=' . rawurlencode(trim((string) $trackingNumber));
}

function trackingMapUrl($trackingNumber) {
    return '/track-result-map?id=' . rawurlencode(trim((string) $trackingNumber));
}

/**
 * Public URL for a static asset with cache-busting when the file changes.
 */
function assetUrl($path) {
    $path = '/' . ltrim(str_replace('\\', '/', (string) $path), '/');
    $localPath = dirname(__DIR__) . $path;

    if (is_file($localPath)) {
        return $path . '?v=' . filemtime($localPath);
    }

    return $path;
}

/**
 * Format a monetary amount for display (USD).
 */
function formatMoney($amount) {
    if ($amount === null || $amount === '') {
        return null;
    }
    return number_format((float) $amount, 2);
}

/**
 * Total amount due: shipping cost + clearance cost.
 */
function getShipmentTotalDue($shipment) {
    if (!empty($shipment['total_cost']) && $shipment['total_cost'] !== '') {
        return (float) $shipment['total_cost'];
    }
    $shipping = isset($shipment['base_cost']) && $shipment['base_cost'] !== '' ? (float) $shipment['base_cost'] : 0;
    $clearance = isset($shipment['clearance_cost']) && $shipment['clearance_cost'] !== '' ? (float) $shipment['clearance_cost'] : 0;
    if ($shipping === 0.0 && $clearance === 0.0) {
        return null;
    }
    return $shipping + $clearance;
}

/**
 * Parse datetime from form input (datetime-local or date string).
 */
function parseDateTimeInput($value) {
    if ($value === null || $value === '') {
        return null;
    }
    $ts = strtotime($value);
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

/**
 * Display / business creation date for a shipment (editable by admin).
 */
function getShipmentCreatedAt($shipment) {
    if (!empty($shipment['shipment_created_at'])) {
        return $shipment['shipment_created_at'];
    }
    return $shipment['created_at'] ?? null;
}

/**
 * Value for HTML datetime-local inputs.
 */
function formatDateTimeLocalValue($datetime) {
    if (empty($datetime)) {
        return '';
    }
    return date('Y-m-d\TH:i', strtotime($datetime));
}

/**
 * True when lat/lng can be plotted (rejects empty and 0,0 from mysqli null→0 binds).
 */
function hasUsableMapCoords($lat, $lng) {
    if ($lat === null || $lat === '' || $lng === null || $lng === '') {
        return false;
    }
    if (!is_numeric($lat) || !is_numeric($lng)) {
        return false;
    }
    $lat = (float) $lat;
    $lng = (float) $lng;
    if ($lat == 0.0 && $lng == 0.0) {
        return false;
    }
    return $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180;
}

/**
 * Human-readable map endpoint label (city/address shown on the tracking map).
 */
function getShipmentMapEndpointLabel($shipment, $endpoint = 'pickup') {
    if ($endpoint === 'dropoff') {
        if (!empty($shipment['dropoff_location'])) {
            return trim((string) $shipment['dropoff_location']);
        }
        $parts = array_filter([
            $shipment['recipient_address'] ?? '',
            trim(($shipment['recipient_city'] ?? '')
                . (!empty($shipment['recipient_state']) ? ', ' . $shipment['recipient_state'] : '')
                . (!empty($shipment['recipient_zip']) ? ' ' . $shipment['recipient_zip'] : '')),
            $shipment['recipient_country'] ?? '',
        ], function ($part) {
            return trim((string) $part) !== '';
        });
        $label = trim(implode(', ', $parts));
        return $label !== '' ? $label : 'Delivery Address';
    }

    if (!empty($shipment['pickup_location'])) {
        return trim((string) $shipment['pickup_location']);
    }
    $parts = array_filter([
        $shipment['sender_address'] ?? '',
        trim(($shipment['sender_city'] ?? '')
            . (!empty($shipment['sender_state']) ? ', ' . $shipment['sender_state'] : '')
            . (!empty($shipment['sender_zip']) ? ' ' . $shipment['sender_zip'] : '')),
        $shipment['sender_country'] ?? '',
    ], function ($part) {
        return trim((string) $part) !== '';
    });
    $label = trim(implode(', ', $parts));
    return $label !== '' ? $label : 'Pickup Address';
}

/**
 * Prefer pickup/dropoff coords; fall back to sender/recipient so city-only shipments still plot.
 */
function getShipmentMapEndpointCoords($shipment, $endpoint = 'pickup') {
    if ($endpoint === 'dropoff') {
        $lat = $shipment['dropoff_latitude'] ?? null;
        $lng = $shipment['dropoff_longitude'] ?? null;
        if (!hasUsableMapCoords($lat, $lng)) {
            $lat = $shipment['recipient_latitude'] ?? null;
            $lng = $shipment['recipient_longitude'] ?? null;
        }
        if (!hasUsableMapCoords($lat, $lng)) {
            return ['lat' => null, 'lng' => null];
        }
        return ['lat' => (float) $lat, 'lng' => (float) $lng];
    }

    $lat = $shipment['pickup_latitude'] ?? null;
    $lng = $shipment['pickup_longitude'] ?? null;
    if (!hasUsableMapCoords($lat, $lng)) {
        $lat = $shipment['sender_latitude'] ?? null;
        $lng = $shipment['sender_longitude'] ?? null;
    }
    if (!hasUsableMapCoords($lat, $lng)) {
        return ['lat' => null, 'lng' => null];
    }
    return ['lat' => (float) $lat, 'lng' => (float) $lng];
}

/**
 * Compact city/country label for map pins when a full address is too long.
 */
function getShipmentMapEndpointShortLabel($shipment, $endpoint = 'pickup') {
    if ($endpoint === 'dropoff') {
        $city = trim((string) ($shipment['recipient_city'] ?? ''));
        $country = trim((string) ($shipment['recipient_country'] ?? ''));
        if ($city !== '' && $country !== '') {
            return $city . ', ' . $country;
        }
        if ($city !== '') {
            return $city;
        }
        if ($country !== '') {
            return $country;
        }
    } else {
        $city = trim((string) ($shipment['sender_city'] ?? ''));
        $country = trim((string) ($shipment['sender_country'] ?? ''));
        if ($city !== '' && $country !== '') {
            return $city . ', ' . $country;
        }
        if ($city !== '') {
            return $city;
        }
        if ($country !== '') {
            return $country;
        }
    }
    return getShipmentMapEndpointLabel($shipment, $endpoint);
}

/**
 * Latest public tracking event (location) keyed by shipment id.
 * Prefers the newest event_date, then highest id for ties.
 */
function getLatestPublicEventsForShipments(array $shipmentIds) {
    global $conn;
    $map = [];
    $ids = array_values(array_filter(array_map('intval', $shipmentIds)));
    if (empty($ids) || !$conn) {
        return $map;
    }

    $placeholders = implode(',', $ids);
    $sql = "SELECT te.shipment_id, te.location, te.latitude, te.longitude
            FROM tracking_events te
            INNER JOIN (
                SELECT t1.shipment_id, MAX(t1.id) AS max_id
                FROM tracking_events t1
                INNER JOIN (
                    SELECT shipment_id, MAX(event_date) AS max_date
                    FROM tracking_events
                    WHERE shipment_id IN ($placeholders) AND event_type != 'Admin Note'
                    GROUP BY shipment_id
                ) t2 ON t1.shipment_id = t2.shipment_id AND t1.event_date = t2.max_date
                WHERE t1.event_type != 'Admin Note'
                GROUP BY t1.shipment_id
            ) latest ON te.id = latest.max_id";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $map[(int) $row['shipment_id']] = $row;
        }
        $result->free();
    }
    return $map;
}

/**
 * Allowed shipment status values (admin dropdowns).
 */
function getShipmentStatusOptions() {
    return ['Label Created', 'Pending', 'Picked Up', 'In Transit', 'On Hold', 'Out for Delivery', 'Delivered', 'Cancelled', 'Returned', 'Exception'];
}

/**
 * Allow only same-host /admin/ return paths (prevents open redirects).
 */
function safeAdminReturnUrl($returnTo, $fallback = '/admin/dashboard.php') {
    if (!$returnTo) {
        return $fallback;
    }
    $parsed = parse_url($returnTo);
    if ($parsed === false) {
        return $fallback;
    }
    if (isset($parsed['scheme']) || isset($parsed['host'])) {
        return $fallback;
    }
    if (!isset($parsed['path']) || $parsed['path'] === '') {
        return $fallback;
    }
    $path = str_replace('\\', '/', $parsed['path']);
    if (strpos($path, '..') !== false || strpos($path, '/admin/') !== 0) {
        return $fallback;
    }
    return $path . (isset($parsed['query']) ? ('?' . $parsed['query']) : '');
}

/**
 * Get status badge class
 */
function getStatusBadgeClass($status) {
    $statusLower = strtolower($status);
    
    if (strpos($statusLower, 'delivered') !== false) {
        return 'bg-green-100 text-green-700';
    } elseif (strpos($statusLower, 'cancel') !== false || strpos($statusLower, 'returned') !== false || strpos($statusLower, 'exception') !== false) {
        return 'bg-red-100 text-red-700';
    } elseif (strpos($statusLower, 'hold') !== false) {
        return 'bg-purple-100 text-purple-700';
    } elseif (strpos($statusLower, 'out for delivery') !== false) {
        return 'bg-orange-100 text-orange-700';
    } elseif (strpos($statusLower, 'transit') !== false) {
        return 'bg-blue-100 text-blue-700';
    } elseif (strpos($statusLower, 'picked') !== false) {
        return 'bg-yellow-100 text-yellow-700';
    } elseif (strpos($statusLower, 'pending') !== false || strpos($statusLower, 'label') !== false) {
        return 'bg-gray-100 text-gray-700';
    } else {
        return 'bg-gray-100 text-gray-700';
    }
}

/**
 * Build tracking progress steps.
 * Always exactly 4 visible steps:
 *   1) Label Created
 *   2) Picked Up
 *   3) Current status (On Hold / In Transit / Out for Delivery / etc.)
 *   4) Delivered (grey until complete)
 *
 * @return array{steps: array<int, array>, progress: int, active_index: int}
 */
function trackingEventsIndicatePickup($events) {
    if (!is_array($events)) {
        return false;
    }
    foreach ($events as $event) {
        $type = strtolower((string) ($event['event_type'] ?? ''));
        if ($type === 'admin note') {
            continue;
        }
        if (strpos($type, 'picked') !== false
            || strpos($type, 'transit') !== false
            || strpos($type, 'out for delivery') !== false
            || strpos($type, 'delivered') !== false
            || strpos($type, 'hold') !== false) {
            return true;
        }
    }
    return false;
}

function getTrackingProgressSteps($status, $events = []) {
    $rawStatus = trim((string) $status);
    $statusLower = strtolower($rawStatus);

    $isDelivered = strpos($statusLower, 'delivered') !== false;
    $isLabel = strpos($statusLower, 'label') !== false;
    $isPicked = strpos($statusLower, 'picked') !== false;
    $isEarly = $isLabel && !$isDelivered && !$isPicked;
    $isFailed = strpos($statusLower, 'cancel') !== false
        || strpos($statusLower, 'returned') !== false
        || strpos($statusLower, 'exception') !== false;
    $hasBeenPickedUp = $isPicked || $isDelivered
        || strpos($statusLower, 'transit') !== false
        || strpos($statusLower, 'out for delivery') !== false
        || strpos($statusLower, 'hold') !== false
        || trackingEventsIndicatePickup($events);

    if ($isLabel && $isEarly) {
        $step1 = ['key' => 'label', 'label' => 'Label Created', 'state' => 'active', 'tone' => 'green', 'icon' => 'inventory_2'];
    } else {
        $step1 = ['key' => 'label', 'label' => 'Label Created', 'state' => 'done', 'tone' => 'green', 'icon' => 'done'];
    }

    if ($isPicked && !$isDelivered) {
        $step2 = ['key' => 'picked', 'label' => 'Picked Up', 'state' => 'active', 'tone' => 'green', 'icon' => 'package_2'];
    } elseif ($isEarly || ($isFailed && !$hasBeenPickedUp)) {
        $step2 = ['key' => 'picked', 'label' => 'Picked Up', 'state' => 'upcoming', 'tone' => 'gray', 'icon' => 'package_2'];
    } else {
        $step2 = ['key' => 'picked', 'label' => 'Picked Up', 'state' => 'done', 'tone' => 'green', 'icon' => 'done'];
    }

    if ($isDelivered) {
        $step3 = ['key' => 'transit', 'label' => 'In Transit', 'state' => 'done', 'tone' => 'green', 'icon' => 'done'];
    } elseif ($isEarly || $isPicked) {
        $step3 = ['key' => 'next', 'label' => 'In Transit', 'state' => 'upcoming', 'tone' => 'gray', 'icon' => 'local_shipping'];
    } else {
        $middle = getTrackingMiddleStepFromStatus($rawStatus);
        $step3 = [
            'key' => $middle['key'],
            'label' => $middle['label'],
            'state' => 'active',
            'tone' => $middle['tone'],
            'icon' => $middle['icon'],
        ];
    }

    if ($isDelivered) {
        $step4 = ['key' => 'delivered', 'label' => 'Delivered', 'state' => 'active', 'tone' => 'green', 'icon' => 'done'];
    } else {
        $step4 = ['key' => 'delivered', 'label' => 'Delivered', 'state' => 'upcoming', 'tone' => 'gray', 'icon' => 'home'];
    }

    $steps = [$step1, $step2, $step3, $step4];

    $activeIndex = 0;
    foreach ($steps as $i => $step) {
        if (($step['state'] ?? '') === 'active') {
            $activeIndex = $i;
            break;
        }
    }

    $progress = (int) round(($activeIndex / 3) * 100);
    if ($progress < 8) {
        $progress = 8;
    }
    if ($isDelivered) {
        $progress = 100;
    }

    return [
        'steps' => $steps,
        'progress' => $progress,
        'active_index' => $activeIndex,
    ];
}

/**
 * Map a live shipment status to the middle progress-step (slot 3).
 */
function getTrackingMiddleStepFromStatus($status) {
    $statusLower = strtolower(trim((string) $status));
    $label = trim((string) $status) !== '' ? trim((string) $status) : 'In Transit';

    if (strpos($statusLower, 'pending') !== false || $statusLower === '') {
        return ['key' => 'pending', 'label' => 'Pending', 'tone' => 'gray', 'icon' => 'schedule'];
    }
    if (strpos($statusLower, 'hold') !== false) {
        return ['key' => 'hold', 'label' => 'On Hold', 'tone' => 'yellow', 'icon' => 'pause_circle'];
    }
    if (strpos($statusLower, 'out for delivery') !== false) {
        return ['key' => 'out', 'label' => 'Out for Delivery', 'tone' => 'orange', 'icon' => 'local_shipping'];
    }
    if (strpos($statusLower, 'transit') !== false) {
        return ['key' => 'transit', 'label' => 'In Transit', 'tone' => 'primary', 'icon' => 'local_shipping'];
    }
    if (strpos($statusLower, 'cancel') !== false) {
        return ['key' => 'cancelled', 'label' => 'Cancelled', 'tone' => 'red', 'icon' => 'cancel'];
    }
    if (strpos($statusLower, 'returned') !== false) {
        return ['key' => 'returned', 'label' => 'Returned', 'tone' => 'red', 'icon' => 'undo'];
    }
    if (strpos($statusLower, 'exception') !== false) {
        return ['key' => 'exception', 'label' => 'Exception', 'tone' => 'red', 'icon' => 'error'];
    }

    return ['key' => 'current', 'label' => $label, 'tone' => 'primary', 'icon' => 'local_shipping'];
}

/**
 * CSS classes for a progress step circle / label by tone + state.
 */
function getTrackingStepVisual($step) {
    $state = $step['state'] ?? 'upcoming';
    $tone = $step['tone'] ?? 'gray';

    $circle = 'bg-gray-200 text-gray-400';
    $label = 'text-gray-400';
    $bar = 'bg-green-600';

    if ($state === 'done') {
        $circle = 'bg-green-600 text-white';
        $label = 'text-gray-800';
        $bar = 'bg-green-600';
    } elseif ($state === 'active') {
        if ($tone === 'yellow') {
            $circle = 'bg-yellow-400 text-black';
            $label = 'text-yellow-600';
            $bar = 'bg-yellow-400';
        } elseif ($tone === 'red') {
            $circle = 'bg-red-500 text-white';
            $label = 'text-red-600';
            $bar = 'bg-red-500';
        } elseif ($tone === 'orange') {
            $circle = 'bg-orange-500 text-white';
            $label = 'text-orange-600';
            $bar = 'bg-orange-500';
        } elseif ($tone === 'primary') {
            $circle = 'bg-yellow-400 text-black animate-pulse';
            $label = 'text-yellow-600';
            $bar = 'bg-yellow-400';
        } elseif ($tone === 'gray') {
            $circle = 'bg-gray-500 text-white';
            $label = 'text-gray-700';
            $bar = 'bg-gray-500';
        } else {
            $circle = 'bg-green-600 text-white';
            $label = 'text-gray-800';
            $bar = 'bg-green-600';
        }
    }

    return [
        'circle' => $circle,
        'label' => $label,
        'bar' => $bar,
    ];
}

/**
 * Mask a secret for logs (show last 4 chars only).
 */
function maskSecret($value) {
    $value = (string) $value;
    if ($value === '') {
        return '';
    }
    $len = strlen($value);
    if ($len <= 4) {
        return str_repeat('*', $len);
    }
    return str_repeat('*', max(0, $len - 4)) . substr($value, -4);
}

/**
 * Append a JSON line to logs/{channel}.log
 * Channels: email, settings
 */
function writeAppLog($channel, $message, $context = [], $level = 'INFO') {
    $allowed = ['email', 'settings'];
    $channel = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string) $channel));
    if (!in_array($channel, $allowed, true)) {
        $channel = 'settings';
    }

    $logsDir = __DIR__ . '/../logs';
    if (!is_dir($logsDir)) {
        @mkdir($logsDir, 0755, true);
    }

    $line = [
        'ts' => date('c'),
        'level' => strtoupper((string) $level),
        'message' => (string) $message,
    ];
    if (!empty($context) && is_array($context)) {
        $line['context'] = $context;
    }

    $encoded = json_encode($line, JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        $encoded = date('c') . ' [' . $level . '] ' . $message;
    }

    $path = $logsDir . '/' . $channel . '.log';
    $written = @file_put_contents($path, $encoded . "\n", FILE_APPEND | LOCK_EX);
    if ($written === false) {
        // Fallback when hosting blocks writes to /logs
        error_log('[app-log:' . $channel . '] ' . $encoded);
        return false;
    }
    return true;
}

/**
 * Send email — through the WordPress email gateway when it is switched on, otherwise (or as fallback)
 * through PHPMailer SMTP.
 *
 * $reference identifies this email at the gateway (for example shipment:12:event:345): a retry with the same
 * reference is never sent twice. SMTP ignores it apart from logging.
 *
 * @return array success, message, error, provider, host, port (+ uncertain, fallback_reason, reference when relevant)
 */
function sendEmail($to, $subject, $body, $isHTML = true, $fromEmail = null, $fromName = null, $reference = null) {
    if (mailGatewayEnabled()) {
        $gateway = sendEmailViaWordPressGateway($to, $subject, $body, $isHTML, $reference);
        if (!$gateway['fallback']) {
            return $gateway['result'];
        }
        recordMailGatewayFallback($gateway['fallback_reason'], $gateway['reference']);
        $result = sendEmailViaConfiguredProvider($to, $subject, $body, $isHTML, $fromEmail, $fromName);
        $result['fallback_reason'] = $gateway['fallback_reason'];
        if ($result['success']) {
            mailGatewayCloseLedgerReference($gateway['reference'], 'backup_sent', 'Sent with the backup provider.');
        }
        writeAppLog('email', $result['success'] ? 'Backup provider sent the email' : 'Backup provider also failed', [
            'provider' => $result['provider'] ?? null,
            'to' => $to,
            'reference' => $gateway['reference'] ?? $reference,
            'fallback_reason' => $gateway['fallback_reason'],
            'error' => $result['error'] ?? null,
        ], $result['success'] ? 'INFO' : 'ERROR');
        return $result;
    }

    return sendEmailViaConfiguredProvider($to, $subject, $body, $isHTML, $fromEmail, $fromName);
}

/**
 * Send email via PHPMailer SMTP (the site's own provider, and the backup when the WordPress gateway is on).
 */
function sendEmailViaConfiguredProvider($to, $subject, $body, $isHTML = true, $fromEmail = null, $fromName = null) {
    $smtpHost = getSetting('smtp_host', defined('SMTP_HOST') ? SMTP_HOST : 'smtp.gmail.com');
    $smtpPort = intval(getSetting('smtp_port', defined('SMTP_PORT') ? SMTP_PORT : 587));
    $smtpUsername = getSetting('smtp_username', defined('SMTP_USERNAME') ? SMTP_USERNAME : '');
    $smtpPassword = getSetting('smtp_password', defined('SMTP_PASSWORD') ? SMTP_PASSWORD : '');
    $smtpEncryption = getSetting('smtp_encryption', defined('SMTP_ENCRYPTION') ? SMTP_ENCRYPTION : 'tls');
    $fromEmail = $fromEmail ?: getSetting('smtp_from_email', defined('SMTP_FROM_EMAIL') ? SMTP_FROM_EMAIL : 'noreply@example.com');
    $fromName = $fromName ?: cleanTextInput(getSetting('smtp_from_name', defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Shipping Company'));

    $base = [
        'provider' => 'phpmailer',
        'host' => $smtpHost,
        'port' => $smtpPort,
    ];
    $logContext = $base + [
        'to' => $to,
        'encryption' => $smtpEncryption,
        'username' => $smtpUsername,
    ];

    try {
        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->SMTPAuth = !empty($smtpUsername) && !empty($smtpPassword);
        $mail->Username = $smtpUsername;
        $mail->Password = $smtpPassword;

        if ($smtpEncryption === 'ssl') {
            $mail->SMTPSecure = 'ssl';
        } elseif ($smtpEncryption === 'none') {
            $mail->SMTPAutoTLS = false;
            $mail->SMTPSecure = '';
        } else {
            $mail->SMTPSecure = 'tls';
        }

        $mail->Port = $smtpPort;
        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 15;
        $mail->SMTPKeepAlive = false;
        $mail->SMTPDebug = 0;

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($to);

        $mail->isHTML($isHTML);
        $mail->Subject = $subject;
        $mail->Body = $body;
        if ($isHTML) {
            $mail->AltBody = mailGatewayPlainText($body);
        }

        $mail->send();
        writeAppLog('email', 'Email sent successfully via SMTP', $logContext, 'INFO');
        return $base + [
            'success' => true,
            'message' => 'Email sent successfully',
            'error' => null,
        ];
    } catch (\Throwable $e) {
        $errorDetail = $e->getMessage();
        $title = 'SMTP Error';
        if (stripos($errorDetail, 'auth') !== false || stripos($errorDetail, '535') !== false) {
            $title = 'SMTP Authentication Failed';
        } elseif (stripos($errorDetail, 'connect') !== false) {
            $title = 'SMTP Connection Failed';
        }
        writeAppLog('email', $title, $logContext + ['error' => $errorDetail], 'ERROR');
        return $base + [
            'success' => false,
            'title' => $title,
            'message' => 'Email could not be sent. ' . $title . ': ' . $errorDetail,
            'error' => $errorDetail,
        ];
    }
}

/**
 * Generate shipment notification email HTML template
 * @param array $shipment Shipment data from database
 * @param array $trackingEvents Array of tracking events
 * @return string HTML email content
 */
function generateShipmentEmailTemplate($shipment, $trackingEvents = []) {
    $companyName = getSetting('company_name', 'Shipping Company');
    $siteUrl = getSetting('site_url', 'https://' . $_SERVER['HTTP_HOST']);
    $supportPhone = getSetting('contact_phone_number', '+1 (800) 555-0199');
    
    // Get logo path and make it absolute URL
    $logoPath = getLogo('light');
    $showTextLogo = getSetting('show_text_logo', '0'); // Default to 0 (hide text logo when image exists)
    $logoUrl = '';
    $emailLogoUrl = trim((string) getSetting('email_logo_url', ''));
    if ($emailLogoUrl !== '' && preg_match('#^https://#i', $emailLogoUrl)) {
        $logoUrl = $emailLogoUrl;
    } elseif (!empty($logoPath)) {
        // If logo path is relative, make it absolute
        if (strpos($logoPath, 'http') !== 0) {
            $logoUrl = rtrim($siteUrl, '/') . '/' . ltrim($logoPath, '/');
        } else {
            $logoUrl = $logoPath;
        }
    }
    
    // Format delivery address
    $deliveryAddress = trim(implode(', ', array_filter([
        $shipment['recipient_address'] ?? '',
        $shipment['recipient_city'] ?? '',
        $shipment['recipient_state'] ?? '',
        $shipment['recipient_zip'] ?? '',
        $shipment['recipient_country'] ?? ''
    ])));
    
    // Format estimated delivery
    $estimatedDelivery = '';
    if (!empty($shipment['estimated_delivery'])) {
        $deliveryDate = new DateTime($shipment['estimated_delivery']);
        $estimatedDelivery = $deliveryDate->format('F j, Y') . ' by 5:00 PM';
    } else {
        $estimatedDelivery = 'To be determined';
    }
    
    // Determine status badge
    $statusLower = strtolower($shipment['status'] ?? 'Pending');
    $statusBadge = 'ON TRACK';
    $statusColor = 'bg-signal-yellow';
    if (strpos($statusLower, 'delivered') !== false) {
        $statusBadge = 'DELIVERED';
        $statusColor = 'bg-green-500';
    } elseif (strpos($statusLower, 'out for delivery') !== false) {
        $statusBadge = 'OUT FOR DELIVERY';
        $statusColor = 'bg-orange-500';
    }
    
    // Build timeline from tracking events using table layout for email compatibility
    $timelineHTML = '';
    if (!empty($trackingEvents)) {
        $eventCount = count($trackingEvents);
        foreach ($trackingEvents as $index => $event) {
            $isLast = ($index === $eventCount - 1);
            $eventDate = new DateTime($event['event_date']);
            $formattedDate = $eventDate->format('M j, g:i A');
            
            $isActive = $isLast && (strpos(strtolower($event['event_type']), 'delivery') !== false || strpos(strtolower($event['event_type']), 'out for delivery') !== false);
            
            // Dot styles
            if ($isActive) {
                $dotBg = '#ffffff';
                $dotBorder = '2px solid #0f49bd';
                $dotContent = '<div style="width: 8px; height: 8px; border-radius: 50%; background-color: #0f49bd; margin: 0 auto;"></div>';
            } else {
                $dotBg = '#0f49bd';
                $dotBorder = 'none';
                $dotContent = '<span style="color: white; font-size: 14px;">✓</span>';
            }
            
            $textColor = $isActive ? '#0f49bd' : '#0d121b';
            $connectorLine = !$isLast ? '<div style="width: 2px; height: 24px; background-color: #e7ebf3; margin: 0 auto;"></div>' : '';
            
            $timelineHTML .= '
            <tr>
                <td style="padding-bottom: ' . (!$isLast ? '24px' : '0') . ';">
                    <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                        <tr>
                            <td style="width: 24px; padding-right: 16px; vertical-align: top;">
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center">
                                    <tr>
                                        <td align="center" style="width: 24px; height: 24px; border-radius: 50%; background-color: ' . $dotBg . '; border: ' . $dotBorder . '; text-align: center; vertical-align: middle;">
                                            ' . $dotContent . '
                                        </td>
                                    </tr>
                                    ' . ($connectorLine ? '<tr><td align="center">' . $connectorLine . '</td></tr>' : '') . '
                                </table>
                            </td>
                            <td style="vertical-align: top;">
                                <p style="font-size: 14px; font-weight: bold; color: ' . $textColor . '; margin: 0; font-family: Arial, Helvetica, sans-serif;">' . htmlspecialchars($event['event_type']) . '</p>
                                <p style="font-size: 12px; color: #4c669a; margin: 4px 0 0 0; font-family: Arial, Helvetica, sans-serif;">' . htmlspecialchars($formattedDate) . '</p>
                                ' . (!empty($event['location']) ? '<p style="font-size: 12px; color: #4c669a; margin: 4px 0 0 0; font-family: Arial, Helvetica, sans-serif;">' . htmlspecialchars($event['location']) . '</p>' : '') . '
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>';
        }
    } else {
        // Default timeline if no events
        $timelineHTML = '
        <tr>
            <td>
                <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                    <tr>
                        <td style="width: 24px; padding-right: 16px; vertical-align: top;">
                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" align="center">
                                <tr>
                                    <td align="center" style="width: 24px; height: 24px; border-radius: 50%; background-color: #0f49bd; text-align: center; vertical-align: middle;">
                                        <div style="width: 8px; height: 8px; border-radius: 50%; background-color: #0f49bd; margin: 0 auto;"></div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                        <td style="vertical-align: top;">
                            <p style="font-size: 14px; font-weight: bold; color: #0f49bd; margin: 0; font-family: Arial, Helvetica, sans-serif;">Shipment Created</p>
                            <p style="font-size: 12px; color: #4c669a; margin: 4px 0 0 0; font-family: Arial, Helvetica, sans-serif;">' . date('M j, g:i A') . '</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>';
    }
    
    // Reference number
    $referenceNumber = $shipment['reference_number'] ?? 'N/A';
    
    // Tracking URL
    $trackingUrl = $siteUrl . trackingResultUrl($shipment['tracking_number']);
    
    // Generate QR code URL using a QR code API service
    $qrCodeUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=' . urlencode($trackingUrl);
    
    $html = '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="utf-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
        <title>Shipment Notification - ' . htmlspecialchars($shipment['tracking_number']) . '</title>
        <style type="text/css">
            /* Mobile Responsive Styles */
            @media only screen and (max-width: 600px) {
                .email-container {
                    width: 100% !important;
                    max-width: 100% !important;
                }
                .email-padding {
                    padding: 20px 16px !important;
                }
                .email-padding-small {
                    padding: 0 16px 20px !important;
                }
                .email-headline {
                    font-size: 28px !important;
                    line-height: 1.3 !important;
                    padding: 30px 16px 12px !important;
                }
                .email-header {
                    padding: 20px 16px !important;
                }
                .email-logo {
                    height: 28px !important;
                    max-width: 150px !important;
                }
                .email-company-name {
                    font-size: 18px !important;
                }
                .email-badge-container {
                    display: block !important;
                }
                .email-badge {
                    display: block !important;
                    margin-bottom: 8px !important;
                    width: 100% !important;
                }
                .email-card {
                    padding: 0 16px 20px !important;
                }
                .email-card-inner {
                    padding: 20px !important;
                }
                .email-card-image {
                    height: 150px !important;
                }
                .email-info-row {
                    display: block !important;
                    padding-bottom: 16px !important;
                }
                .email-icon-cell {
                    padding-bottom: 8px !important;
                }
                .email-button {
                    width: 100% !important;
                    display: block !important;
                    padding: 14px 20px !important;
                    font-size: 14px !important;
                    text-align: center !important;
                }
                .email-button-container {
                    text-align: center !important;
                }
                .email-button-container table {
                    width: 100% !important;
                    margin: 0 auto !important;
                }
                .email-button-container td {
                    text-align: center !important;
                }
                .email-qr-code {
                    width: 140px !important;
                    height: 140px !important;
                }
                .email-qr-container {
                    padding: 12px !important;
                }
                .email-timeline {
                    padding-left: 8px !important;
                    padding-bottom: 24px !important;
                }
                .email-footer {
                    padding: 30px 16px !important;
                }
                .email-footer-links {
                    display: block !important;
                    text-align: center !important;
                    padding-bottom: 16px !important;
                }
                .email-footer-link {
                    display: block !important;
                    padding: 4px 0 !important;
                }
                .email-footer-separator {
                    display: none !important;
                }
                .email-progress-title {
                    padding: 0 16px 20px !important;
                    font-size: 16px !important;
                }
            }
        </style>
    </head>
    <body style="margin: 0; padding: 0; background-color: #f6f6f8; font-family: Arial, Helvetica, sans-serif;">
        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="background-color: #f6f6f8; padding: 20px 0;">
            <tr>
                <td align="center">
                    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="640" class="email-container" style="max-width: 640px; width: 100%; background-color: #ffffff; border-radius: 12px; border: 1px solid #e7ebf3;">
                        <!-- Header -->
                        <tr>
                            <td class="email-header" style="padding: 24px 32px; border-bottom: 1px solid #e7ebf3;">
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                    <tr>
                                        <td>
                                            <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                                <tr>
                                                    ' . (!empty($logoUrl) && $showTextLogo !== '1' ? '
                                                    <!-- Show logo only -->
                                                    <td style="vertical-align: middle;">
                                                        <img src="' . htmlspecialchars($logoUrl) . '" alt="' . htmlspecialchars($companyName) . '" class="email-logo" style="height: 32px; width: auto; max-width: 200px; display: block;">
                                                    </td>
                                                    ' : '
                                                    <!-- Show text logo (no logo image or show_text_logo is enabled) -->
                                                    <td style="vertical-align: middle;">
                                                        <h2 class="email-company-name" style="color: #0d121b; font-size: 20px; font-weight: bold; margin: 0; font-family: Arial, Helvetica, sans-serif;">' . htmlspecialchars($companyName) . '</h2>
                                                    </td>
                                                    ') . '
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        
                        <!-- Headline -->
                        <tr>
                            <td class="email-headline" style="padding: 40px 32px 16px;">
                                <h1 style="color: #0f49bd; font-size: 36px; font-weight: bold; margin: 0 0 16px 0; line-height: 1.2; font-family: Arial, Helvetica, sans-serif;">' . 
                                (strpos(strtolower($shipment['status'] ?? ''), 'delivered') !== false ? 'Your Shipment Has Been Delivered' : 
                                 (strpos(strtolower($shipment['status'] ?? ''), 'out for delivery') !== false ? 'Your Shipment is Out for Delivery' : 
                                  'Your Shipment Update - ' . htmlspecialchars($shipment['status'] ?? 'In Transit'))) . '</h1>
                                <!-- Status Badges -->
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" class="email-badge-container" style="margin: 16px 0;">
                                    <tr>
                                        <td class="email-badge" style="padding-right: 12px; padding-bottom: 8px; display: inline-block;">
                                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="background-color: #fbbf24; border-radius: 9999px; border: 1px solid rgba(251, 191, 36, 0.2);">
                                                <tr>
                                                    <td style="padding: 0 16px; height: 32px; vertical-align: middle;">
                                                        <span style="font-size: 14px; margin-right: 4px;">🚚</span>
                                                        <span style="color: #1a1a1a; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;">' . htmlspecialchars($statusBadge) . '</span>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                        <td class="email-badge" style="padding-bottom: 8px; display: inline-block;">
                                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="background-color: rgba(15, 73, 189, 0.1); border-radius: 9999px; border: 1px solid rgba(15, 73, 189, 0.2);">
                                                <tr>
                                                    <td style="padding: 0 16px; height: 32px; vertical-align: middle;">
                                                        <span style="color: #0f49bd; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;">' . htmlspecialchars($shipment['service_type'] ?? 'Standard') . '</span>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        
                        <!-- Shipment Summary Card -->
                        <tr>
                            <td class="email-card" style="padding: 0 32px 24px;">
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="border-radius: 12px; border: 2px solid rgba(15, 73, 189, 0.1); background-color: #f8f9fc;">
                                    <tr>
                                        <td>
                                            <div class="email-card-image" style="width: 100%; height: 192px; background-image: url(\'https://lh3.googleusercontent.com/aida-public/AB6AXuAGyFrFeQZ-WUwfrOeIAeigcym2vsdKmrfKeA1ISdwYpXx3QqleBzklojVlSWH1kWLWsYOat6VOYCi6NJyu3CuZj27umtDctZlu9XgFd8Vvi2nhj0U8wMe-Mfp8pUp33c3qEzD2SVty4xjcfIoCFvK6MOvsHXr5rKgjBdzHUDSIuNCkAUmxsAMKbvZprrvMqP2qga9UkZpIxg4_AVmmmOMp1Kt10pWdvJJOykSij1p5GfnsePj0_6xkmnv_4H2eDb8txLEO95mel4iv\'); background-size: cover; background-position: center; background-repeat: no-repeat;"></div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="email-card-inner" style="padding: 24px;">
                                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                                <tr>
                                                    <td style="padding-bottom: 16px;">
                                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                                            <tr>
                                                                <td>
                                                                    <p style="color: #0f49bd; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 2px; margin: 0;">Shipment Summary</p>
                                                                </td>
                                                                <td align="right">
                                                                    <span style="color: #4c669a; font-size: 12px; font-weight: 500;">Ref: ' . htmlspecialchars($referenceNumber) . '</span>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td class="email-info-row" style="padding-bottom: 16px;">
                                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                                            <tr>
                                                                <td class="email-icon-cell" style="padding-right: 12px; vertical-align: top; padding-top: 2px; width: 32px;">
                                                                    <span style="font-size: 20px; color: #0f49bd;">📦</span>
                                                                </td>
                                                                <td style="vertical-align: top;">
                                                                    <p style="color: #0d121b; font-size: 16px; font-weight: bold; margin: 0;">Tracking: ' . htmlspecialchars($shipment['tracking_number']) . '</p>
                                                                    <p style="color: #4c669a; font-size: 14px; margin: 4px 0 0 0;">Estimated Arrival: ' . htmlspecialchars($estimatedDelivery) . '</p>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td class="email-info-row" style="padding-bottom: 16px;">
                                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                                            <tr>
                                                                <td class="email-icon-cell" style="padding-right: 12px; vertical-align: top; padding-top: 2px; width: 32px;">
                                                                    <span style="font-size: 20px; color: #0f49bd;">📍</span>
                                                                </td>
                                                                <td style="vertical-align: top;">
                                                                    <p style="color: #0d121b; font-size: 16px; font-weight: bold; margin: 0;">Delivery Address</p>
                                                                    <p style="color: #4c669a; font-size: 14px; margin: 4px 0 0 0; line-height: 1.5;">' . nl2br(htmlspecialchars($deliveryAddress)) . '</p>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td class="email-button-container" style="padding-top: 16px; text-align: center;">
                                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin: 0 auto;">
                                                            <tr>
                                                                <td align="center" style="background-color: #0f49bd; border-radius: 8px; text-align: center;">
                                                                    <a href="' . htmlspecialchars($trackingUrl) . '" class="email-button" style="display: inline-block; padding: 12px 24px; color: #ffffff; font-size: 14px; font-weight: bold; text-decoration: none; border-radius: 8px; text-align: center;">Track Package Details</a>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td align="center" style="padding-top: 24px;">
                                                        <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                                                            <tr>
                                                                <td align="center" style="padding: 16px; background-color: #f8f9fc; border-radius: 12px; border: 1px solid #e7ebf3;">
                                                                    <img src="' . htmlspecialchars($qrCodeUrl) . '" alt="QR Code - Scan to track package" style="width: 160px; height: 160px; display: block; margin: 0 auto;">
                                                                </td>
                                                            </tr>
                                                            <tr>
                                                                <td align="center" style="padding-top: 12px;">
                                                                    <span style="font-size: 11px; font-weight: bold; color: #4c669a; text-transform: uppercase; letter-spacing: 1.5px;">Scan for POD</span>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                            </table>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        
                        <!-- Shipment Progress -->
                        <tr>
                            <td class="email-padding-small" style="padding: 0 32px;">
                                <h3 class="email-progress-title" style="color: #0d121b; font-size: 18px; font-weight: bold; padding-bottom: 24px; padding-top: 8px; margin: 0; font-family: Arial, Helvetica, sans-serif;">Shipment Progress</h3>
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" class="email-timeline" style="padding-left: 16px; padding-bottom: 32px;">
                                    ' . $timelineHTML . '
                                </table>
                            </td>
                        </tr>
                        
                        <!-- Footer -->
                        <tr>
                            <td class="email-footer" style="background-color: #f8f9fc; padding: 40px 32px; border-top: 1px solid #e7ebf3;">
                                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                    <tr>
                                        <td align="center" class="email-footer-links" style="padding-bottom: 24px;">
                                            <a href="' . htmlspecialchars($siteUrl) . '/contact" class="email-footer-link" style="color: #0f49bd; font-size: 14px; font-weight: bold; text-decoration: underline; padding: 0 8px; display: inline-block;">Manage Delivery</a>
                                            <span class="email-footer-separator" style="color: #d1d5db; padding: 0 8px;">|</span>
                                            <a href="' . htmlspecialchars($siteUrl) . '/contact" class="email-footer-link" style="color: #0f49bd; font-size: 14px; font-weight: bold; text-decoration: underline; padding: 0 8px; display: inline-block;">Support Center</a>
                                            <span class="email-footer-separator" style="color: #d1d5db; padding: 0 8px;">|</span>
                                            <a href="#" class="email-footer-link" style="color: #0f49bd; font-size: 14px; font-weight: bold; text-decoration: underline; padding: 0 8px; display: inline-block;">Privacy Policy</a>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td align="center">
                                            <p style="color: #4c669a; font-size: 12px; margin: 8px 0;">© ' . date('Y') . ' ' . htmlspecialchars($companyName) . ' Enterprise Solutions. All rights reserved.</p>
                                            <p style="color: #4c669a; font-size: 10px; line-height: 1.6; max-width: 448px; margin: 8px auto;">
                                                This is an automated notification. If you have any questions regarding your shipment, please contact our 24/7 priority support line at ' . htmlspecialchars($supportPhone) . '.
                                            </p>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </table>
                    
                    <!-- Secondary Info -->
                    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin-top: 24px;">
                        <tr>
                            <td align="center">
                                <p style="color: #4c669a; font-size: 12px; margin: 0;">Having trouble viewing this email? <a href="' . htmlspecialchars($trackingUrl) . '" style="text-decoration: underline; color: #0f49bd;">View in Browser</a></p>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </body>
    </html>';
    
    return $html;
}

/**
 * Keep the email failure reason (or the backup-provider note) for the next admin flash message.
 */
function rememberEmailResultForFlash(array $emailResult) {
    unset($_SESSION['email_flash_reason']);
    if (empty($emailResult['success'])) {
        $_SESSION['email_flash_reason'] = (string) ($emailResult['error'] ?? $emailResult['message'] ?? '');
    } elseif (!empty($emailResult['fallback_reason'])) {
        $_SESSION['email_flash_reason'] = 'Sent with the backup provider because the WordPress email gateway was unavailable: ' . $emailResult['fallback_reason'];
    }
}

/**
 * "sent", "uncertain" (the gateway may have sent it; not resent automatically) or "failed", for the admin redirect.
 */
function emailResultFlashStatus(array $emailResult) {
    if (!empty($emailResult['success'])) {
        return 'sent';
    }
    return !empty($emailResult['uncertain']) ? 'uncertain' : 'failed';
}

/**
 * Gateway reference for a shipment email about one tracking event.
 */
function shipmentEmailReference($shipmentId, $eventId, $resend = 0) {
    $reference = 'shipment:' . (int) $shipmentId . ':event:' . (int) $eventId;
    return $resend > 0 ? $reference . ':resend:' . (int) $resend : $reference;
}

/**
 * Latest public tracking event ID of a shipment (0 if none).
 */
function latestShipmentEventId($shipmentId) {
    global $conn;
    $stmt = $conn->prepare("SELECT id FROM tracking_events WHERE shipment_id = ? AND event_type != 'Admin Note' ORDER BY event_date DESC, id DESC LIMIT 1");
    $stmt->bind_param('i', $shipmentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int) $row['id'] : 0;
}

/**
 * Send shipment notification email to recipient.
 *
 * @param int         $shipmentId Shipment.
 * @param int|null    $eventId    Tracking event the email is about (its reference keeps retries from sending twice).
 * @param string|null $reference  Explicit gateway reference (ledger retries and deliberate resends).
 * @return array sendEmail() result
 */
function sendShipmentNotificationEmail($shipmentId, $eventId = null, $reference = null) {
    $email = buildShipmentNotificationEmail($shipmentId);
    if (!$email['success']) {
        return $email + ['error' => $email['message'] ?? 'Shipment email could not be built'];
    }

    if ($reference === null) {
        $eventId = $eventId ? (int) $eventId : latestShipmentEventId($shipmentId);
        $reference = $eventId > 0 ? shipmentEmailReference($shipmentId, $eventId) : null;
    }

    $emailResult = sendEmail($email['to'], $email['subject'], $email['body'], true, null, null, $reference);
    writeAppLog(
        'email',
        $emailResult['success'] ? 'Shipment notification sent' : (!empty($emailResult['uncertain']) ? 'Shipment notification outcome uncertain' : 'Shipment notification failed'),
        [
            'shipment_id' => $shipmentId,
            'tracking_number' => $email['tracking_number'],
            'to' => $email['to'],
            'reference' => $reference,
            'error' => $emailResult['error'] ?? null,
        ],
        $emailResult['success'] ? 'INFO' : 'ERROR'
    );

    return $emailResult;
}

/**
 * Builds the shipment notification without sending it.
 *
 * @return array success, message (on failure), to, subject, body, tracking_number
 */
function buildShipmentNotificationEmail($shipmentId) {
    global $conn;

    $stmt = $conn->prepare("SELECT * FROM shipments WHERE id = ?");
    $stmt->bind_param("i", $shipmentId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 0) {
        $stmt->close();
        writeAppLog('email', 'Shipment not found for notification', ['shipment_id' => $shipmentId], 'ERROR');
        return ['success' => false, 'message' => 'Shipment not found'];
    }

    $shipment = $result->fetch_assoc();
    $stmt->close();

    if (empty($shipment['recipient_email'])) {
        writeAppLog('email', 'Recipient email empty', ['shipment_id' => $shipmentId], 'ERROR');
        return ['success' => false, 'message' => 'Recipient email not provided'];
    }

    // Recipient emails saved through sanitizeInput may be HTML-escaped.
    $recipientEmail = html_entity_decode(trim($shipment['recipient_email']), ENT_QUOTES, 'UTF-8');
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        writeAppLog('email', 'Recipient email invalid', ['shipment_id' => $shipmentId, 'to' => $recipientEmail], 'ERROR');
        return ['success' => false, 'message' => 'Recipient email is invalid'];
    }

    $eventsStmt = $conn->prepare("SELECT * FROM tracking_events WHERE shipment_id = ? ORDER BY event_date ASC");
    $eventsStmt->bind_param("i", $shipmentId);
    $eventsStmt->execute();
    $eventsResult = $eventsStmt->get_result();

    $trackingEvents = [];
    while ($row = $eventsResult->fetch_assoc()) {
        $trackingEvents[] = $row;
    }
    $eventsStmt->close();

    $emailBody = generateShipmentEmailTemplate($shipment, $trackingEvents);

    $trackingNumber = cleanTextInput($shipment['tracking_number'] ?? '');
    $status = cleanTextInput($shipment['status'] ?? '');
    $statusLower = strtolower($status);

    if (strpos($statusLower, 'delivered') !== false) {
        $subject = 'Your Shipment Has Been Delivered - ' . $trackingNumber;
    } elseif (strpos($statusLower, 'out for delivery') !== false) {
        $subject = 'Your Shipment is Out for Delivery - ' . $trackingNumber;
    } else {
        $subject = 'Shipment Update - ' . $trackingNumber . ' - ' . $status;
    }

    return [
        'success' => true,
        'to' => $recipientEmail,
        'subject' => $subject,
        'body' => $emailBody,
        'tracking_number' => $trackingNumber,
    ];
}

/**
 * Subject and HTML body of the admin test email (sample shipment data).
 *
 * @return array [subject, body]
 */
function buildTestEmail() {
    $companyName = getCompanyName();
    $mockShipment = [
        'tracking_number' => 'TEST-' . strtoupper(substr(md5((string) time()), 0, 8)),
        'reference_number' => 'TEST-REF-' . date('Ymd'),
        'status' => 'Out for Delivery',
        'service_type' => $companyName . ' Express',
        'recipient_name' => 'Test Recipient',
        'recipient_address' => '123 Test Street',
        'recipient_city' => 'Test City',
        'recipient_state' => 'TS',
        'recipient_zip' => '12345',
        'recipient_country' => 'United States',
        'estimated_delivery' => date('Y-m-d', strtotime('+1 day')),
    ];
    $mockTrackingEvents = [
        [
            'event_type' => 'Order Processed',
            'description' => 'Shipment label created',
            'location' => 'Origin Facility',
            'event_date' => date('Y-m-d H:i:s', strtotime('-2 days')),
        ],
        [
            'event_type' => 'In Transit - Hub North',
            'description' => 'Package in transit',
            'location' => 'Distribution Center',
            'event_date' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ],
        [
            'event_type' => 'Out for Delivery',
            'description' => 'Package out for delivery',
            'location' => 'Local Facility',
            'event_date' => date('Y-m-d H:i:s'),
        ],
    ];

    $subject = 'Test Email - ' . $companyName . ' Email Configuration';
    $body = generateShipmentEmailTemplate($mockShipment, $mockTrackingEvents);

    $testNote = '
        <div style="background-color: #fbbf24; color: #1a1a1a; padding: 16px; margin-bottom: 20px; border-radius: 8px; text-align: center; font-weight: bold;">
            This is a TEST EMAIL to verify your email configuration is working correctly.
        </div>';
    $body = preg_replace('/<body\b[^>]*>/i', '$0' . str_replace(['\\', '$'], ['\\\\', '\\$'], $testNote), $body, 1);

    return [$subject, $body];
}

require_once __DIR__ . '/hub-gate.php';