<?php
// Logging out is a POST carrying the CSRF token (the header's Log out button), so a
// link or image on another site can't sign a user out. A plain GET (old bookmark)
// shows a one-button confirmation instead.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    logout_user();
    redirect('/login.php');
}
if (!is_logged_in()) {
    redirect('/login.php');
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Log out</title>
<link rel="stylesheet" href="<?= APP_BASE_URL ?>/assets/css/style.css"></head>
<body><main class="container"><div class="card" style="max-width:420px; margin:60px auto;">
    <h1>Log out?</h1>
    <form method="post"><?= csrf_field() ?><button type="submit" class="btn">Log out</button>
        <a class="btn btn-secondary" href="<?= APP_BASE_URL ?>/index.php">Stay signed in</a></form>
</div></main></body></html>
