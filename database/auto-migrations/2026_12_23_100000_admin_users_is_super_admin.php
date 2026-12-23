<?php
/**
 * Adds admin_users.is_super_admin and promotes the oldest admin when no super admin exists.
 * Super admins keep password access while 7th Trade Hub has the site offline.
 */

return [
    'id' => '2026_12_23_admin_users_is_super_admin',
    'description' => 'Add admin_users.is_super_admin and promote the oldest admin',
    'up' => function (mysqli $conn) {
        DatabaseAutoMigrate::ensureColumn($conn, 'admin_users', 'is_super_admin', '`is_super_admin` TINYINT(1) NOT NULL DEFAULT 0');

        $result = $conn->query('SELECT COUNT(*) AS total FROM admin_users WHERE is_super_admin = 1');
        $row = $result ? $result->fetch_assoc() : null;
        if ($result instanceof mysqli_result) {
            $result->free();
        }
        if ($row && (int) $row['total'] === 0) {
            DatabaseAutoMigrate::execOrFail($conn, 'UPDATE admin_users SET is_super_admin = 1 ORDER BY id ASC LIMIT 1', 'promote oldest admin');
        }
    },
];
