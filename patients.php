<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Location: index.php?page=patients');
    exit;
}
require_once __DIR__ . '/includes.php';
$pdo = db();
$q = trim($_GET['q'] ?? '');
$sex = $_GET['sex'] ?? '';
$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(first_name LIKE ? OR last_name LIKE ? OR patient_no LIKE ? OR phone LIKE ?)';
    array_push($params, ...array_fill(0, 4, "%$q%"));
}
if (in_array($sex, ['Female', 'Male', 'Other'], true)) {
    $where[] = 'sex=?';
    $params[] = $sex;
}
$sql = 'SELECT * FROM patients WHERE is_active=1' . ($where ? ' AND ' . implode(' AND ', $where) : '') . ' ORDER BY last_name,first_name';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();
?>
<div class="toolbar">
    <form class="search-form" method="get" action="index.php"><input type="hidden" name="page" value="patients"><input
            name="q" value="<?= h($q) ?>" placeholder="Search name, patient ID or phone"><select name="sex">
            <option value="">Any sex</option><?php foreach (['Female', 'Male', 'Other'] as $option): ?>
                <option value="<?= $option ?>" <?= $sex === $option ? 'selected' : '' ?>><?= $option ?></option><?php endforeach; ?>
        </select><button class="button secondary search-submit" type="submit" aria-label="Search patients"
            title="Search"><svg viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="10.8" cy="10.8" r="6.8"></circle>
                <path d="m16 16 5 5"></path>
            </svg></button></form>
</div>
<section class="panel">
    <div class="panel-heading">
        <div>
            <h3>Patient directory</h3>
            <p><?= count($rows) ?> patient records</p>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Patient</th>
                    <th>Patient ID</th>
                    <th>Age / sex</th><th>Date in</th>
                    <th>Contact</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $p):
                    $fullName = patient_full_name($p);
                    $age = $p['age'] !== null ? (int) $p['age'] . ' yrs' : ($p['birth_date'] ? date_diff(date_create($p['birth_date']), date_create('today'))->y . ' yrs' : '—'); ?>
                    <tr>
                        <td><b><?= h($fullName) ?></b><small
                                class="cell-sub"><?= h($p['address'] ?: 'No address added') ?></small></td>
                        <td><span class="code"><?= h($p['patient_no']) ?></span></td>
                        <td><?= h($age) ?> · <?= h($p['sex']) ?></td>
                        <td><?= h($p['created_at'] ? date('M j, Y', strtotime($p['created_at'])) : '-') ?></td>
                        <td><?= h($p['phone'] ?: '—') ?></td>
                        <td><div class="patient-actions">
                            <button class="icon-action-button" type="button" aria-label="View patient information" title="View patient information" onclick='viewPatient(<?= json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg></button>
                            <button class="icon-action-button" type="button" aria-label="Edit patient" title="Edit patient" onclick='editPatient(<?= json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg></button>
                            <form method="post" class="inline-form" onsubmit="return confirm('Delete this patient and all connected records? A copy will be kept in Backup Records.')"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="patient_delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="icon-delete-button" type="submit" aria-label="Delete patient" title="Delete patient"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v7m6-7v7"/></svg></button></form>
                        </div></td>
                    </tr><?php endforeach; ?>
            </tbody>
        </table><?php if (!$rows): ?>
            <div class="empty-state"><b>No patients found</b><span>Patients are added here when you confirm a public appointment request.</span></div>
        <?php endif; ?>
    </div>
</section>
<dialog id="patient-modal" class="modal">
    <form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input
            type="hidden" name="action" value="patient_save"><input type="hidden" name="id" value="">
        <div class="modal-title">
            <div>
                <h2>Edit patient</h2>
                <p>Patient details are kept in your clinic database.</p>
            </div><button type="button" class="close-button" data-close>×</button>
        </div>
        <div class="form-grid">
            <?php field('First name', 'first_name', 'text', '', 'required');
            field('Middle name', 'middle_name');
            field('Last name', 'last_name', 'text', '', 'required');
            field('Suffix', 'suffix');
            field('Age', 'age', 'number', '', 'min="0" max="130"');
            field('Date of birth', 'birth_date', 'date'); ?><label>Sex<select
                    name="sex">
                    <option>Female</option>
                    <option>Male</option>
                    <option>Other</option>
                </select></label><?php field('Phone', 'phone'); ?><label>Blood type<select name="blood_type">
                    <option value="">Unknown</option><?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $v): ?>
                        <option><?= h($v) ?></option><?php endforeach; ?>
                </select></label><label class="span-two">Address<input name="address"></label><label>Notes<input
                    name="notes"></label></div>
        <div class="modal-actions"><button type="button" class="button secondary" data-close>Cancel</button><button
                class="button primary">Save patient</button></div>
    </form>
</dialog>
<dialog id="patient-view-modal" class="modal patient-view-modal">
    <div class="history-modal-head"><div><h2 id="patient-view-name">Patient information</h2><p id="patient-view-number"></p></div><button type="button" class="close-button" data-close aria-label="Close patient information">&times;</button></div>
    <div class="patient-profile-grid">
        <div><small>First name</small><b data-patient-field="first_name"></b></div><div><small>Middle name</small><b data-patient-field="middle_name"></b></div>
        <div><small>Last name</small><b data-patient-field="last_name"></b></div><div><small>Suffix</small><b data-patient-field="suffix"></b></div>
        <div><small>Age</small><b data-patient-field="age"></b></div><div><small>Birth date</small><b data-patient-field="birth_date"></b></div>
        <div><small>Sex</small><b data-patient-field="sex"></b></div><div><small>Phone</small><b data-patient-field="phone"></b></div>
        <div><small>Blood type</small><b data-patient-field="blood_type"></b></div><div><small>Registered</small><b data-patient-field="created_at"></b></div>
        <div class="span-two"><small>Address</small><b data-patient-field="address"></b></div><div><small>Allergies</small><b data-patient-field="allergies"></b></div>
        <div><small>Emergency contact</small><b data-patient-field="emergency_contact"></b></div><div class="span-two"><small>Notes</small><b data-patient-field="notes"></b></div>
    </div>
</dialog>
