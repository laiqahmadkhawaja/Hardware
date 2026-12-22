<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../database/migrate.php';

check_auth();
require_permission('settings');

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action']) && $_POST['action'] === 'run_migrations') {
        $mres = run_pending_migrations($conn);
        if (!empty($mres['errors'])) {
            $err = 'Migration error: ' . implode('; ', $mres['errors']);
        } elseif (empty($mres['applied'])) {
            $msg = 'Database is already up to date. No pending migrations.';
        } else {
            $msg = 'Applied migrations: ' . implode(', ', $mres['applied']);
        }
    } elseif (isset($_POST['action']) && $_POST['action'] === 'save_payment_methods') {
        $pm_ids = $_POST['pm_id'] ?? [];
        $pm_names = $_POST['pm_name'] ?? [];
        $pm_types = $_POST['pm_account_type'] ?? [];
        $pm_defs = $_POST['pm_default_account'] ?? [];
        $pm_active = $_POST['pm_active'] ?? [];

        $up = $conn->prepare("UPDATE payment_methods SET name=?, account_type=?, default_account_id=?, requires_account=?, is_active=? WHERE id=?");
        foreach ($pm_ids as $pid) {
            $pid = (int)$pid;
            $pname = clean_input($pm_names[$pid] ?? '');
            $ptype = clean_input($pm_types[$pid] ?? 'cash');
            $pdef = !empty($pm_defs[$pid]) ? (int)$pm_defs[$pid] : null;
            $preq = ($ptype === 'none') ? 0 : 1;
            $pact = isset($pm_active[$pid]) ? 1 : 0;
            if ($ptype === 'none') $pdef = null;
            $up->bind_param("ssiiii", $pname, $ptype, $pdef, $preq, $pact, $pid);
            $up->execute();
        }
        log_audit($conn, 'UPDATE_PAYMENT_METHODS', 'SETTINGS', 'Updated payment methods & linked accounts');
        set_flash('success', 'Payment methods and linked accounts updated!');
        header("Location: " . BASE_URL . "/modules/settings/index.php");
        exit;
    } elseif (isset($_POST['action']) && $_POST['action'] === 'add_payment_method') {
        $code = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', trim($_POST['new_pm_code'] ?? '')));
        $name = clean_input($_POST['new_pm_name'] ?? '');
        $ptype = clean_input($_POST['new_pm_type'] ?? 'bank');
        $pdef = !empty($_POST['new_pm_default']) ? (int)$_POST['new_pm_default'] : null;
        $preq = ($ptype === 'none') ? 0 : 1;
        if ($ptype === 'none') $pdef = null;
        if (empty($code) || empty($name)) {
            $err = 'Payment method code and name are required.';
        } else {
            $ins = $conn->prepare("INSERT INTO payment_methods (code, name, account_type, default_account_id, requires_account, is_active, sort_order) VALUES (?, ?, ?, ?, ?, 1, 99)");
            $ins->bind_param("sssii", $code, $name, $ptype, $pdef, $preq);
            if ($ins->execute()) {
                set_flash('success', "Payment method '$name' added.");
                header("Location: " . BASE_URL . "/modules/settings/index.php");
                exit;
            } else {
                $err = 'Error adding payment method: ' . $conn->error;
            }
        }
    } else {
        $business_name    = clean_input($_POST['business_name'] ?? '');
        $business_name_ur = clean_input($_POST['business_name_ur'] ?? '');
        $phone            = clean_input($_POST['phone'] ?? '');
        $address          = clean_input($_POST['address'] ?? '');
        $country          = clean_input($_POST['country'] ?? 'Pakistan');
        $receipt_footer   = clean_input($_POST['receipt_footer'] ?? '');

        $currency_code    = strtoupper(clean_input($_POST['currency_code'] ?? 'PKR'));
        $currency_symbol  = clean_input($_POST['currency_symbol'] ?? 'PKR');
        $app_name         = clean_input($_POST['app_name'] ?? 'Hardware ERP & POS');
        $app_name_ur      = clean_input($_POST['app_name_ur'] ?? '');
        $timezone         = clean_input($_POST['timezone'] ?? 'Asia/Karachi');
        $qty_step         = (float)($_POST['qty_step'] ?? 0.5);
        if ($qty_step <= 0) $qty_step = 0.5;

        $stmt = $conn->prepare("UPDATE businesses SET name = ?, name_ur = ?, currency_symbol = ?, phone = ?, address = ?, country = ? WHERE id = 1");
        $stmt->bind_param("ssssss", $business_name, $business_name_ur, $currency_symbol, $phone, $address, $country);
        $stmt->execute();

        $settings_to_save = [
            'receipt_footer'  => $receipt_footer,
            'currency_code'   => $currency_code,
            'currency_symbol' => $currency_symbol,
            'app_name'        => $app_name,
            'app_name_ur'     => $app_name_ur,
            'timezone'        => $timezone,
            'qty_step'        => (string)$qty_step,
        ];

        $stmt_set = $conn->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        foreach ($settings_to_save as $k => $v) {
            $stmt_set->bind_param("ss", $k, $v);
            $stmt_set->execute();
        }

        log_audit($conn, 'UPDATE_SETTINGS', 'BIZ-1', "Updated business & currency settings ($currency_code / $currency_symbol)");
        set_flash('success', 'Settings saved successfully!');
        header("Location: " . BASE_URL . "/modules/settings/index.php");
        exit;
    }
}

