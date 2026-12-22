<?php
/**
 * Migration 010: Direct Financial Account Transactions (Deposits, Withdrawals & Transfers)
 */
return function($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `account_transactions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `account_id` INT NOT NULL,
        `related_account_id` INT DEFAULT NULL,
        `transaction_type` ENUM('deposit','withdrawal','transfer_in','transfer_out') NOT NULL,
        `reference_no` VARCHAR(50) NOT NULL,
        `amount` DECIMAL(14,2) NOT NULL,
        `date` DATE NOT NULL,
        `description` VARCHAR(255) DEFAULT NULL,
        `user_id` INT DEFAULT NULL,
        `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_acc_tx_acc` (`account_id`),
        INDEX `idx_acc_tx_date` (`date`)
    ) ENGINE=InnoDB");
};
