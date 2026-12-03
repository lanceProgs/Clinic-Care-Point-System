<?php
require_once __DIR__ . '/includes.php';
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Location: index.php?page=appointments');
    exit;
}

$pdo = db();
$statusFilter = $_GET['status'] ?? '';
$dateFilter = $_GET['date'] ?? '';
$where = ['a.admin_hidden=0'];
$params = [];
if (in_array($statusFilter, ['Confirmed', 'Cancelled'], true)) {
    $where[] = 'a.status=?';
    $params[] = $statusFilter;
} else {
    $statusFilter = '';
}
if (preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $dateFilter) && checkdate((int)substr($dateFilter, 5, 2), (int)substr($dateFilter, 8, 2), (int)substr($dateFilter, 0, 4))) {
    $where[] = 'COALESCE(a.confirmed_date,a.appointment_date)=?';
    $params[] = $dateFilter;
}
$sql = 'SELECT a.*,p.patient_no,p.first_name,p.middle_name,p.last_name,p.suffix,p.age,p.sex,p.phone,p.address FROM appointments a LEFT JOIN patients p ON p.id=a.patient_id' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.appointment_date DESC,a.appointment_time DESC LIMIT 250';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();
$rows = array_map(static function (array $appointment): array {
    if (patient_full_name($appointment) !== '') {
        $appointment['_display_name'] = patient_full_name($appointment);
        return $appointment;
    }
    $requesterParts = array_filter([
        $appointment['requester_first_name'] ?? '',
        $appointment['requester_middle_name'] ?? '',
        $appointment['requester_last_name'] ?? '',
        $appointment['requester_suffix'] ?? '',
    ], static fn($part) => trim((string)$part) !== '' && strcasecmp(trim((string)$part), 'none') !== 0);
    $appointment['_display_name'] = trim(implode(' ', $requesterParts));
    if ($appointment['_display_name'] === '') {
        $appointment['_display_name'] = trim(preg_replace('/\bnone\b/i', '', (string)($appointment['requester_name'] ?? ''))) ?: 'Public booking';
    }
    return $appointment;
}, $rows); ?>
<div class="toolbar">
    <div>
        <h2 class="section-title">Appointments</h2>
        <p class="muted">Schedule appointments.</p>
        <form class="search-form" method="get" action="index.php"><input type="hidden" name="page" value="appointments"><input type="date" name="date" value="<?= h($dateFilter) ?>"><select
                name="status">
                <option value="" disabled <?= $statusFilter === '' ? 'selected' : '' ?>>Filter by status</option>
                <?php foreach (["Confirmed", "Cancelled"] as $option): ?>
                    <option value="<?=h($option)?>" <?= $statusFilter === $option ? "selected" : "" ?>><?= $option ?></option><?php endforeach; ?>
            </select><button class="button secondary" type="submit">Filter</button></form>
    </div>
