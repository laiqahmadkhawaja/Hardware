<?php
/**
 * Migration 005: Loose Sales Returns (nullable sale_id) & Intelligent Unit-Based Steps
 */
return function($conn) {
    // Allow sale_id to be NULL for loose / without-bill sales returns
    $conn->query("ALTER TABLE `sale_returns` MODIFY COLUMN `sale_id` INT DEFAULT NULL");

    // Whole-item units: step = 1, allow_decimal = 0
    $conn->query("UPDATE `units` SET `allow_decimal` = 0, `step_value` = 1.0000 WHERE `code` IN ('pc','bag','box','ctn','bdl','pair')");

    // Half-step units (dozen, packet, roll, foot): step = 0.5, allow_decimal = 1
    $conn->query("UPDATE `units` SET `allow_decimal` = 1, `step_value` = 0.5000 WHERE `code` IN ('dz','pkt','roll','ft')");

    // Fine-decimal units (kg, ton, meter, cm, liter, ml, gram, sqft, inch): step = 0.1, allow_decimal = 1
    $conn->query("UPDATE `units` SET `allow_decimal` = 1, `step_value` = 0.1000 WHERE `code` IN ('kg','ton','m','cm','in','ltr','ml','g','sqft')");
};
