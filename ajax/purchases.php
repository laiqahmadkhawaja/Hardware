<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

check_auth();
require_permission('purchases');

$raw_input = file_get_contents('php://input');
$json_data = json_decode($raw_input, true);
$data = $json_data ?: $_POST;
$action = clean_input($_POST['action'] ?? ($json_data['action'] ?? ($_GET['action'] ?? '')));

function validate_purchase_items($conn, $items) {
    $subtotal = 0.00;
    $validated = [];
    foreach ($items as $it) {
        $pid = (int)($it['product_id'] ?? 0);
        $qty = (float)($it['qty'] ?? 0);
        $cost = (float)($it['cost'] ?? 0);
        $unit_id = (int)($it['unit_id'] ?? 0);
        $conv = (float)($it['conversion_factor'] ?? 1);
        if ($conv <= 0) $conv = 1;

        if ($pid <= 0 || $qty <= 0) continue;

        $p_res = $conn->query("SELECT id, base_unit_id FROM products WHERE id = $pid LIMIT 1");
        $p_row = $p_res ? $p_res->fetch_assoc() : null;
        if (!$p_row) throw new Exception("Product ID #$pid not found.");

        if ($unit_id <= 0) {
            $unit_id = (int)$p_row['base_unit_id'];
            $conv = 1;
        }
        $base_qty = $qty * $conv;
        $line_total = $qty * $cost;
        $subtotal += $line_total;

        $validated[] = [
            'product_id' => $pid,
            'unit_id' => $unit_id,
            'conversion_factor' => $conv,
            'qty' => $qty,
            'base_qty' => $base_qty,
            'cost' => $cost,
            'base_cost' => $conv > 0 ? ($cost / $conv) : $cost,
            'total' => $line_total
        ];
    }
    if (empty($validated)) {
        throw new Exception("At least one valid purchase item is required.");
    }
    return ['subtotal' => $subtotal, 'items' => $validated];
}

function apply_purchase_items($conn, $purchase_id, $purchase_no, $items, $user_id, $note_label = 'Goods Receipt Purchase') {
    foreach ($items as $v) {
        $stmt_item = $conn->prepare("INSERT INTO purchase_items (purchase_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_cost, total)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt_item->bind_param("iiiddddd", $purchase_id, $v['product_id'], $v['unit_id'], $v['conversion_factor'], $v['qty'], $v['base_qty'], $v['cost'], $v['total']);
        $stmt_item->execute();

        $pid = $v['product_id'];
        $bq = $v['base_qty'];
        $bcost = $v['base_cost'];

        $sb_stmt = $conn->prepare("SELECT quantity, average_cost FROM stock_balances WHERE product_id = ? AND warehouse_id = 1 FOR UPDATE");
        $sb_stmt->bind_param("i", $pid);
        $sb_stmt->execute();
        $sb = $sb_stmt->get_result()->fetch_assoc();

        $old_qty = $sb ? (float)$sb['quantity'] : 0.00;
        $old_cost = $sb ? (float)$sb['average_cost'] : 0.00;
        $new_qty = $old_qty + $bq;
        $new_avg = ($new_qty > 0) ? ((($old_qty * $old_cost) + ($bq * $bcost)) / $new_qty) : $bcost;

        if ($sb) {
            $up_sb = $conn->prepare("UPDATE stock_balances SET quantity = ?, average_cost = ? WHERE product_id = ? AND warehouse_id = 1");
            $up_sb->bind_param("ddi", $new_qty, $new_avg, $pid);
            $up_sb->execute();
        } else {
            $ins_sb = $conn->prepare("INSERT INTO stock_balances (product_id, warehouse_id, quantity, average_cost) VALUES (?, 1, ?, ?)");
            $ins_sb->bind_param("idd", $pid, $new_qty, $new_avg);
            $ins_sb->execute();
        }

        $up_p = $conn->prepare("UPDATE products SET cost_price = ? WHERE id = ?");
        $up_p->bind_param("di", $bcost, $pid);
        $up_p->execute();

        $sm = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id)
                              VALUES (?, 1, 'purchase', ?, ?, 0, ?, ?, ?, ?)");
        $sm->bind_param("isdddsi", $pid, $purchase_no, $bq, $new_qty, $bcost, $note_label, $user_id);
        $sm->execute();
    }
}

