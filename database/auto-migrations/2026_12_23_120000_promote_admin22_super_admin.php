<?php
/**
 * Makes the admin account admin22 (admin@demo.com) a super administrator.
 * Matches on both username and email so no other account is touched.
 */

return [
    'id' => '2026_12_23_promote_admin22_super_admin',
    'description' => 'Make admin22 (admin@demo.com) a super administrator',
    'up' => function (mysqli $conn) {
        DatabaseAutoMigrate::ensureColumn($conn, 'admin_users', 'is_super_admin', '`is_super_admin` TINYINT(1) NOT NULL DEFAULT 0');

        $stmt = $conn->prepare('UPDATE admin_users SET is_super_admin = 1 WHERE username = ? AND LOWER(email) = ?');
        if (!$stmt) {
            throw new Exception('Could not prepare super admin update: ' . $conn->error);
        }
        $username = 'admin22';
        $email = 'admin@demo.com';
        $stmt->bind_param('ss', $username, $email);
        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new Exception('Could not promote admin22: ' . $error);
        }
        $stmt->close();
    },
];
