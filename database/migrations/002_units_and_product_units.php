<?php
/**
 * Migration 002: Multi-Unit Conversions (product_units) & Custom Units Support
 */
return function($conn) {
    if (!migration_column_exists($conn, 'units', 'step_value')) {
        $conn->query("ALTER TABLE `units` ADD COLUMN `step_value` DECIMAL(10,4) NOT NULL DEFAULT 0.5000 AFTER `allow_decimal`");
    }

    $conn->query("CREATE TABLE IF NOT EXISTS `product_units` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `product_id` INT NOT NULL,
        `unit_id` INT NOT NULL,
        `conversion_factor` DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
        `unit_price` DECIMAL(14,2) DEFAULT NULL,
        `is_default` TINYINT(1) DEFAULT 0,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `prod_unit_unique` (`product_id`, `unit_id`),
        FOREIGN KEY (`product_id`) REFERENCES `products`(`id`) ON DELETE CASCADE,
        FOREIGN KEY (`unit_id`) REFERENCES `units`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // Seed common retail/hardware units if not already present
    $extra_units = [
        ['Dozen', 'درجن', 'dz', 1, 0.5000],
        ['Packet', 'پیکٹ', 'pkt', 1, 0.5000],
        ['Centimeter', 'سینٹی میٹر', 'cm', 1, 0.5000],
        ['Inch', 'انچ', 'in', 1, 0.5000],
        ['Roll', 'رول', 'roll', 1, 0.5000],
        ['Pair', 'جوڑا', 'pair', 1, 0.5000],
        ['Sq. Foot', 'مربع فٹ', 'sqft', 1, 0.5000],
        ['Gram', 'گرام', 'g', 1, 0.5000],
        ['Milliliter', 'ملی لیٹر', 'ml', 1, 0.5000],
    ];

    $check = $conn->prepare("SELECT id FROM units WHERE code = ? LIMIT 1");
    $ins = $conn->prepare("INSERT INTO units (name, name_ur, code, allow_decimal, step_value) VALUES (?, ?, ?, ?, ?)");
    foreach ($extra_units as $u) {
        $check->bind_param("s", $u[2]);
        $check->execute();
        if ($check->get_result()->num_rows === 0) {
            $ins->bind_param("sssid", $u[0], $u[1], $u[2], $u[3], $u[4]);
            $ins->execute();
        }
    }

    // Enable 0.5 step and decimal support on existing units as well
    $conn->query("UPDATE units SET step_value = 0.5000, allow_decimal = 1 WHERE step_value IS NULL OR step_value = 0 OR allow_decimal = 0");
};
