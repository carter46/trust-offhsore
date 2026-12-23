<?php
/**
 * Super administrators manage admin accounts here, including their own.
 * Super admins keep password access while 7th Trade Hub has the site offline;
 * regular admins are the ones Hub Auto Login signs in.
 */
require_once __DIR__ . '/includes/admin-auth.php';
requireSuperAdmin();

$currentAdminId = (int) ($_SESSION['admin_user_id'] ?? 0);

function adminsFlash(string $type, string $message, string $anchor = ''): void
{
    $_SESSION[($anchor === 'seventh-tradehub' ? 'admins_hub_flash_' : 'admins_flash_') . $type] = $message;
    header('Location: /admin/admins.php' . ($anchor !== '' ? '#' . $anchor : ''));
    exit;
}

function adminsFind(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare('SELECT id, username, email, password_hash, is_super_admin FROM admin_users WHERE id = ? LIMIT 1');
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

function adminsTaken(mysqli $conn, string $username, string $email, int $exceptId): bool
{
    $stmt = $conn->prepare("SELECT id FROM admin_users WHERE id <> ? AND (username = ? OR (email IS NOT NULL AND email != '' AND LOWER(email) = ?)) LIMIT 1");
    $stmt->bind_param('iss', $exceptId, $username, $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (bool) $row;
}

function adminsValidateIdentity(string $username, string $email): ?string
{
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        return 'Username must be 3-50 characters: letters, numbers, dot, dash or underscore.';
    }
    if ($email === '' || strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return 'Enter a valid email address (Hub Auto Login matches on this email).';
    }
    return null;
}

function adminsValidatePassword(string $password, string $confirm): ?string
{
    if (strlen($password) < 8 || strlen($password) > 255) {
        return 'Password must be at least 8 characters long.';
    }
    if (!hash_equals($password, $confirm)) {
        return 'Passwords do not match.';
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfValid()) {
        adminsFlash('error', 'Your session expired. Reload the page and try again.');
    }
    $action = (string) ($_POST['action'] ?? '');
    $targetId = (int) ($_POST['admin_id'] ?? 0);

    if ($action === 'hub_save') {
        $hubIntegrationId = trim((string) ($_POST['hub_integration_id'] ?? ''));
        $hubEmail = trim((string) ($_POST['hub_expected_admin_email'] ?? ''));
        $hubUrl = trim((string) ($_POST['hub_url'] ?? ''));
        if ($hubEmail !== '' && !filter_var($hubEmail, FILTER_VALIDATE_EMAIL)) {
            adminsFlash('error', 'Hub admin email is not a valid email address.', 'seventh-tradehub');
        }
        if ($hubUrl !== '' && !preg_match('#^https://#i', $hubUrl)) {
            adminsFlash('error', 'Hub URL must start with https://', 'seventh-tradehub');
        }
        if ($hubIntegrationId !== '' && !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $hubIntegrationId)) {
            adminsFlash('error', 'Integration ID looks wrong. Copy it from 7th Trade Hub.', 'seventh-tradehub');
        }
        $saved = seventhTradeHubSaveIntegration([
            'integration_id' => $hubIntegrationId,
            'client_id' => $_POST['hub_client_id'] ?? '',
            'client_secret' => $_POST['hub_client_secret'] ?? '',
            'webhook_secret' => $_POST['hub_webhook_secret'] ?? '',
            'expected_admin_email' => $hubEmail,
            'enabled' => !empty($_POST['hub_enabled']),
            'hub_url' => $hubUrl,
        ]);
        if (!$saved) {
            adminsFlash('error', 'Could not save 7th Trade Hub settings.', 'seventh-tradehub');
        }
        writeAppLog('settings', '7th Trade Hub settings saved', ['admin_id' => $currentAdminId]);
        adminsFlash('success', '7th Trade Hub settings saved.', 'seventh-tradehub');
    }
    if ($action === 'hub_pull' || $action === 'hub_ping') {
        $hubResult = $action === 'hub_pull' ? seventhTradeHubPullSubscription(10) : seventhTradeHubSendWebhookPing();
        adminsFlash(!empty($hubResult['ok']) ? 'success' : 'error', (string) ($hubResult['message'] ?? ''), 'seventh-tradehub');
    }

    if ($action === 'add') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $makeSuper = ($_POST['role'] ?? '') === 'super_admin' ? 1 : 0;

        $problem = adminsValidateIdentity($username, $email) ?? adminsValidatePassword($password, (string) ($_POST['password_confirm'] ?? ''));
        if ($problem !== null) {
            adminsFlash('error', $problem);
        }
        if (adminsTaken($conn, $username, $email, 0)) {
            adminsFlash('error', 'An admin with that username or email already exists.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('INSERT INTO admin_users (username, password_hash, email, is_super_admin) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('sssi', $username, $hash, $email, $makeSuper);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            adminsFlash('error', 'Could not create the admin account.');
        }
        writeAppLog('settings', 'Admin account created', ['by' => $currentAdminId, 'username' => $username, 'super' => $makeSuper]);
        adminsFlash('success', ($makeSuper ? 'Super admin' : 'Admin') . ' "' . $username . '" created.');
    }

    $target = $targetId > 0 ? adminsFind($conn, $targetId) : null;
    if (!$target) {
        adminsFlash('error', 'Admin account not found.');
    }
    $isSelf = $targetId === $currentAdminId;
    $targetIsSuper = !empty($target['is_super_admin']);

    if ($action === 'edit') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $makeSuper = ($_POST['role'] ?? '') === 'super_admin';

        $problem = adminsValidateIdentity($username, $email);
        if ($problem !== null) {
            adminsFlash('error', $problem);
        }
        if (adminsTaken($conn, $username, $email, $targetId)) {
            adminsFlash('error', 'Another admin already uses that username or email.');
        }
        if ($targetIsSuper && !$makeSuper && adminsSuperCount($conn) <= 1) {
            adminsFlash('error', 'There must always be at least one super administrator.');
        }

        $previousEmail = strtolower(trim((string) $target['email']));
        $superFlag = $makeSuper ? 1 : 0;
        $stmt = $conn->prepare('UPDATE admin_users SET username = ?, email = ?, is_super_admin = ? WHERE id = ?');
        $stmt->bind_param('ssii', $username, $email, $superFlag, $targetId);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            adminsFlash('error', 'Could not save the changes.');
        }
        writeAppLog('settings', 'Admin account edited', ['by' => $currentAdminId, 'admin_id' => $targetId, 'super' => $superFlag]);

        if ($previousEmail !== $email) {
            seventhTradeHubMaybeSyncOwnedAdminCredentials($targetId, $previousEmail, $email, '');
        }
        if ($isSelf) {
            $_SESSION['admin_username'] = $username;
            if (!$makeSuper) {
                $_SESSION['admin_is_super'] = false;
                $_SESSION['flash_error'] = 'Your account is now a regular admin, so you can no longer manage admins.';
                header('Location: /admin/dashboard.php');
                exit;
            }
        }
        adminsFlash('success', 'Saved changes for "' . $username . '".');
    }

    if ($action === 'set_password') {
        $password = (string) ($_POST['password'] ?? '');
        $problem = adminsValidatePassword($password, (string) ($_POST['password_confirm'] ?? ''));
        if ($problem !== null) {
            adminsFlash('error', $problem);
        }
        if ($isSelf && !password_verify((string) ($_POST['current_password'] ?? ''), (string) $target['password_hash'])) {
            adminsFlash('error', 'Your current password is incorrect.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?');
        $stmt->bind_param('si', $hash, $targetId);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            adminsFlash('error', 'Could not save the new password.');
        }
        writeAppLog('settings', 'Admin password changed from Admins page', ['by' => $currentAdminId, 'admin_id' => $targetId]);
        seventhTradeHubMaybeSyncOwnedAdminCredentials($targetId, '', '', $password);
        adminsFlash('success', $isSelf ? 'Your password has been changed.' : 'Password updated for "' . $target['username'] . '".');
    }

    if ($action === 'delete') {
        if ($isSelf) {
            adminsFlash('error', 'You cannot delete your own account.');
        }
        if ($targetIsSuper) {
            adminsFlash('error', 'Change this account to a regular admin before deleting it.');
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
$hubSuccess = (string) ($_SESSION['admins_hub_flash_success'] ?? '');
$hubError = (string) ($_SESSION['admins_hub_flash_error'] ?? '');
unset($_SESSION['admins_flash_success'], $_SESSION['admins_flash_error'], $_SESSION['admins_hub_flash_success'], $_SESSION['admins_hub_flash_error']);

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
$hubRow = seventhTradeHubGetIntegration() ?: [];
$hubAdminEmail = strtolower(trim((string) ($hubRow['expected_admin_email'] ?? '')));
$hubOperational = seventhTradeHubIntegrationIsOperational($hubRow);
$hubSubscription = !empty($hubRow['integration_id']) ? seventhTradeHubGetSubscription(trim((string) $hubRow['integration_id'])) : null;
$hubShutdown = seventhTradeHubIsOwnedSiteShutdown();
$hubLogs = seventhTradeHubRecentLogs(15);
$siteBase = ((!empty($isHttps) || (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off')) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'your-domain.com');

include __DIR__ . '/includes/admin-header.php';

$inputClass = 'w-full px-4 py-2.5 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-background-dark text-gray-800 dark:text-white focus:ring-2 focus:ring-primary focus:border-primary';
$labelClass = 'block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-1.5';
?>
<div class="mb-8 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
    <div>
        <h1 class="text-3xl font-light text-gray-800 dark:text-white mb-2">Admins</h1>
        <p class="text-gray-600 dark:text-gray-400 max-w-2xl">Super administrators manage every admin account here, including their own, and keep access while 7th Trade Hub has the site offline. Regular admins are signed in by Hub Auto Login (matched by email).</p>
    </div>
    <button type="button" data-modal-open="addAdminModal" class="inline-flex items-center justify-center gap-2 bg-primary hover:bg-primary-dark text-white font-semibold py-2.5 px-5 rounded-lg transition-colors">
        <span class="material-icons-outlined text-[20px]">person_add</span> Add admin
    </button>
</div>

<?php if ($success): ?>
    <div class="flex items-center gap-2 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-lg mb-6">
        <span class="material-icons-outlined text-[20px]">check_circle</span> <?php echo htmlspecialchars($success); ?>
    </div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="flex items-center gap-2 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg mb-6">
        <span class="material-icons-outlined text-[20px]">error_outline</span> <?php echo htmlspecialchars($error); ?>
    </div>
<?php endif; ?>

<div class="bg-white dark:bg-surface-dark rounded-xl shadow">
    <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100 dark:border-gray-700">
        <h2 class="text-lg font-semibold text-gray-800 dark:text-white">Administrators (<?php echo count($admins); ?>)</h2>
        <span class="text-xs text-gray-500"><?php echo $superCount; ?> super admin<?php echo $superCount === 1 ? '' : 's'; ?></span>
    </div>
    <ul class="divide-y divide-gray-100 dark:divide-gray-700">
    <?php foreach ($admins as $row):
        $rowId = (int) $row['id'];
        $rowSuper = !empty($row['is_super_admin']);
        $rowSelf = $rowId === $currentAdminId;
        $rowEmail = (string) $row['email'];
        $isHubAdmin = $hubAdminEmail !== '' && strtolower($rowEmail) === $hubAdminEmail;
        $canDelete = !$rowSelf && !$rowSuper;
        $rowData = htmlspecialchars(json_encode([
            'id' => $rowId,
            'username' => (string) $row['username'],
            'email' => $rowEmail,
            'super' => $rowSuper,
            'self' => $rowSelf,
            'lastSuper' => $rowSuper && $superCount <= 1,
        ]), ENT_QUOTES, 'UTF-8');
        $initial = strtoupper(substr((string) $row['username'], 0, 1));
    ?>
        <li class="flex items-center gap-4 px-6 py-4">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full <?php echo $rowSuper ? 'bg-amber-100 text-amber-700' : 'bg-primary/10 text-primary'; ?> font-semibold">
                <?php echo htmlspecialchars($initial); ?>
            </div>
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-semibold text-gray-800 dark:text-white"><?php echo htmlspecialchars($row['username']); ?></span>
                    <?php if ($rowSuper): ?>
                        <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800"><span class="material-icons-outlined text-[14px]">workspace_premium</span> Super admin</span>
                    <?php else: ?>
                        <span class="rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700">Admin</span>
                    <?php endif; ?>
                    <?php if ($rowSelf): ?>
                        <span class="rounded-full bg-primary px-2.5 py-0.5 text-xs font-semibold text-white">You</span>
                    <?php endif; ?>
                    <?php if ($isHubAdmin): ?>
                        <span class="rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-800">Hub admin</span>
                    <?php endif; ?>
                </div>
                <div class="mt-0.5 truncate text-sm text-gray-600 dark:text-gray-400"><?php echo $rowEmail !== '' ? htmlspecialchars($rowEmail) : '<span class="italic">No email</span>'; ?></div>
                <div class="mt-0.5 text-xs text-gray-400">
                    Added <?php echo htmlspecialchars(formatDate($row['created_at'], 'M j, Y')); ?>
                    · Last login <?php echo $row['last_login'] ? htmlspecialchars(formatDateTime($row['last_login'], 'M j, Y g:i A')) : 'never'; ?>
                </div>
            </div>
            <div class="relative" data-menu>
                <button type="button" data-menu-toggle aria-haspopup="true" aria-expanded="false" title="Actions"
                        class="flex h-9 w-9 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-800 dark:hover:bg-gray-700">
                    <span class="material-icons-outlined">more_vert</span>
                </button>
                <div data-menu-panel class="fixed z-[900] hidden w-52 overflow-hidden rounded-lg border border-gray-100 bg-white py-1 shadow-lg dark:border-gray-700 dark:bg-surface-dark">
                    <button type="button" data-action="edit" data-admin="<?php echo $rowData; ?>" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700">
                        <span class="material-icons-outlined text-[18px]">edit</span> Edit
                    </button>
                    <button type="button" data-action="password" data-admin="<?php echo $rowData; ?>" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-700">
                        <span class="material-icons-outlined text-[18px]">lock_reset</span> <?php echo $rowSelf ? 'Change my password' : 'Set new password'; ?>
                    </button>
                    <?php if ($canDelete): ?>
                    <div class="my-1 border-t border-gray-100 dark:border-gray-700"></div>
                    <button type="button" data-action="delete" data-admin="<?php echo $rowData; ?>" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-red-600 hover:bg-red-50">
                        <span class="material-icons-outlined text-[18px]">delete</span> Delete
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
</div>

<!-- 7th Trade Hub integration -->
<div id="seventh-tradehub" class="mt-8 bg-white dark:bg-surface-dark rounded-xl shadow scroll-mt-20">
    <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4 border-b border-gray-100 dark:border-gray-700">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white"><span class="material-icons-outlined">hub</span> 7th Trade Hub Integration</h2>
        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold <?php echo $hubOperational ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700'; ?>"><?php echo $hubOperational ? 'Enabled' : (!empty($hubRow['enabled']) ? 'Incomplete' : 'Disabled'); ?></span>
    </div>
    <div class="px-6 py-5">
        <?php if ($hubSuccess): ?>
            <div class="mb-5 flex items-center gap-2 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-green-800">
                <span class="material-icons-outlined text-[20px]">check_circle</span> <?php echo htmlspecialchars($hubSuccess); ?>
            </div>
        <?php endif; ?>
        <?php if ($hubError): ?>
            <div class="mb-5 flex items-center gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-red-800">
                <span class="material-icons-outlined text-[20px]">error_outline</span> <?php echo htmlspecialchars($hubError); ?>
            </div>
        <?php endif; ?>
        <p class="mb-5 text-sm text-gray-600 dark:text-gray-400">
            Connects this website to its 7th Trade Hub subscription. When Hub shuts the site down or the subscription expires,
            visitors see "Session expired" and regular admins see a renewal notice. Super administrators keep access.
            If Hub cannot be reached, the site stays as it was.
        </p>

        <div class="mb-6 grid gap-3 text-sm sm:grid-cols-3">
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs uppercase text-gray-500">Subscription</div>
                <div class="font-semibold text-gray-800 dark:text-gray-100"><?php echo htmlspecialchars($hubSubscription['status'] ?? 'Not synced yet'); ?></div>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-xs uppercase text-gray-500">Expires (UTC)</div>
                <div class="font-semibold text-gray-800 dark:text-gray-100"><?php echo htmlspecialchars($hubSubscription['expires_at'] ?? '—'); ?></div>
                <div class="text-xs text-gray-500">Last sync: <?php echo htmlspecialchars($hubSubscription['last_sync_at'] ?? 'never'); ?></div>
            </div>
            <div class="rounded-lg border p-3 <?php echo $hubShutdown ? 'border-red-300 bg-red-50' : 'border-gray-200 dark:border-gray-700'; ?>">
                <div class="text-xs uppercase text-gray-500">Site</div>
                <div class="font-semibold <?php echo $hubShutdown ? 'text-red-700' : 'text-green-700'; ?>"><?php echo $hubShutdown ? 'Offline' : 'Online'; ?></div>
            </div>
        </div>

        <div class="mb-6 space-y-1 rounded-lg bg-gray-50 p-4 text-xs text-gray-700 dark:bg-gray-800 dark:text-gray-300">
            <div class="mb-1 text-sm font-semibold">Site URL to enter on 7th Trade Hub</div>
            <div><code><?php echo htmlspecialchars($siteBase); ?></code></div>
            <div class="text-gray-500">Hub calls <code>/api/7th-tradehub/v1/health</code>, <code>/api/7th-tradehub/v1/subscription/sync</code> and opens <code>/auth/7th-tradehub/demo/consume</code> for Auto Login.</div>
        </div>

        <form method="POST" class="grid gap-4 md:grid-cols-2" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="hub_save">
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_integration_id">Integration ID</label>
                <input type="text" id="hub_integration_id" name="hub_integration_id" value="<?php echo htmlspecialchars((string) ($hubRow['integration_id'] ?? '')); ?>" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_client_id">Client ID</label>
                <input type="text" id="hub_client_id" name="hub_client_id" value="<?php echo htmlspecialchars((string) ($hubRow['client_id'] ?? '')); ?>" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_client_secret">Client Secret</label>
                <input type="password" id="hub_client_secret" name="hub_client_secret" value="" autocomplete="new-password"
                       placeholder="<?php echo !empty($hubRow['client_secret_enc']) ? 'Saved — leave blank to keep' : 'Paste from 7th Trade Hub'; ?>" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_webhook_secret">Webhook Secret</label>
                <input type="password" id="hub_webhook_secret" name="hub_webhook_secret" value="" autocomplete="new-password"
                       placeholder="<?php echo !empty($hubRow['webhook_secret_enc']) ? 'Saved — leave blank to keep' : 'Paste from 7th Trade Hub'; ?>" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_expected_admin_email">Hub admin email</label>
                <input type="email" id="hub_expected_admin_email" name="hub_expected_admin_email" value="<?php echo htmlspecialchars((string) ($hubRow['expected_admin_email'] ?? '')); ?>" class="<?php echo $inputClass; ?>">
                <p class="mt-1 text-xs text-gray-500">The regular admin Hub Auto Login signs in. Must match a regular admin listed above.</p>
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="hub_url">Hub URL</label>
                <input type="url" id="hub_url" name="hub_url" value="<?php echo htmlspecialchars(seventhTradeHubHubUrl()); ?>" class="<?php echo $inputClass; ?>">
            </div>
            <div class="md:col-span-2">
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                    <input type="checkbox" name="hub_enabled" value="1" <?php echo !empty($hubRow['enabled']) ? 'checked' : ''; ?>>
                    Enable 7th Trade Hub integration
                </label>
            </div>
            <div class="md:col-span-2 flex flex-wrap items-center gap-3">
                <button type="submit" class="rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-white hover:bg-primary-dark">Save Hub settings</button>
                <button type="submit" form="hubPullForm" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">Pull subscription from Hub</button>
                <button type="submit" form="hubPingForm" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800">Send webhook ping</button>
            </div>
        </form>
        <form id="hubPullForm" method="POST" class="hidden">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="hub_pull">
        </form>
        <form id="hubPingForm" method="POST" class="hidden">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="hub_ping">
        </form>

        <h3 class="mt-8 mb-2 text-sm font-semibold text-gray-800 dark:text-white">Recent activity</h3>
        <?php if (empty($hubLogs)): ?>
            <p class="text-sm text-gray-500">Nothing yet.</p>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="min-w-full text-xs">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-gray-600 dark:border-gray-700 dark:text-gray-300">
                            <th class="py-2 pr-4">When (UTC)</th>
                            <th class="py-2 pr-4">Direction</th>
                            <th class="py-2 pr-4">Action</th>
                            <th class="py-2 pr-4">Result</th>
                            <th class="py-2">Message</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($hubLogs as $log): ?>
                        <tr class="border-b border-gray-100 align-top dark:border-gray-800">
                            <td class="whitespace-nowrap py-1 pr-4 text-gray-600"><?php echo htmlspecialchars((string) $log['created_at']); ?></td>
                            <td class="whitespace-nowrap py-1 pr-4"><?php echo htmlspecialchars(str_replace('_', ' ', (string) $log['direction'])); ?></td>
                            <td class="whitespace-nowrap py-1 pr-4"><?php echo htmlspecialchars(str_replace('_', ' ', (string) $log['action'])); ?></td>
                            <td class="whitespace-nowrap py-1 pr-4 <?php echo !empty($log['ok']) ? 'text-green-700' : 'text-red-700'; ?>"><?php echo !empty($log['ok']) ? 'OK' : 'Failed'; ?><?php echo $log['http_status'] ? ' (' . (int) $log['http_status'] . ')' : ''; ?></td>
                            <td class="py-1 text-gray-700 dark:text-gray-300"><?php echo htmlspecialchars((string) $log['message']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add admin -->
<div id="addAdminModal" data-modal class="fixed inset-0 z-[1000] hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-lg rounded-xl bg-white shadow-2xl dark:bg-surface-dark">
        <div class="flex items-center justify-between border-b border-gray-100 px-6 py-4 dark:border-gray-700">
            <h3 class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white"><span class="material-icons-outlined">person_add</span> Add admin</h3>
            <button type="button" data-modal-close class="rounded-full p-1 text-gray-500 hover:bg-gray-100"><span class="material-icons-outlined">close</span></button>
        </div>
        <form method="POST" class="space-y-4 px-6 py-5" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="<?php echo $labelClass; ?>" for="add_username">Username</label>
                    <input type="text" id="add_username" name="username" required maxlength="50" class="<?php echo $inputClass; ?>">
                </div>
                <div>
                    <label class="<?php echo $labelClass; ?>" for="add_email">Email</label>
                    <input type="email" id="add_email" name="email" required maxlength="100" class="<?php echo $inputClass; ?>">
                </div>
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="add_role">Role</label>
                <select id="add_role" name="role" class="<?php echo $inputClass; ?>">
                    <option value="admin">Admin</option>
                    <option value="super_admin">Super admin</option>
                </select>
                <p class="mt-1 text-xs text-gray-500">Use a regular admin with the same email as on 7th Trade Hub for Hub Auto Login.</p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="<?php echo $labelClass; ?>" for="add_password">Password</label>
                    <input type="password" id="add_password" name="password" required minlength="8" autocomplete="new-password" class="<?php echo $inputClass; ?>">
                </div>
                <div>
                    <label class="<?php echo $labelClass; ?>" for="add_password_confirm">Confirm password</label>
                    <input type="password" id="add_password_confirm" name="password_confirm" required minlength="8" autocomplete="new-password" class="<?php echo $inputClass; ?>">
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-2">
                <button type="button" data-modal-close class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200">Cancel</button>
                <button type="submit" class="rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-white hover:bg-primary-dark">Add admin</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit admin -->
<div id="editAdminModal" data-modal class="fixed inset-0 z-[1000] hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-lg rounded-xl bg-white shadow-2xl dark:bg-surface-dark">
        <div class="flex items-center justify-between border-b border-gray-100 px-6 py-4 dark:border-gray-700">
            <h3 class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white"><span class="material-icons-outlined">edit</span> <span data-edit-title>Edit admin</span></h3>
            <button type="button" data-modal-close class="rounded-full p-1 text-gray-500 hover:bg-gray-100"><span class="material-icons-outlined">close</span></button>
        </div>
        <form method="POST" class="space-y-4 px-6 py-5" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="admin_id" data-field="id">
            <div>
                <label class="<?php echo $labelClass; ?>" for="edit_username">Username</label>
                <input type="text" id="edit_username" name="username" data-field="username" required maxlength="50" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="edit_email">Email</label>
                <input type="email" id="edit_email" name="email" data-field="email" required maxlength="100" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="edit_role">Role</label>
                <select id="edit_role" name="role" data-field="role" class="<?php echo $inputClass; ?>">
                    <option value="admin">Admin</option>
                    <option value="super_admin">Super admin</option>
                </select>
                <p class="mt-1 hidden text-xs text-amber-700" data-last-super-note>This is the only super admin, so it must stay a super admin.</p>
                <p class="mt-1 hidden text-xs text-amber-700" data-self-note>Changing your own role to Admin removes your access to this page.</p>
            </div>
            <div class="flex justify-end gap-3 pt-2">
                <button type="button" data-modal-close class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200">Cancel</button>
                <button type="submit" class="rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-white hover:bg-primary-dark">Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Set new password -->
<div id="passwordModal" data-modal class="fixed inset-0 z-[1000] hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-xl bg-white shadow-2xl dark:bg-surface-dark">
        <div class="flex items-center justify-between border-b border-gray-100 px-6 py-4 dark:border-gray-700">
            <h3 class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white"><span class="material-icons-outlined">lock_reset</span> <span data-password-title>Set new password</span></h3>
            <button type="button" data-modal-close class="rounded-full p-1 text-gray-500 hover:bg-gray-100"><span class="material-icons-outlined">close</span></button>
        </div>
        <form method="POST" class="space-y-4 px-6 py-5" autocomplete="off">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="set_password">
            <input type="hidden" name="admin_id" data-field="id">
            <div class="hidden" data-current-wrap>
                <label class="<?php echo $labelClass; ?>" for="current_password">Current password</label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" class="<?php echo $inputClass; ?>">
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="new_password">New password</label>
                <input type="password" id="new_password" name="password" required minlength="8" autocomplete="new-password" class="<?php echo $inputClass; ?>">
                <p class="mt-1 text-xs text-gray-500">At least 8 characters.</p>
            </div>
            <div>
                <label class="<?php echo $labelClass; ?>" for="new_password_confirm">Confirm new password</label>
                <input type="password" id="new_password_confirm" name="password_confirm" required minlength="8" autocomplete="new-password" class="<?php echo $inputClass; ?>">
                <p class="mt-1 hidden text-xs text-red-600" data-mismatch>Passwords do not match.</p>
            </div>
            <div class="flex justify-end gap-3 pt-2">
                <button type="button" data-modal-close class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200">Cancel</button>
                <button type="submit" class="rounded-lg bg-primary px-5 py-2.5 text-sm font-semibold text-white hover:bg-primary-dark">Save password</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete admin -->
<div id="deleteModal" data-modal class="fixed inset-0 z-[1000] hidden items-center justify-center bg-black/50 p-4">
    <div class="w-full max-w-md rounded-xl bg-white shadow-2xl dark:bg-surface-dark">
        <div class="px-6 py-5">
            <h3 class="flex items-center gap-2 text-lg font-semibold text-gray-800 dark:text-white"><span class="material-icons-outlined text-red-600">warning</span> Delete admin</h3>
            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">Delete <strong data-delete-name></strong>? They will no longer be able to sign in. This cannot be undone.</p>
        </div>
        <form method="POST" class="flex justify-end gap-3 border-t border-gray-100 px-6 py-4 dark:border-gray-700">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="admin_id" data-field="id">
            <button type="button" data-modal-close class="rounded-lg border border-gray-300 px-5 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200">Cancel</button>
            <button type="submit" class="rounded-lg bg-red-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-red-700">Delete</button>
        </form>
    </div>
</div>

<script>
(function () {
    function closeMenus(except) {
        document.querySelectorAll('[data-menu-panel]').forEach(function (panel) {
            if (panel !== except) {
                panel.classList.add('hidden');
                var toggle = panel.parentElement.querySelector('[data-menu-toggle]');
                if (toggle) toggle.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Fixed to the viewport so card edges never clip it; flips up near the bottom of the screen.
    function positionMenu(toggle, panel) {
        var rect = toggle.getBoundingClientRect();
        var gap = 4;
        var width = panel.offsetWidth;
        var height = panel.offsetHeight;
        var left = Math.min(Math.max(8, rect.right - width), window.innerWidth - width - 8);
        var top = rect.bottom + gap;
        if (top + height > window.innerHeight - 8 && rect.top - gap - height >= 8) {
            top = rect.top - gap - height;
        }
        panel.style.left = left + 'px';
        panel.style.top = top + 'px';
    }

    window.addEventListener('scroll', function () { closeMenus(null); }, true);
    window.addEventListener('resize', function () { closeMenus(null); });

    function openModal(id) {
        closeMenus(null);
        var modal = document.getElementById(id);
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        var first = modal.querySelector('input:not([type=hidden]):not([disabled]), select');
        if (first) setTimeout(function () { first.focus(); }, 30);
    }

    function closeModal(modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        var form = modal.querySelector('form');
        if (form && modal.id !== 'editAdminModal') form.reset();
    }

    document.addEventListener('click', function (e) {
        var toggle = e.target.closest('[data-menu-toggle]');
        if (toggle) {
            var panel = toggle.parentElement.querySelector('[data-menu-panel]');
            var willOpen = panel.classList.contains('hidden');
            closeMenus(panel);
            panel.classList.toggle('hidden', !willOpen);
            toggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (willOpen) positionMenu(toggle, panel);
            return;
        }
        if (!e.target.closest('[data-menu]')) closeMenus(null);

        var opener = e.target.closest('[data-modal-open]');
        if (opener) { openModal(opener.getAttribute('data-modal-open')); return; }

        var closer = e.target.closest('[data-modal-close]');
        if (closer) { closeModal(closer.closest('[data-modal]')); return; }

        if (e.target.matches('[data-modal]')) { closeModal(e.target); return; }

        var actionBtn = e.target.closest('[data-action]');
        if (!actionBtn) return;
        var admin = JSON.parse(actionBtn.getAttribute('data-admin'));
        var action = actionBtn.getAttribute('data-action');

        if (action === 'edit') {
            var m = document.getElementById('editAdminModal');
            m.querySelector('[data-field=id]').value = admin.id;
            m.querySelector('[data-field=username]').value = admin.username;
            m.querySelector('[data-field=email]').value = admin.email;
            var role = m.querySelector('[data-field=role]');
            role.value = admin.super ? 'super_admin' : 'admin';
            role.disabled = !!admin.lastSuper;
            m.querySelector('[data-last-super-note]').classList.toggle('hidden', !admin.lastSuper);
            m.querySelector('[data-self-note]').classList.toggle('hidden', !(admin.self && !admin.lastSuper));
            m.querySelector('[data-edit-title]').textContent = admin.self ? 'Edit my account' : 'Edit ' + admin.username;
            openModal('editAdminModal');
        } else if (action === 'password') {
            var p = document.getElementById('passwordModal');
            p.querySelector('form').reset();
            p.querySelector('[data-field=id]').value = admin.id;
            var currentWrap = p.querySelector('[data-current-wrap]');
            currentWrap.classList.toggle('hidden', !admin.self);
            currentWrap.querySelector('input').required = !!admin.self;
            p.querySelector('[data-password-title]').textContent = admin.self ? 'Change my password' : 'Set new password for ' + admin.username;
            p.querySelector('[data-mismatch]').classList.add('hidden');
            openModal('passwordModal');
        } else if (action === 'delete') {
            var d = document.getElementById('deleteModal');
            d.querySelector('[data-field=id]').value = admin.id;
            d.querySelector('[data-delete-name]').textContent = admin.username;
            openModal('deleteModal');
        }
    });

    // A disabled select is not submitted; keep the last super admin's role in the form.
    document.querySelector('#editAdminModal form').addEventListener('submit', function () {
        var role = this.querySelector('[data-field=role]');
        if (role.disabled) role.disabled = false;
    });

    document.querySelector('#passwordModal form').addEventListener('submit', function (e) {
        var pw = this.querySelector('[name=password]').value;
        var confirm = this.querySelector('[name=password_confirm]').value;
        var mismatch = pw !== confirm;
        this.querySelector('[data-mismatch]').classList.toggle('hidden', !mismatch);
        if (mismatch) e.preventDefault();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        closeMenus(null);
        document.querySelectorAll('[data-modal]').forEach(function (modal) {
            if (!modal.classList.contains('hidden')) closeModal(modal);
        });
    });
})();
</script>

<?php include __DIR__ . '/includes/admin-footer.php'; ?>
