<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

check_auth();

$action = clean_input($_POST['action'] ?? ($_GET['action'] ?? ''));

if ($action === 'quick_add') {
    $name = clean_input($_POST['name'] ?? '');
    $name_ur = clean_input($_POST['name_ur'] ?? '');
    $phone = clean_input($_POST['phone'] ?? '');
    $address = clean_input($_POST['address'] ?? '');
    $customer_type = clean_input($_POST['customer_type'] ?? 'retail');
    $credit_limit = (float)($_POST['credit_limit'] ?? 0);

    if (empty($name)) {
        json_response(false, 'Customer name is required.');
    }
    if (!in_array($customer_type, ['retail', 'wholesale', 'contractor'])) {
        $customer_type = 'retail';
    }

    $stmt = $conn->prepare("INSERT INTO customers (name, name_ur, phone, address, customer_type, credit_limit, opening_balance, current_balance, status)
                            VALUES (?, ?, ?, ?, ?, ?, 0, 0, 'active')");
    $stmt->bind_param("sssssd", $name, $name_ur, $phone, $address, $customer_type, $credit_limit);

    if ($stmt->execute()) {
        $cid = $conn->insert_id;
        log_audit($conn, 'CREATE_CUSTOMER', "CUST-$cid", "Quick added customer: $name ($phone)");
        json_response(true, 'Customer added successfully!', [
            'id' => $cid,
            'name' => $name,
            'phone' => $phone,
            'customer_type' => $customer_type,
            'credit_limit' => $credit_limit,
            'current_balance' => 0
        ]);
    } else {
        json_response(false, 'Database error: ' . $conn->error);
    }
}

json_response(false, 'Invalid action');
