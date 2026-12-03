<?php
require_once __DIR__ . '/includes.php';
$staffRecovery = (($_GET['scope'] ?? $_POST['scope'] ?? '') === 'staff');
$roles = $staffRecovery ? ['admin', 'staff', 'physician'] : ['user'];
$stage = 'email';
$complete = false;
$error = '';
$email = strtolower(trim($_POST['email'] ?? ''));
$recoveryKey = $staffRecovery ? 'staff' : 'user';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_SESSION['password_recovery'][$recoveryKey])) {
    $recoveryState = $_SESSION['password_recovery'][$recoveryKey];
    unset($_SESSION['password_recovery'][$recoveryKey]);
    $stage = $recoveryState['stage'] ?? 'email';
    $complete = (bool)($recoveryState['complete'] ?? false);
    $error = (string)($recoveryState['error'] ?? '');
    $email = (string)($recoveryState['email'] ?? '');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? 'find_account';
    if ($action === 'find_account') {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            $roleSlots = implode(',', array_fill(0, count($roles), '?'));
            $query = db()->prepare("SELECT id FROM users WHERE email=? AND role IN ($roleSlots) AND active=1 LIMIT 1");
            $query->execute(array_merge([$email], $roles));
            if ($query->fetchColumn()) {
                $stage = 'password';
            } else {
                $error = 'No active account was found for this email address.';
            }
        }
    } elseif ($action === 'reset_password') {
        $stage = 'password';
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } elseif (strlen($password) < 8) {
            $error = 'Your new password must contain at least 8 characters.';
        } elseif ($password !== $confirm) {
            $error = 'The passwords do not match.';
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            $roleSlots = implode(',', array_fill(0, count($roles), '?'));
            $query = $pdo->prepare("SELECT id FROM users WHERE email=? AND active=1 AND role IN ($roleSlots) LIMIT 1 FOR UPDATE");
            $query->execute(array_merge([$email], $roles));
            $userId = $query->fetchColumn();
            if ($userId) {
                $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
                $pdo->commit();
                $complete = true;
                $stage = 'done';
            } else {
                $pdo->rollBack();
                $stage = 'email';
                $error = 'No active account was found for this email address.';
            }
        }
    }
    $_SESSION['password_recovery'][$recoveryKey] = [
        'stage' => $stage,
        'complete' => $complete,
        'error' => $error,
        'email' => $email,
    ];
    header('Location: forgot_password.php' . ($staffRecovery ? '?scope=staff' : ''));
    exit;
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Forgot password · <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png?v=carepoint-auth-1"><link rel="stylesheet" href="assets/style.css?v=clinic-auth-5"></head>
<body class="clinic-login-page"><div class="clinic-login-layout"><section class="clinic-login-form-side"><main class="auth-card clinic-login-card">
    <div class="brand-mark">&#10010;</div><p class="eyebrow">ACCOUNT RECOVERY</p>
    <?php if ($complete): ?>
        <h1>Password updated</h1><div class="alert success">Your password has been updated. Sign in with your new password.</div><p class="fineprint"><a href="<?=$staffRecovery ? 'login_admin.php' : 'login.php'?>">Return to sign in</a></p>
    <?php elseif ($stage === 'password'): ?>
        <h1>Choose a new password</h1><p class="muted">Enter and confirm your new password for this account.</p>
        <?php if ($error): ?><div class="alert error"><?=h($error)?></div><?php endif; ?>
        <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="scope" value="<?=$staffRecovery ? 'staff' : 'user'?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="email" value="<?=h($email)?>"><label>New password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label><label>Re-enter new password<input name="confirm_password" type="password" minlength="8" required autocomplete="new-password"></label><button class="button primary full">Change password</button></form>
    <?php else: ?>
        <h1>Reset your password</h1><p class="muted">Enter the email address associated with your account to continue.</p>
        <?php if ($error): ?><div class="alert error"><?=h($error)?></div><?php endif; ?>
        <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="scope" value="<?=$staffRecovery ? 'staff' : 'user'?>"><input type="hidden" name="action" value="find_account"><label>Email address<input name="email" type="email" value="<?=h($email)?>" required autocomplete="email"></label><button class="button primary full">Continue</button></form>
    <?php endif; ?>
    <?php if (!$complete): ?><p class="fineprint"><a href="<?=$staffRecovery ? 'login_admin.php' : 'login.php'?>">Return to <?=$staffRecovery ? 'staff' : 'user'?> sign in</a></p><?php endif; ?>
</main></section><?php include __DIR__ . '/auth_showcase.php'; ?></div></body>
</html>
