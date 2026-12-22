<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('purchases');

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT p.*, s.name as supplier_name, s.company as supplier_company, s.phone as supplier_phone, u.full_name as user_name
                        FROM purchases p
                        JOIN suppliers s ON p.supplier_id = s.id
                        LEFT JOIN users u ON p.user_id = u.id
                        WHERE p.id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$pur = $stmt->get_result()->fetch_assoc();
if (!$pur) die("Purchase bill not found.");

$items = $conn->query("SELECT pi.*, pr.name as product_name, pr.code as product_code, un.name as unit_name
                       FROM purchase_items pi
                       JOIN products pr ON pi.product_id = pr.id
                       JOIN units un ON pi.unit_id = un.id
                       WHERE pi.purchase_id = $id");

$page_title = 'Purchase ' . $pur['purchase_no'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-print-none d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0">Purchase Bill: <?= clean_input($pur['purchase_no']) ?></h4>
        <small class="text-muted">Date: <?= date('d M Y', strtotime($pur['date'])) ?> | Supplier Inv: <?= clean_input($pur['supplier_invoice_no'] ?: '-') ?></small>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= BASE_URL ?>/modules/purchases/index.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i> Back</a>
        <?php if (can_edit_records()): ?>
            <a href="<?= BASE_URL ?>/modules/purchases/edit.php?id=<?= $pur['id'] ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil me-1"></i> Edit Purchase</a>
        <?php endif; ?>
        <button class="btn btn-dark btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i> Print</button>
    </div>
</div>

<div class="card card-custom p-4 bg-white printable-invoice">
    <div class="d-flex justify-content-between border-bottom pb-3 mb-3">
        <div>
            <h4 class="fw-bold text-primary mb-1"><?= __('app_name') ?></h4>
            <div class="small text-muted">Goods Receipt & Purchase Bill</div>
        </div>
        <div class="text-end">
            <div class="fw-bold fs-5"><?= clean_input($pur['purchase_no']) ?></div>
            <div class="small text-muted">Supplier: <strong><?= clean_input($pur['supplier_name']) ?></strong> (<?= clean_input($pur['supplier_company']) ?>)</div>
        </div>
    </div>

    <div class="table-responsive mb-3">
        <table class="table table-bordered align-middle mb-0 no-datatable">
            <thead class="table-light">
                <tr>
                    <th>#</th>
                    <th>Product</th>
                    <th class="text-center">Qty</th>
                    <th class="text-end">Unit Cost</th>
                    <th class="text-end">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php $i = 1; while ($it = $items->fetch_assoc()): ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td>
                            <div class="fw-semibold"><?= clean_input($it['product_name']) ?></div>
                            <small class="text-muted font-monospace"><?= clean_input($it['product_code']) ?></small>
                        </td>
                        <td class="text-center"><?= format_qty($it['quantity'], true) ?> <?= clean_input($it['unit_name']) ?></td>
                        <td class="text-end"><?= format_currency($it['unit_cost']) ?></td>
                        <td class="text-end fw-bold"><?= format_currency($it['total']) ?></td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>

    <div class="row justify-content-end">
        <div class="col-md-4">
            <div class="d-flex justify-content-between mb-1"><span>Grand Total:</span><strong><?= format_currency($pur['grand_total']) ?></strong></div>
            <div class="d-flex justify-content-between mb-1 text-success"><span>Paid:</span><strong><?= format_currency($pur['paid_amount']) ?></strong></div>
            <div class="d-flex justify-content-between border-top pt-1 text-danger"><span>Payable Due:</span><strong><?= format_currency($pur['due_amount']) ?></strong></div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