$biz = $conn->query("SELECT * FROM businesses WHERE id = 1")->fetch_assoc();
$all_settings = [];
$sres = $conn->query("SELECT setting_key, setting_value FROM settings");
if ($sres) {
    while ($r = $sres->fetch_assoc()) {
        $all_settings[$r['setting_key']] = $r['setting_value'];
    }
}

$receipt_footer  = $all_settings['receipt_footer'] ?? '';
$currency_code   = $all_settings['currency_code'] ?? 'PKR';
$currency_symbol = $all_settings['currency_symbol'] ?? 'PKR';
$app_name        = $all_settings['app_name'] ?? 'Pak Hardware ERP';
$app_name_ur     = $all_settings['app_name_ur'] ?? 'پاک ہارڈویئر ای آر پی';
$timezone        = $all_settings['timezone'] ?? 'Asia/Karachi';
$qty_step        = $all_settings['qty_step'] ?? '0.5';

$payment_methods_list = $conn->query("SELECT * FROM payment_methods ORDER BY sort_order ASC, id ASC");
$fin_accounts_res = $conn->query("SELECT id, name, account_type FROM financial_accounts ORDER BY id ASC");
$fin_accounts = [];
if ($fin_accounts_res) {
    while ($fa = $fin_accounts_res->fetch_assoc()) $fin_accounts[] = $fa;
}

$page_title = __('settings');
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><?= __('settings') ?> & Localization</h4>
        <small class="text-muted">Configure store identity, editable currency, country/timezone & print footers</small>
    </div>
    <form method="POST" action="" class="d-inline">
        <input type="hidden" name="action" value="run_migrations">
        <button type="submit" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-database-check me-1"></i> Run Pending DB Migrations
        </button>
    </form>
</div>

<?php if ($msg): ?>
    <div class="alert alert-success py-2 small"><?= clean_input($msg) ?></div>
<?php endif; ?>
<?php if ($err): ?>
    <div class="alert alert-danger py-2 small"><?= clean_input($err) ?></div>
<?php endif; ?>

