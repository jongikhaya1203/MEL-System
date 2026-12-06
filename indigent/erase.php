<?php
/**
 * POPIA erasure of one beneficiary application (super admin), e.g. on the data
 * subject's request. See indigent_anonymise() in includes/privacy.php.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/privacy.php';
require_super_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/indigent/list.php');
}
csrf_verify();
$id = (int)($_POST['id'] ?? 0);
$reason = trim((string)($_POST['reason'] ?? ''));
if (mb_strlen($reason) < 5) {
    flash('error', 'Give the reason for erasing (at least 5 characters), e.g. the request reference.');
    redirect('/indigent/view.php?id=' . $id);
}
$n = indigent_anonymise($pdo, [$id], 'Request: ' . $reason, (int)current_user()['id']);
flash($n ? 'success' : 'error', $n ? 'Personal information erased.' : 'Nothing erased — the application was not found or was already anonymised.');
redirect('/indigent/view.php?id=' . $id);
