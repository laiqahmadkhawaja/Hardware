<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

check_auth();
if (!has_permission('laybys') && !has_permission('sales')) {
    require_permission('laybys');
}

$raw_input = file_get_contents('php://input');
$json_data = json_decode($raw_input, true);
$data = $json_data ?: $_POST;
$action = clean_input($_POST['action'] ?? ($json_data['action'] ?? ($_GET['action'] ?? '')));

if ($action === 'create_layby') {
    $customer_id = (int)($data['customer_id'] ?? 0);
    $start_date = clean_input($data['start_date'] ?? date('Y-m-d'));
    $due_date = clean_input($data['due_date'] ?? date('Y-m-d', strtotime('+30 days')));
    $installment_plan = clean_input($data['installment_plan'] ?? 'monthly');
    $discount_amount = (float)($data['discount_amount'] ?? 0);
    $deposit_amount = (float)($data['deposit_amount'] ?? 0);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $account_id = (int)($data['account_id'] ?? 1);
    $notes = clean_input($data['notes'] ?? '');
    $items = $data['items'] ?? [];
    $user_id = (int)$_SESSION['user_id'];

    if ($customer_id <= 0 || empty($items)) {
        json_response(false, 'Customer and at least one item are required for Lay-by booking.');
    }

    $conn->begin_transaction();
    try {
        $subtotal = 0.00;
        $validated = [];
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            $price = (float)($it['price'] ?? 0);
            $unit_id = (int)($it['unit_id'] ?? 0);
            $conv = (float)($it['conversion_factor'] ?? 1);
            if ($conv <= 0) $conv = 1;
            if ($pid <= 0 || $qty <= 0) continue;

            $p_row = $conn->query("SELECT id, base_unit_id FROM products WHERE id = $pid LIMIT 1")->fetch_assoc();
            if (!$p_row) throw new Exception("Product ID #$pid not found.");
            if ($unit_id <= 0) {
                $unit_id = (int)$p_row['base_unit_id'];
                $conv = 1;
            }
            $base_qty = $qty * $conv;
            $line_total = $qty * $price;
            $subtotal += $line_total;

            $validated[] = [
                'product_id' => $pid,
                'unit_id' => $unit_id,
                'conversion_factor' => $conv,
                'qty' => $qty,
                'base_qty' => $base_qty,
                'price' => $price,
                'total' => $line_total
            ];
        }

        if (empty($validated)) {
            throw new Exception("At least one valid item is required.");
        }

        $grand_total = max(0, $subtotal - $discount_amount);
        if ($deposit_amount > $grand_total) {
            $deposit_amount = $grand_total;
        }
        $balance_amount = max(0, $grand_total - $deposit_amount);
        $status = ($balance_amount <= 0.001) ? 'paid' : 'active';
        if ($balance_amount <= 0.001) $balance_amount = 0;

        $layby_no = generate_reference_no($conn, 'laybys', 'LAY', 'layby_no');

        // Note: Stock is NOT deducted on Lay-by creation (remains in inventory until 100% paid & handed over)
        $stmt = $conn->prepare("INSERT INTO laybys (layby_no, customer_id, warehouse_id, user_id, start_date, due_date, installment_plan, subtotal, discount_amount, grand_total, paid_amount, balance_amount, status, notes)
                                VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("siisssdddddss", $layby_no, $customer_id, $user_id, $start_date, $due_date, $installment_plan, $subtotal, $discount_amount, $grand_total, $deposit_amount, $balance_amount, $status, $notes);
        $stmt->execute();
        $layby_id = $conn->insert_id;

        foreach ($validated as $v) {
            $li = $conn->prepare("INSERT INTO layby_items (layby_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, total)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $li->bind_param("iiiddddd", $layby_id, $v['product_id'], $v['unit_id'], $v['conversion_factor'], $v['qty'], $v['base_qty'], $v['price'], $v['total']);
            $li->execute();
        }

        if ($deposit_amount > 0) {
            $pay_no = generate_reference_no($conn, 'layby_payments', 'LBP', 'payment_no');
            $lp = $conn->prepare("INSERT INTO layby_payments (layby_id, payment_no, account_id, payment_method, amount, date, notes, user_id)
                                  VALUES (?, ?, ?, ?, ?, ?, 'Initial Lay-by Deposit', ?)");
            $lp->bind_param("isisdsi", $layby_id, $pay_no, $account_id, $payment_method, $deposit_amount, $start_date, $user_id);
            $lp->execute();

            $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance + ? WHERE id = ?");
            $acc_up->bind_param("di", $deposit_amount, $account_id);
            $acc_up->execute();
        }

        $conn->commit();
        log_audit($conn, 'CREATE_LAYBY', $layby_no, "Created Lay-by #$layby_id total $grand_total, deposit $deposit_amount (stock not deducted)");
        json_response(true, 'Lay-by booking created successfully! Inventory remains untouched until full payment.', [
            'layby_id' => $layby_id,
            'layby_no' => $layby_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'add_payment') {
    $layby_id = (int)($data['layby_id'] ?? 0);
    $amount = (float)($data['amount'] ?? 0);
    $date = clean_input($data['date'] ?? date('Y-m-d'));
    $account_id = (int)($data['account_id'] ?? 1);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $notes = clean_input($data['notes'] ?? 'Installment Payment');
    $user_id = (int)$_SESSION['user_id'];

    if ($layby_id <= 0 || $amount <= 0) {
        json_response(false, 'Valid Lay-by ID and installment amount are required.');
    }

    $conn->begin_transaction();
    try {
        $lb = $conn->query("SELECT * FROM laybys WHERE id = $layby_id FOR UPDATE")->fetch_assoc();
        if (!$lb) throw new Exception('Lay-by booking not found.');
        if ($lb['status'] === 'completed' || $lb['status'] === 'cancelled') {
            throw new Exception("Cannot add payment: Lay-by is already {$lb['status']}.");
        }

        $rem = (float)$lb['balance_amount'];
        if ($amount > $rem + 0.001) {
            throw new Exception("Payment exceeds remaining Lay-by balance of " . CURRENCY . " " . number_format($rem, 2));
        }

        $new_paid = (float)$lb['paid_amount'] + $amount;
        $new_bal = max(0, (float)$lb['grand_total'] - $new_paid);
        if ($new_bal <= 0.001) {
            $new_bal = 0.00;
            $new_status = 'paid';
        } else {
            $new_status = 'active';
        }

        $pay_no = generate_reference_no($conn, 'layby_payments', 'LBP', 'payment_no');
        $lp = $conn->prepare("INSERT INTO layby_payments (layby_id, payment_no, account_id, payment_method, amount, date, notes, user_id)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $lp->bind_param("isisdssi", $layby_id, $pay_no, $account_id, $payment_method, $amount, $date, $notes, $user_id);
        $lp->execute();

        $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance + ? WHERE id = ?");
        $acc_up->bind_param("di", $amount, $account_id);
        $acc_up->execute();

        $up = $conn->prepare("UPDATE laybys SET paid_amount = ?, balance_amount = ?, status = ? WHERE id = ?");
        $up->bind_param("ddsi", $new_paid, $new_bal, $new_status, $layby_id);
        $up->execute();

        $conn->commit();
        log_audit($conn, 'LAYBY_PAYMENT', $pay_no, "Installment $amount on {$lb['layby_no']}. Remaining: $new_bal");
        json_response(true, $new_bal == 0 ? 'Final installment received! Balance is now 0 — Ready for Stock Handover.' : 'Installment payment recorded successfully!', [
            'new_balance' => $new_bal,
            'status' => $new_status
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'complete_handover') {
    $layby_id = (int)($data['layby_id'] ?? 0);
    $user_id = (int)$_SESSION['user_id'];
    if ($layby_id <= 0) json_response(false, 'Invalid Lay-by ID.');

    $conn->begin_transaction();
    try {
        $lb = $conn->query("SELECT * FROM laybys WHERE id = $layby_id FOR UPDATE")->fetch_assoc();
        if (!$lb) throw new Exception('Lay-by booking not found.');
        if ($lb['status'] === 'completed') throw new Exception('Lay-by is already completed and handed over.');
        if ($lb['status'] === 'cancelled') throw new Exception('Cancelled Lay-by cannot be handed over.');
        if ((float)$lb['balance_amount'] > 0.001) {
            throw new Exception('Cannot handover goods: balance must be 0.00 before stock can be assigned.');
        }

        $items_res = $conn->query("SELECT li.*, p.name as product_name, p.cost_price, IFNULL(sb.quantity, 0) as current_stock
                                   FROM layby_items li
                                   JOIN products p ON li.product_id = p.id
                                   LEFT JOIN stock_balances sb ON li.product_id = sb.product_id AND sb.warehouse_id = 1
                                   WHERE li.layby_id = $layby_id");
        $items = [];
        while ($it = $items_res->fetch_assoc()) {
            if ((float)$it['current_stock'] < (float)$it['base_quantity']) {
                throw new Exception("Insufficient stock for {$it['product_name']}. Available: {$it['current_stock']}, Required: {$it['base_quantity']}");
            }
            $items[] = $it;
        }
        if (empty($items)) throw new Exception('No items found on this Lay-by.');

        // Create finalized Sale Invoice & deduct physical stock now
        $invoice_no = generate_reference_no($conn, 'sales', 'INV', 'invoice_no');
        $today = date('Y-m-d');
        $now_time = date('H:i:s');
        $cust_id = (int)$lb['customer_id'];
        $sub = (float)$lb['subtotal'];
        $disc = (float)$lb['discount_amount'];
        $grand = (float)$lb['grand_total'];
        $note = "Completed from Lay-by {$lb['layby_no']}";

        $s_stmt = $conn->prepare("INSERT INTO sales (invoice_no, customer_id, warehouse_id, user_id, date, time, subtotal, discount_amount, grand_total, paid_amount, due_amount, payment_status, payment_method, account_id, notes)
                                  VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, 0, 'paid', 'layby', 1, ?)");
        $s_stmt->bind_param("siissdddds", $invoice_no, $cust_id, $user_id, $today, $now_time, $sub, $disc, $grand, $grand, $note);
        $s_stmt->execute();
        $sale_id = $conn->insert_id;

        foreach ($items as $it) {
            $pid = (int)$it['product_id'];
            $uid = (int)$it['unit_id'];
            $conv = (float)$it['conversion_factor'];
            $qty = (float)$it['quantity'];
            $bq = (float)$it['base_quantity'];
            $up = (float)$it['unit_price'];
            $cp = (float)$it['cost_price'];
            $tot = (float)$it['total'];

            $si = $conn->prepare("INSERT INTO sale_items (sale_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, cost_price, total)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $si->bind_param("iiidddddd", $sale_id, $pid, $uid, $conv, $qty, $bq, $up, $cp, $tot);
            $si->execute();

            $new_stock = (float)$it['current_stock'] - $bq;
            $conn->query("UPDATE stock_balances SET quantity = $new_stock WHERE product_id = $pid AND warehouse_id = 1");

            $sm = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id)
                                  VALUES (?, 1, 'sale', ?, 0, ?, ?, ?, ?, ?)");
            $sm_note = "Lay-by Handover ({$lb['layby_no']})";
            $sm->bind_param("isdddsi", $pid, $invoice_no, $bq, $new_stock, $cp, $sm_note, $user_id);
            $sm->execute();
        }

        // Record settled sale in customer ledger (debit + credit = 0 net balance change)
        $cl1 = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                               VALUES (?, ?, 'sale', ?, ?, ?, 0, 0)");
        $d1 = "Lay-by Handover Invoice ({$lb['layby_no']})";
        $cl1->bind_param("isssd", $cust_id, $today, $invoice_no, $d1, $grand);
        $cl1->execute();

        $cl2 = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                               VALUES (?, ?, 'payment', ?, ?, 0, ?, 0)");
        $d2 = "Settled via Lay-by Deposits ({$lb['layby_no']})";
        $cl2->bind_param("isssd", $cust_id, $today, $invoice_no, $d2, $grand);
        $cl2->execute();
        recalc_customer_balance($conn, $cust_id);

        $conn->query("UPDATE laybys SET status = 'completed', sale_id = $sale_id WHERE id = $layby_id");

        $conn->commit();
        log_audit($conn, 'COMPLETE_LAYBY', $lb['layby_no'], "Handed over Lay-by #$layby_id via Invoice $invoice_no");
        json_response(true, "Lay-by completed! Stock deducted and Sale Invoice $invoice_no generated.", [
            'sale_id' => $sale_id,
            'invoice_no' => $invoice_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'cancel_layby') {
    if (!can_edit_records() && !can_delete_records()) {
        json_response(false, 'You do not have permission to cancel Lay-by bookings.');
    }
    $layby_id = (int)($data['layby_id'] ?? 0);
    $refund_amount = (float)($data['refund_amount'] ?? 0);
    $account_id = (int)($data['account_id'] ?? 1);
    if ($layby_id <= 0) json_response(false, 'Invalid Lay-by ID.');

    $conn->begin_transaction();
    try {
        $lb = $conn->query("SELECT * FROM laybys WHERE id = $layby_id FOR UPDATE")->fetch_assoc();
        if (!$lb) throw new Exception('Lay-by not found.');
        if ($lb['status'] === 'completed') throw new Exception('Completed Lay-by cannot be cancelled.');

        if ($refund_amount > 0 && $account_id > 0) {
            $conn->query("UPDATE financial_accounts SET balance = balance - $refund_amount WHERE id = $account_id");
        }
        $conn->query("UPDATE laybys SET status = 'cancelled' WHERE id = $layby_id");
        $conn->commit();
        log_audit($conn, 'CANCEL_LAYBY', $lb['layby_no'], "Cancelled Lay-by #$layby_id (refunded $refund_amount)");
        json_response(true, 'Lay-by booking cancelled.');
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'delete_layby') {
    if (!can_delete_records()) {
        json_response(false, 'You do not have permission to delete Lay-by bookings.');
    }
    $layby_id = (int)($data['layby_id'] ?? 0);
    if ($layby_id <= 0) json_response(false, 'Invalid Lay-by ID.');

    $conn->begin_transaction();
    try {
        $lb = $conn->query("SELECT * FROM laybys WHERE id = $layby_id FOR UPDATE")->fetch_assoc();
        if (!$lb) throw new Exception('Lay-by not found.');
        if ($lb['status'] === 'completed') {
            throw new Exception('Cannot delete a completed Lay-by directly. Delete the linked Sale Invoice first.');
        }

        // Reverse all layby_payments from financial_accounts
        $pays = $conn->query("SELECT account_id, amount FROM layby_payments WHERE layby_id = $layby_id");
        while ($pr = $pays->fetch_assoc()) {
            $aid = (int)$pr['account_id'];
            $amt = (float)$pr['amount'];
            if ($aid > 0 && $amt > 0) {
                $conn->query("UPDATE financial_accounts SET balance = balance - $amt WHERE id = $aid");
            }
        }
        $conn->query("DELETE FROM laybys WHERE id = $layby_id");
        $conn->commit();
        log_audit($conn, 'DELETE_LAYBY', $lb['layby_no'], "Deleted Lay-by #$layby_id");
        json_response(true, 'Lay-by booking deleted and deposits reversed.');
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

json_response(false, 'Invalid action');
