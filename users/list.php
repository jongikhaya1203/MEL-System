<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_role(['admin']);

$isSuperAdmin = is_super_admin();
$STAFF_ROLES = ['admin', 'manager', 'viewer', 'field_worker', 'back_office', 'approver', 'indigent_capturer', 'planner'];
$PORTAL_ROLES = portal_roles();
$ALL_ROLES = array_merge($STAFF_ROLES, array_keys($PORTAL_ROLES));
// Role picker groups: MEL staff, then each programme's portal roles.
$roleGroups = ['MEL staff' => $STAFF_ROLES];
foreach ($PORTAL_ROLES as $key => $def) {
    $roleGroups[$def['programme'] === 'BDM' ? 'BDM — Broadcasting Digital Migration' : 'Broadband Connectivity'][] = $key;
}
$programmeOf = function (string $role) use ($PORTAL_ROLES): string {
    return $PORTAL_ROLES[$role]['programme'] ?? 'Staff';
};
// A regular admin can manage every role except admin-tier accounts —
// managing other admins is super-admin-only (see schema.sql's note on
// users.is_super_admin).
$selectableRoles = $isSuperAdmin ? $ALL_ROLES : array_diff($ALL_ROLES, ['admin']);

$editing = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->execute([(int)$_GET['edit']]);
    $editing = $stmt->fetch() ?: null;
    if ($editing && $editing['role'] === 'admin' && !$isSuperAdmin) {
        flash('error', 'Only a super admin account can manage admin-tier accounts.');
        redirect('/users/list.php');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    // Super admin: clear a user's two-step sign-in (lost phone). They set it up again at next sign-in
    // if their role requires it. Not on your own account — another super admin must do that.
    if (isset($_POST['reset_mfa'])) {
        $targetId = (int)($_POST['id'] ?? 0);
        if (!$isSuperAdmin) {
            flash('error', 'Only a super admin can reset two-step sign-in.');
        } elseif ($targetId === (int)current_user()['id']) {
            flash('error', 'You can\'t reset your own two-step sign-in — ask another super admin.');
        } else {
            $pdo->prepare('UPDATE users SET mfa_secret = NULL, mfa_enabled_at = NULL, mfa_last_step = NULL, mfa_recovery_codes = NULL WHERE id = ?')->execute([$targetId]);
            access_audit($pdo, 'mfa_reset', $targetId, 'Two-step sign-in reset by a super admin');
            flash('success', 'Two-step sign-in reset. The user sets it up again the next time they sign in.');
        }
        redirect('/users/list.php' . ($targetId ? '?edit=' . $targetId : ''));
    }

    if (isset($_POST['update_denials'])) {
        $targetId = (int)($_POST['id'] ?? 0);
        if ($targetId === (int)current_user()['id']) {
            flash('error', "You can't deny your own account access to a module — ask another super admin to do this for you.");
            redirect('/users/list.php?edit=' . $targetId);
        }
        $targetStmt = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $targetStmt->execute([$targetId]);
        $targetRole = $targetStmt->fetchColumn();
        if (!$targetRole) {
            flash('error', 'User not found.');
            redirect('/users/list.php');
        }
        if ($targetRole === 'admin' && !$isSuperAdmin) {
            flash('error', 'Only a super admin account can manage admin-tier accounts.');
            redirect('/users/list.php');
        }
        $validKeys = array_column(module_access_definitions(), 'key');
        $submittedKeys = array_map('strval', $_POST['deny_modules'] ?? []);
        $deniedKeys = array_values(array_intersect($submittedKeys, $validKeys));
        sync_user_module_denials($pdo, $targetId, $deniedKeys, (int)current_user()['id']);
        flash('success', 'Module access updated for this profile.');
        redirect('/users/list.php?edit=' . $targetId);
    }

    $id = (int)($_POST['id'] ?? 0);
    $username = trim($_POST['username'] ?? '');
    $fullName = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $role = $_POST['role'] ?? 'viewer';
    $isActive = isset($_POST['is_active']) ? 1 : 0;
    $password = $_POST['password'] ?? '';
    $isSuperAdminFlag = ($isSuperAdmin && isset($_POST['is_super_admin'])) ? 1 : 0;

    if ($id > 0) {
        $existing = $pdo->prepare('SELECT role, auth_source FROM users WHERE id = ?');
        $existing->execute([$id]);
        $existingRow = $existing->fetch() ?: [];
        $existingRole = $existingRow['role'] ?? false;
        if (($existingRow['auth_source'] ?? 'local') === 'ad') {
            $password = ''; // directory accounts have no local password
        }
        if ($existingRole === 'admin' && !$isSuperAdmin) {
            flash('error', 'Only a super admin account can manage admin-tier accounts.');
            redirect('/users/list.php');
        }
    }

    if (!in_array($role, $selectableRoles, true)) {
        $role = 'viewer';
    }
    // is_super_admin only has any meaning on an admin-role account.
    if ($role !== 'admin') {
        $isSuperAdminFlag = 0;
    }

    if ($username === '' || $fullName === '') {
        flash('error', 'Username and full name are required.');
        redirect('/users/list.php');
    }

    if ($id > 0) {
        if ($password !== '') {
            // An admin-set password always forces a change at next login —
            // the admin only ever knows a temporary value for this account.
            // Editing an account also clears any login lockout, since an
            // admin touching the account is itself a form of verification.
            $stmt = $pdo->prepare('UPDATE users SET username=?, full_name=?, email=?, role=?, is_super_admin=?, is_active=?, password_hash=?, must_change_password=1, failed_login_attempts=0, locked_until=NULL WHERE id=?');
            $stmt->execute([$username, $fullName, $email, $role, $isSuperAdminFlag, $isActive, password_hash($password, PASSWORD_DEFAULT), $id]);
            flash('success', 'User updated. They will be asked to set a new password at next login.');
        } else {
            $stmt = $pdo->prepare('UPDATE users SET username=?, full_name=?, email=?, role=?, is_super_admin=?, is_active=?, failed_login_attempts=0, locked_until=NULL WHERE id=?');
            $stmt->execute([$username, $fullName, $email, $role, $isSuperAdminFlag, $isActive, $id]);
            flash('success', 'User updated.');
        }
    } else {
        if ($password === '') {
            flash('error', 'A password is required for new users.');
            redirect('/users/list.php');
        }
        $stmt = $pdo->prepare('INSERT INTO users (username, password_hash, full_name, email, role, is_super_admin, is_active, must_change_password) VALUES (?, ?, ?, ?, ?, ?, ?, 1)');
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $fullName, $email, $role, $isSuperAdminFlag, $isActive]);
        flash('success', 'User added. They will be asked to set a new password at first login.');
    }
    redirect('/users/list.php');
}

