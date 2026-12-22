<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

check_auth();
require_permission('sales');

$raw_input = file_get_contents('php://input');
$json_data = json_decode($raw_input, true);
$data = $json_data ?: $_POST;

$action = clean_input($_POST['action'] ?? ($json_data['action'] ?? ($_GET['action'] ?? '')));

/**
 * Validate and lock sale items, checking stock availability in base units.
 */
function validate_sale_items($conn, $items) {
    $subtotal = 0.00;
    $validated = [];

    foreach ($items as $item) {
        $pid = (int)($item['product_id'] ?? 0);
        $qty = (float)($item['qty'] ?? 0);
        $price = (float)($item['price'] ?? 0);
        $unit_id = (int)($item['unit_id'] ?? 0);
        $conv = (float)($item['conversion_factor'] ?? 1);
        if ($conv <= 0) $conv = 1;

        if ($pid <= 0 || $qty <= 0) continue;

        $p_stmt = $conn->prepare("SELECT p.id, p.name, p.cost_price, p.base_unit_id, IFNULL(sb.quantity, 0) as current_stock 
                                  FROM products p 
                                  LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = 1
                                  WHERE p.id = ? FOR UPDATE");
        $p_stmt->bind_param("i", $pid);
        $p_stmt->execute();
        $p_data = $p_stmt->get_result()->fetch_assoc();

        if (!$p_data) {
            throw new Exception("Product ID #$pid not found.");
        }

        if ($unit_id <= 0) {
            $unit_id = (int)$p_data['base_unit_id'];
            $conv = 1;
        }
        $base_qty = $qty * $conv;

        if ((float)$p_data['current_stock'] < $base_qty) {
            throw new Exception("Insufficient stock for " . $p_data['name'] . ". Available: " . $p_data['current_stock']);
        }

        $line_total = $qty * $price;
        $subtotal += $line_total;

        $validated[] = [
            'product_id' => $pid,
            'unit_id' => $unit_id,
            'conversion_factor' => $conv,
            'qty' => $qty,
            'base_qty' => $base_qty,
            'price' => $price,
            'cost_price' => (float)$p_data['cost_price'],
            'line_total' => $line_total,
            'current_stock' => (float)$p_data['current_stock']
        ];
    }

    if (empty($validated)) {
        throw new Exception("No valid items in sale.");
    }

    return ['subtotal' => $subtotal, 'items' => $validated];
}

/**
 * Validate walk-in customer credit rule.
 */
function check_walkin_rule($conn, $customer_id, $grand_total, $due_amount) {
    $cust_stmt = $conn->prepare("SELECT id, name, name_ur, current_balance, credit_limit FROM customers WHERE id = ? FOR UPDATE");
    $cust_stmt->bind_param("i", $customer_id);
    $cust_stmt->execute();
    $cust = $cust_stmt->get_result()->fetch_assoc();

    if (!$cust) {
        throw new Exception("Customer not found.");
    }

    $cname = strtolower($cust['name']);
    $is_walkin = ($cust['id'] == 1 || strpos($cname, 'walk-in') !== false || strpos($cname, 'walk in') !== false || strpos($cust['name_ur'] ?? '', 'واک ان') !== false);

    if ($is_walkin && $due_amount > 0.001) {
        throw new Exception("Walk-in customer sales cannot be on credit (ادھار). Full payment of " . CURRENCY . " " . number_format($grand_total, 2) . " is required.");
    }

    return $cust;
}

/**
 * Reverse stock, account balance, and ledger entries of an existing sale (used by update_sale and delete_sale).
 */
function reverse_sale_effects($conn, $sale_id, $user_id, $reason = 'Sale Reversal') {
    $s_stmt = $conn->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
    $s_stmt->bind_param("i", $sale_id);
    $s_stmt->execute();
    $old_sale = $s_stmt->get_result()->fetch_assoc();
    if (!$old_sale) {
        throw new Exception("Sale invoice #$sale_id not found.");
    }

    $invoice_no = $old_sale['invoice_no'];
    $old_customer_id = (int)$old_sale['customer_id'];

    // 1. Restore stock for old items
    $items_res = $conn->query("SELECT * FROM sale_items WHERE sale_id = $sale_id");
    while ($it = $items_res->fetch_assoc()) {
        $pid = (int)$it['product_id'];
        $restore_qty = (float)$it['base_quantity'];
        $conn->query("UPDATE stock_balances SET quantity = quantity + $restore_qty WHERE product_id = $pid AND warehouse_id = 1");
        $bal_row = $conn->query("SELECT quantity FROM stock_balances WHERE product_id = $pid AND warehouse_id = 1")->fetch_assoc();
        $bal_after = (float)($bal_row['quantity'] ?? 0);

        $sm = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id)
                              VALUES (?, 1, 'adjustment', ?, ?, 0, ?, ?, ?, ?)");
        $sm->bind_param("isdddsi", $pid, $invoice_no, $restore_qty, $bal_after, $it['cost_price'], $reason, $user_id);
        $sm->execute();
    }

    // 2. Reverse financial account payments linked to this sale
    $pay_res = $conn->query("SELECT account_id, amount FROM sale_payments WHERE sale_id = $sale_id");
    $reversed_from_payments = false;
    if ($pay_res && $pay_res->num_rows > 0) {
        while ($pr = $pay_res->fetch_assoc()) {
            $acc_id = (int)$pr['account_id'];
            $amt = (float)$pr['amount'];
            if ($acc_id > 0 && $amt > 0) {
                $conn->query("UPDATE financial_accounts SET balance = balance - $amt WHERE id = $acc_id");
            }
        }
        $reversed_from_payments = true;
    }
    if (!$reversed_from_payments && (float)$old_sale['paid_amount'] > 0 && (int)($old_sale['account_id'] ?? 0) > 0) {
        $acc_id = (int)$old_sale['account_id'];
        $amt = (float)$old_sale['paid_amount'];
        $conn->query("UPDATE financial_accounts SET balance = balance - $amt WHERE id = $acc_id");
    }

    // 3. Remove old sale_payments and customer_ledger entries for this invoice & recalculate customer balance
    $conn->query("DELETE FROM sale_payments WHERE sale_id = $sale_id");
    $ref_esc = $conn->real_escape_string($invoice_no);
    $conn->query("DELETE FROM customer_ledger WHERE customer_id = $old_customer_id AND reference_no = '$ref_esc'");
    recalc_customer_balance($conn, $old_customer_id);

    return $old_sale;
}

