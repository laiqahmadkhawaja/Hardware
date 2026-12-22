<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('expenses');

if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete expenses.');
        header("Location: " . BASE_URL . "/modules/expenses/index.php");
        exit;
    }
    $del_id = (int)$_GET['id'];
    $conn->begin_transaction();
    try {
        $exp = $conn->query("SELECT * FROM expenses WHERE id = $del_id FOR UPDATE")->fetch_assoc();
        if (!$exp) throw new Exception('Expense not found.');
        $acc_id = (int)$exp['account_id'];
        $amt = (float)$exp['amount'];
        $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $acc_id");
        $conn->query("DELETE FROM expenses WHERE id = $del_id");
        $conn->commit();
        log_audit($conn, 'DELETE_EXPENSE', $exp['expense_no'], "Deleted expense #$del_id");
        set_flash('success', 'Expense deleted and account balance restored.');
    } catch (Exception $e) {
        $conn->rollback();
        set_flash('error', $e->getMessage());
    }
    header("Location: " . BASE_URL . "/modules/expenses/index.php");
    exit;
}

$page_title = __('expenses');

$expenses = $conn->query("SELECT e.*, ec.name as category_name, ec.name_ur as category_name_ur, fa.name as account_name, u.username 
                          FROM expenses e 
                          JOIN expense_categories ec ON e.category_id = ec.id 
                          JOIN financial_accounts fa ON e.account_id = fa.id 
                          LEFT JOIN users u ON e.user_id = u.id 
                          ORDER BY e.date DESC, e.id DESC LIMIT 100");

// Total expenses
$tot_exp = $conn->query("SELECT IFNULL(SUM(amount), 0) as total FROM expenses")->fetch_assoc()['total'];

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0"><?= __('expenses') ?> Management</h4>
        <small class="text-muted">Shop rent, electricity, loading/unloading, carriage, staff wages & refreshments</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/expenses/new.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-1"></i> <?= __('new_expense') ?>
    </a>
</div>

<div class="row g-3 mb-4">
    <div class="col-12 col-md-4">
        <div class="stat-card">
            <div class="stat-icon bg-danger bg-opacity-10 text-danger">
                <i class="bi bi-wallet2"></i>
            </div>
            <div>
                <div class="stat-title"><?= __('total_expenses') ?></div>
                <div class="stat-value text-danger"><?= format_currency($tot_exp) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card card-custom">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Expense #</th>
                    <th>Date</th>
                    <th>Category</th>
                    <th>Account Disbursed</th>
                    <th>Payee / Description</th>
                    <th class="text-end">Amount (<?= CURRENCY ?>)</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($expenses->num_rows > 0): ?>
                    <?php while ($e = $expenses->fetch_assoc()): ?>
                        <tr>
                            <td class="font-monospace fw-bold text-primary"><?= clean_input($e['expense_no']) ?></td>
                            <td class="small text-muted"><?= date('d M Y', strtotime($e['date'])) ?></td>
                            <td>
                                <span class="badge bg-secondary">
                                    <?= is_rtl() && !empty($e['category_name_ur']) ? clean_input($e['category_name_ur']) : clean_input($e['category_name']) ?>
                                </span>
                            </td>
                            <td><?= clean_input($e['account_name']) ?></td>
                            <td>
                                <div><?= clean_input($e['payee'] ?: 'General') ?></div>
                                <small class="text-muted"><?= clean_input($e['description']) ?></small>
                            </td>
                            <td class="text-end fw-bold text-danger"><?= format_currency($e['amount']) ?></td>
                            <td class="text-end text-nowrap">
                                <?php if (can_edit_records()): ?>
                                    <a href="<?= BASE_URL ?>/modules/expenses/edit.php?id=<?= $e['id'] ?>" class="btn btn-sm btn-light border" title="Edit Expense"><i class="bi bi-pencil"></i></a>
                                <?php endif; ?>
                                <?php if (can_delete_records()): ?>
                                    <a href="?action=delete&id=<?= $e['id'] ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this expense and refund account balance?')" title="Delete Expense"><i class="bi bi-trash"></i></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted"><?= __('no_records') ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
