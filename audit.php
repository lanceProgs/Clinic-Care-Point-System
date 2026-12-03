<?php
require_once __DIR__ . '/includes.php';
require_login();
if (!is_admin()) {
    http_response_code(403);
    exit('Administrator access required.');
}
$pdo = db();
$embedded = basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php';
$pdo->exec('CREATE TABLE IF NOT EXISTS audit_logs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id INT UNSIGNED NULL, action VARCHAR(80) NOT NULL, entity VARCHAR(80) NULL, entity_id INT NULL, details LONGTEXT NULL, ip_address VARCHAR(45) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_audit_created(created_at), CONSTRAINT fk_audit_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL) ENGINE=InnoDB');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') !== 'audit_clear') { http_response_code(400); exit('Invalid activity log request.'); }
    $pdo->exec('DELETE FROM audit_logs');
    flash('Staff activity log cleared.');
    header('Location: index.php?page=audit');
    exit;
}
$rows = $pdo->query('SELECT a.*,u.name,u.email FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 500')->fetchAll();
$operationLabels=['patient_save'=>'Patient profile saved','patient_delete'=>'Patient deleted','appointment_save'=>'Appointment booked','appointment_status'=>'Appointment status changed','appointment_delete'=>'Appointment removed','record_save'=>'Health record submitted','log_save'=>'Physician activity recorded','inventory_save'=>'Inventory item saved','stock_adjust'=>'Stock quantity adjusted','inventory_delete'=>'Inventory item deleted','user_save'=>'Staff account created','user_toggle'=>'Staff account status changed'];
$entityLabels=['patient_save'=>'Patient','patient_delete'=>'Patient','appointment_save'=>'Appointment','appointment_status'=>'Appointment','appointment_delete'=>'Appointment','record_save'=>'Health record','log_save'=>'Physician log','inventory_save'=>'Inventory','stock_adjust'=>'Inventory','inventory_delete'=>'Inventory','user_save'=>'Staff account','user_toggle'=>'Staff account'];
$fieldLabels=['first_name'=>'First name','last_name'=>'Last name','age'=>'Age','birth_date'=>'Date of birth','sex'=>'Sex','phone'=>'Phone','address'=>'Address','blood_type'=>'Blood type','allergies'=>'Allergies','emergency_contact'=>'Emergency contact','notes'=>'Notes','patient_id'=>'Patient','appointment_date'=>'Appointment date','appointment_time'=>'Appointment time','physician'=>'Physician','reason'=>'Reason','status'=>'Status','visit_date'=>'Visit date','chief_complaint'=>'Chief complaint','diagnosis'=>'Diagnosis','treatment'=>'Treatment','prescription'=>'Prescription','follow_up_date'=>'Follow-up date','quantity'=>'Quantity','change_qty'=>'Quantity change','item_name'=>'Item name','email'=>'Email','role'=>'Role','name'=>'Name'];
$describeAuditRow=static function(array $row) use($operationLabels,$entityLabels,$fieldLabels):array {
    $action=$row['action']; $entity=$row['entity']??''; $data=json_decode((string)($row['details']??''),true);
    if($action==='form_submit') { $action=$operationLabels[$entity]??'Clinic form submitted'; $entity=$entityLabels[$entity]??'Clinic'; }
    else { $action=['backup_download'=>'Full backup downloaded','patient_backup_download'=>'Patient spreadsheet downloaded','backup_restore'=>'Backup restored'][$action]??$action; }
    if(is_array($data)&&isset($data['summary'])) $details=$data['summary'];
    elseif(is_array($data)&&is_array($data['field_names']??null)) { $fields=array_values(array_filter(array_map(fn($field)=>$fieldLabels[$field]??null,$data['field_names']))); $details=$fields?'Submitted fields: '.implode(', ',$fields):'Form submitted.'; }
    elseif($row['details']) $details='Additional detail not available in readable format.';
    else $details='—';
    return [$action,$entity,$details];
};
?><?php if (!$embedded): ?><!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Activity log · <?= h(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="logo/logo%20barangay.png">
    <link rel="stylesheet" href="assets/style.css">
</head>

<body>
    <main class="content"><?php endif; ?>
        <div class="toolbar">
            <div>
                <h1 class="section-title">Staff activity log</h1>
                <p class="muted">Administrator only ·</p>
            </div><div class="toolbar-actions"><?php if ($rows): ?><form method="post" action="index.php?page=audit" onsubmit="return confirm('Clear the entire staff activity log? This cannot be undone.')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="audit_clear"><button type="submit" class="button secondary danger-button">Clear log</button></form><?php endif; ?><?php if (!$embedded): ?><a class="button secondary" href="index.php">Back to clinic</a><?php endif; ?></div>
        </div>
        <section class="panel">
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Staff member</th>
                            <th>Action</th>
                            <th>Record</th>
                            <th>Details</th>
                            <th>IP</th>
                        </tr>
                    </thead>
                    <tbody><?php foreach ($rows as $r): [$actionLabel,$entityLabel,$detailsLabel]=$describeAuditRow($r); ?>
                            <tr>
                                <td><?= h($r['created_at']) ?></td>
                                <td><?= h($r['name'] ?? 'Deleted account') ?></td>
                                <td><?= h($actionLabel) ?></td>
                                <td><?= h($entityLabel . (!empty($r['entity_id']) ? ' #'.$r['entity_id'] : '')) ?></td>
                                <td><?= h($detailsLabel) ?></td>
                                <td><?= h($r['ip_address'] ?? '') ?></td>
                            </tr><?php endforeach; ?>
                    </tbody>
                </table><?php if (!$rows): ?>
                    <div class="empty-state">No activity has been recorded yet.</div><?php endif; ?>
            </div>
        </section>
    <?php if (!$embedded): ?></main>
</body>

</html><?php endif; ?>