if ($action === 'create_sale') {
    $customer_id = (int)($data['customer_id'] ?? 1);
    $items = $data['items'] ?? [];
    $discount_amount = (float)($data['discount_amount'] ?? 0);
    $paid_amount = (float)($data['paid_amount'] ?? 0);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $account_id = (int)($data['account_id'] ?? 1);
    $notes = clean_input($data['notes'] ?? '');

    if (empty($items)) {
        json_response(false, 'Cart is empty. Please add items to checkout.');
    }

    $conn->begin_transaction();
    try {
        $val = validate_sale_items($conn, $items);
        $subtotal = $val['subtotal'];
        $validated_items = $val['items'];

        $grand_total = max(0, $subtotal - $discount_amount);
        $due_amount = max(0, $grand_total - $paid_amount);

        $cust = check_walkin_rule($conn, $customer_id, $grand_total, $due_amount);

        $payment_status = 'paid';
        if ($paid_amount <= 0 && $grand_total > 0) {
            $payment_status = 'due';
        } elseif ($paid_amount < $grand_total) {
            $payment_status = 'partial';
        }

        $invoice_no = generate_reference_no($conn, 'sales', 'INV', 'invoice_no');
        $user_id = (int)$_SESSION['user_id'];
        $today = date('Y-m-d');
        $now_time = date('H:i:s');

        $sale_stmt = $conn->prepare("INSERT INTO sales (invoice_no, customer_id, warehouse_id, user_id, date, time, subtotal, discount_amount, grand_total, paid_amount, due_amount, payment_status, payment_method, account_id, notes) 
                                    VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $sale_stmt->bind_param("siissdddddssis", $invoice_no, $customer_id, $user_id, $today, $now_time, $subtotal, $discount_amount, $grand_total, $paid_amount, $due_amount, $payment_status, $payment_method, $account_id, $notes);
        $sale_stmt->execute();
        $sale_id = $conn->insert_id;

        foreach ($validated_items as $v) {
            $item_stmt = $conn->prepare("INSERT INTO sale_items (sale_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, cost_price, total) 
                                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $item_stmt->bind_param("iiidddddd", $sale_id, $v['product_id'], $v['unit_id'], $v['conversion_factor'], $v['qty'], $v['base_qty'], $v['price'], $v['cost_price'], $v['line_total']);
            $item_stmt->execute();

            $new_stock = $v['current_stock'] - $v['base_qty'];
            $stock_stmt = $conn->prepare("UPDATE stock_balances SET quantity = ? WHERE product_id = ? AND warehouse_id = 1");
            $stock_stmt->bind_param("di", $new_stock, $v['product_id']);
            $stock_stmt->execute();

            $sm_stmt = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id) 
                                       VALUES (?, 1, 'sale', ?, 0, ?, ?, ?, 'POS Sale Invoice', ?)");
            $sm_stmt->bind_param("isdddi", $v['product_id'], $invoice_no, $v['base_qty'], $new_stock, $v['cost_price'], $user_id);
            $sm_stmt->execute();
        }

        $running = (float)$cust['current_balance'];
        $running += $grand_total;
        $ld_stmt = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance) 
                                   VALUES (?, ?, 'sale', ?, 'Sales Invoice', ?, 0, ?)");
        $ld_stmt->bind_param("issdd", $customer_id, $today, $invoice_no, $grand_total, $running);
        $ld_stmt->execute();

        if ($paid_amount > 0) {
            $running -= $paid_amount;
            $lc_stmt = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance) 
                                       VALUES (?, ?, 'payment', ?, 'Receipt Against Invoice', 0, ?, ?)");
            $lc_stmt->bind_param("issdd", $customer_id, $today, $invoice_no, $paid_amount, $running);
            $lc_stmt->execute();

            $pay_stmt = $conn->prepare("INSERT INTO sale_payments (sale_id, customer_id, account_id, payment_method, amount, date, reference_no) 
                                        VALUES (?, ?, ?, ?, ?, ?, ?)");
            $pay_stmt->bind_param("iiisdss", $sale_id, $customer_id, $account_id, $payment_method, $paid_amount, $today, $invoice_no);
            $pay_stmt->execute();

            $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance + ? WHERE id = ?");
            $acc_up->bind_param("di", $paid_amount, $account_id);
            $acc_up->execute();
        }

        $c_up = $conn->prepare("UPDATE customers SET current_balance = ? WHERE id = ?");
        $c_up->bind_param("di", $running, $customer_id);
        $c_up->execute();

        $conn->commit();
        log_audit($conn, 'CREATE_SALE', $invoice_no, "Sale invoice generated: Grand Total $grand_total, Paid $paid_amount");

        json_response(true, 'Sale invoice created successfully!', [
            'invoice_id' => $sale_id,
            'invoice_no' => $invoice_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'update_sale') {
    if (!can_edit_records()) {
        json_response(false, 'You do not have permission to edit sales invoices.');
    }

    $sale_id = (int)($data['sale_id'] ?? 0);
    $customer_id = (int)($data['customer_id'] ?? 1);
    $items = $data['items'] ?? [];
    $discount_amount = (float)($data['discount_amount'] ?? 0);
    $paid_amount = (float)($data['paid_amount'] ?? 0);
    $payment_method = clean_input($data['payment_method'] ?? 'cash');
    $account_id = (int)($data['account_id'] ?? 1);
    $notes = clean_input($data['notes'] ?? '');
    $user_id = (int)$_SESSION['user_id'];

    if ($sale_id <= 0 || empty($items)) {
        json_response(false, 'Valid sale ID and items are required.');
    }

    $conn->begin_transaction();
    try {
        $old_sale = reverse_sale_effects($conn, $sale_id, $user_id, 'Invoice Edited - Stock Reversed');
        $invoice_no = $old_sale['invoice_no'];
        $sale_date = $old_sale['date'];

        $val = validate_sale_items($conn, $items);
        $subtotal = $val['subtotal'];
        $validated_items = $val['items'];

        $grand_total = max(0, $subtotal - $discount_amount);
        $due_amount = max(0, $grand_total - $paid_amount);

        check_walkin_rule($conn, $customer_id, $grand_total, $due_amount);

        $payment_status = 'paid';
        if ($paid_amount <= 0 && $grand_total > 0) {
            $payment_status = 'due';
        } elseif ($paid_amount < $grand_total) {
            $payment_status = 'partial';
        }

        // Replace sale_items
        $conn->query("DELETE FROM sale_items WHERE sale_id = $sale_id");

        $up_stmt = $conn->prepare("UPDATE sales SET customer_id=?, subtotal=?, discount_amount=?, grand_total=?, paid_amount=?, due_amount=?, payment_status=?, payment_method=?, account_id=?, notes=? WHERE id=?");
        $up_stmt->bind_param("idddddssisi", $customer_id, $subtotal, $discount_amount, $grand_total, $paid_amount, $due_amount, $payment_status, $payment_method, $account_id, $notes, $sale_id);
        $up_stmt->execute();

        foreach ($validated_items as $v) {
            $item_stmt = $conn->prepare("INSERT INTO sale_items (sale_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, cost_price, total) 
                                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $item_stmt->bind_param("iiidddddd", $sale_id, $v['product_id'], $v['unit_id'], $v['conversion_factor'], $v['qty'], $v['base_qty'], $v['price'], $v['cost_price'], $v['line_total']);
            $item_stmt->execute();

            $new_stock = $v['current_stock'] - $v['base_qty'];
            $stock_stmt = $conn->prepare("UPDATE stock_balances SET quantity = ? WHERE product_id = ? AND warehouse_id = 1");
            $stock_stmt->bind_param("di", $new_stock, $v['product_id']);
            $stock_stmt->execute();

            $sm_stmt = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id) 
                                       VALUES (?, 1, 'sale', ?, 0, ?, ?, ?, 'Edited Sale Invoice', ?)");
            $sm_stmt->bind_param("isdddi", $v['product_id'], $invoice_no, $v['base_qty'], $new_stock, $v['cost_price'], $user_id);
            $sm_stmt->execute();
        }

        $ld_stmt = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance) 
                                   VALUES (?, ?, 'sale', ?, 'Sales Invoice (Edited)', ?, 0, 0)");
        $ld_stmt->bind_param("issd", $customer_id, $sale_date, $invoice_no, $grand_total);
        $ld_stmt->execute();

        if ($paid_amount > 0) {
            $lc_stmt = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance) 
                                       VALUES (?, ?, 'payment', ?, 'Receipt Against Invoice (Edited)', 0, ?, 0)");
            $lc_stmt->bind_param("issd", $customer_id, $sale_date, $invoice_no, $paid_amount);
            $lc_stmt->execute();

            $pay_stmt = $conn->prepare("INSERT INTO sale_payments (sale_id, customer_id, account_id, payment_method, amount, date, reference_no) 
                                        VALUES (?, ?, ?, ?, ?, ?, ?)");
            $pay_stmt->bind_param("iiisdss", $sale_id, $customer_id, $account_id, $payment_method, $paid_amount, $sale_date, $invoice_no);
            $pay_stmt->execute();

            $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance + ? WHERE id = ?");
            $acc_up->bind_param("di", $paid_amount, $account_id);
            $acc_up->execute();
        }

        recalc_customer_balance($conn, $customer_id);

        $conn->commit();
        log_audit($conn, 'UPDATE_SALE', $invoice_no, "Edited sale invoice #$sale_id: Grand Total $grand_total, Paid $paid_amount");

        json_response(true, 'Sale invoice updated successfully!', [
            'invoice_id' => $sale_id,
            'invoice_no' => $invoice_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'delete_sale') {
    if (!can_delete_records()) {
        json_response(false, 'You do not have permission to delete sales invoices.');
    }

    $sale_id = (int)($data['sale_id'] ?? ($_GET['id'] ?? 0));
    $user_id = (int)$_SESSION['user_id'];
    if ($sale_id <= 0) {
        json_response(false, 'Invalid sale ID.');
    }

    $conn->begin_transaction();
    try {
        $old_sale = reverse_sale_effects($conn, $sale_id, $user_id, 'Invoice Deleted - Stock Restored');
        $conn->query("DELETE FROM sales WHERE id = $sale_id");
        $conn->commit();

        log_audit($conn, 'DELETE_SALE', $old_sale['invoice_no'], "Deleted sale invoice #$sale_id");
        json_response(true, 'Sale invoice deleted and stock/ledger reversed successfully.');
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'create_return') {
    $sale_id = (int)($data['sale_id'] ?? 0);
    $items = $data['items'] ?? [];
    $refund_amount = (float)($data['refund_amount'] ?? 0);
    $refund_method = clean_input($data['refund_method'] ?? 'credit_adjustment');
    $account_id = (int)($data['account_id'] ?? 1);
    $notes = clean_input($data['notes'] ?? '');
    $user_id = (int)$_SESSION['user_id'];
    $today = date('Y-m-d');

    if ($sale_id <= 0 || empty($items)) {
        json_response(false, 'Select at least one item to return.');
    }

    $conn->begin_transaction();
    try {
        $s_stmt = $conn->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
        $s_stmt->bind_param("i", $sale_id);
        $s_stmt->execute();
        $sale = $s_stmt->get_result()->fetch_assoc();
        if (!$sale) {
            throw new Exception("Original sale invoice not found.");
        }

        $return_no = generate_reference_no($conn, 'sale_returns', 'SRT', 'return_no');
        $subtotal = 0.00;
        $validated_returns = [];

        foreach ($items as $it) {
            $sale_item_id = (int)($it['sale_item_id'] ?? 0);
            $ret_qty = (float)($it['qty'] ?? 0);
            if ($sale_item_id <= 0 || $ret_qty <= 0) continue;

            $si_stmt = $conn->prepare("SELECT * FROM sale_items WHERE id = ? AND sale_id = ? LIMIT 1");
            $si_stmt->bind_param("ii", $sale_item_id, $sale_id);
            $si_stmt->execute();
            $si = $si_stmt->get_result()->fetch_assoc();
            if (!$si) {
                throw new Exception("Sale item #$sale_item_id not found.");
            }

            // Check already returned qty
            $prev_res = $conn->query("SELECT IFNULL(SUM(quantity), 0) as returned_qty FROM sale_return_items WHERE sale_item_id = $sale_item_id");
            $already_ret = (float)($prev_res ? $prev_res->fetch_assoc()['returned_qty'] : 0);
            $max_returnable = (float)$si['quantity'] - $already_ret;

            if ($ret_qty > ($max_returnable + 0.0001)) {
                throw new Exception("Return quantity ($ret_qty) exceeds remaining returnable quantity ($max_returnable).");
            }

            $conv = (float)($si['conversion_factor'] ?: 1);
            $base_qty = $ret_qty * $conv;
            $unit_price = (float)$si['unit_price'];
            $line_total = $ret_qty * $unit_price;
            $subtotal += $line_total;

            $validated_returns[] = [
                'sale_item_id' => $sale_item_id,
                'product_id' => (int)$si['product_id'],
                'unit_id' => (int)$si['unit_id'],
                'conversion_factor' => $conv,
                'quantity' => $ret_qty,
                'base_quantity' => $base_qty,
                'unit_price' => $unit_price,
                'cost_price' => (float)$si['cost_price'],
                'total' => $line_total
            ];
        }

        if (empty($validated_returns)) {
            throw new Exception("No valid return quantities entered.");
        }

        $grand_total = $subtotal;
        if ($refund_method === 'credit_adjustment') {
            $refund_amount = 0;
            $acc_id_db = null;
        } else {
            $acc_id_db = $account_id;
        }

        $sr_stmt = $conn->prepare("INSERT INTO sale_returns (return_no, sale_id, customer_id, warehouse_id, user_id, date, subtotal, grand_total, refund_amount, refund_method, account_id, notes)
                                   VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)");
        $sr_stmt->bind_param("siiisdddsis", $return_no, $sale_id, $sale['customer_id'], $user_id, $today, $subtotal, $grand_total, $refund_amount, $refund_method, $acc_id_db, $notes);
        $sr_stmt->execute();
        $return_id = $conn->insert_id;

        foreach ($validated_returns as $vr) {
            $sri = $conn->prepare("INSERT INTO sale_return_items (sale_return_id, sale_item_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, total)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $sri->bind_param("iiiiddddd", $return_id, $vr['sale_item_id'], $vr['product_id'], $vr['unit_id'], $vr['conversion_factor'], $vr['quantity'], $vr['base_quantity'], $vr['unit_price'], $vr['total']);
            $sri->execute();

            // Restore stock
            $pid = $vr['product_id'];
            $bq = $vr['base_quantity'];
            $conn->query("UPDATE stock_balances SET quantity = quantity + $bq WHERE product_id = $pid AND warehouse_id = 1");
            $bal_row = $conn->query("SELECT quantity FROM stock_balances WHERE product_id = $pid AND warehouse_id = 1")->fetch_assoc();
            $bal_after = (float)($bal_row['quantity'] ?? 0);

            $sm = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id)
                                  VALUES (?, 1, 'sale_return', ?, ?, 0, ?, ?, ?, ?)");
            $ret_note = "Sales Return against {$sale['invoice_no']}";
            $sm->bind_param("isdddsi", $pid, $return_no, $bq, $bal_after, $vr['cost_price'], $ret_note, $user_id);
            $sm->execute();
        }

        // Credit customer ledger for returned goods
        $cust_id = (int)$sale['customer_id'];
        $cl = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                              VALUES (?, ?, 'sale_return', ?, ?, 0, ?, 0)");
        $desc = "Sales Return ($return_no) for Inv #{$sale['invoice_no']}";
        $cl->bind_param("isssd", $cust_id, $today, $return_no, $desc, $grand_total);
        $cl->execute();

        // If cash/bank refund was actually paid out to customer, debit customer ledger & deduct account
        if ($refund_amount > 0 && $acc_id_db) {
            $cl2 = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                                   VALUES (?, ?, 'payment', ?, ?, ?, 0, 0)");
            $desc2 = "Cash Refund Paid ($return_no)";
            $cl2->bind_param("isssd", $cust_id, $today, $return_no, $desc2, $refund_amount);
            $cl2->execute();

            $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance - ? WHERE id = ?");
            $acc_up->bind_param("di", $refund_amount, $acc_id_db);
            $acc_up->execute();
        }

        recalc_customer_balance($conn, $cust_id);

        $conn->commit();
        log_audit($conn, 'SALE_RETURN', $return_no, "Created sales return against {$sale['invoice_no']} total $grand_total");
        json_response(true, 'Sales return processed and stock restored successfully!', [
            'return_id' => $return_id,
            'return_no' => $return_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'create_loose_return') {
    $customer_id = (int)($data['customer_id'] ?? 1);
    $items = $data['items'] ?? [];
    $refund_amount = (float)($data['refund_amount'] ?? 0);
    $refund_method = clean_input($data['refund_method'] ?? 'credit_adjustment');
    $account_id = (int)($data['account_id'] ?? 1);
    $notes = clean_input($data['notes'] ?? '');
    $user_id = (int)$_SESSION['user_id'];
    $today = date('Y-m-d');

    if ($customer_id <= 0 || empty($items)) {
        json_response(false, 'Customer and at least one return item are required.');
    }

    $conn->begin_transaction();
    try {
        $return_no = generate_reference_no($conn, 'sale_returns', 'SRT', 'return_no');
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

            $p_row = $conn->query("SELECT id, base_unit_id, cost_price FROM products WHERE id = $pid LIMIT 1")->fetch_assoc();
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
                'quantity' => $qty,
                'base_quantity' => $base_qty,
                'unit_price' => $price,
                'cost_price' => (float)$p_row['cost_price'],
                'total' => $line_total
            ];
        }

        if (empty($validated)) {
            throw new Exception("No valid return items.");
        }

        $grand_total = $subtotal;
        if ($refund_method === 'credit_adjustment') {
            $refund_amount = 0;
            $acc_id_db = null;
        } else {
            $acc_id_db = $account_id;
        }

        $sr_stmt = $conn->prepare("INSERT INTO sale_returns (return_no, sale_id, customer_id, warehouse_id, user_id, date, subtotal, grand_total, refund_amount, refund_method, account_id, notes)
                                   VALUES (?, NULL, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)");
        $sr_stmt->bind_param("siisdddsis", $return_no, $customer_id, $user_id, $today, $subtotal, $grand_total, $refund_amount, $refund_method, $acc_id_db, $notes);
        $sr_stmt->execute();
        $return_id = $conn->insert_id;

        foreach ($validated as $vr) {
            $sri = $conn->prepare("INSERT INTO sale_return_items (sale_return_id, sale_item_id, product_id, unit_id, conversion_factor, quantity, base_quantity, unit_price, total)
                                   VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?)");
            $sri->bind_param("iiiddddd", $return_id, $vr['product_id'], $vr['unit_id'], $vr['conversion_factor'], $vr['quantity'], $vr['base_quantity'], $vr['unit_price'], $vr['total']);
            $sri->execute();

            $pid = $vr['product_id'];
            $bq = $vr['base_quantity'];
            $conn->query("UPDATE stock_balances SET quantity = quantity + $bq WHERE product_id = $pid AND warehouse_id = 1");
            $bal_row = $conn->query("SELECT quantity FROM stock_balances WHERE product_id = $pid AND warehouse_id = 1")->fetch_assoc();
            $bal_after = (float)($bal_row['quantity'] ?? 0);

            $sm = $conn->prepare("INSERT INTO stock_movements (product_id, warehouse_id, transaction_type, reference_no, qty_in, qty_out, balance_after, unit_cost, notes, user_id)
                                  VALUES (?, 1, 'sale_return', ?, ?, 0, ?, ?, 'Loose Sales Return (No Bill)', ?)");
            $sm->bind_param("isdddi", $pid, $return_no, $bq, $bal_after, $vr['cost_price'], $user_id);
            $sm->execute();
        }

        $cl = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                              VALUES (?, ?, 'sale_return', ?, ?, 0, ?, 0)");
        $desc = "Loose Sales Return ($return_no - No Bill)";
        $cl->bind_param("isssd", $customer_id, $today, $return_no, $desc, $grand_total);
        $cl->execute();

        if ($refund_amount > 0 && $acc_id_db) {
            $cl2 = $conn->prepare("INSERT INTO customer_ledger (customer_id, date, transaction_type, reference_no, description, debit, credit, running_balance)
                                   VALUES (?, ?, 'payment', ?, ?, ?, 0, 0)");
            $desc2 = "Cash Refund Paid ($return_no)";
            $cl2->bind_param("isssd", $customer_id, $today, $return_no, $desc2, $refund_amount);
            $cl2->execute();

            $acc_up = $conn->prepare("UPDATE financial_accounts SET balance = balance - ? WHERE id = ?");
            $acc_up->bind_param("di", $refund_amount, $acc_id_db);
            $acc_up->execute();
        }

        recalc_customer_balance($conn, $customer_id);
        $conn->commit();
        log_audit($conn, 'LOOSE_SALE_RETURN', $return_no, "Created loose sales return total $grand_total");
        json_response(true, 'Loose sales return processed and stock restored!', [
            'return_id' => $return_id,
            'return_no' => $return_no
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        json_response(false, $e->getMessage());
    }
}

if ($action === 'lookup_invoice') {
    $inv = clean_input($_GET['invoice_no'] ?? '');
    if (empty($inv)) json_response(false, 'Invoice number is required.');
    $stmt = $conn->prepare("SELECT id, invoice_no FROM sales WHERE invoice_no = ? LIMIT 1");
    $stmt->bind_param("s", $inv);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row) {
        json_response(true, 'Invoice found', $row);
    }
    json_response(false, "Invoice '$inv' not found.");
}

json_response(false, 'Invalid action');
