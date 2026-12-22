<?php
/**
 * Migration 007: Lay-by / Layaway Bookings, Items & Installment Payments Tables
 */
return function($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `laybys` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `layby_no` VARCHAR(50) NOT NULL UNIQUE,
        `customer_id` INT NOT NULL,
        `warehouse_id` INT NOT NULL DEFAULT 1,
        `user_id` INT NOT NULL,
        `start_date` DATE NOT NULL,
        `due_date` DATE DEFAULT NULL,
        `installment_plan` ENUM('weekly','biweekly','monthly','custom') DEFAULT 'monthly',
        `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `grand_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `paid_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `balance_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `status` ENUM('active','paid','completed','cancelled') NOT NULL DEFAULT 'active',
        `sale_id` INT DEFAULT NULL,
        `notes` TEXT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_layby_customer` (`customer_id`),
        INDEX `idx_layby_status` (`status`)
    ) ENGINE=InnoDB");

    $conn->query("CREATE TABLE IF NOT EXISTS `layby_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `layby_id` INT NOT NULL,
        `product_id` INT NOT NULL,
        `unit_id` INT NOT NULL,
        `conversion_factor` DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
        `quantity` DECIMAL(12,4) NOT NULL,
        `base_quantity` DECIMAL(12,4) NOT NULL,
        `unit_price` DECIMAL(14,2) NOT NULL,
        `total` DECIMAL(14,2) NOT NULL,
        FOREIGN KEY (`layby_id`) REFERENCES `laybys`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    $conn->query("CREATE TABLE IF NOT EXISTS `layby_payments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `layby_id` INT NOT NULL,
        `payment_no` VARCHAR(50) NOT NULL UNIQUE,
        `account_id` INT NOT NULL,
        `payment_method` ENUM('cash','bank','jazzcash','easypaisa','other') DEFAULT 'cash',
        `amount` DECIMAL(14,2) NOT NULL,
        `date` DATE NOT NULL,
        `notes` VARCHAR(255) DEFAULT NULL,
        `user_id` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (`layby_id`) REFERENCES `laybys`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Grant laybys permission to manager & cashier roles by default
    $res = $conn->query("SELECT id, permissions FROM roles WHERE name IN ('manager', 'cashier')");
    if ($res) {
        $up = $conn->prepare("UPDATE roles SET permissions = ? WHERE id = ?");
        while ($row = $res->fetch_assoc()) {
            $perms = array_filter(array_map('trim', explode(',', (string)$row['permissions'])));
            if (!in_array('laybys', $perms)) {
                $perms[] = 'laybys';
                $new_perms = implode(',', $perms);
                $up->bind_param("si", $new_perms, $row['id']);
                $up->execute();
            }
        }
    }
};
