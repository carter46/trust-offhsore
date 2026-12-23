<?php
/**
 * Super administrators manage admin accounts here.
 * Super admins keep password access while 7th Trade Hub has the site offline;
 * regular admins are the ones Hub Auto Login signs in.
 */
require_once __DIR__ . '/includes/admin-auth.php';
requireSuperAdmin();

$currentAdminId = (int) ($_SESSION['admin_user_id'] ?? 0);

function adminsFlash(string $type, string $message): void
{
    $_SESSION['admins_flash_' . $type] = $message;
    header('Location: /admin/admins.php');
    exit;
}

function adminsFind(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT id, username, email, is_super_admin FROM admin_users WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function adminsSuperCount(mysqli $conn): int
{
    $result = $conn->query('SELECT COUNT(*) AS total FROM admin_users WHERE is_super_admin = 1');
    $row = $result ? $result->fetch_assoc() : null;
    return (int) ($row['total'] ?? 0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValid()) {
        adminsFlash('error', 'Your session expired. Reload the page and try again.');
    }
    $action = (string) ($_POST['action'] ?? '');
    $targetId = (int) ($_POST['admin_id'] ?? 0);

    if ($action === 'add') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');

        if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
            adminsFlash('error', 'Username must be 3-50 characters: letters, numbers, dot, dash or underscore.');
        }
        if ($email === '' || strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            adminsFlash('error', 'Enter a valid email address (Hub Auto Login matches on this email).');
        }
        if (strlen($password) < 8 || strlen($password) > 255) {
            adminsFlash('error', 'Password must be at least 8 characters long.');
        }
        if (!hash_equals($password, $confirm)) {
            adminsFlash('error', 'Passwords do not match.');
        }

        $stmt = $conn->prepare("SELECT id FROM admin_users WHERE username = ? OR (email IS NOT NULL AND email != '' AND LOWER(email) = ?) LIMIT 1");
        $stmt->bind_param('ss', $username, $email);
        $stmt->execute();
        $exists = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($exists) {
            adminsFlash('error', 'An admin with that username or email already exists.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('INSERT INTO admin_users (username, password_hash, email, is_super_admin) VALUES (?, ?, ?, 0)');
        $stmt->bind_param('sss', $username, $hash, $email);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            adminsFlash('error', 'Could not create the admin account.');
        }
        writeAppLog('settings', 'Admin account created', ['by' => $currentAdminId, 'username' => $username]);
        adminsFlash('success', 'Admin "' . $username . '" created.');
    }

    $target = $targetId > 0 ? adminsFind($conn, $targetId) : null;
    if (!$target) {
        adminsFlash('error', 'Admin account not found.');
    }

    if ($action === 'grant_super') {
        $stmt = $conn->prepare('UPDATE admin_users SET is_super_admin = 1 WHERE id = ?');
        $stmt->bind_param('i', $targetId);
        $stmt->execute();
        $stmt->close();
        writeAppLog('settings', 'Super admin granted', ['by' => $currentAdminId, 'admin_id' => $targetId]);
        adminsFlash('success', '"' . $target['username'] . '" is now a super administrator.');
    }

    if ($action === 'revoke_super') {
        if (empty($target['is_super_admin'])) {
            adminsFlash('error', 'That admin is not a super administrator.');
        }
        if (adminsSuperCount($conn) <= 1) {
            adminsFlash('error', 'There must always be at least one super administrator.');
        }
        $stmt = $conn->prepare('UPDATE admin_users SET is_super_admin = 0 WHERE id = ?');
        $stmt->bind_param('i', $targetId);
        $stmt->execute();
        $stmt->close();
        writeAppLog('settings', 'Super admin revoked', ['by' => $currentAdminId, 'admin_id' => $targetId]);
        if ($targetId === $currentAdminId) {
            $_SESSION['admin_is_super'] = false;
            $_SESSION['flash_error'] = 'You are no longer a super administrator.';
            header('Location: /admin/dashboard.php');
            exit;
        }
        adminsFlash('success', '"' . $target['username'] . '" is now a regular admin.');
    }

    if ($action === 'set_password') {
        $password = (string) ($_POST['password'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 255) {
            adminsFlash('error', 'Password must be at least 8 characters long.');
        }
        if (!empty($target['is_super_admin']) && $targetId !== $currentAdminId) {
            adminsFlash('error', 'Super administrators change their own password from Profile.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?');
        $stmt->bind_param('si', $hash, $targetId);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            adminsFlash('error', 'Could not save the new password.');
        }
        writeAppLog('settings', 'Admin password set by super admin', ['by' => $currentAdminId, 'admin_id' => $targetId]);
        seventhTradeHubMaybeSyncOwnedAdminCredentials($targetId, '', '', $password);
        adminsFlash('success', 'Password updated for "' . $target['username'] . '".');
    }

    if ($action === 'delete') {
        if ($targetId === $currentAdminId) {
            adminsFlash('error', 'You cannot delete your own account.');
        }
        if (!empty($target['is_super_admin'])) {
            adminsFlash('error', 'Revoke super administrator access before deleting this account.');
        }
        $stmt = $conn->prepare('DELETE FROM admin_users WHERE id = ? AND is_super_admin = 0');
        $stmt->bind_param('i', $targetId);
        $stmt->execute();
        $stmt->close();
        writeAppLog('settings', 'Admin account deleted', ['by' => $currentAdminId, 'admin_id' => $targetId, 'username' => $target['username']], 'WARN');
        adminsFlash('success', 'Admin "' . $target['username'] . '" deleted.');
    }

    adminsFlash('error', 'Unknown action.');
}

$success = (string) ($_SESSION['admins_flash_success'] ?? '');
$error = (string) ($_SESSION['admins_flash_error'] ?? '');
unset($_SESSION['admins_flash_success'], $_SESSION['admins_flash_error']);

$admins = [];
$result = $conn->query('SELECT id, username, email, is_super_admin, last_login, created_at FROM admin_users ORDER BY is_super_admin DESC, id ASC');
if ($result) {
    $admins = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
}
$superCount = 0;
foreach ($admins as $row) {
    $superCount += !empty($row['is_super_admin']) ? 1 : 0;
}
$hubIntegration = seventhTradeHubGetIntegration();
$hubAdminEmail = strtolower(trim((string) ($hubIntegration['expected_admin_email'] ?? '')));

include __DIR__ . '/includes/admin-header.php';

$inputClass = 'w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded bg-white dark:bg-background-dark text-gray-800 dark:text-white focus:ring-2 focus:ring-primary';
?>
<div class="mb-8">
    <h1 class="text-3xl font-light text-gray-800 dark:text-white mb-2">Admins</h1>
    <p class="text-gray-600 dark:text-gray-400">Super administrators manage admin accounts and keep access while 7th Trade Hub has the site offline. Regular admins are signed in by Hub Auto Login (matched by email).</p>
</div>

<?php if ($success): ?>
    <div class="bg-green-100 dark:bg-green-900 text-green-700 dark:text-green-200 px-4 py-3 rounded mb-6"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="bg-red-100 dark:bg-red-900 text-red-700 dark:text-red-200 px-4 py-3 rounded mb-6"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="bg-white dark:bg-surface-dark rounded-lg shadow mb-6 overflow-x-auto">
    <table class="min-w-full text-sm">
        <thead class="bg-gray-50 dark:bg-gray-800 text-left text-gray-600 dark:text-gray-300">
            <tr>
                <th class="px-4 py-3">Username</th>
                <th class="px-4 py-3">Email</th>
                <th class="px-4 py-3">Role</th>
                <th class="px-4 py-3">Last login</th>
                <th class="px-4 py-3">Actions</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
        <?php foreach ($admins as $row):
            $rowId = (int) $row['id'];
            $rowSuper = !empty($row['is_super_admin']);
            $isHubAdmin = $hubAdminEmail !== '' && strtolower((string) $row['email']) === $hubAdminEmail;
        ?>
            <tr class="text-gray-800 dark:text-gray-200 align-top">
                <td class="px-4 py-3 font-medium">
                    <?php echo htmlspecialchars($row['username']); ?>
                    <?php if ($rowId === $currentAdminId): ?><span class="text-xs text-gray-500">(you)</span><?php endif; ?>
                </td>
                <td class="px-4 py-3">
                    <?php echo htmlspecialchars((string) $row['email']); ?>
                    <?php if ($isHubAdmin): ?><span class="ml-1 inline-block rounded bg-blue-100 px-2 py-0.5 text-xs text-blue-800">Hub admin</span><?php endif; ?>
                </td>
                <td class="px-4 py-3">
                    <?php if ($rowSuper): ?>
                        <span class="inline-block rounded bg-purple-100 px-2 py-0.5 text-xs font-semibold text-purple-800">Super admin</span>
                    <?php else: ?>
                        <span class="inline-block rounded bg-gray-100 px-2 py-0.5 text-xs text-gray-700">Admin</span>
                    <?php endif; ?>
                </td>
                <td class="px-4 py-3 text-gray-500"><?php echo $row['last_login'] ? htmlspecialchars(formatDateTime($row['last_login'])) : 'Never'; ?></td>
                <td class="px-4 py-3">
                    <div class="flex flex-wrap gap-2">
                        <?php if ($rowSuper): ?>
                            <?php if ($superCount > 1): ?>
                            <form method="POST" onsubmit="return confirm('Make this account a regular admin?');">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="revoke_super">
                                <input type="hidden" name="admin_id" value="<?php echo $rowId; ?>">
                                <button class="rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Revoke super</button>
                            </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <form method="POST" onsubmit="return confirm('Give this account super administrator access?');">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="grant_super">
                                <input type="hidden" name="admin_id" value="<?php echo $rowId; ?>">
                                <button class="rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Make super</button>
                            </form>
                            <form method="POST" class="flex gap-1">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="set_password">
                                <input type="hidden" name="admin_id" value="<?php echo $rowId; ?>">
                                <input type="password" name="password" minlength="8" required placeholder="New password" class="w-36 rounded border border-gray-300 px-2 py-1 text-xs">
                                <button class="rounded border border-gray-300 px-3 py-1 text-xs hover:bg-gray-50">Set</button>
                            </form>
                            <?php if ($rowId !== $currentAdminId): ?>
                            <form method="POST" onsubmit="return confirm('Delete this admin account?');">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="admin_id" value="<?php echo $rowId; ?>">
                                <button class="rounded border border-red-300 px-3 py-1 text-xs text-red-700 hover:bg-red-50">Delete</button>
                            </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="bg-white dark:bg-surface-dark rounded-lg shadow p-6">
    <h2 class="text-xl font-bold text-gray-800 dark:text-white mb-1">Add admin</h2>
    <p class="text-sm text-gray-500 mb-4">New accounts are regular admins. Use the same email as the admin email on 7th Trade Hub so Hub Auto Login can sign this account in.</p>
    <form method="POST" class="grid gap-4 md:grid-cols-2">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="add">
        <div>
            <label class="block text-sm font-bold text-gray-700 dark:text-gray-300 mb-2" for="username">Username</label>
            <input type="text" id="username" name="username" required maxlength="50" class="<?php echo $inputClass; ?>">
        </div>
        <div>
            <label class="block text-sm font-bold text-gray-700 dark:text-gray-300 mb-2" for="email">Email</label>
            <input type="email" id="email" name="email" required maxlength="100" class="<?php echo $inputClass; ?>">
        </div>
        <div>
            <label class="block text-sm font-bold text-gray-700 dark:text-gray-300 mb-2" for="password">Password</label>
            <input type="password" id="password" name="password" required minlength="8" class="<?php echo $inputClass; ?>">
        </div>
        <div>
            <label class="block text-sm font-bold text-gray-700 dark:text-gray-300 mb-2" for="password_confirm">Confirm password</label>
            <input type="password" id="password_confirm" name="password_confirm" required minlength="8" class="<?php echo $inputClass; ?>">
        </div>
        <div class="md:col-span-2">
            <button type="submit" class="bg-primary hover:bg-primary-dark text-white font-bold py-3 px-8 rounded uppercase tracking-wide transition-colors">Add admin</button>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/admin-footer.php'; ?>
