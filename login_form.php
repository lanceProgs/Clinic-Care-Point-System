<?php
require_once __DIR__ . '/includes.php';
if (!isset($loginRoles,$loginTitle,$loginSubtitle,$loginTarget)) { http_response_code(500); exit('Login configuration missing.'); }
$key = implode('_', $loginRoles);
if (!empty($_SESSION['user']['id'])) {
    if (in_array($_SESSION['user']['role'] ?? '', $loginRoles, true)) { header('Location: ' . $loginTarget); exit; }
    unset($_SESSION['user'], $_SESSION['csrf']);
    session_regenerate_id(true);
}
$error = $_SESSION['login_error_' . $key] ?? '';
unset($_SESSION['login_error_' . $key]);
$notice = $_SESSION['login_notice'] ?? '';
if (in_array('admin', $loginRoles, true)) unset($_SESSION['login_notice']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    try {
        $stmt = db()->prepare('SELECT id,name,email,password_hash,role,active,phone FROM users WHERE email=? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        if ($user && (int)$user['active'] === 1 && in_array($user['role'], $loginRoles, true) && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id'=>(int)$user['id'],'name'=>$user['name'],'email'=>$user['email'],'role'=>$user['role'],'phone'=>$user['phone']];
            header('Location: ' . $loginTarget);
            exit;
        }
        $_SESSION['login_error_' . $key] = 'The email and password do not match this sign-in, or the account is inactive.';
    } catch (Throwable $e) {
        error_log('Login database error: ' . $e->getMessage());
        $_SESSION['login_error_' . $key] = 'Could not connect to the database. Check that MySQL is running and config.php is correct.';
    }
    header('Location: ' . $_SERVER['SCRIPT_NAME']);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($loginTitle)?> · <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png?v=carepoint-auth-1"><link rel="stylesheet" href="assets/style.css?v=clinic-auth-5"></head>
<body class="clinic-login-page"><div class="clinic-login-layout">
    <section class="clinic-login-form-side"><main class="auth-card clinic-login-card">
        <div class="brand-mark">&#10010;</div><p class="eyebrow">BARANGAY HEALTH SERVICES</p><h1><?=h($loginTitle)?></h1><p class="muted"><?=h($loginSubtitle)?></p>
        <?php if ($notice): ?><div class="alert success"><?=h($notice)?></div><?php endif; ?>
        <?php if ($error): ?><div class="alert error"><?=h($error)?></div><?php endif; ?>
        <form method="post"><label>Email address<input name="email" type="email" required autocomplete="username" autofocus></label><label>Password<input name="password" type="password" required autocomplete="current-password"></label><button class="button primary full">Sign in</button></form>
        <?php if (in_array('user', $loginRoles, true)): ?><p class="fineprint"><a href="register.php">Create a public account</a> · <a href="forgot_password.php">Forgot password?</a></p><?php else: ?><p class="fineprint"><a href="forgot_password.php?scope=staff">Forgot password?</a> · <a href="setup.php">First time? Create administrator account</a></p><?php endif; ?>
    </main></section>
    <?php include __DIR__ . '/auth_showcase.php'; ?>
</div></body>
</html>
