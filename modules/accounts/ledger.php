<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('settings');

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM financial_accounts WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$acc = $stmt->get_result()->fetch_assoc();
if (!$acc) die("Financial account not found.");

// Handle Direct Deposit / Withdrawal / Transfer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record_tx') {
    $tx_type = clean_input($_POST['tx_type'] ?? 'deposit');
    $amount = (float)($_POST['amount'] ?? 0);
    $date = clean_input($_POST['date'] ?? date('Y-m-d'));
    $desc = clean_input($_POST['description'] ?? '');
    $target_acc = (int)($_POST['target_account_id'] ?? 0);
    $user_id = (int)$_SESSION['user_id'];

    if ($amount <= 0) {
        set_flash('error', 'Amount must be greater than 0.');
    } elseif ($tx_type === 'transfer' && ($target_acc <= 0 || $target_acc === $id)) {
        set_flash('error', 'Select a valid destination account for transfer.');
    } else {
        $conn->begin_transaction();
        try {
            $ref = 'ATX-' . date('YmdHis');
            if ($tx_type === 'deposit') {
                $s = $conn->prepare("INSERT INTO account_transactions (account_id, transaction_type, reference_no, amount, date, description, user_id) VALUES (?, 'deposit', ?, ?, ?, ?, ?)");
                $s->bind_param("isdssi", $id, $ref, $amount, $date, $desc, $user_id);
                $s->execute();
                $conn->query("UPDATE financial_accounts SET balance = balance + $amount WHERE id = $id");
                set_flash('success', 'Deposit recorded successfully.');
            } elseif ($tx_type === 'withdrawal') {
                $s = $conn->prepare("INSERT INTO account_transactions (account_id, transaction_type, reference_no, amount, date, description, user_id) VALUES (?, 'withdrawal', ?, ?, ?, ?, ?)");
                $s->bind_param("isdssi", $id, $ref, $amount, $date, $desc, $user_id);
                $s->execute();
                $conn->query("UPDATE financial_accounts SET balance = balance - $amount WHERE id = $id");
                set_flash('success', 'Withdrawal recorded successfully.');
            } elseif ($tx_type === 'transfer') {
                $t_acc_row = $conn->query("SELECT name FROM financial_accounts WHERE id = $target_acc")->fetch_assoc();
                $t_name = $t_acc_row['name'] ?? "Account #$target_acc";
                $d_out = "Transfer to $t_name" . ($desc ? ": $desc" : '');
                $d_in  = "Transfer from {$acc['name']}" . ($desc ? ": $desc" : '');

                $s1 = $conn->prepare("INSERT INTO account_transactions (account_id, related_account_id, transaction_type, reference_no, amount, date, description, user_id) VALUES (?, ?, 'transfer_out', ?, ?, ?, ?, ?)");
                $s1->bind_param("iisdssi", $id, $target_acc, $ref, $amount, $date, $d_out, $user_id);
                $s1->execute();

                $s2 = $conn->prepare("INSERT INTO account_transactions (account_id, related_account_id, transaction_type, reference_no, amount, date, description, user_id) VALUES (?, ?, 'transfer_in', ?, ?, ?, ?, ?)");
                $s2->bind_param("iisdssi", $target_acc, $id, $ref, $amount, $date, $d_in, $user_id);
                $s2->execute();

                $conn->query("UPDATE financial_accounts SET balance = balance - $amount WHERE id = $id");
                $conn->query("UPDATE financial_accounts SET balance = balance + $amount WHERE id = $target_acc");
                set_flash('success', 'Funds transferred successfully.');
            }
            $conn->commit();
            log_audit($conn, 'ACCOUNT_TX', $ref, "$tx_type " . CURRENCY . " $amount on account #$id");
        } catch (Exception $e) {
            $conn->rollback();
            set_flash('error', $e->getMessage());
        }
    }
    header("Location: " . BASE_URL . "/modules/accounts/ledger.php?id=$id");
    exit;
}

// Re-fetch updated account
$acc = $conn->query("SELECT * FROM financial_accounts WHERE id = $id")->fetch_assoc();
$other_accounts = $conn->query("SELECT id, name, account_type FROM financial_accounts WHERE id != $id ORDER BY id ASC");

$start_date = clean_input($_GET['start_date'] ?? '');
$end_date   = clean_input($_GET['end_date'] ?? '');

