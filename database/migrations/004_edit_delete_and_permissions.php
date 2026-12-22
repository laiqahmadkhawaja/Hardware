<?php
/**
 * Migration 004: Edit/Delete Tracking Columns & Role Permissions
 */
return function($conn) {
    if (!migration_column_exists($conn, 'sales', 'payment_method')) {
        $conn->query("ALTER TABLE `sales` ADD COLUMN `payment_method` VARCHAR(30) DEFAULT 'cash' AFTER `payment_status`");
    }
    if (!migration_column_exists($conn, 'sales', 'account_id')) {
        $conn->query("ALTER TABLE `sales` ADD COLUMN `account_id` INT DEFAULT 1 AFTER `payment_method`");
    }
    if (!migration_column_exists($conn, 'sales', 'updated_at')) {
        $conn->query("ALTER TABLE `sales` ADD COLUMN `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");
    }
    if (!migration_column_exists($conn, 'purchases', 'account_id')) {
        $conn->query("ALTER TABLE `purchases` ADD COLUMN `account_id` INT DEFAULT 1 AFTER `payment_status`");
    }
    if (!migration_column_exists($conn, 'purchases', 'updated_at')) {
        $conn->query("ALTER TABLE `purchases` ADD COLUMN `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");
    }
    if (!migration_column_exists($conn, 'expenses', 'updated_at')) {
        $conn->query("ALTER TABLE `expenses` ADD COLUMN `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");
    }

    // Ensure manager role has units and sales_return permissions by default
    $res = $conn->query("SELECT id, permissions FROM roles WHERE name = 'manager' LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $perms = array_filter(array_map('trim', explode(',', $row['permissions'])));
        foreach (['units', 'sales_return', 'edit_records'] as $p) {
            if (!in_array($p, $perms)) {
                $perms[] = $p;
            }
        }
        $new_perms = implode(',', $perms);
        $stmt = $conn->prepare("UPDATE roles SET permissions = ? WHERE id = ?");
        $stmt->bind_param("si", $new_perms, $row['id']);
        $stmt->execute();
    }
};
