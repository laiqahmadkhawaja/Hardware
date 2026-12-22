<?php
// Core Helper & Utility Functions
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/language.php';

// Load dynamic application settings from DB (currency, app name, timezone, qty step)
if (!function_exists('load_app_settings')) {
    function load_app_settings($conn) {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;

        $defaults = [
            'currency_code'   => 'PKR',
            'currency_symbol' => 'PKR',
            'app_name'        => 'Pak Hardware ERP',
            'app_name_ur'     => 'پاک ہارڈویئر ای آر پی',
            'timezone'        => 'Asia/Karachi',
            'qty_step'        => '0.5',
        ];

        $res = @$conn->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('currency_code','currency_symbol','app_name','app_name_ur','timezone','qty_step')");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if ($row['setting_value'] !== null && $row['setting_value'] !== '') {
                    $defaults[$row['setting_key']] = $row['setting_value'];
                }
            }
        }

        if (!defined('CURRENCY')) define('CURRENCY', $defaults['currency_symbol'] ?: $defaults['currency_code']);
        if (!defined('CURRENCY_CODE')) define('CURRENCY_CODE', $defaults['currency_code']);
        if (!defined('CURRENCY_SYMBOL')) define('CURRENCY_SYMBOL', $defaults['currency_symbol']);
        if (!defined('CURRENCY_UR')) define('CURRENCY_UR', $defaults['currency_symbol']);
        if (!defined('APP_NAME')) define('APP_NAME', $defaults['app_name']);
        if (!defined('APP_NAME_UR')) define('APP_NAME_UR', $defaults['app_name_ur']);
        if (!defined('QTY_STEP')) define('QTY_STEP', $defaults['qty_step']);

        if (!empty($defaults['timezone'])) {
            @date_default_timezone_set($defaults['timezone']);
        }
    }
}
// Auto-apply pending DB migrations once per session when deployed to a server
if (isset($conn) && (!isset($_SESSION['db_migrations_ver']) || $_SESSION['db_migrations_ver'] !== '010')) {
    require_once __DIR__ . '/../database/migrate.php';
    $mres = @run_pending_migrations($conn);
    if (empty($mres['errors'])) {
        $_SESSION['db_migrations_ver'] = '010';
    }
}
load_app_settings($conn);

// Safe sanitization
function clean_input($data) {
    if (is_array($data)) {
        return array_map('clean_input', $data);
    }
    return htmlspecialchars(trim((string)$data), ENT_QUOTES, 'UTF-8', false);
}

// Format currency
function format_currency($amount) {
    $formatted = number_format((float)$amount, 2);
    return CURRENCY . ' ' . $formatted;
}

// Format quantity with dynamic decimals
function format_qty($qty, $allow_decimal = false) {
    if ($allow_decimal) {
        return rtrim(rtrim(number_format((float)$qty, 4), '0'), '.');
    }
    return number_format((float)$qty, 0);
}

// Generate unique invoice / reference numbers
function generate_reference_no($conn, $table, $prefix, $column = 'invoice_no') {
    $prefix_with_date = $prefix . '-' . date('Ymd') . '-';
    $stmt = $conn->prepare("SELECT $column FROM $table WHERE $column LIKE ? ORDER BY id DESC LIMIT 1");
    $search = $prefix_with_date . '%';
    $stmt->bind_param("s", $search);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $next_seq = $row ? str_pad((int)substr($row[$column], -4) + 1, 4, '0', STR_PAD_LEFT) : '0001';
    return $prefix_with_date . $next_seq;
}

// Log audit trail
function log_audit($conn, $action, $ref = '', $details = '') {
    $user_id = $_SESSION['user_id'] ?? null;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $stmt = $conn->prepare("INSERT INTO audit_logs (user_id, action, reference, details, ip_address) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("issss", $user_id, $action, $ref, $details, $ip);
    $stmt->execute();
}

// JSON Response helper
function json_response($success, $message, $data = [], $errors = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data,
        'errors' => $errors
    ]);
    exit;
}

