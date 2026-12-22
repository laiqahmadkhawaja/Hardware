<?php
/**
 * Migration 001: Editable Currency, App Name, Timezone & Localization Settings
 */
return function($conn) {
    if (!migration_column_exists($conn, 'businesses', 'country')) {
        $conn->query("ALTER TABLE `businesses` ADD COLUMN `country` VARCHAR(100) DEFAULT 'Pakistan' AFTER `address`");
    }

    $defaults = [
        'currency_code'   => 'PKR',
        'currency_symbol' => 'PKR',
        'app_name'        => 'Pak Hardware ERP',
        'app_name_ur'     => 'پاک ہارڈویئر ای آر پی',
        'timezone'        => 'Asia/Karachi',
        'qty_step'        => '0.5',
    ];

    $stmt = $conn->prepare("INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?)");
    foreach ($defaults as $k => $v) {
        $stmt->bind_param("ss", $k, $v);
        $stmt->execute();
    }
};