<div class="card card-custom" style="max-width: 850px;">
    <div class="card-body p-4">
        <form method="POST" action="">
            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="bi bi-globe me-1"></i> Region, Currency & Branding</h6>

            <div class="mb-3">
                <label class="form-label small fw-bold">Quick Country / Currency Preset</label>
                <div class="d-flex flex-wrap gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="applyPreset('Pakistan', 'PKR', 'PKR', 'Asia/Karachi')">Pakistan (PKR)</button>
                    <button type="button" class="btn btn-sm btn-outline-success" onclick="applyPreset('South Africa', 'ZAR', 'R', 'Africa/Johannesburg')">South Africa (ZAR / R)</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPreset('UAE', 'AED', 'AED', 'Asia/Dubai')">UAE (AED)</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPreset('Saudi Arabia', 'SAR', 'SAR', 'Asia/Riyadh')">Saudi Arabia (SAR)</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPreset('USA', 'USD', '$', 'America/New_York')">USA (USD / $)</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="applyPreset('UK', 'GBP', '£', 'Europe/London')">UK (GBP / £)</button>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Country</label>
                    <input type="text" name="country" id="inpCountry" class="form-control" value="<?= clean_input($biz['country'] ?? 'Pakistan') ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Currency Code *</label>
                    <input type="text" name="currency_code" id="inpCurrencyCode" class="form-control text-uppercase" value="<?= clean_input($currency_code) ?>" placeholder="e.g. ZAR, PKR, USD" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Currency Symbol / Display *</label>
                    <input type="text" name="currency_symbol" id="inpCurrencySymbol" class="form-control fw-bold" value="<?= clean_input($currency_symbol) ?>" placeholder="e.g. R, PKR, $" required>
                    <small class="text-muted">Shown before prices across POS & invoices</small>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Timezone</label>
                    <select name="timezone" id="inpTimezone" class="form-select">
                        <?php
                        $tzs = ['Asia/Karachi', 'Africa/Johannesburg', 'Asia/Dubai', 'Asia/Riyadh', 'Europe/London', 'America/New_York', 'UTC'];
                        if (!in_array($timezone, $tzs)) $tzs[] = $timezone;
                        foreach ($tzs as $tz): ?>
                            <option value="<?= clean_input($tz) ?>" <?= $timezone === $tz ? 'selected' : '' ?>><?= clean_input($tz) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Software / App Title (English)</label>
                    <input type="text" name="app_name" class="form-control" value="<?= clean_input($app_name) ?>" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-bold">Default Qty Step</label>
                    <input type="number" step="0.1" min="0.1" name="qty_step" class="form-control" value="<?= clean_input($qty_step) ?>" required>
                    <small class="text-muted">Default increment step (e.g. 0.5)</small>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Software / App Title (Urdu / Secondary)</label>
                    <input type="text" name="app_name_ur" class="form-control text-end" value="<?= clean_input($app_name_ur) ?>">
                </div>
            </div>

            <h6 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="bi bi-shop me-1"></i> Business Profile & Receipts</h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Business Name (English) *</label>
                    <input type="text" name="business_name" class="form-control" value="<?= clean_input($biz['name']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Business Name (Urdu / Secondary)</label>
                    <input type="text" name="business_name_ur" class="form-control text-end" value="<?= clean_input($biz['name_ur']) ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Contact Phone Number</label>
                    <input type="text" name="phone" class="form-control" value="<?= clean_input($biz['phone']) ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">Store & Yard Address</label>
                    <input type="text" name="address" class="form-control" value="<?= clean_input($biz['address']) ?>">
                </div>
                <div class="col-12">
                    <label class="form-label small fw-bold">Thermal Receipt & Invoice Footer Terms</label>
                    <textarea name="receipt_footer" class="form-control" rows="3"><?= clean_input($receipt_footer) ?></textarea>
                </div>
            </div>

            <div class="mt-4 pt-3 border-top text-end">
                <button type="submit" class="btn btn-primary px-4 fw-bold">
                    <i class="bi bi-save me-1"></i> <?= __('save') ?> Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Payment Methods & Linked Accounts Card -->
