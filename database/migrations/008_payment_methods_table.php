<?php
/**
 * Migration 008: Payment Methods & Linked Financial Account Types
 */
return function($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `payment_methods` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `code` VARCHAR(30) NOT NULL UNIQUE,
        `name` VARCHAR(80) NOT NULL,
        `account_type` ENUM('cash','bank','mobile_wallet','all','none') NOT NULL DEFAULT 'cash',
        `default_account_id` INT DEFAULT NULL,
        `requires_account` TINYINT(1) NOT NULL DEFAULT 1,
        `is_active` TINYINT(1) NOT NULL DEFAULT 1,
        `sort_order` INT NOT NULL DEFAULT 0,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");

    // Seed default payment methods if empty
    $cnt = (int)$conn->query("SELECT COUNT(*) as c FROM payment_methods")->fetch_assoc()['c'];
    if ($cnt === 0) {
        $cash_acc = $conn->query("SELECT id FROM financial_accounts WHERE account_type = 'cash' ORDER BY id ASC LIMIT 1")->fetch_assoc()['id'] ?? 1;
        $bank_acc = $conn->query("SELECT id FROM financial_accounts WHERE account_type = 'bank' ORDER BY id ASC LIMIT 1")->fetch_assoc()['id'] ?? null;
        $mob_acc  = $conn->query("SELECT id FROM financial_accounts WHERE account_type = 'mobile_wallet' ORDER BY id ASC LIMIT 1")->fetch_assoc()['id'] ?? null;

        $defaults = [
            ['cash',      'Cash (نقد)',                'cash',          $cash_acc, 1, 1],
            ['bank',      'Bank Transfer',             'bank',          $bank_acc, 1, 2],
            ['jazzcash',  'JazzCash',                  'mobile_wallet', $mob_acc,  1, 3],
            ['easypaisa', 'Easypaisa',                 'mobile_wallet', $mob_acc,  1, 4],
            ['partial',   'Partial Payment',           'all',           $cash_acc, 1, 5],
            ['credit',    'Credit / Khata (ادھار)',     'none',          null,      0, 6],
        ];

        $stmt = $conn->prepare("INSERT INTO payment_methods (code, name, account_type, default_account_id, requires_account, sort_order) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($defaults as $d) {
            $stmt->bind_param("sssiii", $d[0], $d[1], $d[2], $d[3], $d[4], $d[5]);
            $stmt->execute();
        }
    }
};
