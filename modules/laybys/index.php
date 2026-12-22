<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('laybys') && !has_permission('sales')) {
    require_permission('laybys');
}

$laybys = $conn->query("SELECT l.*, c.name as customer_name, c.phone as customer_phone, s.invoice_no
                        FROM laybys l
                        JOIN customers c ON l.customer_id = c.id
                        LEFT JOIN sales s ON l.sale_id = s.id
                        ORDER BY l.id DESC LIMIT 200");

$stats_res = $conn->query("SELECT
    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_cnt,
    SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) as ready_cnt,
    IFNULL(SUM(CASE WHEN status IN ('active','paid') THEN paid_amount ELSE 0 END), 0) as held_deposits,
    IFNULL(SUM(CASE WHEN status = 'active' THEN balance_amount ELSE 0 END), 0) as pending_balance
    FROM laybys");
$stats = $stats_res ? $stats_res->fetch_assoc() : ['active_cnt' => 0, 'ready_cnt' => 0, 'held_deposits' => 0, 'pending_balance' => 0];

$page_title = 'Lay-by / Installment Bookings';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-calendar2-check me-1 text-primary"></i> Lay-by / Booking Plans (لے بائے)</h4>
        <small class="text-muted">Customers pay in installments while stock stays in inventory until 100% paid & handed over</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/laybys/new.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-1"></i> New Lay-by Booking
    </a>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-hourglass-split"></i></div>
            <div>
                <div class="stat-title">Active Lay-bys</div>
                <div class="stat-value"><?= (int)($stats['active_cnt'] ?? 0) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-box-seam"></i></div>
            <div>
                <div class="stat-title">Ready for Handover</div>
                <div class="stat-value text-success"><?= (int)($stats['ready_cnt'] ?? 0) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-info bg-opacity-10 text-info"><i class="bi bi-cash-coin"></i></div>
            <div>
                <div class="stat-title">Deposits Held</div>
                <div class="stat-value text-info"><?= format_currency($stats['held_deposits'] ?? 0) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-warning bg-opacity-10 text-warning"><i class="bi bi-wallet2"></i></div>
            <div>
                <div class="stat-title">Remaining Installments</div>
                <div class="stat-value text-warning"><?= format_currency($stats['pending_balance'] ?? 0) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card card-custom">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Lay-by #</th>
                    <th>Customer</th>
                    <th>Start / Due Date</th>
                    <th class="text-end">Total</th>
                    <th class="text-end">Paid</th>
                    <th class="text-end">Remaining</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($laybys && $laybys->num_rows > 0): ?>
                    <?php while ($l = $laybys->fetch_assoc()): ?>
                        <tr>
                            <td class="font-monospace fw-bold text-primary"><?= clean_input($l['layby_no']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= clean_input($l['customer_name']) ?></div>
                                <small class="text-muted"><?= clean_input($l['customer_phone']) ?></small>
                            </td>
                            <td class="small text-muted">
                                <?= date('d M Y', strtotime($l['start_date'])) ?>
                                <div class="text-danger">Due: <?= $l['due_date'] ? date('d M Y', strtotime($l['due_date'])) : '-' ?></div>
                            </td>
                            <td class="text-end fw-bold"><?= format_currency($l['grand_total']) ?></td>
                            <td class="text-end text-success fw-semibold"><?= format_currency($l['paid_amount']) ?></td>
                            <td class="text-end text-danger fw-bold"><?= format_currency($l['balance_amount']) ?></td>
                            <td>
                                <?php if ($l['status'] === 'active'): ?>
                                    <span class="badge bg-primary">Active (Installments)</span>
                                <?php elseif ($l['status'] === 'paid'): ?>
                                    <span class="badge bg-success">Paid - Ready for Handover</span>
                                <?php elseif ($l['status'] === 'completed'): ?>
                                    <span class="badge bg-dark">Completed (<?= clean_input($l['invoice_no']) ?>)</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Cancelled</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="<?= BASE_URL ?>/modules/laybys/view.php?id=<?= $l['id'] ?>" class="btn btn-sm btn-outline-primary" title="View Ledger / Pay / Handover">
                                    <i class="bi bi-eye me-1"></i> Manage
                                </a>
                                <?php if (can_delete_records() && $l['status'] !== 'completed'): ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="deleteLayby(<?= $l['id'] ?>, '<?= clean_input($l['layby_no']) ?>')" title="Delete Lay-by">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (can_delete_records()): ?>
<script>
function deleteLayby(id, no) {
    if (!confirm('Delete Lay-by ' + no + '? This will reverse all collected deposits from account balances.')) return;
    $.ajax({
        url: '<?= BASE_URL ?>/ajax/laybys.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ action: 'delete_layby', layby_id: id }),
        success: function(res) {
            if (res.success) location.reload();
            else alert('Error: ' + res.message);
        }
    });
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