$users = $pdo->query('SELECT * FROM users ORDER BY created_at DESC')->fetchAll();
$roleCounts = array_count_values(array_column($users, 'role'));
$programmeFilter = in_array($_GET['programme'] ?? '', ['Staff', 'BDM', 'Broadband'], true) ? $_GET['programme'] : '';
if ($programmeFilter !== '') {
    $users = array_values(array_filter($users, fn($u) => $programmeOf($u['role']) === $programmeFilter));
}
// What each role can reach, for the hint under the role picker.
$roleSummaries = [];
foreach ($PORTAL_ROLES as $key => $def) {
    $roleSummaries[$key] = $def['summary'] . ' Signs in with the “' . $def['label'] . '” option and sees only these pages.';
}
$roleSummaries += [
    'admin' => 'Full access to every module and the Administration menu.',
    'manager' => 'Manages projects, registers, imports and reports across all programmes.',
    'viewer' => 'Read-only across all modules.',
    'field_worker' => 'Installer: submits site completions, captures applications and assets, logs allocation progress.',
    'back_office' => 'Reviewer: verifies submitted site completions.',
    'approver' => 'Approves verified site completions for payment.',
    'indigent_capturer' => 'Data Capturer: captures beneficiary applications and assets.',
    'planner' => 'Dispatches installer allocations and manages the rollout register.',
];

$pageTitle = 'Users';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Users</h1>
        <p class="subtitle">Create accounts for MEL staff and the BDM and Broadband programmes, and grant their access</p>
    </div>
    <?php if ($isSuperAdmin): ?>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/users/access_review.php">Access Review</a>
    <?php endif; ?>
</div>

<?php if (!$isSuperAdmin): ?>
<div class="alert alert-info">Admin-tier accounts (including granting Super Admin) can only be managed by a super admin account.</div>
<?php endif; ?>

