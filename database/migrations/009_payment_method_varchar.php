<?php
/**
 * Migration 009: Convert payment_method columns to VARCHAR(30) to support custom payment methods
 */
return function($conn) {
    $conn->query("ALTER TABLE `sale_payments` MODIFY COLUMN `payment_method` VARCHAR(30) DEFAULT 'cash'");
    $conn->query("ALTER TABLE `purchase_payments` MODIFY COLUMN `payment_method` VARCHAR(30) DEFAULT 'cash'");
    $conn->query("ALTER TABLE `layby_payments` MODIFY COLUMN `payment_method` VARCHAR(30) DEFAULT 'cash'");
};