// Unified chronological ledger query across all transaction sources
$union_sql = "
    SELECT sp.date as tx_date, sp.created_at as sort_ts, 'Sale / Receipt' as tx_type, sp.reference_no as ref_no,
           CONCAT(c.name, IF(sp.notes IS NOT NULL AND sp.notes != '', CONCAT(' - ', sp.notes), '')) as description,
           sp.amount as inflow, 0 as outflow
    FROM sale_payments sp
    LEFT JOIN customers c ON sp.customer_id = c.id
    WHERE sp.account_id = $id

    UNION ALL

    SELECT lp.date as tx_date, lp.created_at as sort_ts, 'Lay-by Deposit' as tx_type, lp.payment_no as ref_no,
           CONCAT(IFNULL(c.name, 'Customer'), ' (', lb.layby_no, ') - ', IFNULL(lp.notes, '')) as description,
           lp.amount as inflow, 0 as outflow
    FROM layby_payments lp
    JOIN laybys lb ON lp.layby_id = lb.id
    LEFT JOIN customers c ON lb.customer_id = c.id
    WHERE lp.account_id = $id

    UNION ALL

    SELECT pp.date as tx_date, pp.created_at as sort_ts, 'Supplier Payment' as tx_type, pp.reference_no as ref_no,
           CONCAT(IFNULL(s.name, 'Supplier'), IF(pp.notes IS NOT NULL AND pp.notes != '', CONCAT(' - ', pp.notes), '')) as description,
           0 as inflow, pp.amount as outflow
    FROM purchase_payments pp
    LEFT JOIN suppliers s ON pp.supplier_id = s.id
    WHERE pp.account_id = $id

    UNION ALL

    SELECT e.date as tx_date, e.created_at as sort_ts, 'Expense' as tx_type, e.expense_no as ref_no,
           CONCAT(IFNULL(ec.name, 'Expense'), IF(e.payee IS NOT NULL AND e.payee != '', CONCAT(' - ', e.payee), ''), IF(e.description IS NOT NULL AND e.description != '', CONCAT(' (', e.description, ')'), '')) as description,
           0 as inflow, e.amount as outflow
    FROM expenses e
    LEFT JOIN expense_categories ec ON e.category_id = ec.id
    WHERE e.account_id = $id

    UNION ALL

    SELECT sr.date as tx_date, sr.created_at as sort_ts, 'Sales Return Refund' as tx_type, sr.return_no as ref_no,
           CONCAT(IFNULL(c.name, 'Customer'), ' - Cash/Bank Refund') as description,
           0 as inflow, sr.refund_amount as outflow
    FROM sale_returns sr
    LEFT JOIN customers c ON sr.customer_id = c.id
    WHERE sr.account_id = $id AND sr.refund_amount > 0

    UNION ALL

    SELECT atx.date as tx_date, atx.created_at as sort_ts,
           CASE atx.transaction_type
               WHEN 'deposit' THEN 'Direct Deposit'
               WHEN 'withdrawal' THEN 'Withdrawal'
               WHEN 'transfer_in' THEN 'Transfer In'
               WHEN 'transfer_out' THEN 'Transfer Out'
           END as tx_type,
           atx.reference_no as ref_no,
           IFNULL(atx.description, '') as description,
           IF(atx.transaction_type IN ('deposit','transfer_in'), atx.amount, 0) as inflow,
           IF(atx.transaction_type IN ('withdrawal','transfer_out'), atx.amount, 0) as outflow
    FROM account_transactions atx
    WHERE atx.account_id = $id
";

$res = $conn->query("SELECT * FROM ($union_sql) as ledger ORDER BY tx_date ASC, sort_ts ASC");
$all_rows = [];
$all_inflow = 0.00;
$all_outflow = 0.00;
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $all_inflow += (float)$r['inflow'];
        $all_outflow += (float)$r['outflow'];
        $all_rows[] = $r;
    }
}

$opening_balance = (float)$acc['balance'] - ($all_inflow - $all_outflow);
$running = $opening_balance;
$filtered_rows = [];
$period_inflow = 0.00;
$period_outflow = 0.00;

foreach ($all_rows as $r) {
    $in = (float)$r['inflow'];
    $out = (float)$r['outflow'];
    $running += ($in - $out);
    $r['running_balance'] = $running;

    $in_range = true;
    if ($start_date && $r['tx_date'] < $start_date) $in_range = false;
    if ($end_date && $r['tx_date'] > $end_date) $in_range = false;
    if ($in_range) {
        $period_inflow += $in;
        $period_outflow += $out;
        $filtered_rows[] = $r;
    }
}

