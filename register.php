<?php
require_once __DIR__ . '/includes.php';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $name = trim($_POST['name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            $error = 'Enter your name, a valid email address, and a password of at least 8 characters.';
    } else {
        try {
            $stmt = db()->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'user')");
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $_SESSION['user'] = ['id'=>(int)db()->lastInsertId(),'name'=>$name,'email'=>$email,'role'=>'user','phone'=>null];
            header('Location: portal.php');
            exit;
        } catch (PDOException $e) {
            $error = 'The account could not be created. This email address may already be in use.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Create an account · <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png?v=carepoint-auth-1"><link rel="stylesheet" href="assets/style.css?v=clinic-auth-5"></head>
<body class="clinic-login-page"><div class="clinic-login-layout">
    <section class="clinic-login-form-side"><main class="auth-card clinic-login-card">
        <div class="brand-mark">&#10010;</div><p class="eyebrow">PUBLIC ACCOUNT</p><h1>Create an account</h1><p class="muted">Create an account to request appointments and view available medicines.</p>
        <?php if ($error): ?><div class="alert error"><?=h($error)?></div><?php endif; ?>
        <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><label>Full name<input name="name" required autocomplete="name"></label><label>Email address<input name="email" type="email" required autocomplete="email"></label><label>Password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label><button class="button primary full">Create account</button></form>
        <p class="fineprint"><a href="login.php">Already have an account? Sign in</a></p>
    </main></section>
    <?php include __DIR__ . '/auth_showcase.php'; ?>
</div></body>
</html>
