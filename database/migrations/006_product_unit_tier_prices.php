<?php
/**
 * Migration 006: Tier Prices (Wholesale & Contractor) on product_units
 */
return function($conn) {
    if (!migration_column_exists($conn, 'product_units', 'wholesale_price')) {
        $conn->query("ALTER TABLE `product_units` ADD COLUMN `wholesale_price` DECIMAL(14,2) DEFAULT NULL AFTER `unit_price`");
    }
    if (!migration_column_exists($conn, 'product_units', 'contractor_price')) {
        $conn->query("ALTER TABLE `product_units` ADD COLUMN `contractor_price` DECIMAL(14,2) DEFAULT NULL AFTER `wholesale_price`");
    }
};
