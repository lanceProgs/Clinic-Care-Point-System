<?php
require_once __DIR__ . '/includes.php';
require_clinic_staff();
$pdo = db();
$embedded = basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php';
$stats = [
    'patients' => (int)$pdo->query('SELECT COUNT(*) FROM patients WHERE is_active=1')->fetchColumn(),
    'visits' => (int)$pdo->query('SELECT COUNT(*) FROM medical_records')->fetchColumn(),
    'upcoming' => (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE appointment_date>=CURDATE() AND status IN ('Scheduled','Confirmed')")->fetchColumn(),
    'followups' => (int)$pdo->query('SELECT COUNT(*) FROM medical_records WHERE follow_up_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 14 DAY)')->fetchColumn(),
];
$statusRows = $pdo->query('SELECT status,COUNT(*) total FROM appointments GROUP BY status ORDER BY total DESC')->fetchAll();
$recent = $pdo->query('SELECT r.visit_date,r.physician,r.chief_complaint,r.diagnosis,p.id patient_id,p.patient_no,p.first_name,p.last_name FROM medical_records r JOIN patients p ON p.id=r.patient_id ORDER BY r.visit_date DESC,r.id DESC LIMIT 8')->fetchAll();
$followups = $pdo->query('SELECT r.follow_up_date,r.physician,r.chief_complaint,p.id patient_id,p.patient_no,p.first_name,p.last_name FROM medical_records r JOIN patients p ON p.id=r.patient_id WHERE r.follow_up_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 30 DAY) ORDER BY r.follow_up_date LIMIT 8')->fetchAll();
?>
<?php if (!$embedded): ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Clinic reports - <?=h(APP_NAME)?></title><link rel="icon" type="image/png" href="logo/logo%20barangay.png"><link rel="stylesheet" href="assets/style.css"></head><body class="staff-page page-reports"><main class="content"><?php endif; ?>
<div class="toolbar"><div><h1 class="section-title">Monthly Health Reports</h1><p class="muted">Summary of clinic activities and healthcare services.</p></div><?php if (!$embedded): ?><a class="button secondary" href="index.php">Back to clinic</a><?php endif; ?></div>
<?php include __DIR__ . '/monthly_health_report.php'; ?>
<div class="stat-grid report-stats">
    <article class="stat-card"><span class="stat-label">Registered patients</span><b><?=$stats['patients']?></b><small><a href="index.php?page=patients">Open patient directory</a></small></article>
    <article class="stat-card"><span class="stat-label">Health visits recorded</span><b><?=$stats['visits']?></b><small><a href="index.php?page=records">Browse patient histories</a></small></article>
    <article class="stat-card"><span class="stat-label">Upcoming appointments</span><b><?=$stats['upcoming']?></b><small><a href="index.php?page=appointments">Review appointments</a></small></article>
    <article class="stat-card"><span class="stat-label">Follow-ups in 14 days</span><b><?=$stats['followups']?></b><small>Scheduled from health records</small></article>
</div>
<div class="dashboard-grid">
    <section class="panel"><div class="panel-heading"><div><h3>Recent consultations</h3><p>Latest 8 patient health records</p></div><a class="text-link" href="index.php?page=records">All patients &rarr;</a></div>
        <div class="table-wrap"><table><thead><tr><th>Date</th><th>Patient</th><th>Physician</th><th>Reason / diagnosis</th></tr></thead><tbody>
        <?php foreach ($recent as $visit): ?><tr><td><?=h(date('M j, Y',strtotime($visit['visit_date'])))?></td><td><b><?=h($visit['first_name'].' '.$visit['last_name'])?></b><small class="cell-sub"><?=h($visit['patient_no'])?></small></td><td><?=h($visit['physician'])?></td><td><?=h($visit['chief_complaint'])?><small class="cell-sub"><?=h($visit['diagnosis']?:'Diagnosis not entered')?></small></td></tr><?php endforeach; ?>
        </tbody></table><?php if (!$recent): ?><div class="empty-state"><b>No consultations recorded</b><span>Patient visit history will appear here.</span></div><?php endif; ?></div>
    </section>
    <section class="panel"><div class="panel-heading"><div><h3>Follow-ups due soon</h3><p>Next 30 days</p></div></div>
        <?php foreach ($followups as $item): ?><div class="stock-row"><span><b><?=h($item['first_name'].' '.$item['last_name'])?></b><small><?=h(date('M j, Y',strtotime($item['follow_up_date'])))?> &middot; <?=h($item['physician'])?></small></span><a class="text-link" href="index.php?page=records&amp;patient=<?=(int)$item['patient_id']?>">History</a></div><?php endforeach; ?>
        <?php if (!$followups): ?><div class="empty-state"><b>No upcoming follow-ups</b><span>Follow-up dates entered in patient records will appear here.</span></div><?php endif; ?>
    </section>
</div>
<section class="panel margin-top"><div class="panel-heading"><div><h3>Appointment status</h3><p>All appointments currently in the system</p></div><a class="text-link" href="index.php?page=appointments">Manage appointments &rarr;</a></div>
    <div class="stat-grid report-status-grid"><?php foreach ($statusRows as $row): ?><article class="stat-card"><span class="stat-label"><?=h($row['status'])?></span><b><?=h($row['total'])?></b></article><?php endforeach; ?><?php if (!$statusRows): ?><div class="empty-state">No appointments have been created.</div><?php endif; ?></div>
</section>
<?php if (!$embedded): ?></main></body></html><?php endif; ?>
