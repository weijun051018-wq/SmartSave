<?php
require_once __DIR__ . '/includes/bootstrap.php';
// Logging out requires a POST with the CSRF token, so another website cannot log a user out with a simple link or image.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(current_user() ? 'dashboard.php' : 'login.php');
csrf_check();
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();
redirect('login.php');
