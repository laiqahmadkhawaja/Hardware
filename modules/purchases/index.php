<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('purchases');

if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete purchases.');
        header("Location: " . BASE_URL . "/modules/purchases/index.php");
        exit;
    }
    $pur_id = (int)$_GET['id'];
    $conn->begin_transaction();
    try {
        $pur = $conn->query("SELECT * FROM purchases WHERE id = $pur_id FOR UPDATE")->fetch_assoc();
        if (!$pur) throw new Exception('Purchase bill not found.');

        $p_items = $conn->query("SELECT * FROM purchase_items WHERE purchase_id = $pur_id");
        while ($it = $p_items->fetch_assoc()) {
            $pid = (int)$it['product_id'];
            $bq = (float)$it['base_quantity'];
            $conn->query("UPDATE stock_balances SET quantity = quantity - $bq WHERE product_id = $pid AND warehouse_id = 1");
        }

        $pay_res = $conn->query("SELECT account_id, amount FROM purchase_payments WHERE purchase_id = $pur_id");
        $rev = false;
        if ($pay_res && $pay_res->num_rows > 0) {
            while ($pr = $pay_res->fetch_assoc()) {
                $acc_id = (int)$pr['account_id'];
                $amt = (float)$pr['amount'];
                if ($acc_id > 0 && $amt > 0) {
                    $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $acc_id");
                }
            }
            $rev = true;
        }
        if (!$rev && (float)$pur['paid_amount'] > 0 && (int)($pur['account_id'] ?? 0) > 0) {
            $acc_id = (int)$pur['account_id'];
            $amt = (float)$pur['paid_amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $acc_id");
        }

        $conn->query("DELETE FROM purchase_payments WHERE purchase_id = $pur_id");
        $ref_esc = $conn->real_escape_string($pur['purchase_no']);
        $sup_id = (int)$pur['supplier_id'];
        $conn->query("DELETE FROM supplier_ledger WHERE supplier_id = $sup_id AND reference_no = '$ref_esc'");
        recalc_supplier_balance($conn, $sup_id);

        $conn->query("DELETE FROM purchases WHERE id = $pur_id");
        $conn->commit();
        log_audit($conn, 'DELETE_PURCHASE', $pur['purchase_no'], "Deleted purchase #$pur_id");
        set_flash('success', 'Purchase bill deleted and stock/ledger reversed.');
    } catch (Exception $e) {
        $conn->rollback();
        set_flash('error', $e->getMessage());
    }
    header("Location: " . BASE_URL . "/modules/purchases/index.php");
    exit;
}

$page_title = __('purchases_list');

$purchases = $conn->query("SELECT p.*, s.name as supplier_name, s.name_ur as supplier_name_ur, u.username 
                           FROM purchases p 
                           JOIN suppliers s ON p.supplier_id = s.id 
                           LEFT JOIN users u ON p.user_id = u.id 
                           ORDER BY p.id DESC LIMIT 100");

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0"><?= __('purchases_list') ?></h4>
        <small class="text-muted">Procurement bills from steel mills, cement distributors & wholesale suppliers</small>
    </div>
    <a href="<?= BASE_URL ?>/modules/purchases/new.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-1"></i> <?= __('new_purchase') ?>
    </a>
</div>

<div class="card card-custom">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Purchase #</th>
                    <th>Supplier Bill #</th>
                    <th>Date</th>
                    <th>Supplier Name</th>
                    <th>Total Bill</th>
                    <th>Paid</th>
                    <th>Payable Balance</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($purchases->num_rows > 0): ?>
                    <?php while ($p = $purchases->fetch_assoc()): ?>
                        <tr>
                            <td class="font-monospace fw-bold text-primary"><?= clean_input($p['purchase_no']) ?></td>
                            <td class="font-monospace text-muted"><?= clean_input($p['supplier_invoice_no'] ?: '-') ?></td>
                            <td class="small text-muted"><?= date('d M Y', strtotime($p['date'])) ?></td>
                            <td><?= is_rtl() && !empty($p['supplier_name_ur']) ? clean_input($p['supplier_name_ur']) : clean_input($p['supplier_name']) ?></td>
                            <td class="fw-bold text-dark"><?= format_currency($p['grand_total']) ?></td>
                            <td class="text-success fw-semibold"><?= format_currency($p['paid_amount']) ?></td>
                            <td class="text-danger fw-semibold"><?= format_currency($p['due_amount']) ?></td>
                            <td>
                                <?php if ($p['payment_status'] === 'paid'): ?>
                                    <span class="badge bg-success">Paid</span>
                                <?php elseif ($p['payment_status'] === 'partial'): ?>
                                    <span class="badge bg-warning text-dark">Partial</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Payable</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <a href="<?= BASE_URL ?>/modules/purchases/view.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-light border" title="View Purchase">
                                    <i class="bi bi-eye"></i>
                                </a>
                                <?php if (can_edit_records()): ?>
                                    <a href="<?= BASE_URL ?>/modules/purchases/edit.php?id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edit Purchase">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                <?php endif; ?>
                                <?php if (can_delete_records()): ?>
                                    <a href="?action=delete&id=<?= $p['id'] ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this purchase bill and reverse stock/ledger?')" title="Delete Purchase">
                                        <i class="bi bi-trash"></i>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="9" class="text-center py-4 text-muted"><?= __('no_records') ?></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