// Flash messages
function set_flash($type, $message) {
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

function get_flash() {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

// Generate high-resolution vector Code39 barcode SVG
function generate_barcode_svg($text, $height = 36, $barWidth = 1.3) {
    $text = strtoupper(trim((string)$text));
    $chars = [
        '0'=>'000110100', '1'=>'100100001', '2'=>'001100001', '3'=>'101100000', '4'=>'000110001',
        '5'=>'100110000', '6'=>'001110000', '7'=>'000100101', '8'=>'100100100', '9'=>'001100100',
        'A'=>'100001001', 'B'=>'001001001', 'C'=>'101001000', 'D'=>'000011001', 'E'=>'100011000',
        'F'=>'001011000', 'G'=>'000001101', 'H'=>'100001100', 'I'=>'001001100', 'J'=>'000011100',
        'K'=>'100000011', 'L'=>'001000011', 'M'=>'101000010', 'N'=>'000010011', 'O'=>'100010010',
        'P'=>'001010010', 'Q'=>'000000111', 'R'=>'100000110', 'S'=>'001000110', 'T'=>'000010110',
        'U'=>'110000001', 'V'=>'011000001', 'W'=>'111000000', 'X'=>'010010001', 'Y'=>'110010000',
        'Z'=>'011010000', '-'=>'010000101', '.'=>110000100, ' '=>'011000100', '*'=>'010010100'
    ];
    $code = '*' . $text . '*';
    $rects = '';
    $curX = 4;
    for ($i = 0; $i < strlen($code); $i++) {
        $c = $code[$i];
        if (!isset($chars[$c])) continue;
        $pattern = (string)$chars[$c];
        for ($p = 0; $p < 9; $p++) {
            $isBar = ($p % 2 == 0);
            $w = ($pattern[$p] === '1') ? ($barWidth * 2.2) : $barWidth;
            if ($isBar) {
                $rects .= "<rect x='$curX' y='0' width='$w' height='$height' fill='#000'/>";
            }
            $curX += $w;
        }
        $curX += $barWidth;
    }
    $totalWidth = $curX + 4;
    return "<svg viewBox='0 0 $totalWidth $height' width='$totalWidth' height='$height' xmlns='http://www.w3.org/2000/svg' style='display:inline-block; max-width: 100%; height: auto;'>$rects</svg>";
}

// Recalculate customer ledger running balances and current_balance cleanly
function recalc_customer_balance($conn, $customer_id) {
    $customer_id = (int)$customer_id;
    $res = $conn->query("SELECT id, debit, credit FROM customer_ledger WHERE customer_id = $customer_id ORDER BY date ASC, id ASC");
    $running = 0.00;
    if ($res) {
        $up = $conn->prepare("UPDATE customer_ledger SET running_balance = ? WHERE id = ?");
        while ($row = $res->fetch_assoc()) {
            $running += (float)$row['debit'] - (float)$row['credit'];
            $lid = (int)$row['id'];
            $up->bind_param("di", $running, $lid);
            $up->execute();
        }
    }
    $stmt = $conn->prepare("UPDATE customers SET current_balance = ? WHERE id = ?");
    $stmt->bind_param("di", $running, $customer_id);
    $stmt->execute();
    return $running;
}

// Recalculate supplier ledger running balances and current_balance cleanly
function recalc_supplier_balance($conn, $supplier_id) {
    $supplier_id = (int)$supplier_id;
    $res = $conn->query("SELECT id, debit, credit FROM supplier_ledger WHERE supplier_id = $supplier_id ORDER BY date ASC, id ASC");
    $running = 0.00;
    if ($res) {
        $up = $conn->prepare("UPDATE supplier_ledger SET running_balance = ? WHERE id = ?");
        while ($row = $res->fetch_assoc()) {
            $running += (float)$row['credit'] - (float)$row['debit'];
            $lid = (int)$row['id'];
            $up->bind_param("di", $running, $lid);
            $up->execute();
        }
    }
    $stmt = $conn->prepare("UPDATE suppliers SET current_balance = ? WHERE id = ?");
    $stmt->bind_param("di", $running, $supplier_id);
    $stmt->execute();
    return $running;
}

// Fetch active payment methods with their linked account types & default accounts
function get_payment_methods($conn, $include_credit = true) {
    $where = $include_credit ? "is_active = 1" : "is_active = 1 AND account_type != 'none'";
    $res = @$conn->query("SELECT * FROM payment_methods WHERE $where ORDER BY sort_order ASC, id ASC");
    $rows = [];
    if ($res) {
        while ($r = $res->fetch_assoc()) $rows[] = $r;
    }
    if (empty($rows)) {
        $rows = [
            ['code' => 'cash', 'name' => 'Cash', 'account_type' => 'cash', 'default_account_id' => 1, 'requires_account' => 1],
            ['code' => 'bank', 'name' => 'Bank Transfer', 'account_type' => 'bank', 'default_account_id' => 2, 'requires_account' => 1],
            ['code' => 'jazzcash', 'name' => 'JazzCash', 'account_type' => 'mobile_wallet', 'default_account_id' => 3, 'requires_account' => 1],
            ['code' => 'easypaisa', 'name' => 'Easypaisa', 'account_type' => 'mobile_wallet', 'default_account_id' => 3, 'requires_account' => 1],
            ['code' => 'partial', 'name' => 'Partial Payment', 'account_type' => 'all', 'default_account_id' => 1, 'requires_account' => 1],
        ];
        if ($include_credit) {
            $rows[] = ['code' => 'credit', 'name' => 'Credit / Khata', 'account_type' => 'none', 'default_account_id' => null, 'requires_account' => 0];
        }
    }
    return $rows;
}

function render_payment_method_options($conn, $selected_code = 'cash', $include_credit = true) {
    $methods = get_payment_methods($conn, $include_credit);
    $html = '';
    foreach ($methods as $m) {
        $sel = ($m['code'] === $selected_code) ? 'selected' : '';
        $def = (int)($m['default_account_id'] ?? 0);
        $req = (int)($m['requires_account'] ?? 1);
        $html .= '<option value="' . clean_input($m['code']) . '" data-account-type="' . clean_input($m['account_type']) . '" data-default-account="' . $def . '" data-requires-account="' . $req . '" ' . $sel . '>' . clean_input($m['name']) . '</option>';
    }
    return $html;
}

function render_account_options($conn, $selected_id = 0) {
    $res = $conn->query("SELECT id, name, account_type FROM financial_accounts ORDER BY id ASC");
    $html = '';
    if ($res) {
        while ($a = $res->fetch_assoc()) {
            $sel = ((int)$selected_id === (int)$a['id']) ? 'selected' : '';
            $html .= '<option value="' . (int)$a['id'] . '" data-account-type="' . clean_input($a['account_type']) . '" ' . $sel . '>' . clean_input($a['name']) . '</option>';
        }
    }
    return $html;
}
