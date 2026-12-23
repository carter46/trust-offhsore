<?php
/**
 * Settings API
 * Get and update site settings
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php';

/** Keys anyone may read (browser maps, branding, public contact details). */
const SETTINGS_API_PUBLIC_KEYS = [
    'google_maps_api_key',
    'company_name',
    'company_tagline',
    'primary_color',
    'secondary_color',
    'contact_email',
    'contact_phone',
    'contact_address',
];

function settingsApiIsSecretKey(string $key): bool
{
    $k = strtolower($key);
    foreach (['password', 'secret', 'token', 'smtp_', 'seventh_tradehub_', 'wp_gateway_'] as $needle) {
        if (strpos($k, $needle) !== false) {
            return true;
        }
    }
    return false;
}

function settingsApiMayRead(string $key): bool
{
    if (settingsApiIsSecretKey($key)) {
        return false;
    }
    if (in_array($key, SETTINGS_API_PUBLIC_KEYS, true)) {
        return true;
    }
    return isAdminLoggedIn();
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $key = isset($_GET['key']) ? (string) $_GET['key'] : null;

    if ($key !== null && $key !== '') {
        if (!settingsApiMayRead($key)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Forbidden']);
            exit;
        }
        echo json_encode([
            'success' => true,
            'key' => $key,
            'value' => getSetting($key),
        ]);
    } else {
        if (!isAdminLoggedIn()) {
            http_response_code(401);
            echo json_encode(['success' => false, 'error' => 'Unauthorized']);
            exit;
        }

        $stmt = $conn->prepare("SELECT setting_key, setting_value FROM settings");
        $stmt->execute();
        $result = $stmt->get_result();

        $settings = [];
        while ($row = $result->fetch_assoc()) {
            if (settingsApiIsSecretKey((string) $row['setting_key'])) {
                continue;
            }
            $settings[$row['setting_key']] = $row['setting_value'];
        }

        $stmt->close();

        echo json_encode([
            'success' => true,
            'settings' => $settings,
        ]);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Update settings (Admin only)
    if (!isAdminLoggedIn()) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }
    
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (empty($input['key']) || !isset($input['value'])) {
        http_response_code(400);
        echo json_encode(['error' => 'key and value are required']);
        exit;
    }
    
    $key = sanitizeInput($input['key']);
    $value = sanitizeInput($input['value']);

    if (stripos((string) $key, 'seventh_tradehub_') === 0) {
        http_response_code(403);
        echo json_encode(['error' => 'Use the 7th Trade Hub card in Settings']);
        exit;
    }
    
    if (updateSetting($key, $value)) {
        echo json_encode([
            'success' => true,
            'message' => 'Setting updated successfully'
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update setting']);
    }
} else {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
}