<div class="card">
    <h2><?= $editing ? 'Edit user' : 'Add a user' ?></h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $editing ? (int)$editing['id'] : 0 ?>">
        <div class="form-grid">
            <div class="field">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" required value="<?= e($editing['username'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name" required value="<?= e($editing['full_name'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= e($editing['email'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="role">Role</label>
                <?php $selectedRole = $editing['role'] ?? ($_GET['role'] ?? 'viewer'); ?>
                <select id="role" name="role">
                    <?php foreach ($roleGroups as $groupName => $groupRoles): $groupRoles = array_intersect($groupRoles, $selectableRoles); if (!$groupRoles) continue; ?>
                        <optgroup label="<?= e($groupName) ?>">
                        <?php foreach ($groupRoles as $r): ?>
                            <option value="<?= $r ?>" data-summary="<?= e($roleSummaries[$r] ?? '') ?>" <?= $selectedRole === $r ? 'selected' : '' ?>><?= e(role_label($r)) ?></option>
                        <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <div class="hint" id="roleSummary"><?= e($roleSummaries[$selectedRole] ?? '') ?></div>
            </div>
            <?php if (($editing['auth_source'] ?? 'local') === 'ad'): ?>
            <div class="field">
                <label>Sign-in</label>
                <div class="hint" style="margin-top:6px;">Active Directory account &mdash; password is managed in AD.
                    <?= $editing['role_source'] === 'directory' ? '<strong>Role follows AD group mappings</strong>; a role chosen here is replaced at the next sign-in or sync.' : 'Role is set manually.' ?>
                    <?php if ($isSuperAdmin): ?><a href="<?= APP_BASE_URL ?>/users/directory.php">Directory Access</a><?php endif; ?></div>
            </div>
            <?php else: ?>
            <div class="field">
                <label for="password"><?= $editing ? 'Reset password (optional)' : 'Password' ?></label>
                <input type="password" id="password" name="password" <?= $editing ? '' : 'required' ?>>
            </div>
            <?php endif; ?>
            <div class="field">
                <label for="is_active">Active</label>
                <select id="is_active" name="is_active">
                    <option value="1" <?= (!$editing || $editing['is_active']) ? 'selected' : '' ?>>Yes</option>
                    <option value="0" <?= ($editing && !$editing['is_active']) ? 'selected' : '' ?>>No</option>
                </select>
            </div>
            <?php if ($isSuperAdmin): ?>
            <div class="field full">
                <label style="display:flex; align-items:center; gap:6px;">
                    <input type="checkbox" name="is_super_admin" value="1" style="width:auto;" <?= !empty($editing['is_super_admin']) ? 'checked' : '' ?>>
                    Super Admin (only meaningful when role is Admin) &mdash; can manage other admin accounts, system settings and irreversible deletes.
                </label>
            </div>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn"><?= $editing ? 'Save changes' : 'Add user' ?></button>
        <?php if ($editing): ?>
            <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/users/list.php">Cancel</a>
        <?php endif; ?>
    </form>
    <script>
    (function () {
        var sel = document.getElementById('role'), out = document.getElementById('roleSummary');
        sel.addEventListener('change', function () { out.textContent = sel.options[sel.selectedIndex].getAttribute('data-summary') || ''; });
    })();
    </script>
</div>

<?php if (!$editing): ?>
<div class="card">
    <h2>BDM and Broadband access roles</h2>
    <p class="hint" style="margin-top:0;">These accounts sign in with their own option on the login page and see only the pages listed.
        Click <strong>Add</strong> to create an account with that role.</p>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Role</th><th>Programme</th><th>Can access</th><th>Users</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($PORTAL_ROLES as $key => $def): ?>
            <tr>
                <td><strong><?= e($def['label']) ?></strong><div class="hint"><?= e($def['summary']) ?></div></td>
                <td><?= e($def['programme']) ?></td>
                <td>
                    <?php foreach (user_accessible_modules($key, false) as $m): ?>
                        <div><?= e($m['module']) ?>: <span class="hint"><?= e(implode('; ', $m['levels'])) ?></span></div>
                    <?php endforeach; ?>
                </td>
                <td><?= (int)($roleCounts[$key] ?? 0) ?></td>
                <td><a href="?role=<?= e($key) ?>#username">Add</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php if ($editing && $isSuperAdmin && !empty($editing['mfa_enabled_at']) && (int)$editing['id'] !== (int)current_user()['id']): ?>
<div class="card">
    <h2>Two-step sign-in</h2>
    <p class="hint" style="margin-top:0;">On since <?= e(format_datetime($editing['mfa_enabled_at'])) ?>. Reset it if the user lost their phone and recovery codes —
        confirm who they are first. <?= mfa_required_for_role($editing['role']) ? 'Their role requires it, so they set it up again at next sign-in.' : '' ?></p>
    <form method="post" onsubmit="return confirm('Reset two-step sign-in for this user?');">
        <?= csrf_field() ?><input type="hidden" name="reset_mfa" value="1"><input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
        <button type="submit" class="btn btn-danger btn-sm">Reset two-step sign-in</button>
    </form>
</div>
<?php endif; ?>

<?php if ($editing): ?>
<div class="card">
    <h2>Module access for this profile</h2>
    <p class="hint" style="margin-top:0;">
        Access level is linked from <?= e(role_label($editing['role'])) ?><?= !empty($editing['is_super_admin']) ? ' + Super Admin' : '' ?>'s
        current role (change the role above to change it). Tick <strong>Deny</strong> on a module to explicitly
        block this one profile from it, regardless of role &mdash; enforced the same way as every other access
        rule in this system, on every page of that module.
    </p>
    <?php
        $isSelfProfile = (int)$editing['id'] === (int)current_user()['id'];
        $deniedKeys = user_denied_module_keys($pdo, (int)$editing['id']);
        $access = user_accessible_modules($editing['role'], (bool)$editing['is_super_admin'], $deniedKeys);
    ?>
    <?php if ($isSelfProfile): ?>
        <div class="alert alert-info">You can't deny your own account access to a module, to avoid locking yourself out. Ask another super admin to do this if it's ever needed.</div>
    <?php endif; ?>
    <?php if ($access): ?>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="update_denials" value="1">
        <input type="hidden" name="id" value="<?= (int)$editing['id'] ?>">
        <div class="table-wrap">
        <table>
            <thead><tr><th>Module</th><th>Access level</th><th>Deny</th></tr></thead>
            <tbody>
            <?php foreach ($access as $a): ?>
                <tr>
                    <td>
                        <a href="<?= APP_BASE_URL . e($a['href']) ?>"><?= e($a['module']) ?></a>
                        <?php if ($a['denied']): ?><span class="badge badge-overdue">Denied</span><?php endif; ?>
                    </td>
                    <td><?= e(implode('; ', $a['levels'])) ?></td>
                    <td>
                        <?php if ($isSelfProfile): ?>
                            <span class="hint">&mdash;</span>
                        <?php else: ?>
                            <input type="checkbox" name="deny_modules[]" value="<?= e($a['key']) ?>" style="width:auto;" <?= $a['denied'] ? 'checked' : '' ?>>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if (!$isSelfProfile): ?>
            <button type="submit" class="btn btn-secondary" style="margin-top:10px;">Update module access</button>
        <?php endif; ?>
    </form>
    <?php else: ?>
        <p class="hint">This role has no access to any module (this shouldn't normally happen).</p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <form method="get" style="display:flex; gap:8px; align-items:center; margin-bottom:10px;">
        <label for="programme" style="margin:0;">Show</label>
        <select id="programme" name="programme" style="width:auto;" onchange="this.form.submit()">
            <option value="">All users</option>
            <?php foreach (['Staff' => 'MEL staff', 'BDM' => 'BDM', 'Broadband' => 'Broadband'] as $v => $l): ?>
                <option value="<?= $v ?>" <?= $programmeFilter === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-secondary" type="submit">Filter</button></noscript>
        <span class="hint"><?= count($users) ?> user<?= count($users) === 1 ? '' : 's' ?></span>
    </form>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Username</th><th>Full name</th><th>Role</th><th>Sign-in</th><th>Active</th><th>Password</th><th>Two-step</th><th>Login</th><th>Created</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): $isLocked = $u['locked_until'] && strtotime($u['locked_until']) > time(); $canEditRow = $isSuperAdmin || $u['role'] !== 'admin'; ?>
            <tr>
                <td><?= e($u['username']) ?></td>
                <td><?= e($u['full_name']) ?></td>
                <td><?= user_role_badge($u) ?></td>
                <td><?= $u['auth_source'] === 'ad' ? '<span class="badge badge-open" title="Signs in with Active Directory">AD</span>' : '<span class="hint">Local</span>' ?></td>
                <td><?= $u['is_active'] ? 'Yes' : 'No' ?></td>
                <td><?= $u['auth_source'] === 'ad' ? '<span class="hint">In AD</span>' : ($u['must_change_password'] ? '<span class="badge badge-progress">Must change</span>' : '<span class="hint">OK</span>') ?></td>
                <td><?= !empty($u['mfa_enabled_at']) ? '<span class="badge badge-closed" title="Since ' . e(format_datetime($u['mfa_enabled_at'])) . '">On</span>'
                        : (mfa_required_for_role($u['role']) ? '<span class="badge badge-progress" title="Required for this role — set up at next sign-in">Required</span>' : '<span class="hint">Off</span>') ?></td>
                <td><?= $isLocked ? '<span class="badge badge-overdue">Locked until ' . e(format_datetime($u['locked_until'])) . '</span>' : '<span class="hint">OK</span>' ?></td>
                <td><?= format_date($u['created_at']) ?></td>
                <td><?= $canEditRow ? '<a href="?edit=' . (int)$u['id'] . '">Edit</a>' : '<span class="hint">Super admin only</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
