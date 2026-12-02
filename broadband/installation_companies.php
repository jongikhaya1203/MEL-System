<?php
/**
 * Broadband > Setup > Installation Companies — the predefined list offered in the
 * "Installing Company" dropdown of the Broadband Infrastructure Acceptance Form.
 * A company already used on a form is deactivated (hidden from the dropdown) rather than deleted.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_role(['admin', 'manager']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $do = $_POST['do'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $name = mb_substr(preg_replace('/\s+/', ' ', trim((string)($_POST['name'] ?? ''))), 0, 255);
    try {
        if ($do === 'save') {
            if ($name === '') {
                throw new RuntimeException('Enter the company name.');
            }
            if ($id) {
                $old = $pdo->prepare('SELECT name FROM broadband_installation_companies WHERE id = ?');
                $old->execute([$id]);
                $oldName = $old->fetchColumn();
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE broadband_installation_companies SET name = ? WHERE id = ?')->execute([$name, $id]);
                // Forms keep the company's name as text, so a rename follows through to them.
                if ($oldName !== false && $oldName !== $name) {
                    $pdo->prepare('UPDATE site_acceptance_forms SET installing_company = ? WHERE installing_company = ?')->execute([$name, $oldName]);
                }
                $pdo->commit();
            } else {
                $pdo->prepare('INSERT INTO broadband_installation_companies (name, created_by) VALUES (?, ?)')
                    ->execute([$name, (int)current_user()['id']]);
            }
            flash('success', 'Installation company "' . $name . '" saved.');
        } elseif ($do === 'toggle' && $id) {
            $pdo->prepare('UPDATE broadband_installation_companies SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
            flash('success', 'Updated.');
        } elseif ($do === 'delete' && $id) {
            $u = $pdo->prepare('SELECT COUNT(*) FROM site_acceptance_forms f JOIN broadband_installation_companies c ON c.name = f.installing_company WHERE c.id = ?');
            $u->execute([$id]);
            if ((int)$u->fetchColumn() > 0) {
                throw new RuntimeException('This company is on acceptance forms — deactivate it instead.');
            }
            $pdo->prepare('DELETE FROM broadband_installation_companies WHERE id = ?')->execute([$id]);
            flash('success', 'Deleted.');
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e->getCode() === '23000' ? 'That company is already on the list.' : 'Could not save: ' . $e->getMessage());
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/broadband/installation_companies.php');
}

$companies = $pdo->query(
    'SELECT c.*, (SELECT COUNT(*) FROM site_acceptance_forms f WHERE f.installing_company = c.name) AS used
     FROM broadband_installation_companies c ORDER BY c.is_active DESC, c.name'
)->fetchAll();
$edit = null;
foreach ($companies as $c) {
    if ((int)$c['id'] === (int)($_GET['edit'] ?? 0)) {
        $edit = $c;
    }
}

$pageTitle = 'Installation Companies';
include __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
    <div>
        <h1>Installation Companies</h1>
        <p class="subtitle">Broadband setup &mdash; the companies offered in the acceptance form's <strong>Installing Company</strong> dropdown</p>
    </div>
    <div class="actions-row" style="margin:0;"><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/sites/acceptance_list.php">Acceptance Forms</a></div>
</div>

<div class="card">
    <h2><?= $edit ? 'Rename ' . e($edit['name']) : 'Add an installation company' ?></h2>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="do" value="save">
        <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="field full">
            <label for="name">Company name</label>
            <input type="text" id="name" name="name" maxlength="255" required value="<?= e($edit['name'] ?? '') ?>" autofocus>
            <?php if ($edit && $edit['used']): ?>
                <p class="hint">Renaming also updates the <?= (int)$edit['used'] ?> acceptance form(s) that name this company.</p>
            <?php endif; ?>
        </div>
        <div class="field">
            <button type="submit" class="btn"><?= $edit ? 'Save' : 'Add company' ?></button>
            <?php if ($edit): ?><a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/broadband/installation_companies.php">Cancel</a><?php endif; ?>
        </div>
    </form>
</div>

<div class="card">
    <div class="table-wrap">
    <table>
        <thead><tr><th>Company</th><th>Status</th><th>Acceptance forms</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($companies as $c): ?>
            <tr>
                <td><?= e($c['name']) ?></td>
                <td><?= $c['is_active'] ? '<span class="badge badge-closed">Active</span>' : '<span class="badge badge-role">Inactive</span>' ?></td>
                <td><?= (int)$c['used'] ?></td>
                <td style="white-space:nowrap;">
                    <a class="btn btn-secondary btn-sm" href="?edit=<?= (int)$c['id'] ?>">Rename</a>
                    <form method="post" style="display:inline;">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                        <button class="btn btn-secondary btn-sm" name="do" value="toggle"><?= $c['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                        <?php if (!$c['used']): ?>
                            <button class="btn btn-secondary btn-sm" name="do" value="delete" onclick="return confirm('Delete <?= e(addslashes($c['name'])) ?>?');">Delete</button>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$companies): ?>
            <tr><td colspan="4">No installation companies yet &mdash; add the first one above.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