<div class="card card-custom mt-4" style="max-width: 850px;">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h6 class="fw-bold mb-0"><i class="bi bi-credit-card-2-front me-1 text-primary"></i> Payment Methods & Linked Accounts (پیمنٹ میتھڈ اور اکاؤنٹس لنک)</h6>
            <small class="text-muted">Link each payment method to its account type (Cash, Bank, Mobile Wallet, All, or None for Credit)</small>
        </div>
        <a href="<?= BASE_URL ?>/modules/accounts/index.php" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-bank me-1"></i> Manage Bank / Cash Accounts
        </a>
    </div>
    <div class="card-body p-4">
        <form method="POST" action="">
            <input type="hidden" name="action" value="save_payment_methods">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-3 no-datatable">
                    <thead class="table-light">
                        <tr>
                            <th>Code</th>
                            <th>Display Name</th>
                            <th>Linked Account Type</th>
                            <th>Default Account</th>
                            <th class="text-center">Active</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($payment_methods_list): while ($pm = $payment_methods_list->fetch_assoc()): $pid = (int)$pm['id']; ?>
                            <tr>
                                <td class="font-monospace small fw-bold">
                                    <?= clean_input($pm['code']) ?>
                                    <input type="hidden" name="pm_id[]" value="<?= $pid ?>">
                                </td>
                                <td>
                                    <input type="text" name="pm_name[<?= $pid ?>]" class="form-control form-control-sm" value="<?= clean_input($pm['name']) ?>" required>
                                </td>
                                <td>
                                    <select name="pm_account_type[<?= $pid ?>]" class="form-select form-select-sm">
                                        <option value="cash" <?= $pm['account_type'] === 'cash' ? 'selected' : '' ?>>Cash Accounts Only</option>
                                        <option value="bank" <?= $pm['account_type'] === 'bank' ? 'selected' : '' ?>>Bank Accounts Only</option>
                                        <option value="mobile_wallet" <?= $pm['account_type'] === 'mobile_wallet' ? 'selected' : '' ?>>Mobile Wallets Only</option>
                                        <option value="all" <?= $pm['account_type'] === 'all' ? 'selected' : '' ?>>All Accounts (Partial)</option>
                                        <option value="none" <?= $pm['account_type'] === 'none' ? 'selected' : '' ?>>No Account (Credit / Khata)</option>
                                    </select>
                                </td>
                                <td>
                                    <select name="pm_default_account[<?= $pid ?>]" class="form-select form-select-sm">
                                        <option value="">-- None --</option>
                                        <?php foreach ($fin_accounts as $fa): ?>
                                            <option value="<?= $fa['id'] ?>" <?= (int)$pm['default_account_id'] === (int)$fa['id'] ? 'selected' : '' ?>>
                                                <?= clean_input($fa['name']) ?> (<?= ucfirst($fa['account_type']) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td class="text-center">
                                    <input type="checkbox" class="form-check-input" name="pm_active[<?= $pid ?>]" value="1" <?= $pm['is_active'] ? 'checked' : '' ?>>
                                </td>
                            </tr>
                        <?php endwhile; endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="text-end mb-4">
                <button type="submit" class="btn btn-primary btn-sm px-4 fw-bold"><i class="bi bi-save me-1"></i> Save Payment Method Links</button>
            </div>
        </form>

        <hr>
        <h6 class="fw-bold small text-secondary mb-2">Add New Custom Payment Method (e.g. EFT, Card, SnapScan)</h6>
        <form method="POST" action="" class="row g-2 align-items-end">
            <input type="hidden" name="action" value="add_payment_method">
            <div class="col-md-2">
                <label class="form-label small fw-bold">Code *</label>
                <input type="text" name="new_pm_code" class="form-control form-control-sm font-monospace" placeholder="eft" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Display Name *</label>
                <input type="text" name="new_pm_name" class="form-control form-control-sm" placeholder="EFT / Card" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Account Type</label>
                <select name="new_pm_type" class="form-select form-select-sm">
                    <option value="bank">Bank Accounts Only</option>
                    <option value="cash">Cash Accounts Only</option>
                    <option value="mobile_wallet">Mobile Wallets Only</option>
                    <option value="all">All Accounts</option>
                    <option value="none">No Account (Credit)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold">Default Account</label>
                <select name="new_pm_default" class="form-select form-select-sm">
                    <option value="">-- None --</option>
                    <?php foreach ($fin_accounts as $fa): ?>
                        <option value="<?= $fa['id'] ?>"><?= clean_input($fa['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <button type="submit" class="btn btn-success btn-sm w-100"><i class="bi bi-plus-lg"></i></button>
            </div>
        </form>
    </div>
</div>

<script>
function applyPreset(country, code, symbol, tz) {
    document.getElementById('inpCountry').value = country;
    document.getElementById('inpCurrencyCode').value = code;
    document.getElementById('inpCurrencySymbol').value = symbol;
    document.getElementById('inpTimezone').value = tz;
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
