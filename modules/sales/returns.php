<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('sales_return') && !has_permission('sales')) {
    require_permission('sales_return');
}

// Handle delete return (admin / permitted)
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete sales returns.');
        header("Location: " . BASE_URL . "/modules/sales/returns.php");
        exit;
    }
    $ret_id = (int)$_GET['id'];
    $conn->begin_transaction();
    try {
        $sr = $conn->query("SELECT * FROM sale_returns WHERE id = $ret_id FOR UPDATE")->fetch_assoc();
        if (!$sr) throw new Exception('Sales return not found.');

        $items = $conn->query("SELECT * FROM sale_return_items WHERE sale_return_id = $ret_id");
        while ($it = $items->fetch_assoc()) {
            $pid = (int)$it['product_id'];
            $bq = (float)$it['base_quantity'];
            $conn->query("UPDATE stock_balances SET quantity = quantity - $bq WHERE product_id = $pid AND warehouse_id = 1");
        }

        if ((float)$sr['refund_amount'] > 0 && !empty($sr['account_id'])) {
            $acc_id = (int)$sr['account_id'];
            $ref_amt = (float)$sr['refund_amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance + $ref_amt WHERE id = $acc_id");
        }

        $ref_esc = $conn->real_escape_string($sr['return_no']);
        $cust_id = (int)$sr['customer_id'];
        $conn->query("DELETE FROM customer_ledger WHERE customer_id = $cust_id AND reference_no = '$ref_esc'");
        recalc_customer_balance($conn, $cust_id);

        $conn->query("DELETE FROM sale_returns WHERE id = $ret_id");
        $conn->commit();
        log_audit($conn, 'DELETE_SALE_RETURN', $sr['return_no'], "Deleted sales return #$ret_id");
        set_flash('success', 'Sales return deleted and stock/ledger reversed.');
    } catch (Exception $e) {
        $conn->rollback();
        set_flash('error', $e->getMessage());
    }
    header("Location: " . BASE_URL . "/modules/sales/returns.php");
    exit;
}

