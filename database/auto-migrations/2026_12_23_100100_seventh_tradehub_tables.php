<?php
/**
 * 7th Trade Hub integration tables (settings, subscription state, nonces, credential outbox, logs).
 */

return [
    'id' => '2026_12_23_seventh_tradehub_tables',
    'description' => 'Create 7th Trade Hub integration tables',
    'up' => function (mysqli $conn) {
        require_once __DIR__ . '/../../includes/seventh-tradehub.php';
        if (!seventhTradeHubEnsureSchema($conn, true)) {
            throw new Exception('Could not create 7th Trade Hub tables: ' . $conn->error);
        }
    },
];
