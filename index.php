<?php
require_once __DIR__ . '/includes.php';
require_clinic_staff();
$pdo = db();
ensure_runtime_schema($pdo);
$page = $_GET['page'] ?? 'dashboard';
if ($page === 'users' && !is_admin()) { http_response_code(403); exit('Administrator access required.'); }
$uid = (int) ($_SESSION['user']['id'] ?? 0);
$ageColumn = $pdo->query("SHOW COLUMNS FROM patients LIKE 'age'")->fetch();
if (!$ageColumn)
    $pdo->exec('ALTER TABLE patients ADD age TINYINT UNSIGNED NULL AFTER birth_date');
$pdo->exec('CREATE TABLE IF NOT EXISTS patient_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, patient_no VARCHAR(24) NOT NULL, patient_name VARCHAR(170) NOT NULL, date_in DATETIME NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, patient_data LONGTEXT NOT NULL, deleted_by INT UNSIGNED NULL, INDEX idx_patient_archive_deleted(deleted_at), INDEX idx_patient_archive_no(patient_no)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS physician_log_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, log_data LONGTEXT NOT NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_by INT UNSIGNED NULL, INDEX idx_deleted_log_date(deleted_at)) ENGINE=InnoDB');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'backup') {
    require __DIR__ . '/backup.php';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'audit' && ($_POST['action'] ?? '') === 'audit_clear') {
    require __DIR__ . '/audit.php';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $page === 'backup_records' && in_array(($_POST['action'] ?? ''), ['archive_clear', 'backup_files_clear', 'patient_restore', 'physician_log_restore'], true)) {
    require __DIR__ . '/backup_records.php';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $activityNames=['patient_save'=>'Patient profile saved','patient_delete'=>'Patient deleted','patient_visit_count'=>'Patient visit counted','patient_blood_type_save'=>'Patient blood type updated','physician_log_delete'=>'Physician log deleted','appointment_save'=>'Appointment booked','appointment_status'=>'Appointment status changed','appointment_delete'=>'Appointment removed','record_save'=>'Health record submitted','log_save'=>'Physician activity recorded','inventory_save'=>'Inventory item saved','stock_adjust'=>'Stock quantity adjusted','inventory_delete'=>'Inventory item deleted','user_save'=>'Staff account created','user_toggle'=>'Staff account status changed'];
    $activityEntities=['patient_save'=>'Patient','patient_delete'=>'Patient','patient_visit_count'=>'Patient','patient_blood_type_save'=>'Patient','physician_log_delete'=>'Physician log','appointment_save'=>'Appointment','appointment_status'=>'Appointment','appointment_delete'=>'Appointment','record_save'=>'Health record','log_save'=>'Physician log','inventory_save'=>'Inventory','stock_adjust'=>'Inventory','inventory_delete'=>'Inventory','user_save'=>'Staff account','user_toggle'=>'Staff account'];
    $activityId=match($action){'patient_save'=>((int)($_POST['id']??0)?:null),'patient_delete'=>(int)($_POST['id']??0),'patient_visit_count'=>(int)($_POST['id']??0),'patient_blood_type_save'=>(int)($_POST['patient_id']??0),'physician_log_delete'=>(int)($_POST['id']??0),'appointment_status'=>(int)($_POST['id']??0),'appointment_delete'=>(int)($_POST['id']??0),'inventory_save'=>((int)($_POST['id']??0)?:null),'stock_adjust'=>(int)($_POST['id']??0),'inventory_delete'=>(int)($_POST['id']??0),'user_toggle'=>(int)($_POST['id']??0),default=>null};
    $activitySummary=match($action){
        'patient_save'=>(!empty($_POST['id'])?'Updated':'Added').' patient profile: '.trim(($_POST['first_name']??'').' '.($_POST['last_name']??'')),
        'patient_delete'=>'Removed the patient and connected records; saved a copy in Backup Records.',
        'patient_visit_count'=>'Counted a visit for patient #'.(int)($_POST['id']??0),
        'patient_blood_type_save'=>'Updated blood type for patient #'.(int)($_POST['patient_id']??0),
        'physician_log_delete'=>'Deleted physician log #'.(int)($_POST['id']??0),
        'appointment_save'=>'Booked for patient record #'.(int)($_POST['patient_id']??0).' on '.($_POST['appointment_date']??'').' at '.($_POST['appointment_time']??''),
        'appointment_status'=>'Appointment #'.(int)($_POST['id']??0).' status set to '.($_POST['status']??''),
        'appointment_delete'=>'Removed appointment #'.(int)($_POST['id']??0),
        'record_save'=>'Added a health record for patient #'.(int)($_POST['patient_id']??0).' with visit date '.($_POST['visit_date']??''),
        'log_save'=>'Recorded physician activity for '.($_POST['physician']??'').' on '.($_POST['log_date']??''),
        'inventory_save'=>(!empty($_POST['id'])?'Updated':'Added').' inventory item: '.($_POST['item_name']??'Inventory item'),
        'stock_adjust'=>'Adjusted stock item #'.(int)($_POST['id']??0).' by '.(int)($_POST['change_qty']??0),
        'inventory_delete'=>'Removed inventory item #'.(int)($_POST['id']??0),
        'user_save'=>'Created staff account for '.($_POST['email']??''),
        'user_toggle'=>'Changed active status for staff account #'.(int)($_POST['id']??0),
        default=>'Submitted a clinic form.'
    };
    audit_log($pdo,$uid,$activityNames[$action]??'Clinic form submitted',$activityEntities[$action]??'Clinic',$activityId,['summary'=>$activitySummary]);
    try {
        if ($action === 'patient_save') {
            $id = (int) ($_POST['id'] ?? 0);
            $ageRaw = trim($_POST['age'] ?? '');
            $age = $ageRaw === '' ? null : filter_var($ageRaw, FILTER_VALIDATE_INT);
            if ($ageRaw !== '' && ($age === false || $age < 0 || $age > 130))
                throw new RuntimeException('Age must be between 0 and 130.');
            $allergies = trim($_POST['allergies'] ?? '');
            $emergencyContact = trim($_POST['emergency_contact'] ?? '');
            if ($id && (!array_key_exists('allergies', $_POST) || !array_key_exists('emergency_contact', $_POST))) {
                $existing = $pdo->prepare('SELECT allergies,emergency_contact FROM patients WHERE id=?');
                $existing->execute([$id]);
                $existingDetails = $existing->fetch() ?: [];
                if (!array_key_exists('allergies', $_POST)) $allergies = (string)($existingDetails['allergies'] ?? '');
                if (!array_key_exists('emergency_contact', $_POST)) $emergencyContact = (string)($existingDetails['emergency_contact'] ?? '');
            }
            $data = [trim($_POST['first_name'] ?? ''), trim($_POST['middle_name'] ?? ''), trim($_POST['last_name'] ?? ''), trim($_POST['suffix'] ?? ''), ($_POST['birth_date'] ?? '') ?: null, $age, $_POST['sex'] ?? 'Other', trim($_POST['phone'] ?? ''), trim($_POST['address'] ?? ''), $_POST['blood_type'] ?? '', $allergies, $emergencyContact, trim($_POST['notes'] ?? '')];
            if (!$data[0] || !$data[2])
                throw new RuntimeException('First and last name are required.');
            if ($id) {
                $s = $pdo->prepare('UPDATE patients SET first_name=?,middle_name=?,last_name=?,suffix=?,birth_date=?,age=?,sex=?,phone=?,address=?,blood_type=?,allergies=?,emergency_contact=?,notes=? WHERE id=?');
                $s->execute([...$data, $id]);
            } else {
                $number = 'P-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $s = $pdo->prepare('INSERT INTO patients(patient_no,first_name,middle_name,last_name,suffix,birth_date,age,sex,phone,address,blood_type,allergies,emergency_contact,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $s->execute([$number, ...$data]);
            }
            flash('Patient record saved.');
            redirect('patients');
        }
        if ($action === 'patient_delete') {
            $pdo->beginTransaction();
            archive_and_remove_patient($pdo, (int)$_POST['id'], $uid);
            $pdo->commit();
            flash('Patient and connected records deleted. A copy was saved in Backup Records.');
            redirect('patients');
        }
        if ($action === 'patient_visit_count') {
            $patientId = (int)($_POST['id'] ?? 0);
            $updateVisits = $pdo->prepare('UPDATE patients SET visit_count=visit_count+1 WHERE id=? AND is_active=1');
            $updateVisits->execute([$patientId]);
            if (!$updateVisits->rowCount()) throw new RuntimeException('Patient record was not found.');
            flash('Patient visit count updated.');
            redirect('records');
        }
        if ($action === 'patient_blood_type_save') {
            $patientId = (int)($_POST['patient_id'] ?? 0);
            $bloodType = trim((string)($_POST['blood_type'] ?? ''));
            if ($bloodType !== '' && !in_array($bloodType, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
                throw new RuntimeException('Choose a valid blood type.');
            }
            $saveBloodType = $pdo->prepare('UPDATE patients SET blood_type=? WHERE id=?');
            $saveBloodType->execute([$bloodType ?: null, $patientId]);
            flash('Patient blood type updated.');
            header('Location: index.php?page=records&patient=' . $patientId);
            exit;
        }
        if ($action === 'physician_log_delete') {
            $pdo->beginTransaction();
            $findLog = $pdo->prepare('SELECT * FROM physician_logs WHERE id=? FOR UPDATE');
            $findLog->execute([(int)($_POST['id'] ?? 0)]);
            $log = $findLog->fetch();
            if (!$log) throw new RuntimeException('Physician log entry was not found.');
            $pdo->prepare('INSERT INTO physician_log_deletion_archive(log_data,deleted_by) VALUES(?,?)')->execute([json_encode($log, JSON_UNESCAPED_UNICODE), $uid]);
            $pdo->prepare('DELETE FROM physician_logs WHERE id=?')->execute([(int)$_POST['id']]);
            $pdo->commit();
            flash('Physician log entry deleted.');
            redirect('physicians');
        }
        if ($action === 'appointment_save') {
            $patientId=(int)$_POST['patient_id'];
            $duplicate=$pdo->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id=? AND appointment_date=? AND status<>'Cancelled'");
            $duplicate->execute([$patientId,$_POST['appointment_date']]);
            if ((int)$duplicate->fetchColumn()) throw new RuntimeException('This patient already has an active appointment on that date. Choose another date.');
            $s = $pdo->prepare('INSERT INTO appointments(patient_id,physician,appointment_date,appointment_time,reason,status,notes,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $s->execute([$patientId, trim($_POST['physician']), $_POST['appointment_date'], $_POST['appointment_time'], trim($_POST['reason']), $_POST['status'] ?? 'Scheduled', trim($_POST['notes'] ?? ''), $uid]);
            flash('Appointment added.');
            redirect('appointments');
        }
        if ($action === 'appointment_status') {
            if (!in_array($_POST['status'] ?? '', ['Confirmed', 'Cancelled'], true))
                throw new RuntimeException('Invalid appointment status.');
            $appointmentId = (int)($_POST['id'] ?? 0);
            $newStatus = $_POST['status'];
            $confirmedDate = trim((string)($_POST['confirmed_date'] ?? ''));
            $confirmedTime = trim((string)($_POST['confirmed_time'] ?? ''));
            $confirmationNotes = trim((string)($_POST['notes'] ?? ''));
            if ($newStatus === 'Confirmed') {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $confirmedDate) || $confirmedDate < date('Y-m-d')) {
                    throw new RuntimeException('Choose a valid clinic visit date today or later.');
                }
                if (!preg_match('/^\d{2}:\d{2}$/', $confirmedTime)) {
                    throw new RuntimeException('Choose a valid clinic visit time.');
                }
            }
            $pdo->beginTransaction();
            $lookup = $pdo->prepare('SELECT * FROM appointments WHERE id=? FOR UPDATE');
            $lookup->execute([$appointmentId]);
            $appointment = $lookup->fetch();
            if (!$appointment) throw new RuntimeException('Appointment was not found.');
            if (!empty($appointment['cancelled_by_user'])) throw new RuntimeException('This appointment was cancelled by the user and cannot be changed.');
            $createdPatient = false;
            if ($newStatus === 'Confirmed' && empty($appointment['patient_id']) && !empty($appointment['user_id'])) {
                $firstName = trim((string)($appointment['requester_first_name'] ?? '')) ?: 'Unknown';
                $lastName = trim((string)($appointment['requester_last_name'] ?? '')) ?: 'Unknown';
                $patientNo = 'P-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $createPatient = $pdo->prepare('INSERT INTO patients(patient_no,first_name,middle_name,last_name,suffix,birth_date,account_user_id,age,sex,phone,address,emergency_contact,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $createPatient->execute([$patientNo, $firstName, trim((string)($appointment['requester_middle_name'] ?? '')) ?: null, $lastName, trim((string)($appointment['requester_suffix'] ?? '')) ?: null, $appointment['requester_birth_date'] ?: null, (int)$appointment['user_id'], $appointment['requester_age'] === null ? null : (int)$appointment['requester_age'], $appointment['requester_gender'] ?: 'Other', $appointment['requester_phone'] ?: null, $appointment['requester_address'] ?: null, $appointment['requester_emergency_contact'] ?: null, $appointment['reason'] ?: null]);
                $patientId = (int)$pdo->lastInsertId();
                $createdPatient = true;
                $pdo->prepare('UPDATE appointments SET patient_id=?,status=?,confirmed_date=?,confirmed_time=?,notes=? WHERE id=?')->execute([$patientId, $newStatus, $confirmedDate, $confirmedTime, $confirmationNotes, $appointmentId]);
            } elseif ($newStatus === 'Cancelled') {
                if (!empty($appointment['user_id'])) {
                    $patientId = !empty($appointment['patient_id']) ? (int)$appointment['patient_id'] : null;
                    $pdo->prepare("UPDATE appointments SET patient_id=NULL,status='Cancelled',cancelled_by_user=0 WHERE id=?")->execute([$appointmentId]);
                    remove_unused_online_patient($pdo, $patientId);
                } else {
                    $pdo->prepare("UPDATE appointments SET status='Cancelled',cancelled_by_user=0 WHERE id=?")->execute([$appointmentId]);
                }
            } else {
                $pdo->prepare('UPDATE appointments SET status=?,confirmed_date=?,confirmed_time=?,notes=? WHERE id=?')->execute([$newStatus, $confirmedDate, $confirmedTime, $confirmationNotes, $appointmentId]);
            }
            $pdo->commit();
            flash($createdPatient ? 'Appointment confirmed and patient added to Patient records.' : 'Appointment status updated.');
            redirect('appointments');
        }
        if ($action === 'appointment_delete') {
            $appointmentQuery = $pdo->prepare('SELECT patient_id FROM appointments WHERE id=?');
            $appointmentQuery->execute([(int)($_POST['id'] ?? 0)]);
            $appointmentPatientId = $appointmentQuery->fetchColumn();
            if ($appointmentPatientId !== false && $appointmentPatientId !== null) {
                $pdo->beginTransaction();
                archive_and_remove_patient($pdo, (int)$appointmentPatientId, $uid, true);
                $pdo->commit();
                flash('Patient and connected records moved to Deleted patient archive. Online requests remain in the user portal.');
            } else {
                $pdo->prepare('UPDATE appointments SET admin_hidden=1 WHERE id=?')->execute([(int) $_POST['id']]);
                flash('Appointment removed from the admin list. The request remains in the user portal.');
            }
            redirect('appointments');
        }
        if ($action === 'record_save') {
            $patientId = (int)($_POST['patient_id'] ?? 0);
            $recordId = (int)($_POST['record_id'] ?? 0);
            $selectedPhysician = trim((string)($_POST['physician'] ?? ''));
            $physicianCheck = $pdo->prepare("SELECT COUNT(*) FROM physician_logs WHERE TRIM(physician)=?");
            $physicianCheck->execute([$selectedPhysician]);
            if ($selectedPhysician === '' || !(int)$physicianCheck->fetchColumn()) throw new RuntimeException('Choose a physician listed in Physicians Log.');
            $allergies = trim((string)($_POST['allergies'] ?? ''));
            if (array_key_exists('blood_type', $_POST)) {
                $bloodType = trim((string)$_POST['blood_type']);
                if ($bloodType !== '' && !in_array($bloodType, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
                    throw new RuntimeException('Choose a valid blood type.');
                }
                $pdo->prepare('UPDATE patients SET blood_type=?,allergies=? WHERE id=?')->execute([$bloodType ?: null, $allergies ?: null, $patientId]);
            }
            $values = [$_POST['visit_date'], trim($_POST['physician']), trim($_POST['chief_complaint']), trim($_POST['diagnosis'] ?? ''), trim($_POST['treatment'] ?? ''), trim($_POST['prescription'] ?? ''), $allergies ?: null, ($_POST['follow_up_date'] ?? '') ?: null];
            if ($recordId) {
                $existingRecord = $pdo->prepare('SELECT id FROM medical_records WHERE id=? AND patient_id=?');
                $existingRecord->execute([$recordId, $patientId]);
                if (!$existingRecord->fetchColumn()) throw new RuntimeException('Consultation record was not found.');
                $s = $pdo->prepare('UPDATE medical_records SET visit_date=?,physician=?,chief_complaint=?,diagnosis=?,treatment=?,prescription=?,allergies=?,follow_up_date=? WHERE id=? AND patient_id=?');
                $s->execute([...$values, $recordId, $patientId]);
            } else {
                $existingCount = $pdo->prepare('SELECT COUNT(*) FROM medical_records WHERE patient_id=?');
                $existingCount->execute([$patientId]);
                if ((int)$existingCount->fetchColumn() > 0) throw new RuntimeException('A consultation record already exists for this patient. Edit the existing record instead.');
                $s = $pdo->prepare('INSERT INTO medical_records(patient_id,visit_date,physician,chief_complaint,diagnosis,treatment,prescription,allergies,follow_up_date,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)');
                $s->execute([$patientId, ...$values, $uid]);
            }
            flash('Visit record saved.');
            header('Location: index.php?page=records&patient=' . $patientId);
            exit;
        }
        if ($action === 'log_save') {
            $s = $pdo->prepare('INSERT INTO physician_logs(physician,log_date,start_time,end_time,activity,patient_count,notes,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $s->execute([trim($_POST['physician']), $_POST['log_date'], ($_POST['start_time'] ?? '') ?: null, ($_POST['end_time'] ?? '') ?: null, trim($_POST['activity']), (int) ($_POST['patient_count'] ?? 0), trim($_POST['notes'] ?? ''), $uid]);
            flash('Physician log saved.');
            redirect('physicians');
        }
        if ($action === 'inventory_save') {
            $id = (int) ($_POST['id'] ?? 0);
            $qty = (int) $_POST['quantity'];
            $level = (int) $_POST['reorder_level'];
            if ($qty < 0 || $level < 0)
                throw new RuntimeException('Quantity and reorder level cannot be negative.');
            if (!$id) {
                $s = $pdo->prepare('INSERT INTO inventory(item_name,category,quantity,unit,reorder_level,expiry_date,supplier,public_description,is_medicine,public_visible) VALUES(?,?,?,?,?,?,?,?,?,?)');
                $s->execute([trim($_POST['item_name']), trim($_POST['category']), $qty, trim($_POST['unit']), $level, ($_POST['expiry_date'] ?? '') ?: null, trim($_POST['supplier'] ?? ''), trim($_POST['public_description']??''), isset($_POST['is_medicine']) ? 1 : 0, isset($_POST['public_visible']) ? 1 : 0]);
            } else {
                $s = $pdo->prepare('UPDATE inventory SET item_name=?,category=?,quantity=?,unit=?,reorder_level=?,expiry_date=?,supplier=?,public_description=?,is_medicine=?,public_visible=? WHERE id=?');
                $s->execute([trim($_POST['item_name']), trim($_POST['category']), $qty, trim($_POST['unit']), $level, ($_POST['expiry_date'] ?? '') ?: null, trim($_POST['supplier'] ?? ''), trim($_POST['public_description']??''), isset($_POST['is_medicine']) ? 1 : 0, isset($_POST['public_visible']) ? 1 : 0, $id]);
            }
            $id = $id ?: (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO inventory_transactions(inventory_id,change_qty,reason,user_id) VALUES(?,?,?,?)')->execute([$id, 0, $qty ? 'Initial stock / count updated' : 'Stock item created', $uid]);
            flash('Inventory item saved.');
            redirect('inventory');
        }
        if ($action === 'stock_adjust') {
            $id = (int) $_POST['id'];
            $delta = (int) $_POST['change_qty'];
            if (!$delta)
                throw new RuntimeException('Enter a non-zero stock adjustment.');
            $pdo->beginTransaction();
            $s = $pdo->prepare('SELECT quantity FROM inventory WHERE id=? FOR UPDATE');
            $s->execute([$id]);
            $current = $s->fetchColumn();
            if ($current === false || (int) $current + $delta < 0) {
                $pdo->rollBack();
                throw new RuntimeException('Adjustment is unavailable: stock cannot be negative.');
            }
            $pdo->prepare('UPDATE inventory SET quantity=quantity+? WHERE id=?')->execute([$delta, $id]);
            $pdo->prepare('INSERT INTO inventory_transactions(inventory_id,change_qty,reason,user_id) VALUES(?,?,?,?)')->execute([$id, $delta, trim($_POST['reason']), $uid]);
            $pdo->commit();
            flash('Stock adjustment recorded.');
            redirect('inventory');
        }
        if ($action === 'inventory_delete') {
            $pdo->prepare('DELETE FROM inventory WHERE id=?')->execute([(int) $_POST['id']]);
            flash('Inventory item deleted.');
            redirect('inventory');
        }
        if ($action === 'user_save' && is_admin()) {
            $password = $_POST['password'] ?? '';
            $role = in_array($_POST['role'] ?? '', ['admin','physician'], true) ? $_POST['role'] : 'staff';
            if (strlen($password) < 8)
                throw new RuntimeException('Password must contain at least 8 characters.');
            $s = $pdo->prepare('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)');
            $s->execute([trim($_POST['name']), strtolower(trim($_POST['email'])), password_hash($password, PASSWORD_DEFAULT), $role]);
            flash('Staff account created.');
            redirect('users');
        }
        if ($action === 'user_toggle' && is_admin()) {
            if ((int) $_POST['id'] === $uid)
                throw new RuntimeException('You cannot deactivate your own account.');
            $pdo->prepare('UPDATE users SET active=1-active WHERE id=?')->execute([(int) $_POST['id']]);
            flash('Account status updated.');
            redirect('users');
        }
        throw new RuntimeException('You do not have access to that action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction())
            $pdo->rollBack();
        flash($e instanceof PDOException ? 'Could not save. Check the entered values and try again.' : $e->getMessage(), 'error');
        redirect($page);
    }
}
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$today = date('Y-m-d');
$stats = ['today' => (int) $pdo->query('SELECT COUNT(*) FROM appointments WHERE appointment_date=CURDATE() AND status<>"Cancelled"')->fetchColumn()];
if ($page === 'dashboard') {
    $stats += [
        'patients' => (int) $pdo->query('SELECT COUNT(*) FROM patients WHERE is_active=1')->fetchColumn(),
        'stock' => (int) $pdo->query('SELECT COUNT(*) FROM inventory WHERE quantity<=reorder_level')->fetchColumn(),
        'visits' => (int) $pdo->query('SELECT COUNT(*) FROM medical_records WHERE visit_date=CURDATE()')->fetchColumn(),
    ];
}
$title = ['dashboard' => 'Overview', 'appointments' => 'Appointments', 'patients' => 'Patient records', 'records' => 'Health records', 'physicians' => 'Physicians log', 'inventory' => 'Inventory', 'users' => 'Staff accounts', 'backup' => 'Backup', 'backup_records' => 'Backup Records', 'reports' => 'Reports', 'audit' => 'Activity log'][$page] ?? 'Overview';
?><!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · <?= h(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="logo/logo%20barangay.png">
    <link rel="stylesheet" href="assets/style.css?v=staff-readable-3">
</head>

<body class="staff-page page-<?= h((string)$page) ?>">
    <div class="app-shell">
        <aside class="sidebar"><a class="brand" href="index.php"><img class="brand-logo"
                    src="assets/barangay-clinic-logo.png"
                    alt="Barangay clinic logo"><span><b>CarePoint</b><small>Barangay Clinic</small></span></a>
            <div class="nav-caption">WORKSPACE</div>
            <nav>
                <?php foreach ([
                    'dashboard' => '&#9635;|Overview',
                    'inventory' => '&#9638;|Inventory',
                    'appointments' => '&#9633;|Appointments',
                ] as $key => $entry): [$icon, $label] = explode('|', $entry); ?>
                    <a class="nav-link <?= $page === $key ? 'active' : '' ?>" href="index.php?page=<?= $key ?>"><span><?= $icon ?></span><?= h($label) ?></a>
                <?php endforeach; ?>
                <div class="sidebar-divider"></div>
                <?php foreach ([
                    'patients' => '&#9823;|Patients',
                    'records' => '&#9634;|Health records',
                    'physicians' => '&#9711;|Physicians log',
                ] as $key => $entry): [$icon, $label] = explode('|', $entry); ?>
                    <a class="nav-link <?= $page === $key ? 'active' : '' ?>" href="index.php?page=<?= $key ?>"><span><?= $icon ?></span><?= h($label) ?></a>
                <?php endforeach; ?>
                <?php if (is_admin()): ?><div class="sidebar-divider"></div><?php endif; ?>
                <?php if (is_admin()): ?>
                    <details class="nav-group" <?= in_array($page, ['reports','backup','backup_records','audit'], true) ? 'open' : '' ?>>
                        <summary class="nav-link"><span>⚙</span>System Administration<span class="nav-chevron">⌄</span></summary>
                        <div class="nav-submenu">
                            <?php foreach (['reports' => '◧|Reports', 'backup' => '↓|Backup', 'backup_records' => '▤|Backup Records', 'audit' => '◷|Activity Log'] as $key => $entry): [$icon,$label]=explode('|',$entry); ?>
                                <a class="nav-link <?= $page === $key ? 'active' : '' ?>" href="index.php?page=<?= $key ?>"><span><?=h($icon)?></span><?= h($label) ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endif; ?>
            </nav>
            <div class="sidebar-bottom">
                <?php if (is_admin()): ?><a class="nav-link <?= $page === 'users' ? 'active' : '' ?>" href="index.php?page=users"><span>♧</span>Staff Accounts</a><?php endif; ?><div class="user-badge">
                    <div class="avatar"><?= h(strtoupper(substr($_SESSION['user']['name'], 0, 1))) ?></div>
                    <span><b><?= h($_SESSION['user']['name']) ?></b><small><?= h(ucfirst($_SESSION['user']['role'])) ?></small></span><a
                        title="Sign out" href="logout.php?scope=staff">↗</a>
                </div>
            </div>
        </aside>
        <main class="main">
            <header class="topbar">
                <div><span class="eyebrow">CLINIC WORKSPACE</span>
                    <h1><?= h($title) ?></h1>
                </div>
                <div class="top-actions"><span class="date-chip">◷ &nbsp;<?= date('D, M j, Y') ?></span><span
                        class="avatar small-avatar"><?= h(strtoupper(substr($_SESSION['user']['name'], 0, 1))) ?></span>
                </div>
            </header>
            <section class="content">
                <?php if ($flash): ?>
                    <div class="alert <?= h($flash[1]) ?>"><?= h($flash[0]) ?></div><?php endif; ?>
                <?php if ($page === 'dashboard'):
                    $upcoming = $pdo->query("SELECT a.*,COALESCE(a.confirmed_date,a.appointment_date) AS clinic_date,COALESCE(a.confirmed_time,a.appointment_time) AS clinic_time,p.patient_no,p.first_name,p.last_name FROM appointments a JOIN patients p ON p.id=a.patient_id WHERE COALESCE(a.confirmed_date,a.appointment_date)>=CURDATE() AND a.status IN ('Scheduled','Confirmed') ORDER BY COALESCE(a.confirmed_date,a.appointment_date),COALESCE(a.confirmed_time,a.appointment_time) LIMIT 7")->fetchAll();
                    $missed = (int) $pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date<CURDATE() AND status IN ('Scheduled','Confirmed')")->fetchColumn();
                    $expiring = (int) $pdo->query("SELECT COUNT(*) FROM inventory WHERE expiry_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 90 DAY)")->fetchColumn();
                    $low = $pdo->query('SELECT * FROM inventory WHERE quantity<=reorder_level ORDER BY quantity ASC LIMIT 5')->fetchAll(); ?>
                    <div class="welcome overview-welcome">
                        <div>
                            <p class="eyebrow light">YOUR CLINIC AT A GLANCE</p>
                            <h2>Good <?= date('H') < 12 ? 'morning' : (date('H') < 18 ? 'afternoon' : 'evening') ?>,
                                <?= h(explode(' ', $_SESSION['user']['name'])[0]) ?>.
                            </h2>
                            <p>Here’s what’s happening at your clinic today.</p>
                        </div>
                        <div class="welcome-icon">✚</div>
                    </div>
                    <div class="stat-grid overview-stats">
                        <article class="stat-card"><span class="stat-icon mint">♙</span><span class="stat-label">Registered
                                patients</span><b><?= $stats['patients'] ?></b><small>Patient directory</small></article>
                        <article class="stat-card"><span class="stat-icon blue">▣</span><span
                                class="stat-label">Appointments
                                today</span><b><?= $stats['today'] ?></b><small><?= date('F j') ?></small></article>
                        <article class="stat-card"><span class="stat-icon amber">▧</span><span class="stat-label">Items to
                                restock</span><b><?= $stats['stock'] ?></b><small>At or below reorder level</small>
                        </article>
                        <article class="stat-card"><span class="stat-icon violet">▤</span><span class="stat-label">Visits
                                recorded today</span><b><?= $stats['visits'] ?></b><small>Health records</small></article>
                    </div><?php include __DIR__ . '/monthly_health_report.php'; ?><?php if ($missed): ?>
                        <div class="alert error"><b><?= $missed ?></b> appointment(s) are overdue and need a status update. <a
                                href="index.php?page=appointments">Review appointments</a></div>
                    <?php endif; ?>     <?php if ($expiring): ?>
                        <div class="alert error"><b><?= $expiring ?></b> inventory item<?= $expiring === 1 ? '' : 's' ?> <?= $expiring === 1 ? 'expires' : 'expire' ?> within the next 90 days. <a
                                href="index.php?page=inventory">Review inventory</a></div><?php endif; ?>
                    <div class="dashboard-grid">
                        <section class="panel">
                            <div class="panel-heading">
                                <div>
                                    <h3>Upcoming appointments</h3>
                                    <p>Next scheduled clinic visits</p>
                                </div><a class="text-link" href="index.php?page=appointments">View all →</a>
                            </div><?php if (!$upcoming): ?>
                                <div class="empty-state">
                                    <div>▣</div><b>No upcoming appointments</b><span>New bookings will appear here.</span>
                                </div><?php else: ?>
                                <div class="table-wrap">
                                    <table>
                                        <thead>
                                            <tr>
                                                <th>Patient</th>
                                                <th>Date & time</th>
                                                <th>Physician</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody><?php foreach ($upcoming as $a): ?>
                                                <tr>
                                                    <td><b><?= h($a['first_name'] . ' ' . $a['last_name']) ?></b><small
                                                            class="cell-sub"><?= h($a['patient_no']) ?></small></td>
                                                    <td><?= h(date('M j, Y', strtotime($a['clinic_date']))) ?><small
                                                            class="cell-sub"><?= h(date('g:i A', strtotime($a['clinic_time']))) ?></small>
                                                    </td>
                                                    <td><?= h($a['physician']) ?></td>
                                                    <td><span
                                                            class="pill <?= strtolower($a['status']) ?>"><?= h($a['status']) ?></span>
                                                    </td>
                                                </tr><?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div><?php endif; ?>
                        </section>
                        <section class="panel">
                            <div class="panel-heading">
                                <div>
                                    <h3>Stock alerts</h3>
                                    <p>Supplies that need attention</p>
                                </div><a class="text-link" href="index.php?page=inventory">Inventory →</a>
                            </div><?php if (!$low): ?>
                                <div class="empty-state">
                                    <div>✓</div><b>Stock levels look good</b><span>No items need a reorder right now.</span>
                                </div><?php else:
                                foreach ($low as $item): ?>
                                    <div class="stock-row"><span
                                            class="stock-symbol">▧</span><span><b><?= h($item['item_name']) ?></b><small><?= h($item['category']) ?></small></span><span
                                            class="stock-count low-stock"><?= h($item['quantity']) ?>             <?= h($item['unit']) ?></span>
                                    </div><?php endforeach; endif; ?>
                        </section>
                    </div>
                    <section class="workspace-about margin-top"><div><p class="eyebrow">CAREPOINT WORKSPACE</p><h2>One place for everyday clinic work</h2><p>Keep patient details organized, review each person's consultation history, and coordinate appointments and supplies from the same workspace.</p></div><div class="guide-grid"><article class="guide-card"><span class="stat-icon mint">♙</span><h3>Patient information</h3><p>Maintain contact details, age, allergies, and emergency contacts.</p><a class="text-link" href="index.php?page=patients">Open patients →</a></article><article class="guide-card"><span class="stat-icon blue">▤</span><h3>Care history</h3><p>View each patient's profile and previous consultations.</p><a class="text-link" href="index.php?page=records">View health records →</a></article><article class="guide-card"><span class="stat-icon amber">▣</span><h3>Clinic operations</h3><p>Keep appointments current and check medicine and supply levels.</p><a class="text-link" href="index.php?page=appointments">Manage appointments →</a></article></div></section>
                <?php elseif ($page === 'patients'): include __DIR__ . '/patients.php'; ?><?php elseif ($page === 'appointments'): include __DIR__ . '/appointment.php'; ?><?php elseif ($page === 'records'): include __DIR__ . '/health_record.php'; ?><?php elseif ($page === 'physicians'): include __DIR__ . '/physicians.php'; ?><?php elseif ($page === 'inventory'): include __DIR__ . '/inventory.php'; ?><?php elseif ($page === 'backup'): include __DIR__ . '/backup.php'; ?><?php elseif ($page === 'reports'): include __DIR__ . '/reports.php'; ?><?php elseif ($page === 'audit'): include __DIR__ . '/audit.php'; ?><?php elseif ($page === 'users'):
                                                                 include __DIR__ . '/staff_account.php'; ?><?php elseif ($page === 'backup_records'): include __DIR__ . '/backup_records.php'; ?><?php else: ?>
                    <section class="panel">
                        <div class="empty-state"><b>Page not found</b><span>That section is unavailable for your
                                account.</span><a href="index.php">Return to overview</a></div>
                    </section><?php endif; ?>
            </section>
            <footer class="footer">CarePoint Clinic Management <span>·</span> Private clinic workspace</footer>
        </main>
    </div>
    <script src="assets/app.js"></script>
</body>

</html>
