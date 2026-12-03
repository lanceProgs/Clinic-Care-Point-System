<?php
require_once __DIR__ . '/includes.php';
$token = $_GET['token'] ?? $_POST['token'] ?? '';
$staffRecovery = (($_GET['scope'] ?? $_POST['scope'] ?? '') === 'staff');
$error = '';
$valid = false;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $query = db()->prepare('SELECT id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW() LIMIT 1');
    $query->execute([hash('sha256', $token)]);
    $valid = (bool)$query->fetchColumn();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    if (!$valid) {
        $error = 'This reset link is invalid. Request a new password reset.';
    } elseif (strlen($password) < 8) {
        $error = 'Your password must contain at least 8 characters.';
    } elseif ($password !== $confirm) {
        $error = 'The passwords do not match.';
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        $query = $pdo->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW() FOR UPDATE');
        $query->execute([hash('sha256', $token)]);
        $userId = $query->fetchColumn();
        if ($userId) {
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            $pdo->prepare('UPDATE password_reset_tokens SET used_at=NOW() WHERE user_id=? AND used_at IS NULL')->execute([$userId]);
            $pdo->commit();
            header('Location: ' . ($staffRecovery ? 'login_admin.php' : 'login.php'));
            exit;
        }
        $pdo->rollBack();
        $valid = false;
        $error = 'This reset link is invalid. Request a new password reset.';
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Reset password · <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png?v=carepoint-auth-1"><link rel="stylesheet" href="assets/style.css?v=clinic-auth-5"></head>
<body class="clinic-login-page"><div class="clinic-login-layout"><section class="clinic-login-form-side"><main class="auth-card clinic-login-card"><div class="brand-mark">&#10010;</div><p class="eyebrow">ACCOUNT RECOVERY</p><h1>Reset password</h1>
<?php if ($error): ?><div class="alert error"><?=h($error)?></div><?php endif; ?>
<?php if ($valid): ?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="token" value="<?=h($token)?>"><input type="hidden" name="scope" value="<?=$staffRecovery ? 'staff' : 'user'?>"><label>New password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label><label>Re-enter new password<input name="confirm_password" type="password" minlength="8" required autocomplete="new-password"></label><button class="button primary full">Save new password</button></form>
<?php else: ?><p class="muted">This reset link has expired or has already been used.</p><a class="button primary" href="forgot_password.php?scope=<?=$staffRecovery ? 'staff' : 'user'?>">Request a new reset</a><?php endif; ?>
</main></section><?php include __DIR__ . '/auth_showcase.php'; ?></div></body>
</html>
