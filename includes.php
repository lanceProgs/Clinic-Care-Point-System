<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
function ensure_runtime_schema(PDO $pdo): void
{
    $columns = [
        'patients' => ['visit_count' => 'INT UNSIGNED NOT NULL DEFAULT 0'],
        'appointments' => ['confirmed_date' => 'DATE NULL', 'confirmed_time' => 'TIME NULL', 'requester_birth_date' => 'DATE NULL', 'requester_emergency_contact' => 'VARCHAR(160) NULL', 'admin_hidden' => 'TINYINT(1) NOT NULL DEFAULT 0'],
        'medical_records' => ['allergies' => 'TEXT NULL'],
    ];
    foreach ($columns as $table => $definitions) {
        foreach ($definitions as $column => $definition) {
            $check = $pdo->query("SHOW COLUMNS FROM {$table} LIKE " . $pdo->quote($column));
            if (!$check->fetch()) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            }
        }
    }
    $uniquePatientAccountIndexes = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='patients' GROUP BY INDEX_NAME HAVING MAX(NON_UNIQUE)=0 AND COUNT(*)=1 AND MAX(COLUMN_NAME='account_user_id')=1")->fetchAll(PDO::FETCH_COLUMN);
    $patientAccountIndex = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='patients' AND COLUMN_NAME='account_user_id' AND NON_UNIQUE=1")->fetchColumn();
    if (!(int)$patientAccountIndex) $pdo->exec('ALTER TABLE patients ADD INDEX idx_patient_account_user(account_user_id)');
    foreach ($uniquePatientAccountIndexes as $indexName) $pdo->exec('ALTER TABLE patients DROP INDEX `' . str_replace('`', '``', $indexName) . '`');

    // Split legacy confirmed bookings that were incorrectly attached to one
    // account-level patient profile before multi-patient accounts were supported.
    $legacyBookings = $pdo->query("SELECT a.id,a.user_id,a.requester_first_name,a.requester_middle_name,a.requester_last_name,a.requester_suffix,a.requester_birth_date,a.requester_age,a.requester_gender,a.requester_phone,a.requester_address,a.requester_emergency_contact,a.reason,p.id AS linked_patient_id,p.first_name AS linked_first_name,p.last_name AS linked_last_name,p.birth_date AS linked_birth_date FROM appointments a JOIN patients p ON p.id=a.patient_id WHERE a.user_id IS NOT NULL AND a.requester_first_name IS NOT NULL AND (LOWER(TRIM(a.requester_first_name))<>LOWER(TRIM(p.first_name)) OR LOWER(TRIM(COALESCE(a.requester_last_name,'')))<>LOWER(TRIM(p.last_name)) OR (a.requester_birth_date IS NOT NULL AND p.birth_date IS NOT NULL AND a.requester_birth_date<>p.birth_date))")->fetchAll();
    $findMatchingPatient = $pdo->prepare('SELECT id FROM patients WHERE account_user_id=? AND LOWER(TRIM(first_name))=LOWER(TRIM(?)) AND LOWER(TRIM(last_name))=LOWER(TRIM(?)) AND birth_date <=> ? ORDER BY id LIMIT 1');
    $createMatchingPatient = $pdo->prepare('INSERT INTO patients(patient_no,first_name,middle_name,last_name,suffix,birth_date,account_user_id,age,sex,phone,address,emergency_contact,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $relinkAppointment = $pdo->prepare('UPDATE appointments SET patient_id=? WHERE id=?');
    foreach ($legacyBookings as $booking) {
        $findMatchingPatient->execute([(int)$booking['user_id'], $booking['requester_first_name'], $booking['requester_last_name'], $booking['requester_birth_date'] ?: null]);
        $matchingPatientId = (int)$findMatchingPatient->fetchColumn();
        if (!$matchingPatientId) {
            $patientNo = 'P-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $createMatchingPatient->execute([$patientNo, $booking['requester_first_name'], $booking['requester_middle_name'] ?: null, $booking['requester_last_name'] ?: 'Unknown', $booking['requester_suffix'] ?: null, $booking['requester_birth_date'] ?: null, (int)$booking['user_id'], $booking['requester_age'], $booking['requester_gender'] ?: 'Other', $booking['requester_phone'] ?: null, $booking['requester_address'] ?: null, $booking['requester_emergency_contact'] ?: null, $booking['reason'] ?: null]);
            $matchingPatientId = (int)$pdo->lastInsertId();
        }
        $relinkAppointment->execute([$matchingPatientId, (int)$booking['id']]);
    }
}
if (session_status() !== PHP_SESSION_ACTIVE) {
    $scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $sessionScope = $_GET['scope'] ?? '';
    $staffSession = $sessionScope === 'staff' || in_array($scriptName, ['login_admin.php', 'setup.php', 'index.php', 'backup.php', 'backup_records.php', 'audit.php', 'reports.php'], true);
    session_name($staffSession ? 'CAREPOINT_STAFF_SESSION' : 'CAREPOINT_PUBLIC_SESSION');
    session_start();
}
function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
function patient_full_name(array $patient): string
{
    return trim(implode(' ', array_filter([
        $patient['first_name'] ?? '', $patient['middle_name'] ?? '',
        $patient['last_name'] ?? '', $patient['suffix'] ?? '',
    ], static fn($part) => trim((string)$part) !== '' && strcasecmp(trim((string)$part), 'none') !== 0)));
}
function require_login(): void
{
    if (empty($_SESSION['user']['id'])) {
        header('Location: login.php');
        exit;
    }
    $stmt = db()->prepare('SELECT name,role,active,phone FROM users WHERE id=?');
    $stmt->execute([(int) $_SESSION['user']['id']]);
    $account = $stmt->fetch();
    if (!$account || !(int) $account['active']) {
        unset($_SESSION['user']);
        header('Location: login.php');
        exit;
    }
    $_SESSION['user']['name'] = $account['name'];
    $_SESSION['user']['role'] = $account['role'];
    $_SESSION['user']['phone'] = $account['phone'];
}
function is_admin(): bool
{
    return ($_SESSION['user']['role'] ?? '') === 'admin';
}
function is_clinic_staff(): bool
{
    return in_array(($_SESSION['user']['role'] ?? ''), ['admin', 'physician', 'staff'], true);
}
function require_clinic_staff(): void
{
    if (empty($_SESSION['user']['id'])) { header('Location: login_admin.php'); exit; }
    $stmt = db()->prepare('SELECT name,role,active,phone FROM users WHERE id=?');
    $stmt->execute([(int)$_SESSION['user']['id']]); $account=$stmt->fetch();
    if (!$account || !(int)$account['active']) { unset($_SESSION['user']); header('Location: login_admin.php'); exit; }
    $_SESSION['user']['name']=$account['name']; $_SESSION['user']['role']=$account['role']; $_SESSION['user']['phone']=$account['phone'];
    if (!is_clinic_staff()) { header('Location: portal.php'); exit; }
}
function remove_unused_online_patient(PDO $pdo, ?int $patientId): void
{
    if (!$patientId) return;
    $lookup = $pdo->prepare('SELECT account_user_id FROM patients WHERE id=? FOR UPDATE');
    $lookup->execute([$patientId]);
    $accountUserId = $lookup->fetchColumn();
    if ($accountUserId === false || $accountUserId === null) return;
    $pdo->prepare("UPDATE appointments SET patient_id=NULL WHERE patient_id=? AND status='Cancelled'")->execute([$patientId]);
    $activeAppointments = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id=? AND status IN ('Scheduled','Confirmed')");
    $activeAppointments->execute([$patientId]);
    if ((int)$activeAppointments->fetchColumn() > 0) return;
    $references = $pdo->prepare('SELECT (SELECT COUNT(*) FROM appointments WHERE patient_id=?) + (SELECT COUNT(*) FROM medical_records WHERE patient_id=?)');
    $references->execute([$patientId, $patientId]);
    if ((int)$references->fetchColumn() === 0) $pdo->prepare('DELETE FROM patients WHERE id=? AND account_user_id IS NOT NULL')->execute([$patientId]);
    else $pdo->prepare('UPDATE patients SET is_active=0 WHERE id=? AND account_user_id IS NOT NULL')->execute([$patientId]);
}
function archive_and_remove_patient(PDO $pdo, int $patientId, int $deletedBy, bool $hideOnlineAppointments = false): void
{
    $lookup = $pdo->prepare('SELECT * FROM patients WHERE id=? FOR UPDATE');
    $lookup->execute([$patientId]);
    $patient = $lookup->fetch();
    if (!$patient) throw new RuntimeException('Patient record was not found.');
    $related = [];
    foreach (['appointments', 'medical_records'] as $table) {
        $query = $pdo->prepare("SELECT * FROM `$table` WHERE patient_id=?");
        $query->execute([$patientId]);
        $related[$table] = $query->fetchAll();
    }
    $archive = $pdo->prepare('INSERT INTO patient_deletion_archive(patient_no,patient_name,date_in,patient_data,deleted_by) VALUES(?,?,?,?,?)');
    $archive->execute([$patient['patient_no'], trim($patient['first_name'].' '.$patient['last_name']), $patient['created_at'] ?? null, json_encode(['patient' => $patient] + $related, JSON_UNESCAPED_UNICODE), $deletedBy]);
    if ($hideOnlineAppointments) {
        $pdo->prepare('UPDATE appointments SET patient_id=NULL,admin_hidden=1 WHERE patient_id=? AND user_id IS NOT NULL')->execute([$patientId]);
    } else {
        $pdo->prepare('UPDATE appointments SET patient_id=NULL WHERE patient_id=? AND user_id IS NOT NULL')->execute([$patientId]);
    }
    $pdo->prepare('DELETE FROM patients WHERE id=?')->execute([$patientId]);
}
function csrf_token(): string
{
    if (empty($_SESSION['csrf']))
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Invalid request token. Please go back and retry.');
    }
}
function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = [$message, $type];
}
function redirect(string $page): void
{
    header('Location: index.php?page=' . urlencode($page));
    exit;
}
function field(string $label, string $name, string $type = 'text', string $value = '', string $extra = ''): void
{
    echo '<label>' . h($label) . '<input type="' . h($type) . '" name="' . h($name) . '" value="' . h($value) . '" ' . $extra . '></label>';
}
function audit_log(PDO $pdo, int $userId, string $action, string $entity = '', ?int $entityId = null, array $details = []): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS audit_logs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, action VARCHAR(80) NOT NULL, entity VARCHAR(80) NULL, entity_id INT NULL, details LONGTEXT NULL, ip_address VARCHAR(45) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_audit_created(created_at), CONSTRAINT fk_audit_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB');
    $s = $pdo->prepare('INSERT INTO audit_logs(user_id,action,entity,entity_id,details,ip_address) VALUES(?,?,?,?,?,?)');
    $s->execute([$userId ?: null, $action, $entity ?: null, $entityId, $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
}
