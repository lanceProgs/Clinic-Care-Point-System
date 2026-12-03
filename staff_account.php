<?php
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Location: index.php?page=users');
    exit;
}

$rows = $pdo->query("SELECT id,name,email,role,active,created_at FROM users WHERE role IN ('admin','staff','physician') ORDER BY created_at DESC")->fetchAll(); ?>
<div class="toolbar">
    <div>
        <h2 class="section-title">Staff accounts</h2>
        <p class="muted">Create staff sign-ins and manage access.</p>
    </div><button class="button primary" data-modal="user-modal">＋ Add staff account</button>
</div>
<section class="panel">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Added</th>
                    <th>Access</th>
                    <th></th>
                </tr>
            </thead>
            <tbody><?php
            foreach ($rows as $u): ?>
                    <tr>
                        <td><b><?= h($u['name']) ?></b></td>
                        <td><?= h($u['email']) ?></td>
                        <td><span class="pill <?= h($u['role']) ?>"><?= h(ucfirst($u['role'])) ?></span></td>
                        <td><?= h(date('M j, Y', strtotime($u['created_at']))) ?></td>
                        <td><span
                                class="pill <?= $u['active'] ? 'confirmed' : 'cancelled' ?>"><?= $u['active'] ? 'Active' : 'Inactive' ?></span>
                        </td>
                        <td><?php
                        if ($u['id'] !== $uid): ?>
                                <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input
                                        type="hidden" name="action" value="user_toggle"><input type="hidden" name="id"
                                        value="<?= $u['id'] ?>"><button
                                        class="link-button"><?= $u['active'] ? 'Deactivate' : 'Activate' ?></button></form><?php
                        endif; ?>
                        </td>
                    </tr><?php
            endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<dialog id="user-modal" class="modal">
    <form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input
            type="hidden" name="action" value="user_save">
        <div class="modal-title">
            <div>
                <h2>Add staff account</h2>
                <p>Give the team member their clinic sign-in details.</p>
            </div><button type="button" class="close-button" data-close>×</button>
        </div>
        <div class="form-grid"><label class="span-two">Full name<input name="name" required></label><label
                class="span-two">Email<input name="email" type="email" required></label><label>Password<input
                    name="password" type="password" minlength="8" required></label><label>Role<select name="role">
                    <option value="staff">Staff</option>
                    <option value="physician">Physician</option>
                    <option value="admin">Admin</option>
                </select></label></div>
        <div class="modal-actions"><button type="button" class="button secondary" data-close>Cancel</button><button
                class="button primary">Create account</button></div>
    </form>
</dialog>
