<?php
require_once __DIR__ . '/includes.php';
require_clinic_staff();
$pdo = db();
if (!is_admin()) { http_response_code(403); exit('Administrator access required.'); }
$pdo->exec('CREATE TABLE IF NOT EXISTS patient_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, patient_no VARCHAR(24) NOT NULL, patient_name VARCHAR(170) NOT NULL, date_in DATETIME NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, patient_data LONGTEXT NOT NULL, deleted_by INT UNSIGNED NULL, INDEX idx_patient_archive_deleted(deleted_at), INDEX idx_patient_archive_no(patient_no)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS patient_backup_files (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, file_name VARCHAR(180) NOT NULL UNIQUE, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, patient_count INT UNSIGNED NOT NULL DEFAULT 0, patients_json LONGTEXT NOT NULL, INDEX idx_patient_backup_created(created_at)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE IF NOT EXISTS physician_log_deletion_archive (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, log_data LONGTEXT NOT NULL, deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_by INT UNSIGNED NULL, INDEX idx_deleted_log_date(deleted_at)) ENGINE=InnoDB');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'archive_clear') {
        $pdo->exec('DELETE FROM patient_deletion_archive');
        flash('Deleted patient archive cleared.');
    } elseif ($action === 'backup_files_clear') {
        $pdo->exec('DELETE FROM patient_backup_files');
        flash('Patient backup records cleared.');
    } elseif ($action === 'patient_restore') {
        $pdo->beginTransaction();
        try {
            $archiveQuery = $pdo->prepare('SELECT * FROM patient_deletion_archive WHERE id=? FOR UPDATE');
            $archiveQuery->execute([(int)($_POST['archive_id'] ?? 0)]);
            $archiveRow = $archiveQuery->fetch();
            if (!$archiveRow) throw new RuntimeException('Archived patient was not found.');
            $snapshot = json_decode($archiveRow['patient_data'], true);
            $patient = is_array($snapshot['patient'] ?? null) ? $snapshot['patient'] : [];
            if (!$patient || empty($patient['patient_no'])) throw new RuntimeException('The archived patient data is incomplete.');
            $exists = $pdo->prepare('SELECT id FROM patients WHERE patient_no=?');
            $exists->execute([$patient['patient_no']]);
            if ($exists->fetchColumn()) throw new RuntimeException('A patient with this Patient ID already exists.');

            $patientColumns = $pdo->query('SHOW COLUMNS FROM patients')->fetchAll(PDO::FETCH_COLUMN);
            unset($patient['id']);
            $patient['is_active'] = 1;
            if (!empty($patient['account_user_id'])) {
                $accountId = (int)$patient['account_user_id'];
                $account = $pdo->prepare('SELECT id FROM users WHERE id=?');
                $account->execute([$accountId]);
                if (!$account->fetchColumn()) $patient['account_user_id'] = null;
            }
            $patient = array_intersect_key($patient, array_flip($patientColumns));
            $patientNames = array_keys($patient);
            $insertPatient = $pdo->prepare('INSERT INTO patients (`' . implode('`,`', $patientNames) . '`) VALUES (' . implode(',', array_fill(0, count($patientNames), '?')) . ')');
            $insertPatient->execute(array_values($patient));
            $newPatientId = (int)$pdo->lastInsertId();

            $restoreRows = static function (array $rows, string $table, int $patientId, PDO $pdo): void {
                $columns = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows as $row) {
                    if (!is_array($row)) continue;
                    $oldId = (int)($row['id'] ?? 0);
                    if ($table === 'appointments' && $oldId > 0) {
                        $current = $pdo->prepare('SELECT id,patient_id,user_id,appointment_date,appointment_time,reason FROM appointments WHERE id=?');
                        $current->execute([$oldId]);
                        $currentRow = $current->fetch(PDO::FETCH_ASSOC);
                        $sameRequest = $currentRow
                            && (string)($currentRow['user_id'] ?? '') === (string)($row['user_id'] ?? '')
                            && (string)$currentRow['appointment_date'] === (string)($row['appointment_date'] ?? '')
                            && (string)$currentRow['appointment_time'] === (string)($row['appointment_time'] ?? '')
                            && (string)$currentRow['reason'] === (string)($row['reason'] ?? '');
                        if ($sameRequest && ($currentRow['patient_id'] === null || (int)$currentRow['patient_id'] === $patientId)) {
                            $pdo->prepare('UPDATE appointments SET patient_id=?,admin_hidden=? WHERE id=?')->execute([$patientId, (int)($row['admin_hidden'] ?? 0), $oldId]);
                            continue;
                        }
                    }
                    unset($row['id']);
                    $row['patient_id'] = $patientId;
                    $row = array_intersect_key($row, array_flip($columns));
                    if (!$row) continue;
                    $names = array_keys($row);
                    $insert = $pdo->prepare("INSERT INTO `$table` (`" . implode('`,`', $names) . '`) VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')');
                    $insert->execute(array_values($row));
                }
            };
            $restoreRows(is_array($snapshot['medical_records'] ?? null) ? $snapshot['medical_records'] : [], 'medical_records', $newPatientId, $pdo);
            $restoreRows(is_array($snapshot['appointments'] ?? null) ? $snapshot['appointments'] : [], 'appointments', $newPatientId, $pdo);
            $pdo->prepare('DELETE FROM patient_deletion_archive WHERE id=?')->execute([(int)$archiveRow['id']]);
            $pdo->commit();
            flash('Patient, consultation history, and appointment records restored.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash($error instanceof PDOException ? 'Could not restore this patient. Check for conflicting patient or account records.' : $error->getMessage(), 'error');
            header('Location: index.php?page=backup_records');
            exit;
        }
    } elseif ($action === 'physician_log_restore') {
        $archiveId = (int)($_POST['archive_id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $logQuery = $pdo->prepare('SELECT * FROM physician_log_deletion_archive WHERE id=? FOR UPDATE');
            $logQuery->execute([$archiveId]);
            $logArchive = $logQuery->fetch();
            $log = $logArchive ? json_decode($logArchive['log_data'], true) : null;
            if (!is_array($log) || empty($log['physician']) || empty($log['log_date']) || empty($log['activity'])) throw new RuntimeException('The archived physician log is incomplete.');
            unset($log['id']);
            if (!empty($log['created_by'])) {
                $userExists = $pdo->prepare('SELECT id FROM users WHERE id=?');
                $userExists->execute([(int)$log['created_by']]);
                if (!$userExists->fetchColumn()) $log['created_by'] = null;
            }
            $columns = $pdo->query('SHOW COLUMNS FROM physician_logs')->fetchAll(PDO::FETCH_COLUMN);
            $log = array_intersect_key($log, array_flip($columns));
            $names = array_keys($log);
            $insert = $pdo->prepare('INSERT INTO physician_logs (`' . implode('`,`', $names) . '`) VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')');
            $insert->execute(array_values($log));
            $pdo->prepare('DELETE FROM physician_log_deletion_archive WHERE id=?')->execute([$archiveId]);
            $pdo->commit();
            flash('Physician log entry restored.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash($error instanceof PDOException ? 'Could not restore the physician log entry.' : $error->getMessage(), 'error');
        }
        header('Location: index.php?page=backup_records');
        exit;
    } else { http_response_code(400); exit('Invalid backup records request.'); }
    header('Location: index.php?page=backup_records');
    exit;
}
$files = $pdo->query('SELECT * FROM patient_backup_files ORDER BY created_at DESC,id DESC LIMIT 200')->fetchAll();
$deleted = $pdo->query('SELECT * FROM patient_deletion_archive ORDER BY deleted_at DESC LIMIT 1000')->fetchAll();
$deletedLogs = $pdo->query('SELECT * FROM physician_log_deletion_archive ORDER BY deleted_at DESC LIMIT 500')->fetchAll();

// Older downloads stored only patient columns. Attach current visit and appointment
// histories when those patients still exist, while newer downloads use their snapshot.
$patientIdByNumber = [];
 $patientIdByUser = [];
 $currentPatientByNumber = [];
foreach ($pdo->query('SELECT * FROM patients')->fetchAll() as $row) {
    $patientIdByNumber[$row['patient_no']] = (int)$row['id'];
    $currentPatientByNumber[$row['patient_no']] = $row;
    if ($row['account_user_id'] !== null) $patientIdByUser[(int)$row['account_user_id']] = (int)$row['id'];
}
$currentRecords = [];
foreach ($pdo->query('SELECT * FROM medical_records ORDER BY visit_date DESC,id DESC')->fetchAll() as $row) $currentRecords[(int)$row['patient_id']][] = $row;
$currentAppointments = [];
foreach ($pdo->query('SELECT * FROM appointments ORDER BY appointment_date DESC,appointment_time DESC,id DESC')->fetchAll() as $row) {
    $patientId = $row['patient_id'] !== null ? (int)$row['patient_id'] : ($patientIdByUser[(int)($row['user_id'] ?? 0)] ?? 0);
    if ($patientId) $currentAppointments[$patientId][] = $row;
}
$formatValue = static function ($value): string {
    if ($value === null || $value === '') return '—';
    if (is_array($value) || is_object($value)) return (string)json_encode($value, JSON_UNESCAPED_UNICODE);
    return (string)$value;
};
$patientLabels = [
    'patient_no'=>'Patient ID','first_name'=>'First name','middle_name'=>'Middle name','last_name'=>'Last name','suffix'=>'Suffix',
    'birth_date'=>'Birth date','age'=>'Age','sex'=>'Sex','phone'=>'Phone','address'=>'Address','blood_type'=>'Blood type',
    'allergies'=>'Allergies','emergency_contact'=>'Emergency contact','notes'=>'Notes','visit_count'=>'Visit count','is_active'=>'Active',
    'created_at'=>'Registered','account_user_id'=>'Account user ID'
];
$recordLabels = ['visit_date'=>'Visit date','physician'=>'Physician','chief_complaint'=>'Chief complaint','diagnosis'=>'Diagnosis','treatment'=>'Treatment','prescription'=>'Prescription','allergies'=>'Allergies','follow_up_date'=>'Follow-up date','created_at'=>'Recorded at'];
$appointmentLabels = ['requester_name'=>'Requester name','requester_first_name'=>'First name','requester_middle_name'=>'Middle name','requester_last_name'=>'Last name','requester_suffix'=>'Suffix','requester_gender'=>'Gender','requester_age'=>'Age','requester_phone'=>'Contact number','requester_address'=>'Address','requester_birth_date'=>'Birth date','requester_emergency_contact'=>'Emergency contact','cancelled_by_user'=>'Cancelled by user','physician'=>'Physician','appointment_date'=>'Requested appointment date','appointment_time'=>'Requested appointment time','confirmed_date'=>'Confirmed visit date','confirmed_time'=>'Confirmed visit time','reason'=>'Purpose','status'=>'Status','notes'=>'Notes','created_at'=>'Request submitted at'];
?>
<section class="toolbar">
    <div><h2 class="section-title">Backup Records</h2><p class="muted">Open a saved patient backup to review profile details, consultation history, and appointments.</p></div>
    <a class="button secondary" href="backup.php?scope=staff">Open backup and restore</a>
</section>
<section class="panel">
    <div class="panel-heading"><div><h3>Patient backup files</h3><p><?=count($files)?> saved download(s) · newest first</p></div><?php if ($files): ?><form method="post" action="index.php?page=backup_records" onsubmit="return confirm('Clear all saved patient backup records? This does not delete the original backup files on your device.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="backup_files_clear"><button type="submit" class="button secondary danger-button">Clear backup records</button></form><?php endif; ?></div>
    <div class="backup-file-list">
        <?php foreach ($files as $file): $savedPatients = json_decode($file['patients_json'], true) ?: []; ?>
            <details class="backup-file">
                <summary><span class="backup-file-name"><?=h($file['file_name'])?></span><span class="backup-file-meta"><?=h(date('M j, Y g:i A', strtotime($file['created_at'])))?> · <?=h($file['patient_count'])?> patients</span><span class="text-link">View patients</span></summary>
                <?php if (!$savedPatients): ?><div class="empty-state">This backup file contains no patient records.</div><?php else: ?>
                    <div class="backup-patient-list">
                        <?php foreach ($savedPatients as $saved):
                            $patient = isset($saved['patient']) && is_array($saved['patient']) ? $saved['patient'] : $saved;
                            $patientId = $patientIdByNumber[$patient['patient_no'] ?? ''] ?? 0;
                            $medicalRecords = $saved['medical_records'] ?? ($currentRecords[$patientId] ?? []);
                            $appointments = $saved['appointments'] ?? ($currentAppointments[$patientId] ?? []);
                            $livePatient = $currentPatientByNumber[$patient['patient_no'] ?? ''] ?? [];
                            foreach (['birth_date','emergency_contact','allergies','notes'] as $profileField) {
                                if (empty($patient[$profileField]) && !empty($livePatient[$profileField])) $patient[$profileField] = $livePatient[$profileField];
                            }
                            if (empty($patient['allergies'])) foreach ($medicalRecords as $record) if (!empty($record['allergies'])) { $patient['allergies'] = $record['allergies']; break; }
                            if (empty($patient['birth_date']) || empty($patient['emergency_contact'])) foreach ($appointments as $appointment) {
                                if (empty($patient['birth_date']) && !empty($appointment['requester_birth_date'])) $patient['birth_date'] = $appointment['requester_birth_date'];
                                if (empty($patient['emergency_contact']) && !empty($appointment['requester_emergency_contact'])) $patient['emergency_contact'] = $appointment['requester_emergency_contact'];
                            }
                            if (empty($patient['notes'])) foreach ($appointments as $appointment) if (!empty($appointment['reason'])) { $patient['notes'] = $appointment['reason']; break; }
                            $fullName = trim(implode(' ', array_filter([$patient['first_name'] ?? '', $patient['middle_name'] ?? '', $patient['last_name'] ?? '', $patient['suffix'] ?? ''])));
                        ?>
                            <details class="backup-patient-details">
                                <summary><b><?=h($fullName ?: 'Patient')?></b><span class="code"><?=h($patient['patient_no'] ?? '')?></span><span><?=count($medicalRecords)?> consultation(s)</span><span><?=count($appointments)?> appointment(s)</span><span class="text-link">View full record</span></summary>
                                <div class="backup-data-grid">
                                    <section class="backup-data-card"><h4>Patient information</h4><dl><?php foreach ($patientLabels as $key => $label): if (!array_key_exists($key, $patient)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($patient[$key]))?></dd></div><?php endforeach; ?></dl></section>
                                    <section class="backup-data-card"><h4>Consultation records (<?=count($medicalRecords)?>)</h4>
                                        <?php if (!$medicalRecords): ?><p class="muted">No consultation records were saved.</p><?php else: foreach ($medicalRecords as $recordIndex => $record): ?>
                                            <article class="backup-history-entry"><h5>Consultation #<?=$recordIndex + 1?></h5><dl><?php foreach ($recordLabels as $key => $label): if (!array_key_exists($key, $record)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($record[$key]))?></dd></div><?php endforeach; ?></dl></article>
                                        <?php endforeach; endif; ?>
                                    </section>
                                    <section class="backup-data-card"><h4>Appointment history (<?=count($appointments)?>)</h4>
                                        <?php if (!$appointments): ?><p class="muted">No appointment history was saved.</p><?php else: foreach ($appointments as $appointmentIndex => $appointment): ?>
                                            <article class="backup-history-entry"><h5>Appointment #<?=$appointmentIndex + 1?></h5><dl><?php foreach ($appointmentLabels as $key => $label): if (!array_key_exists($key, $appointment)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($appointment[$key]))?></dd></div><?php endforeach; ?></dl></article>
                                        <?php endforeach; endif; ?>
                                    </section>
                                </div>
                            </details>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
        <?php if (!$files): ?><div class="empty-state"><b>No backup files saved yet</b><span>Download a patient backup from Backup and restore. New downloads will be listed here.</span></div><?php endif; ?>
    </div>
</section>
<section class="panel margin-top">
    <div class="panel-heading"><div><h3>Deleted patient archive</h3><p><?=count($deleted)?> deleted patient record(s)</p></div><?php if ($deleted): ?><form method="post" action="index.php?page=backup_records" onsubmit="return confirm('Clear all deleted patient archive records? This cannot be undone.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="archive_clear"><button type="submit" class="button secondary danger-button">Clear archive</button></form><?php endif; ?></div>
    <div class="backup-file-list">
        <?php foreach ($deleted as $archive): $archiveData = json_decode($archive['patient_data'], true) ?: []; $archivedPatient = $archiveData['patient'] ?? []; if (empty($archivedPatient['allergies'])) foreach (($archiveData['medical_records'] ?? []) as $record) if (!empty($record['allergies'])) { $archivedPatient['allergies'] = $record['allergies']; break; } if (empty($archivedPatient['notes'])) foreach (($archiveData['appointments'] ?? []) as $appointment) if (!empty($appointment['reason'])) { $archivedPatient['notes'] = $appointment['reason']; break; } foreach (($archiveData['appointments'] ?? []) as $appointment) { if (empty($archivedPatient['birth_date']) && !empty($appointment['requester_birth_date'])) $archivedPatient['birth_date'] = $appointment['requester_birth_date']; if (empty($archivedPatient['emergency_contact']) && !empty($appointment['requester_emergency_contact'])) $archivedPatient['emergency_contact'] = $appointment['requester_emergency_contact']; } ?>
            <article class="backup-file">
                <div class="backup-file-static"><span class="backup-file-name"><?=h($archive['patient_name'])?></span><span class="backup-file-meta"><?=h($archive['patient_no'])?> · Deleted <?=h(date('M j, Y g:i A', strtotime($archive['deleted_at'])))?></span><form method="post" action="index.php?page=backup_records" onsubmit="return confirm('Restore this patient and their saved records?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="patient_restore"><input type="hidden" name="archive_id" value="<?=(int)$archive['id']?>"><button type="submit" class="button secondary">Restore patient</button></form></div>
                <div class="backup-data-grid">
                    <section class="backup-data-card"><h4>Patient information</h4><dl><?php foreach ($patientLabels as $key => $label): if (!array_key_exists($key, $archivedPatient)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($archivedPatient[$key]))?></dd></div><?php endforeach; ?></dl></section>
                    <section class="backup-data-card"><h4>Consultation records (<?=count($archiveData['medical_records'] ?? [])?>)</h4><?php foreach (($archiveData['medical_records'] ?? []) as $recordIndex => $record): ?><article class="backup-history-entry"><h5>Consultation #<?=$recordIndex + 1?></h5><dl><?php foreach ($recordLabels as $key => $label): if (!array_key_exists($key, $record)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($record[$key]))?></dd></div><?php endforeach; ?></dl></article><?php endforeach; ?></section>
                    <section class="backup-data-card"><h4>Appointment history (<?=count($archiveData['appointments'] ?? [])?>)</h4><?php foreach (($archiveData['appointments'] ?? []) as $appointmentIndex => $appointment): ?><article class="backup-history-entry"><h5>Appointment #<?=$appointmentIndex + 1?></h5><dl><?php foreach ($appointmentLabels as $key => $label): if (!array_key_exists($key, $appointment)) continue; ?><div><dt><?=h($label)?></dt><dd><?=h($formatValue($appointment[$key]))?></dd></div><?php endforeach; ?></dl></article><?php endforeach; ?></section>
                </div>
            </article>
        <?php endforeach; ?>
        <?php if (!$deleted): ?><div class="empty-state">No deleted patients have been archived.</div><?php endif; ?>
    </div>
</section>
<section class="panel margin-top">
    <div class="panel-heading"><div><h3>Deleted physician log archive</h3><p><?=count($deletedLogs)?> deleted log record(s)</p></div></div>
    <div class="backup-file-list">
        <?php foreach ($deletedLogs as $deletedLog): $savedLog = json_decode($deletedLog['log_data'], true) ?: []; ?>
            <article class="backup-file-static"><span class="backup-file-name"><?=h($savedLog['physician'] ?? 'Physician log')?> · <?=h($savedLog['activity'] ?? 'Deleted entry')?></span><span class="backup-file-meta"><?=h($savedLog['log_date'] ?? '')?> · Deleted <?=h(date('M j, Y g:i A', strtotime($deletedLog['deleted_at'])))?></span><form method="post" action="index.php?page=backup_records" onsubmit="return confirm('Restore this physician log entry?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="physician_log_restore"><input type="hidden" name="archive_id" value="<?=(int)$deletedLog['id']?>"><button class="button secondary" type="submit">Restore log</button></form></article>
        <?php endforeach; ?>
        <?php if (!$deletedLogs): ?><div class="empty-state">No deleted physician log entries.</div><?php endif; ?>
    </div>
</section>
