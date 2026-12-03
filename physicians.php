<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Location: index.php?page=physicians');
    exit;
}

require_once __DIR__ . '/includes.php';
$pdo = db();
$rows = $pdo->query('SELECT * FROM physician_logs ORDER BY log_date DESC,id DESC LIMIT 300')->fetchAll();
?>
<div class="toolbar">
    <div>
        <h2 class="section-title">Physicians log</h2>
        <p class="muted">Daily provider schedule, activity and patient load.</p>
    </div><button class="button primary" data-modal="log-modal">＋ Add log entry</button>
</div>
<section class="panel">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Physician</th>
                    <th>Duty hours</th>
                    <th>Activity</th>
                    <th>Patients seen</th>
                    <th>Notes</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody><?php
            foreach ($rows as $r): ?>
                    <tr>
                        <td><?= h(date('M j, Y', strtotime($r['log_date']))) ?></td>
                        <td><b><?= h($r['physician']) ?></b></td>
                        <td><?= h($r['start_time'] ? date('g:i A', strtotime($r['start_time'])) : '—') ?> –
                            <?= h($r['end_time'] ? date('g:i A', strtotime($r['end_time'])) : '—') ?></td>
                        <td><?= h($r['activity']) ?></td>
                        <td><?= h($r['patient_count']) ?></td>
                        <td><?= h($r['notes'] ?: '—') ?></td>
                        <td><form method="post" class="inline-form" onsubmit="return confirm('Delete this physician log entry?')"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="physician_log_delete"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="icon-delete-button" type="submit" aria-label="Delete physician log entry" title="Delete log entry"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v7m6-7v7"/></svg></button></form></td>
                    </tr><?php
            endforeach; ?>
            </tbody>
        </table><?php
        if (!$rows): ?>
            <div class="empty-state"><b>No physician activity logged</b><span>Add a daily log entry to keep track of clinic
                    services.</span></div><?php
        endif; ?>
    </div>
</section>
<dialog id="log-modal" class="modal">
    <form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input
            type="hidden" name="action" value="log_save">
        <div class="modal-title">
            <div>
                <h2>Physician log entry</h2>
                <p>Record a provider's work for the day.</p>
            </div><button type="button" class="close-button" data-close>×</button>
        </div>
        <div class="form-grid">
            <?php
            field('Physician', 'physician', 'text', '', 'required');
            field('Date', 'log_date', 'date', date('Y-m-d'), 'required');
            field('Start time', 'start_time', 'time');
            field('End time', 'end_time', 'time');
            field('Patients seen', 'patient_count', 'number', '0', 'min="0"'); ?><label
                class="span-two">Activity / service<input name="activity" required
                    placeholder="General consultation"></label><label class="span-two">Notes<textarea name="notes"
                    rows="2"></textarea></label></div>
        <div class="modal-actions"><button type="button" class="button secondary" data-close>Cancel</button><button
                class="button primary">Save log</button></div>
    </form>
</dialog>
