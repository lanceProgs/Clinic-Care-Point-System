<?php
require_once __DIR__ . '/config.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('CAREPOINT_STAFF_SESSION');
    session_start();
}
$error = $_SESSION['setup_error'] ?? '';
unset($_SESSION['setup_error']);
$setupAvailable = false;
$setupChecked = false;
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec('USE `' . DB_NAME . '`');
    $schema = file_get_contents(__DIR__ . '/database.sql');
    foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement)
        $pdo->exec($statement);
    // Keep existing installations in step with database.sql; CREATE IF NOT EXISTS alone
    // does not add columns to tables created by an older version.
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','staff','physician','user') NOT NULL DEFAULT 'user'");
    $userColumns = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('phone', $userColumns, true)) $pdo->exec('ALTER TABLE users ADD COLUMN phone VARCHAR(40) NULL AFTER active');
    $pdo->exec('ALTER TABLE appointments MODIFY patient_id INT UNSIGNED NULL');
    $pdo->exec('ALTER TABLE inventory ALTER reorder_level SET DEFAULT 0');
    foreach ([
        'patients' => [
            'middle_name' => 'VARCHAR(80) NULL', 'suffix' => 'VARCHAR(20) NULL', 'account_user_id' => 'INT UNSIGNED NULL', 'is_active' => 'TINYINT(1) NOT NULL DEFAULT 1',
            'visit_count' => 'INT UNSIGNED NOT NULL DEFAULT 0'
        ],
        'appointments' => [
            'user_id' => 'INT UNSIGNED NULL', 'requester_name' => 'VARCHAR(160) NULL', 'requester_first_name' => 'VARCHAR(80) NULL',
            'requester_middle_name' => 'VARCHAR(80) NULL', 'requester_last_name' => 'VARCHAR(80) NULL', 'requester_suffix' => 'VARCHAR(20) NULL',
            'requester_gender' => "ENUM('Female','Male','Other') NULL", 'requester_age' => 'TINYINT UNSIGNED NULL',
            'requester_phone' => 'VARCHAR(40) NULL', 'requester_address' => 'VARCHAR(255) NULL', 'requester_birth_date' => 'DATE NULL',
            'requester_emergency_contact' => 'VARCHAR(160) NULL', 'cancelled_by_user' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'admin_hidden' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'confirmed_date' => 'DATE NULL', 'confirmed_time' => 'TIME NULL'
        ],
        'medical_records' => ['allergies' => 'TEXT NULL'],
        'inventory' => [
            'is_medicine' => 'TINYINT(1) NOT NULL DEFAULT 0', 'public_visible' => 'TINYINT(1) NOT NULL DEFAULT 0', 'public_description' => 'VARCHAR(500) NULL'
        ],
    ] as $table => $columns) {
        $existing = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($columns as $column => $definition) {
            if (!in_array($column, $existing, true)) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }
    $uniquePatientAccountIndexes = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='patients' GROUP BY INDEX_NAME HAVING MAX(NON_UNIQUE)=0 AND COUNT(*)=1 AND MAX(COLUMN_NAME='account_user_id')=1")->fetchAll(PDO::FETCH_COLUMN);
    $patientAccountIndex = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='patients' AND COLUMN_NAME='account_user_id' AND NON_UNIQUE=1")->fetchColumn();
    if (!(int)$patientAccountIndex) $pdo->exec('ALTER TABLE patients ADD INDEX idx_patient_account_user(account_user_id)');
    foreach ($uniquePatientAccountIndexes as $indexName) $pdo->exec('ALTER TABLE patients DROP INDEX `' . str_replace('`', '``', $indexName) . '`');
    $patientFk = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='patients' AND CONSTRAINT_NAME='fk_patient_account_user'")->fetchColumn();
    if (!(int)$patientFk) $pdo->exec('ALTER TABLE patients ADD CONSTRAINT fk_patient_account_user FOREIGN KEY(account_user_id) REFERENCES users(id) ON DELETE SET NULL');
    $fk = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='appointments' AND CONSTRAINT_NAME='fk_appointment_account'")->fetchColumn();
    if (!(int)$fk) $pdo->exec('ALTER TABLE appointments ADD CONSTRAINT fk_appointment_account FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL');
    $setupAvailable = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
    $setupChecked = true;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!$setupAvailable) {
                throw new RuntimeException('An account already exists. Sign in instead.');
            }
            if (!hash_equals($_SESSION['setup_csrf'] ?? '', $_POST['csrf'] ?? '')) {
                http_response_code(403);
                exit('Invalid request token. Please reload the page and try again.');
            }
            $name = trim($_POST['name'] ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password'] ?? '';
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
                $_SESSION['setup_error'] = 'Enter a name, valid email, and password of at least 8 characters.';
                header('Location: setup.php');
                exit;
            }
            else {
                $stmt = $pdo->prepare('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)');
                $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), 'admin']);
                $_SESSION['login_notice'] = 'Administrator account created. Sign in with your new email and password.';
                header('Location: login_admin.php');
                exit;
            }
    }
} catch (Throwable $e) {
    $error = 'Setup could not complete: ' . $e->getMessage();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $_SESSION['setup_error'] = $error;
        header('Location: setup.php');
        exit;
    }
}
if (empty($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(32));
}
?><!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Clinic setup</title>
    <link rel="icon" type="image/png" href="assets/barangay-clinic-logo.png?v=carepoint-auth-1">
    <link rel="stylesheet" href="assets/style.css?v=clinic-auth-5">
</head>

<body class="clinic-login-page">
    <div class="clinic-login-layout">
    <section class="clinic-login-form-side">
    <main class="auth-card clinic-login-card">
        <a class="button secondary setup-back" href="login_admin.php" aria-label="Back to login">&larr; Back to login</a>
        <div class="brand-mark">&#10010;</div>
        <p class="eyebrow">FIRST TIME SETUP</p>
        <h1>Prepare your clinic</h1>
        <p class="muted">Create the first administrator account for this clinic.</p><?php if ($error): ?>
            <div class="alert error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
            <?php if ($setupAvailable): ?><form method="post"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['setup_csrf'], ENT_QUOTES, 'UTF-8') ?>"><label>Name<input name="name" required
                        autocomplete="name"></label><label>Email address<input name="email" type="email" required
                        autocomplete="email"></label><label>Password<input name="password" type="password" minlength="8"
                        required autocomplete="new-password"><small>At least 8 characters</small></label><button
                    class="button primary full">Create account</button></form><?php elseif ($setupChecked): ?><p class="muted">An account is already set up. <a href="login_admin.php">Sign in</a>.</p><?php endif; ?>
    </main>
    </section>
    <?php include __DIR__ . '/auth_showcase.php'; ?>
    </div>
</body>

</html>