$page_title = 'Account Ledger: ' . $acc['name'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-print-none d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-journal-text me-1 text-primary"></i> Account Ledger: <?= clean_input($acc['name']) ?></h4>
        <small class="text-muted">
            Type: <strong class="text-uppercase"><?= clean_input($acc['account_type']) ?></strong>
            <?php if (!empty($acc['bank_name'])): ?> | <?= clean_input($acc['bank_name']) ?><?php endif; ?>
            <?php if (!empty($acc['account_number'])): ?> | A/C: <?= clean_input($acc['account_number']) ?><?php endif; ?>
        </small>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="<?= BASE_URL ?>/modules/accounts/index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i> Back to Accounts
        </a>
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalAccountTx">
            <i class="bi bi-arrow-left-right me-1"></i> Deposit / Withdraw / Transfer
        </button>
        <button class="btn btn-dark btn-sm" onclick="window.print()">
            <i class="bi bi-printer me-1"></i> Print Statement
        </button>
    </div>
</div>

<!-- Summary Cards -->
<div class="row g-3 mb-3">
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-secondary bg-opacity-10 text-secondary"><i class="bi bi-flag"></i></div>
            <div>
                <div class="stat-title">Opening Balance</div>
                <div class="stat-value"><?= format_currency($opening_balance) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-success bg-opacity-10 text-success"><i class="bi bi-arrow-down-left"></i></div>
            <div>
                <div class="stat-title">Total Inflow (+)</div>
                <div class="stat-value text-success"><?= format_currency($period_inflow) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-danger bg-opacity-10 text-danger"><i class="bi bi-arrow-up-right"></i></div>
            <div>
                <div class="stat-title">Total Outflow (-)</div>
                <div class="stat-value text-danger"><?= format_currency($period_outflow) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card">
            <div class="stat-icon bg-primary bg-opacity-10 text-primary"><i class="bi bi-bank"></i></div>
            <div>
                <div class="stat-title">Current Balance</div>
                <div class="stat-value text-primary"><?= format_currency($acc['balance']) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Date Filter -->
<div class="card card-custom mb-3 p-3 d-print-none">
    <form method="GET" class="row g-2 align-items-end">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="col-auto">
            <label class="form-label small fw-bold mb-1">From Date</label>
            <input type="date" name="start_date" class="form-control form-control-sm" value="<?= clean_input($start_date) ?>">
        </div>
        <div class="col-auto">
            <label class="form-label small fw-bold mb-1">To Date</label>
            <input type="date" name="end_date" class="form-control form-control-sm" value="<?= clean_input($end_date) ?>">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-filter me-1"></i> Filter</button>
            <?php if ($start_date || $end_date): ?>
                <a href="?id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Statement Table -->
<div class="card card-custom bg-white printable-invoice">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Reference #</th>
                    <th>Description / Party</th>
                    <th class="text-end text-success">Inflow (+)</th>
                    <th class="text-end text-danger">Outflow (-)</th>
                    <th class="text-end">Balance (<?= CURRENCY ?>)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$start_date): ?>
                    <tr class="table-light">
                        <td class="small text-muted">-</td>
                        <td><span class="badge bg-secondary">OPENING</span></td>
                        <td class="font-monospace">INIT</td>
                        <td class="fw-semibold">Opening Account Balance</td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end fw-bold"><?= number_format($opening_balance, 2) ?></td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($filtered_rows as $r): ?>
                    <tr>
                        <td class="small text-muted"><?= date('d-m-Y', strtotime($r['tx_date'])) ?></td>
                        <td><span class="badge bg-light text-dark border"><?= clean_input($r['tx_type']) ?></span></td>
                        <td class="font-monospace fw-semibold"><?= clean_input($r['ref_no']) ?></td>
                        <td><?= clean_input($r['description']) ?></td>
                        <td class="text-end text-success fw-semibold"><?= $r['inflow'] > 0 ? number_format($r['inflow'], 2) : '-' ?></td>
                        <td class="text-end text-danger fw-semibold"><?= $r['outflow'] > 0 ? number_format($r['outflow'], 2) : '-' ?></td>
                        <td class="text-end fw-bold"><?= number_format($r['running_balance'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Deposit / Withdraw / Transfer Modal -->
<div class="modal fade" id="modalAccountTx" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="record_tx">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Account Transaction: <?= clean_input($acc['name']) ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Transaction Type *</label>
                        <select name="tx_type" id="txTypeSel" class="form-select" onchange="document.getElementById('txTargetWrap').style.display = (this.value === 'transfer' ? 'block' : 'none')">
                            <option value="deposit">Deposit / Cash In (+)</option>
                            <option value="withdrawal">Withdrawal / Cash Out (-)</option>
                            <option value="transfer">Transfer to Another Account</option>
                        </select>
                    </div>
                    <div class="mb-3" id="txTargetWrap" style="display:none;">
                        <label class="form-label small fw-bold">Destination Account *</label>
                        <select name="target_account_id" class="form-select">
                            <option value="">-- Select Account --</option>
                            <?php while ($oa = $other_accounts->fetch_assoc()): ?>
                                <option value="<?= $oa['id'] ?>"><?= clean_input($oa['name']) ?> (<?= ucfirst($oa['account_type']) ?>)</option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Amount (<?= CURRENCY ?>) *</label>
                            <input type="number" step="0.5" min="0.5" name="amount" class="form-control fw-bold" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Date *</label>
                            <input type="date" name="date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Description / Remarks</label>
                        <input type="text" name="description" class="form-control" placeholder="e.g. Daily cash deposit to bank">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm px-4">Save Transaction</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
