<?php
/**
 * Migration 003: Sales Returns & Return Items Tables
 */
return function($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `sale_returns` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `return_no` VARCHAR(50) NOT NULL UNIQUE,
        `sale_id` INT NOT NULL,
        `customer_id` INT NOT NULL,
        `warehouse_id` INT NOT NULL DEFAULT 1,
        `user_id` INT NOT NULL,
        `date` DATE NOT NULL,
        `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `discount_amount` DECIMAL(14,2) DEFAULT 0.00,
        `grand_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `refund_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `refund_method` ENUM('cash','bank','jazzcash','easypaisa','credit_adjustment','other') DEFAULT 'credit_adjustment',
        `account_id` INT DEFAULT NULL,
        `notes` TEXT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sale_returns_sale` (`sale_id`),
        INDEX `idx_sale_returns_customer` (`customer_id`)
    ) ENGINE=InnoDB");

    $conn->query("CREATE TABLE IF NOT EXISTS `sale_return_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `sale_return_id` INT NOT NULL,
        `sale_item_id` INT DEFAULT NULL,
        `product_id` INT NOT NULL,
        `unit_id` INT NOT NULL,
        `conversion_factor` DECIMAL(12,4) DEFAULT 1.0000,
        `quantity` DECIMAL(12,4) NOT NULL,
        `base_quantity` DECIMAL(12,4) NOT NULL,
        `unit_price` DECIMAL(14,2) NOT NULL,
        `total` DECIMAL(14,2) NOT NULL,
        FOREIGN KEY (`sale_return_id`) REFERENCES `sale_returns`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB");
};
