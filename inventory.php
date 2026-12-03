<?php
require_once __DIR__ . '/includes.php';
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Location: index.php?page=inventory');
    exit;
}

$pdo = db();
$today = date('Y-m-d');
$rows = $pdo->query('SELECT * FROM inventory ORDER BY (quantity<=reorder_level) DESC,item_name')->fetchAll();
$tx = $pdo->query('SELECT t.*,i.item_name,i.unit,u.name FROM inventory_transactions t JOIN inventory i ON i.id=t.inventory_id LEFT JOIN users u ON u.id=t.user_id ORDER BY t.created_at DESC LIMIT 12')->fetchAll(); ?>
<div class="toolbar">
    <div>
        <h2 class="section-title">Inventory monitoring</h2>
        <p class="muted">Track supplies, reorder levels, expiry dates and stock movements.</p>
    </div><button class="button primary" data-modal="inventory-modal">＋ Add inventory item</button>
</div>
<section class="panel">
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Category</th>
                    <th>In stock</th>
                    <th>Reorder at</th>
                    <th>Expiry</th>
                    <th>Supplier</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                foreach ($rows as $it):
                    $low = $it['quantity'] <= $it['reorder_level'];
                    $expired = $it['expiry_date'] && $it['expiry_date'] < $today;
                    $expiringSoon = $it['expiry_date'] >= $today && $it['expiry_date'] <= date('Y-m-d', strtotime('+90 days')); ?>
                    <tr>
                        <td><b><?= h($it['item_name']) ?></b><?php if ($expired): ?><small
                                    class="cell-sub danger-text">Expired</small><?php elseif ($expiringSoon): ?><small
                                    class="cell-sub danger-text">Expiring within 90 days</small><?php endif; ?></td>
                        <td><?= h($it['category']) ?></td>
                        <td><span class="<?= $low ? 'low-stock' : 'good-stock' ?>"><?= h($it['quantity']) ?>
                                <?= h($it['unit']) ?></span></td>
                        <td><?= h($it['reorder_level']) ?>     <?= h($it['unit']) ?></td>
                        <td><?= h($it['expiry_date'] ? date('M j, Y', strtotime($it['expiry_date'])) : '—') ?></td>
                        <td><?= h($it['supplier'] ?: '—') ?></td>
                        <td><button class="link-button" type="button" onclick='editInventory(<?= json_encode($it, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>Edit</button> · <button class="link-button" type="button"
                                onclick='adjustStock(<?= (int) $it['id'] ?>,<?= json_encode($it['item_name'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>)'>Adjust
                                stock</button>
                            <form method="post" class="inline-form" onsubmit="return confirm('Delete this inventory item? Its stock movement history will also be removed.')"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="inventory_delete"><input type="hidden" name="id" value="<?= (int)$it['id'] ?>"><button class="icon-delete-button" type="submit" aria-label="Delete <?= h($it['item_name']) ?>" title="Delete item"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m3 0-.9 14H5.9L5 6m4 4v7m6-7v7"/></svg></button></form></td>
                    </tr><?php
                endforeach; ?>
            </tbody>
        </table><?php
        if (!$rows): ?>
            <div class="empty-state"><b>Inventory is empty</b><span>Add medicines and clinic supplies to monitor
                    stock.</span></div><?php
        endif; ?>
    </div>
</section>
<section class="panel margin-top">
    <div class="panel-heading">
        <div>
            <h3>Recent stock activity</h3>
            <p>Latest counts and adjustments</p>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Item</th>
                    <th>Change</th>
                    <th>Reason</th>
                    <th>Recorded by</th>
                </tr>
            </thead>
            <tbody><?php
            foreach ($tx as $t): ?>
                    <tr>
                        <td><?= h(date('M j, Y · g:i A', strtotime($t['created_at']))) ?></td>
                        <td><b><?= h($t['item_name']) ?></b></td>
                        <td><?= $t['change_qty'] > 0 ? '+' : '' ?><?= h($t['change_qty']) ?>     <?= h($t['unit']) ?></td>
                        <td><?= h($t['reason']) ?></td>
                        <td><?= h($t['name'] ?: '—') ?></td>
                    </tr><?php
            endforeach; ?>
            </tbody>
        </table><?php
        if (!$tx): ?>
            <div class="empty-state">Stock movements will show here.</div><?php
        endif; ?>
    </div>
</section>
<dialog id="inventory-modal" class="modal">
    <form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="id"><input
            type="hidden" name="action" value="inventory_save">
        <div class="modal-title">
            <div>
                <h2>Add inventory item</h2>
                <p>Set a reorder threshold so low stock is easy to spot.</p>
            </div><button type="button" class="close-button" data-close>×</button>
        </div>
        <div class="form-grid">
            <?php
            field('Item name', 'item_name', 'text', '', 'required');
            field('Category', 'category', 'text', '', 'required');
            field('Quantity', 'quantity', 'number', '0', 'min="0" required');
            field('Unit', 'unit', 'text', 'pcs', 'required');
            field('Reorder level', 'reorder_level', 'number', '0', 'min="0" required');
            field('Expiry date', 'expiry_date', 'date');
            field('Supplier', 'supplier'); ?>
            <label>Public notes<textarea name="public_description" rows="2" maxlength="500"></textarea></label>
            <label class="checkbox-label"><input type="checkbox" name="is_medicine" value="1"> This item is medicine</label>
            <label class="checkbox-label"><input type="checkbox" name="public_visible" value="1"> Show in public portal</label>
        </div>
        <div class="modal-actions"><button type="button" class="button secondary" data-close>Cancel</button><button
                class="button primary">Save item</button></div>
    </form>
</dialog>
<dialog id="adjust-modal" class="modal">
    <form method="post" class="modal-form"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input
            type="hidden" name="action" value="stock_adjust"><input type="hidden" name="id">
        <div class="modal-title">
            <div>
                <h2>Adjust stock</h2>
                <p id="adjust-label">Enter received stock as a positive number or used stock as a negative number.</p>
            </div><button type="button" class="close-button" data-close>×</button>
        </div>
        <div class="form-grid"><?php
        field('Quantity change (use minus for stock out)', 'change_qty', 'number', '1', 'required'); ?><label
                class="span-two">Reason<input name="reason" required
                    placeholder="Delivery received or supplies used"></label></div>
        <div class="modal-actions"><button type="button" class="button secondary" data-close>Cancel</button><button
                class="button primary">Save adjustment</button></div>
    </form>
</dialog>