$returns = $conn->query("SELECT sr.*, s.invoice_no, c.name as customer_name, u.username
                         FROM sale_returns sr
                         LEFT JOIN sales s ON sr.sale_id = s.id
                         JOIN customers c ON sr.customer_id = c.id
                         LEFT JOIN users u ON sr.user_id = u.id
                         ORDER BY sr.id DESC LIMIT 100");

$recent_sales = $conn->query("SELECT s.id, s.invoice_no, s.date, s.grand_total, c.name as customer_name
                              FROM sales s
                              JOIN customers c ON s.customer_id = c.id
                              ORDER BY s.id DESC LIMIT 50");

$page_title = 'Sales Returns';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-arrow-return-left me-1 text-danger"></i> Sales Returns (سیلز واپسی)</h4>
        <small class="text-muted">Scan invoice barcode/QR, return from bill, or process loose returns without bill</small>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>/modules/sales/loose_return.php" class="btn btn-warning btn-sm fw-semibold">
            <i class="bi bi-box-arrow-in-left me-1"></i> Loose Return (No Bill)
        </a>
        <button class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#modalPickInvoice">
            <i class="bi bi-plus-circle me-1"></i> Return From Invoice
        </button>
    </div>
</div>

<!-- Quick Invoice Barcode / QR Scanner Lookup -->
<div class="card card-custom p-3 mb-3">
    <div class="row g-2 align-items-center">
        <div class="col-md-8">
            <div class="input-group">
                <span class="input-group-text bg-dark text-white"><i class="bi bi-qr-code-scan"></i></span>
                <input type="text" id="scanInvInput" class="form-control" placeholder="Scan Receipt Barcode / QR or type Invoice # (e.g. INV-20261025-0001) and press Enter...">
                <button type="button" class="btn btn-primary" onclick="lookupInvoiceForReturn()">Find Invoice</button>
            </div>
        </div>
        <div class="col-md-4 text-md-end">
            <button type="button" class="btn btn-outline-dark w-100" id="btnScanInvCam">
                <i class="bi bi-camera-fill me-1"></i> Scan Receipt QR / Barcode with Camera
            </button>
        </div>
    </div>
</div>

<div class="card card-custom">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Return #</th>
                    <th>Original Invoice #</th>
                    <th>Date</th>
                    <th>Customer</th>
                    <th class="text-end">Return Total</th>
                    <th class="text-end">Cash Refunded</th>
                    <th>Method</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($returns && $returns->num_rows > 0): ?>
                    <?php while ($r = $returns->fetch_assoc()): ?>
                        <tr>
                            <td class="font-monospace fw-bold text-danger"><?= clean_input($r['return_no']) ?></td>
                            <td class="font-monospace">
                                <?php if (!empty($r['sale_id']) && !empty($r['invoice_no'])): ?>
                                    <a href="<?= BASE_URL ?>/modules/sales/view.php?id=<?= $r['sale_id'] ?>" class="text-decoration-none fw-semibold">
                                        <?= clean_input($r['invoice_no']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border">Loose / No Bill</span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?= date('d M Y', strtotime($r['date'])) ?></td>
                            <td><?= clean_input($r['customer_name']) ?></td>
                            <td class="text-end fw-bold"><?= format_currency($r['grand_total']) ?></td>
                            <td class="text-end text-success fw-semibold"><?= format_currency($r['refund_amount']) ?></td>
                            <td><span class="badge bg-light text-dark border text-uppercase"><?= clean_input(str_replace('_', ' ', $r['refund_method'])) ?></span></td>
                            <td class="text-end text-nowrap">
                                <?php if (!empty($r['sale_id'])): ?>
                                    <a href="<?= BASE_URL ?>/modules/sales/view.php?id=<?= $r['sale_id'] ?>" class="btn btn-sm btn-light border" title="View Original Invoice">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                <?php endif; ?>
                                <?php if (can_delete_records()): ?>
                                    <a href="?action=delete&id=<?= $r['id'] ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this sales return and reverse stock/ledger?')" title="Delete Return">
                                        <i class="bi bi-trash"></i>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">No sales returns recorded yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal: Pick Invoice to Return -->
<div class="modal fade" id="modalPickInvoice" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Select Invoice for Return</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="GET" action="<?= BASE_URL ?>/modules/sales/return.php">
                <div class="modal-body">
                    <label class="form-label small fw-bold">Choose Sale Invoice *</label>
                    <select name="id" class="form-select" required>
                        <option value="">-- Select Invoice --</option>
                        <?php while ($rs = $recent_sales->fetch_assoc()): ?>
                            <option value="<?= $rs['id'] ?>">
                                <?= clean_input($rs['invoice_no']) ?> | <?= clean_input($rs['customer_name']) ?> | <?= format_currency($rs['grand_total']) ?> (<?= date('d M', strtotime($rs['date'])) ?>)
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger btn-sm px-4">Proceed to Return</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Camera Invoice Scanner Modal -->
<div class="modal fade" id="modalInvCam" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white py-2">
                <h6 class="modal-title fw-bold mb-0"><i class="bi bi-qr-code-scan text-warning me-1"></i> Scan Invoice Barcode / QR</h6>
                <button type="button" class="btn-close btn-close-white" onclick="stopInvCam()"></button>
            </div>
            <div class="modal-body text-center p-3">
                <div id="invCamReader" style="width:100%; min-height:260px; background:#000; border-radius:8px;"></div>
                <div id="invCamStatus" class="small text-muted mt-2">Point camera at receipt barcode or QR code...</div>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
function lookupInvoiceForReturn(invCode) {
    const code = (invCode || $('#scanInvInput').val()).trim();
    if (!code) return;
    $.getJSON('<?= BASE_URL ?>/ajax/sales.php?action=lookup_invoice&invoice_no=' + encodeURIComponent(code), function(res) {
        if (res.success) {
            window.location.href = '<?= BASE_URL ?>/modules/sales/return.php?id=' + res.data.id;
        } else {
            alert(res.message);
        }
    });
}
$('#scanInvInput').on('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); lookupInvoiceForReturn(); }
});

let invQr = null;
$('#btnScanInvCam').click(function() {
    new bootstrap.Modal(document.getElementById('modalInvCam')).show();
    if (!invQr) invQr = new Html5Qrcode('invCamReader');
    invQr.start({ facingMode: 'environment' }, { fps: 12, qrbox: { width: 250, height: 150 } }, (txt) => {
        stopInvCam();
        lookupInvoiceForReturn(txt);
    }, () => {});
});
function stopInvCam() {
    const m = bootstrap.Modal.getInstance(document.getElementById('modalInvCam'));
    if (invQr && invQr.isScanning) {
        invQr.stop().then(() => m && m.hide()).catch(() => m && m.hide());
    } else if (m) m.hide();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
