<?php
require_once __DIR__ . '/includes.php';
require_clinic_staff();
if (!is_admin()) { http_response_code(403); exit('Administrator access required.'); }
$embedded = basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php';
$pdo = db();
ensure_runtime_schema($pdo);
$ageColumn = $pdo->query("SHOW COLUMNS FROM patients LIKE 'age'")->fetch();
if (!$ageColumn) $pdo->exec('ALTER TABLE patients ADD age TINYINT UNSIGNED NULL AFTER birth_date');
$pdo->exec('CREATE TABLE IF NOT EXISTS patient_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, patient_no VARCHAR(24) NOT NULL, patient_name VARCHAR(170) NOT NULL, date_in DATETIME NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, patient_data LONGTEXT NOT NULL, deleted_by INT UNSIGNED NULL, INDEX idx_patient_archive_deleted(deleted_at), INDEX idx_patient_archive_no(patient_no)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS patient_backup_files (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, file_name VARCHAR(180) NOT NULL UNIQUE, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, patient_count INT UNSIGNED NOT NULL DEFAULT 0, patients_json LONGTEXT NOT NULL, INDEX idx_patient_backup_created(created_at)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS physician_log_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, log_data LONGTEXT NOT NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_by INT UNSIGNED NULL, INDEX idx_deleted_log_date(deleted_at)) ENGINE=InnoDB');
$tables = ['users','patients','patient_deletion_archive','patient_backup_files','appointments','physician_logs','physician_log_deletion_archive','inventory','medical_records','inventory_transactions','audit_logs'];
if (isset($_GET['cancel'])) { unset($_SESSION['restore_preview']); header('Location: ' . ($embedded ? 'index.php?page=backup' : 'backup.php')); exit; }
$patientColumns = ['patient_no','first_name','middle_name','last_name','suffix','birth_date','age','sex','phone','address','blood_type','allergies','emergency_contact','notes','visit_count','is_active','created_at'];
if (isset($_GET['download']) && $_GET['download'] === 'patients') {
    $rows = $pdo->query('SELECT '.implode(',', $patientColumns).' FROM patients ORDER BY last_name,first_name')->fetchAll();
    $filename='barangay-clinic-patients-'.date('Y-m-d-His').'-'.strtoupper(bin2hex(random_bytes(2))).'.csv';
    $patientIds = $pdo->query('SELECT id,patient_no,account_user_id FROM patients')->fetchAll();
    $patientIdByNumber = [];
    $patientIdByUser = [];
    foreach ($patientIds as $patientRow) {
        $patientIdByNumber[$patientRow['patient_no']] = (int)$patientRow['id'];
        if ($patientRow['account_user_id'] !== null) $patientIdByUser[(int)$patientRow['account_user_id']] = (int)$patientRow['id'];
    }
    $recordsByPatient = [];
    foreach ($pdo->query('SELECT * FROM medical_records ORDER BY visit_date DESC,id DESC')->fetchAll() as $record) $recordsByPatient[(int)$record['patient_id']][] = $record;
    $appointmentsByPatient = [];
    foreach ($pdo->query('SELECT * FROM appointments ORDER BY appointment_date DESC,appointment_time DESC,id DESC')->fetchAll() as $appointment) {
        $patientId = $appointment['patient_id'] !== null ? (int)$appointment['patient_id'] : ($patientIdByUser[(int)($appointment['user_id'] ?? 0)] ?? 0);
        if ($patientId) $appointmentsByPatient[$patientId][] = $appointment;
    }
    $patientSnapshots = [];
    foreach ($rows as $patientRow) {
        $patientId = $patientIdByNumber[$patientRow['patient_no']] ?? 0;
        $patientSnapshots[] = [
            'patient' => $patientRow,
            'medical_records' => $recordsByPatient[$patientId] ?? [],
            'appointments' => $appointmentsByPatient[$patientId] ?? [],
        ];
    }
    $save=$pdo->prepare('INSERT INTO patient_backup_files(file_name,patient_count,patients_json) VALUES(?,?,?)');
    $save->execute([$filename,count($rows),json_encode($patientSnapshots,JSON_UNESCAPED_UNICODE)]);
    audit_log($pdo, (int)$_SESSION['user']['id'], 'patient_backup_download', 'patients');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, $patientColumns);
    foreach ($rows as $row) fputcsv($out, $row);
    fclose($out);
    exit;
}
if (isset($_GET['download']) && $_GET['download'] === 'full') {
    $data = ['format'=>'barangay-clinic-backup','version'=>2,'created_at'=>date(DATE_ATOM),'tables'=>[]];
    foreach ($tables as $table) $data['tables'][$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll();
    audit_log($pdo, (int)$_SESSION['user']['id'], 'backup_download', 'database');
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="barangay-clinic-full-backup-'.date('Y-m-d-His').'.json"');
    echo json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
    exit;
}
$backupFlash = $_SESSION['backup_flash'] ?? [];
unset($_SESSION['backup_flash']);
$error = $backupFlash['error'] ?? '';
$message = $backupFlash['message'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['action'] ?? '') === 'preview') {
            if (empty($_FILES['backup']['tmp_name']) || $_FILES['backup']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Pumili muna ng valid na backup file.');
            $filename = basename($_FILES['backup']['name']);
            $raw = file_get_contents($_FILES['backup']['tmp_name']);
            if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'csv') {
                $stream = fopen('php://temp', 'r+'); fwrite($stream, $raw); rewind($stream);
                $headers = fgetcsv($stream);
                if (!$headers) throw new RuntimeException('Walang laman ang CSV backup.');
                $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
                if (!in_array('patient_no',$headers,true) || !in_array('first_name',$headers,true) || !in_array('last_name',$headers,true)) throw new RuntimeException('Hindi ito patient backup CSV mula sa clinic system.');
                $import = [];
                while (($values=fgetcsv($stream)) !== false) { if (count($values)!==count($headers)) continue; $row=array_combine($headers,$values); if (trim($row['patient_no']??'')!=='') $import[]=$row; }
                fclose($stream);
                // A downloaded patient CSV has matching visit and appointment snapshots
                // stored in this database. Reuse them when the same file is restored.
                $savedByNumber = [];
                $savedBackup = $pdo->prepare('SELECT patients_json FROM patient_backup_files WHERE file_name=? ORDER BY id DESC LIMIT 1');
                $savedBackup->execute([$filename]);
                $savedSnapshots = json_decode((string)$savedBackup->fetchColumn(), true) ?: [];
                foreach ($savedSnapshots as $savedSnapshot) {
                    $savedPatient = $savedSnapshot['patient'] ?? $savedSnapshot;
                    if (!empty($savedPatient['patient_no'])) $savedByNumber[$savedPatient['patient_no']] = $savedSnapshot;
                }
                $patientIdByNumber = [];
                $patientIdByUser = [];
                foreach ($pdo->query('SELECT id,patient_no,account_user_id FROM patients')->fetchAll() as $patientRow) {
                    $patientIdByNumber[$patientRow['patient_no']] = (int)$patientRow['id'];
                    if ($patientRow['account_user_id'] !== null) $patientIdByUser[(int)$patientRow['account_user_id']] = (int)$patientRow['id'];
                }
                $recordsByPatient = [];
                foreach ($pdo->query('SELECT * FROM medical_records ORDER BY visit_date DESC,id DESC')->fetchAll() as $record) $recordsByPatient[(int)$record['patient_id']][] = $record;
                $appointmentsByPatient = [];
                foreach ($pdo->query('SELECT * FROM appointments ORDER BY appointment_date DESC,appointment_time DESC,id DESC')->fetchAll() as $appointment) {
                    $patientId = $appointment['patient_id'] !== null ? (int)$appointment['patient_id'] : ($patientIdByUser[(int)($appointment['user_id'] ?? 0)] ?? 0);
                    if ($patientId) $appointmentsByPatient[$patientId][] = $appointment;
                }
                $previewSnapshots = [];
                foreach ($import as $patientRow) {
                    $patientId = $patientIdByNumber[$patientRow['patient_no']] ?? 0;
                    $saved = $savedByNumber[$patientRow['patient_no']] ?? [];
                    $previewSnapshots[] = ['patient'=>$patientRow,'medical_records'=>$saved['medical_records'] ?? ($recordsByPatient[$patientId] ?? []),'appointments'=>$saved['appointments'] ?? ($appointmentsByPatient[$patientId] ?? [])];
                }
                $_SESSION['restore_preview'] = ['kind'=>'patients_csv','filename'=>$filename,'patients'=>$import,'snapshots'=>$previewSnapshots];
            } else {
                $backup = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (($backup['format']??'')!=='barangay-clinic-backup' || !is_array($backup['tables']??null)) throw new RuntimeException('Hindi ito Barangay Clinic full-system backup.');
                $patients = $backup['tables']['patients']??[];
                if (!is_array($patients)) throw new RuntimeException('Invalid ang patient data sa backup.');
                $_SESSION['restore_preview'] = ['kind'=>'full_json','filename'=>$filename,'backup'=>$backup,'patients'=>$patients];
            }
        } elseif (($_POST['action'] ?? '') === 'restore_confirm') {
            $preview = $_SESSION['restore_preview']??null;
            if (!$preview) throw new RuntimeException('Mag-upload muna ng backup at tingnan ang preview.');
            if ($preview['kind'] === 'patients_csv') {
                $pdo->beginTransaction();
                $sql='INSERT INTO patients('.implode(',',array_map(fn($c)=>"`$c`",$patientColumns)).') VALUES('.implode(',',array_fill(0,count($patientColumns),'?')).') ON DUPLICATE KEY UPDATE '.implode(',',array_map(fn($c)=>"`$c`=VALUES(`$c`)",array_slice($patientColumns,1)));
                $stmt=$pdo->prepare($sql);
                foreach ($preview['patients'] as $row) { $values=[]; foreach ($patientColumns as $column) { $value=$row[$column]??null; if($column==='is_active'&&($value===null||$value===''))$value=1; if($column==='visit_count'&&($value===null||$value===''))$value=0; $values[]=$value===''?null:$value; } $stmt->execute($values); }
                $currentPatientIds = [];
                foreach ($pdo->query('SELECT id,patient_no FROM patients')->fetchAll() as $patientRow) $currentPatientIds[$patientRow['patient_no']] = (int)$patientRow['id'];
                $appointmentColumns = $pdo->query('SHOW COLUMNS FROM appointments')->fetchAll(PDO::FETCH_COLUMN);
                $findSavedAppointment = $pdo->prepare('SELECT id,patient_id,user_id,appointment_date,appointment_time,reason,status FROM appointments WHERE id=?');
                $findDuplicateAppointment = $pdo->prepare('SELECT id FROM appointments WHERE patient_id=? AND appointment_date=? AND appointment_time=? AND reason=? AND status=? AND created_at <=> ? LIMIT 1');
                foreach (($preview['snapshots'] ?? []) as $snapshot) {
                    $patient = $snapshot['patient'] ?? [];
                    $patientId = $currentPatientIds[$patient['patient_no'] ?? ''] ?? 0;
                    if (!$patientId) continue;
                    foreach (($snapshot['appointments'] ?? []) as $appointment) {
                        if (!is_array($appointment)) continue;
                        $oldId = (int)($appointment['id'] ?? 0);
                        if ($oldId) {
                            $findSavedAppointment->execute([$oldId]);
                            $current = $findSavedAppointment->fetch();
                            if ($current && (string)($current['user_id'] ?? '') === (string)($appointment['user_id'] ?? '') && (string)$current['appointment_date'] === (string)($appointment['appointment_date'] ?? '') && (string)$current['appointment_time'] === (string)($appointment['appointment_time'] ?? '') && (string)$current['reason'] === (string)($appointment['reason'] ?? '') && (string)$current['status'] === (string)($appointment['status'] ?? '') && ($current['patient_id'] === null || (int)$current['patient_id'] === $patientId)) {
                                $pdo->prepare('UPDATE appointments SET patient_id=?,admin_hidden=? WHERE id=?')->execute([$patientId, (int)($appointment['admin_hidden'] ?? 0), $oldId]);
                                continue;
                            }
                        }
                        unset($appointment['id']);
                        $appointment['patient_id'] = $patientId;
                        $findDuplicateAppointment->execute([$patientId, $appointment['appointment_date'] ?? '', $appointment['appointment_time'] ?? '', $appointment['reason'] ?? '', $appointment['status'] ?? 'Scheduled', $appointment['created_at'] ?? null]);
                        if ($findDuplicateAppointment->fetchColumn()) continue;
                        if (!empty($appointment['user_id'])) { $userCheck=$pdo->prepare('SELECT id FROM users WHERE id=?'); $userCheck->execute([(int)$appointment['user_id']]); if (!$userCheck->fetchColumn()) $appointment['user_id']=null; }
                        if (!empty($appointment['created_by'])) { $userCheck=$pdo->prepare('SELECT id FROM users WHERE id=?'); $userCheck->execute([(int)$appointment['created_by']]); if (!$userCheck->fetchColumn()) $appointment['created_by']=null; }
                        $appointment = array_intersect_key($appointment, array_flip($appointmentColumns));
                        $appointmentNames = array_keys($appointment);
                        $insertAppointment = $pdo->prepare('INSERT INTO appointments (`' . implode('`,`', $appointmentNames) . '`) VALUES (' . implode(',', array_fill(0, count($appointmentNames), '?')) . ')');
                        $insertAppointment->execute(array_values($appointment));
                    }
                }
                $sourceFilename = basename($preview['filename']);
                $sourceExtension = pathinfo($sourceFilename, PATHINFO_EXTENSION);
                $restoreSuffix = ' - restored ' . date('Y-m-d-His') . '-' . strtoupper(bin2hex(random_bytes(2)));
                $extensionSuffix = $sourceExtension !== '' ? '.' . $sourceExtension : '';
                $baseLimit = max(1, 180 - strlen($restoreSuffix) - strlen($extensionSuffix));
                $storedFilename = substr(pathinfo($sourceFilename, PATHINFO_FILENAME), 0, $baseLimit) . $restoreSuffix . $extensionSuffix;
                $savedSnapshots = $preview['snapshots'] ?? [];
                $savePreview = $pdo->prepare('INSERT INTO patient_backup_files(file_name,patient_count,patients_json) VALUES(?,?,?)');
                $savePreview->execute([$storedFilename,count($savedSnapshots),json_encode($savedSnapshots,JSON_UNESCAPED_UNICODE)]);
                $pdo->commit();
                $message='Naibalik ang '.count($preview['patients']).' patient record(s). Existing records with the same Patient ID were updated.';
            } else {
                $backup=$preview['backup'];
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $pdo->beginTransaction();
                foreach (array_reverse($tables) as $table) $pdo->exec("DELETE FROM `$table`");
                foreach ($tables as $table) {
                    $rows=$backup['tables'][$table]??[];
                    if (!is_array($rows)) throw new RuntimeException('Invalid ang backup table data.');
                    foreach ($rows as $row) {
                        if (!is_array($row)||!$row) continue;
                        $available=$pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
                        $columns=array_values(array_intersect(array_keys($row),$available));
                        if (!$columns) continue;
                        $sql='INSERT INTO `'.$table.'` (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')';
                        $pdo->prepare($sql)->execute(array_map(fn($column)=>$row[$column],$columns));
                    }
                }
                $pdo->commit(); $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                $message='Naibalik ang full clinic backup.';
            }
            unset($_SESSION['restore_preview']);
            $actorId=(int)($_SESSION['user']['id']??0);
            if ($actorId) { $actorCheck=$pdo->prepare('SELECT id FROM users WHERE id=?'); $actorCheck->execute([$actorId]); if (!$actorCheck->fetchColumn()) $actorId=0; }
            audit_log($pdo,$actorId,'backup_restore','database');
        } else throw new RuntimeException('Invalid na restore request.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Throwable $ignored) {}
        $error='Hindi natuloy: '.$e->getMessage();
    }
    $_SESSION['backup_flash'] = ['error' => $error, 'message' => $message];
    header('Location: ' . ($embedded ? 'index.php?page=backup' : 'backup.php'));
    exit;
}
$preview=$_SESSION['restore_preview']??null;
?><?php if (!$embedded): ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Backup and restore · <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="logo/logo%20barangay.png"><link rel="stylesheet" href="assets/style.css"></head><body><main class="content"><?php endif; ?><div class="toolbar"><div><h1 class="section-title">Data backup and restore</h1><p class="muted">Download the patient list as a spreadsheet-friendly CSV file.</p></div><?php if (!$embedded): ?><a class="button secondary" href="index.php">Back to clinic</a><?php endif; ?></div><?php if($error):?><div class="alert error"><?=h($error)?></div><?php endif;?><?php if($message):?><div class="alert success"><?=h($message)?></div><?php endif;?><section class="panel"><div class="panel-heading"><div><h3>Download backup</h3><p>Patient CSV includes the recorded patient information and date in. Existing JSON backups can still be previewed and restored.</p></div><div class="backup-buttons"><a class="button primary" href="backup.php?scope=staff&amp;download=patients">Download patient backup (Excel)</a></div></div></section><section class="panel margin-top"><form class="modal-form" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="preview"><div class="modal-title"><div><h2>Restore from backup</h2><p>Piliin ang CSV patient backup o JSON full-system backup. Ipapakita muna ang patient list bago mag-restore.</p></div></div><label>Backup file<input type="file" name="backup" accept=".csv,.json,text/csv,application/json" required></label><div class="modal-actions"><button class="button primary">Preview backup</button></div></form></section><?php if($preview):?><section class="panel margin-top"><div class="panel-heading"><div><h3>Backup preview</h3><p><?=h($preview['filename'])?> · <?=count($preview['patients'])?> patient record(s) · <?=h($preview['kind']==='patients_csv'?'Patient records will be merged by Patient ID.':'Full-system restore will replace current clinic data.')?></p></div></div><div class="table-wrap"><table><thead><tr><th>Patient</th><th>Patient ID</th><th>Age</th><th>Sex</th><th>Contact</th><th>Date in</th></tr></thead><tbody><?php foreach(array_slice($preview['patients'],0,500) as $patient):?><tr><td><?=h(trim(($patient['first_name']??'').' '.($patient['last_name']??'')))?></td><td><?=h($patient['patient_no']??'')?></td><td><?=h($patient['age']??'')?></td><td><?=h($patient['sex']??'')?></td><td><?=h($patient['phone']??'')?></td><td><?=h($patient['created_at']??'')?></td></tr><?php endforeach;?></tbody></table><?php if(count($preview['patients'])>500):?><div class="empty-state">Showing first 500 records in the preview. All records will be restored.</div><?php endif;?></div><form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="restore_confirm"><div class="modal-actions"><a class="button secondary" href="<?= $embedded ? 'index.php?page=backup&amp;cancel=1' : 'backup.php?cancel=1' ?>">Cancel restore</a><button class="button primary" onclick="return confirm('Proceed with restoring this backup?')">Restore backup?</button></div></form></section><?php endif;?><?php if (!$embedded): ?></main></body></html><?php endif; ?>