</div>
<section class="panel">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>Personal details</th>
                    <th>Date & time</th>
                    <th>Physician</th>
                    <th>Purpose</th>
                    <th>Status</th>
                    <th>Update</th>
                </tr>
            </thead>
            <tbody><?php
            foreach ($rows as $a): $appointmentName = $a['_display_name']; $displayDate = $a['confirmed_date'] ?: $a['appointment_date']; $displayTime = $a['confirmed_time'] ?: $a['appointment_time']; ?>
                    <tr>
                        <td><b><?= h($appointmentName) ?></b><small
                                class="cell-sub"><?= h($a['patient_no'] ?? 'Online request') ?><?= !empty($a['requester_phone']) ? ' · ' . h($a['requester_phone']) : '' ?></small></td>
                        <td><?= h(($a['requester_age'] ?? $a['age'] ?? '—') . ' · ' . ($a['requester_gender'] ?? $a['sex'] ?? '—')) ?><small class="cell-sub"><?= h($a['requester_phone'] ?? $a['phone'] ?? 'No contact number') ?></small><small class="cell-sub"><?= h($a['requester_address'] ?? $a['address'] ?? 'No address') ?></small></td>
                        <td><?= h(date('M j, Y', strtotime($displayDate))) ?><small
                                class="cell-sub"><?= h(date('g:i A', strtotime($displayTime))) ?> <?= !empty($a['confirmed_date']) ? 'clinic visit' : 'requested' ?></small>
                            <?php if (!empty($a['confirmed_date'])): ?><small class="cell-sub">Requested: <?= h(date('M j, Y', strtotime($a['appointment_date']))) ?> · <?= h(date('g:i A', strtotime($a['appointment_time']))) ?></small><?php endif; ?>
                        </td>
                        <td><?= h($a['physician']) ?></td>
                        <td><?= h($a['reason']) ?></td>
                        <td><span class="pill <?= strtolower($a['status'] === 'Scheduled' ? 'scheduled' : $a['status']) ?>"><?= h($a['status'] === 'Scheduled' ? 'Pending' : $a['status']) ?></span></td>
                        <td>
                            <div class="appointment-actions"><?php if (!empty($a['cancelled_by_user'])): ?><span class="muted">Cancelled by user</span><?php else: ?>
                            <?php if ($a['status'] === 'Confirmed'): ?><button class="link-button" type="button" onclick="toggleAppointmentEditor(this)">Edit confirmation</button><?php endif; ?>
                            <form class="inline-form appointment-status-form" method="post"><div class="appointment-editor" <?= $a['status'] === 'Confirmed' ? 'hidden' : '' ?>><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="action" value="appointment_status"><select name="status" onchange="toggleConfirmationFields(this)">
                                <?php if ($a['status'] === 'Scheduled'): ?><option value="Scheduled" selected disabled>Pending</option><?php elseif (!in_array($a['status'], ['Confirmed','Cancelled'], true)): ?><option value="" selected disabled><?= h($a['status']) ?></option><?php endif; ?>
                                <?php foreach (['Confirmed', 'Cancelled'] as $st): ?><option value="<?=h($st)?>" <?= $a['status'] === $st ? 'selected' : '' ?>><?= h($st) ?></option><?php endforeach; ?>
                            </select><div class="confirmation-fields" <?= $a['status'] === 'Confirmed' ? '' : 'hidden' ?>>
                                <label>Clinic visit date<input type="date" name="confirmed_date" min="<?=h(date('Y-m-d'))?>" value="<?=h($a['confirmed_date'] ?? '')?>"></label>
                                <label>Clinic visit time<input type="time" name="confirmed_time" value="<?=h($a['confirmed_time'] ?? '')?>"></label>
                                <label>Notes for user<textarea name="notes" rows="2"><?=h($a['notes'] ?? '')?></textarea></label>
                            </div><button class="button secondary" type="submit">Save update</button></div></form><?php endif; ?>
                            <form method="post" class="inline-form" onsubmit="return confirm('<?=h(!empty($a['patient_id']) ? 'Delete this patient and connected health records? The patient will be archived, and online requests remain visible to the user.' : 'Remove this appointment from the admin list? The user can still see it in My Appointment Requests.')?>')"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="appointment_delete"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><button class="icon-delete-button" type="submit" aria-label="<?=h(!empty($a['patient_id']) ? 'Archive patient '.$appointmentName : 'Remove appointment for '.$appointmentName)?>" title="<?=h(!empty($a['patient_id']) ? 'Archive patient' : 'Remove from admin list')?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v7m6-7v7"/></svg></button></form></div>
                        </td>
                    </tr><?php
            endforeach; ?>
            </tbody>
        </table><?php
        if (!$rows): ?>
            <div class="empty-state"><b><?= $statusFilter ? 'No ' . h(strtolower($statusFilter)) . ' appointments found' : 'No appointments found' ?></b><span>Try another status or date.</span></div><?php
        endif; ?>
    </div>
</section>