if ($action === 'create_purchase') {
    $supplier_id = (int)($data['supplier_id'] ?? 0);
    $supplier_inv = clean_input($data['supplier_invoice_no'] ?? '');
    $date = clean_input($data['date'] ?? date('Y-m-d'));
    $paid_amount = (float)($data['paid_amount'] ?? 0);
    $account_id = (int)($data['account_id'] ?? 1);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $notes = clean_input($data['notes'] ?? '');
    $items = $data['items'] ?? [];
    $user_id = (int)$_SESSION['user_id'];

    if ($supplier_id <= 0 || empty($items)) {
        json_response(false, 'Supplier and at least one product item are required.');
    }

    $conn->begin_transaction();
    try {
        $val = validate_purchase_items($conn, $items);
        $subtotal = $val['subtotal'];
        $grand_total = $subtotal;
        $due_amount = max(0, $grand_total - $paid_amount);

        $payment_status = 'paid';
        if ($paid_amount <= 0) $payment_status = 'due';
        elseif ($paid_amount < $grand_total) $payment_status = 'partial';

        $purchase_no = generate_reference_no($conn, 'purchases', 'PUR', 'purchase_no');

        $stmt_pur = $conn->prepare("INSERT INTO purchases (purchase_no, supplier_invoice_no, supplier_id, warehouse_id, user_id, date, subtotal, grand_total, paid_amount, due_amount, payment_status, account_id, notes)
                                    VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt_pur->bind_param("ssiisddddsis", $purchase_no, $supplier_inv, $supplier_id, $user_id, $date, $subtotal, $grand_total, $paid_amount, $due_amount, $payment_status, $account_id, $notes);
        $stmt_pur->execute();
        $purchase_id = $conn->insert_id;

        apply_purchase_items($conn, $purchase_id, $purchase_no, $val['items'], $user_id, 'Goods Receipt Purchase');

        $sl1 = $conn->prepare("INSERT INTO supplier_ledger (supplier_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                               VALUES (?, ?, 'purchase', ?, ?, 0, ?, 0)");
        $desc1 = "Purchase Bill (Ref: $supplier_inv)";
        $sl1->bind_param("isssd", $supplier_id, $date, $purchase_no, $desc1, $grand_total);
        $sl1->execute();

        if ($paid_amount > 0) {
            $sl2 = $conn->prepare("INSERT INTO supplier_ledger (supplier_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                                   VALUES (?, ?, 'payment', ?, 'Payment on Purchase Bill', ?, 0, 0)");
            $sl2->bind_param("issd", $supplier_id, $date, $purchase_no, $paid_amount);
            $sl2->execute();

            $pp = $conn->prepare("INSERT INTO purchase_payments (purchase_id, supplier_id, account_id, payment_method, amount, date, reference_no)
                                  VALUES (?, ?, ?, ?, ?, ?, ?)");
            $pp->bind_param("iiisdss", $purchase_id, $supplier_id, $account_id, $payment_method, $paid_amount, $date, $purchase_no);
            $pp->execute();

            $acc = $conn->prepare("UPDATE financial_accounts SET balance = balance - ? WHERE id = ?");
            $acc->bind_param("di", $paid_amount, $account_id);
            $acc->execute();
        }

        recalc_supplier_balance($conn, $supplier_id);
        $conn->commit();
        log_audit($conn, 'CREATE_PURCHASE', $purchase_no, "Created purchase #$purchase_id total $grand_total");

        json_response(true, 'Purchase bill recorded and stock updated!', [
            'purchase_id' => $purchase_id,
            'purchase_no' => $purchase_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'update_purchase') {
    if (!can_edit_records()) {
        json_response(false, 'You do not have permission to edit purchases.');
    }

    $purchase_id = (int)($data['purchase_id'] ?? 0);
    $supplier_id = (int)($data['supplier_id'] ?? 0);
    $supplier_inv = clean_input($data['supplier_invoice_no'] ?? '');
    $date = clean_input($data['date'] ?? date('Y-m-d'));
    $paid_amount = (float)($data['paid_amount'] ?? 0);
    $account_id = (int)($data['account_id'] ?? 1);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $notes = clean_input($data['notes'] ?? '');
    $items = $data['items'] ?? [];
    $user_id = (int)$_SESSION['user_id'];

    if ($purchase_id <= 0 || $supplier_id <= 0 || empty($items)) {
        json_response(false, 'Valid purchase ID, supplier, and items are required.');
    }

    $conn->begin_transaction();
    try {
        $old = $conn->query("SELECT * FROM purchases WHERE id = $purchase_id FOR UPDATE")->fetch_assoc();
        if (!$old) throw new Exception("Purchase #$purchase_id not found.");

        $purchase_no = $old['purchase_no'];
        $old_supplier_id = (int)$old['supplier_id'];

        // Reverse old stock
        $old_items = $conn->query("SELECT * FROM purchase_items WHERE purchase_id = $purchase_id");
        while ($oi = $old_items->fetch_assoc()) {
            $pid = (int)$oi['product_id'];
            $bq = (float)$oi['base_quantity'];
            $conn->query("UPDATE stock_balances SET quantity = quantity - $bq WHERE product_id = $pid AND warehouse_id = 1");
        }

        // Reverse old payments
        $pay_res = $conn->query("SELECT account_id, amount FROM purchase_payments WHERE purchase_id = $purchase_id");
        $rev = false;
        if ($pay_res && $pay_res->num_rows > 0) {
            while ($pr = $pay_res->fetch_assoc()) {
                $aid = (int)$pr['account_id'];
                $amt = (float)$pr['amount'];
                if ($aid > 0 && $amt > 0) $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $aid");
            }
            $rev = true;
        }
        if (!$rev && (float)$old['paid_amount'] > 0 && (int)($old['account_id'] ?? 0) > 0) {
            $aid = (int)$old['account_id'];
            $amt = (float)$old['paid_amount'];
            $conn->query("UPDATE financial_accounts SET balance = balance + $amt WHERE id = $aid");
        }

        $conn->query("DELETE FROM purchase_payments WHERE purchase_id = $purchase_id");
        $conn->query("DELETE FROM purchase_items WHERE purchase_id = $purchase_id");
        $ref_esc = $conn->real_escape_string($purchase_no);
        $conn->query("DELETE FROM supplier_ledger WHERE supplier_id = $old_supplier_id AND reference_no = '$ref_esc'");
        recalc_supplier_balance($conn, $old_supplier_id);

        // Apply new purchase
        $val = validate_purchase_items($conn, $items);
        $subtotal = $val['subtotal'];
        $grand_total = $subtotal;
        $due_amount = max(0, $grand_total - $paid_amount);

        $payment_status = 'paid';
        if ($paid_amount <= 0) $payment_status = 'due';
        elseif ($paid_amount < $grand_total) $payment_status = 'partial';

        $up = $conn->prepare("UPDATE purchases SET supplier_invoice_no=?, supplier_id=?, date=?, subtotal=?, grand_total=?, paid_amount=?, due_amount=?, payment_status=?, account_id=?, notes=? WHERE id=?");
        $up->bind_param("sisddddsisi", $supplier_inv, $supplier_id, $date, $subtotal, $grand_total, $paid_amount, $due_amount, $payment_status, $account_id, $notes, $purchase_id);
        $up->execute();

        apply_purchase_items($conn, $purchase_id, $purchase_no, $val['items'], $user_id, 'Edited Purchase Bill');

        $sl1 = $conn->prepare("INSERT INTO supplier_ledger (supplier_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                               VALUES (?, ?, 'purchase', ?, ?, 0, ?, 0)");
        $desc1 = "Purchase Bill (Edited, Ref: $supplier_inv)";
        $sl1->bind_param("isssd", $supplier_id, $date, $purchase_no, $desc1, $grand_total);
        $sl1->execute();

        if ($paid_amount > 0) {
            $sl2 = $conn->prepare("INSERT INTO supplier_ledger (supplier_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                                   VALUES (?, ?, 'payment', ?, 'Payment on Purchase Bill (Edited)', ?, 0, 0)");
            $sl2->bind_param("issd", $supplier_id, $date, $purchase_no, $paid_amount);
            $sl2->execute();

            $pp = $conn->prepare("INSERT INTO purchase_payments (purchase_id, supplier_id, account_id, payment_method, amount, date, reference_no)
                                  VALUES (?, ?, ?, ?, ?, ?, ?)");
            $pp->bind_param("iiisdss", $purchase_id, $supplier_id, $account_id, $payment_method, $paid_amount, $date, $purchase_no);
            $pp->execute();

            $acc = $conn->prepare("UPDATE financial_accounts SET balance = balance - ? WHERE id = ?");
            $acc->bind_param("di", $paid_amount, $account_id);
            $acc->execute();
        }

        recalc_supplier_balance($conn, $supplier_id);
        $conn->commit();
        log_audit($conn, 'UPDATE_PURCHASE', $purchase_no, "Edited purchase #$purchase_id total $grand_total");

        json_response(true, 'Purchase bill updated successfully!', [
            'purchase_id' => $purchase_id,
            'purchase_no' => $purchase_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

json_response(false, 'Invalid action');
