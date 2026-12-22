<?php
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

check_auth();
require_permission('pos');

$customers = $conn->query("SELECT id, name, name_ur, phone, current_balance, credit_limit FROM customers WHERE status = 'active' ORDER BY (id = 1 OR name LIKE '%Walk%') DESC, name ASC");
$accounts = $conn->query("SELECT id, name, name_ur, account_type FROM financial_accounts ORDER BY id ASC");
$categories = $conn->query("SELECT c.id, c.name, c.name_ur, COUNT(p.id) as product_count 
                           FROM categories c 
                           JOIN products p ON c.id = p.category_id AND p.status = 'active' 
                           GROUP BY c.id, c.name, c.name_ur 
                           ORDER BY c.name ASC");

$products_query = "SELECT p.id, p.code, p.barcode, p.name, p.name_ur, p.cost_price, 
                   p.retail_price, p.wholesale_price, p.contractor_price,
                   p.category_id,
                   u.id as unit_id, u.name as unit_name, u.name_ur as unit_name_ur, u.allow_decimal,
                   c.name as category_name, c.name_ur as category_name_ur,
                   b.name as brand_name, b.name_ur as brand_name_ur,
                   IFNULL(sb.quantity, 0) as stock_qty
            FROM products p
            JOIN units u ON p.base_unit_id = u.id
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN brands b ON p.brand_id = b.id
            LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = 1
            WHERE p.status = 'active'
            ORDER BY p.name ASC";
$products_list = $conn->query($products_query);
$all_products = [];
$prod_ids = [];
if ($products_list) {
    while ($pr = $products_list->fetch_assoc()) {
        $pr['alt_units'] = [];
        $all_products[$pr['id']] = $pr;
        $prod_ids[] = (int)$pr['id'];
    }
}

if (!empty($prod_ids)) {
    $ids_str = implode(',', $prod_ids);
    $pu_res = $conn->query("SELECT pu.product_id, pu.unit_id, pu.conversion_factor, pu.unit_price, pu.wholesale_price, pu.contractor_price, u.name as unit_name, u.code as unit_code, u.step_value
                            FROM product_units pu
                            JOIN units u ON pu.unit_id = u.id
                            WHERE pu.product_id IN ($ids_str)");
    if ($pu_res) {
        while ($pur = $pu_res->fetch_assoc()) {
            $pid = (int)$pur['product_id'];
            if (isset($all_products[$pid])) {
                $all_products[$pid]['alt_units'][] = $pur;
            }
        }
    }
}
$all_products = array_values($all_products);

$units_res = $conn->query("SELECT id, name, name_ur, code, allow_decimal, step_value FROM units ORDER BY name ASC");
$all_units = [];
if ($units_res) {
    while ($ur = $units_res->fetch_assoc()) {
        $all_units[] = $ur;
    }
}

// Optional: preload quotation into POS when converting from Quotation
$preload_quote_id = (int)($_GET['quote_id'] ?? 0);
$preload_quote_data = null;
if ($preload_quote_id > 0) {
    $q_row = $conn->query("SELECT * FROM quotations WHERE id = $preload_quote_id LIMIT 1")->fetch_assoc();
    if ($q_row) {
        $qi_res = $conn->query("SELECT qi.*, p.name, p.code, p.base_unit_id, p.retail_price, p.wholesale_price, p.contractor_price,
                                       u.name as unit_name, bu.name as base_unit_name, IFNULL(sb.quantity, 0) as stock_qty
                                FROM quotation_items qi
                                JOIN products p ON qi.product_id = p.id
                                JOIN units u ON qi.unit_id = u.id
                                JOIN units bu ON p.base_unit_id = bu.id
                                LEFT JOIN stock_balances sb ON p.id = sb.product_id AND sb.warehouse_id = 1
                                WHERE qi.quotation_id = $preload_quote_id");
        $q_items = [];
        while ($qr = $qi_res->fetch_assoc()) {
            $pid = (int)$qr['product_id'];
            $q_items[] = [
                'product_id' => $pid,
                'name' => $qr['name'],
                'code' => $qr['code'],
                'base_unit_id' => (int)$qr['base_unit_id'],
                'base_unit_name' => $qr['base_unit_name'],
                'unit_id' => (int)$qr['unit_id'],
                'unit_name' => $qr['unit_name'],
                'conversion_factor' => 1,
                'base_retail' => (float)$qr['retail_price'],
                'base_wholesale' => (float)($qr['wholesale_price'] ?: $qr['retail_price']),
                'base_contractor' => (float)($qr['contractor_price'] ?: $qr['retail_price']),
                'price' => (float)$qr['unit_price'],
                'qty' => (float)$qr['quantity'],
                'max_stock' => (float)$qr['stock_qty'],
                'alt_units' => $all_products[array_search($pid, array_column($all_products, 'id'))]['alt_units'] ?? []
            ];
        }
        $preload_quote_data = [
            'customer_id' => (int)$q_row['customer_id'],
            'discount_amount' => (float)$q_row['discount_amount'],
            'items' => $q_items
        ];
    }
}

$page_title = __('pos');
include __DIR__ . '/includes/header.php';
?>

<div class="pos-container">
    <div class="row g-3 h-100">
        <!-- Left Column: Search Bar & Product Catalog Grid -->
        <div class="col-12 col-xl-6 col-lg-6 d-flex flex-column">
            <!-- Search & Barcode input -->
            <div class="card card-custom mb-3 p-3 position-relative">
                <div class="input-group">
                    <span class="input-group-text bg-primary text-white"><i class="bi bi-upc-scan fs-5"></i></span>
                    <input type="text" id="productSearch" class="form-control form-control-lg" placeholder="Scan barcode or type hardware item (e.g. Saria, Cement, Elbow, Screws)..." autofocus autocomplete="off">
                    <button class="btn btn-outline-secondary" type="button" id="clearSearch" title="Clear Search"><i class="bi bi-x-lg"></i></button>
                    <button class="btn btn-outline-primary px-3 d-flex align-items-center gap-1" type="button" id="btnOpenScanner" title="Scan Barcode using Camera">
                        <i class="bi bi-camera-fill fs-5"></i>
                        <span class="d-none d-sm-inline fw-semibold">Camera</span>
                    </button>
                </div>
                <!-- Dropdown Search Results for barcode/live lookups -->
                <div id="searchResults" class="search-results-floating d-none"></div>
            </div>

            <!-- Product Catalog Grid Card -->
            <div class="card card-custom flex-grow-1 p-3 d-flex flex-column mb-0">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-bold"><i class="bi bi-grid-fill me-1 text-primary"></i> Product Catalog (سامان کی فہرست)</span>
                    <span class="badge bg-primary-subtle text-primary border" id="productCountBadge"><?= count($all_products) ?> Items</span>
                </div>

                <!-- Category Filter Pills -->
                <div class="pos-category-pills">
                    <button type="button" class="pos-category-pill active" data-category="all">All (<?= count($all_products) ?>)</button>
                    <?php while ($cat = $categories->fetch_assoc()): ?>
                        <button type="button" class="pos-category-pill" data-category="<?= $cat['id'] ?>">
                            <?= clean_input($cat['name']) ?> (<?= $cat['product_count'] ?>)
                        </button>
                    <?php endwhile; ?>
                </div>

                <!-- Scrollable Product Cards Grid -->
                <div class="pos-product-grid-wrapper flex-grow-1">
                    <div class="row row-cols-2 row-cols-sm-3 row-cols-md-3 row-cols-xxl-3 g-2" id="posProductGrid">
                        <?php foreach ($all_products as $idx => $p): ?>
                            <div class="col pos-product-col">
                                <div class="pos-product-card <?= ($p['stock_qty'] <= 0) ? 'out-of-stock' : '' ?>" 
                                     data-index="<?= $idx ?>"
                                     data-id="<?= $p['id'] ?>"
                                     data-category-id="<?= $p['category_id'] ?>"
                                     data-search="<?= strtolower(htmlspecialchars($p['name'] . ' ' . $p['name_ur'] . ' ' . $p['code'] . ' ' . $p['barcode'] . ' ' . $p['category_name'] . ' ' . $p['brand_name'])) ?>"
                                     onclick="addProductFromCard(<?= $idx ?>)">
                                    <div>
                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                            <span class="badge bg-light text-secondary border font-monospace" style="font-size: 0.68rem;">
                                                <?= clean_input($p['code']) ?>
                                            </span>
                                            <?php if ($p['stock_qty'] > 0): ?>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 0.68rem;">
                                                    <?= format_qty($p['stock_qty']) ?> <?= clean_input($p['unit_name']) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size: 0.68rem;">
                                                    Out of stock
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="card-item-title"><?= clean_input($p['name']) ?></div>
                                        <?php if (!empty($p['name_ur'])): ?>
                                            <div class="card-item-ur"><?= clean_input($p['name_ur']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                                        <span class="card-item-price" 
                                              data-retail="<?= $p['retail_price'] ?>" 
                                              data-wholesale="<?= $p['wholesale_price'] ?: $p['retail_price'] ?>" 
                                              data-contractor="<?= $p['contractor_price'] ?: $p['retail_price'] ?>">
                                            <?= CURRENCY ?> <?= number_format($p['retail_price'], 2) ?>
                                        </span>
                                        <span class="btn btn-sm btn-outline-primary py-0 px-2 rounded-pill fw-semibold" style="font-size: 0.75rem;">
                                            <i class="bi bi-plus-lg"></i> Add
                                        </span>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div id="noProductsFound" class="text-center py-5 text-muted d-none">
                        <i class="bi bi-search fs-1 d-block mb-2 text-secondary"></i>
                        No matching products found
                    </div>
                </div>
            </div>
        </div>

        <!-- Right Column: Current Invoice Cart & Customer Payment -->
        <div class="col-12 col-xl-6 col-lg-6 d-flex flex-column">
            <!-- Cart Table Card -->
            <div class="card card-custom mb-3 d-flex flex-column" id="cartCard" style="min-height: 320px; max-height: 54vh;">
                <div class="card-header d-flex justify-content-between align-items-center py-2 px-3 flex-wrap gap-1">
                    <span class="fw-bold"><i class="bi bi-cart3 me-1 text-primary"></i> Current Invoice (<span id="cartItemCount">0</span>)</span>
                    <div class="d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" data-bs-toggle="modal" data-bs-target="#modalPosQuickUnit" title="Create New Custom Unit">
                            <i class="bi bi-rulers me-1"></i> + Unit
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" data-bs-toggle="offcanvas" data-bs-target="#offcanvasCart" title="Open Wide Side Cart Panel">
                            <i class="bi bi-layout-sidebar-reverse me-1"></i> Wide Cart
                        </button>
                        <button class="btn btn-sm btn-outline-danger py-0 px-2" id="btnClearCart"><i class="bi bi-trash me-1"></i> Clear</button>
                    </div>
                </div>
                <div class="table-responsive flex-grow-1 p-0" style="overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0" id="cartTable">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Item</th>
                                <th style="width: 90px;" class="text-center">Qty</th>
                                <th style="width: 105px;">Unit</th>
                                <th style="width: 95px;" class="text-end">Price</th>
                                <th style="width: 90px;" class="text-end">Total</th>
                                <th style="width: 32px;"></th>
                            </tr>
                        </thead>
                        <tbody id="cartBody">
                            <tr id="emptyCartRow">
                                <td colspan="6" class="text-center py-4 text-muted">
                                    <i class="bi bi-cart-x fs-2 d-block mb-1 text-secondary"></i>
                                    <?= __('empty_cart') ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Customer & Payment Card -->
            <div class="card card-custom flex-grow-1 d-flex flex-column p-3" id="paymentCard" style="overflow-y: auto;">
                <h6 class="fw-bold mb-3 border-bottom pb-2"><i class="bi bi-person-check-fill me-1 text-primary"></i> Customer & Payment</h6>
                
                <!-- Customer Selection -->
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Select Customer (کھاتہ دار)</label>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none fw-semibold" data-bs-toggle="modal" data-bs-target="#modalPosQuickCustomer">
                            <i class="bi bi-person-plus-fill me-1"></i>New Customer
                        </button>
                    </div>
                    <select id="customerId" class="form-select">
                        <?php while ($c = $customers->fetch_assoc()): 
                            $is_walkin_val = ($c['id'] == 1 || stripos($c['name'], 'walk') !== false) ? 1 : 0;
                        ?>
                            <option value="<?= $c['id'] ?>" data-balance="<?= $c['current_balance'] ?>" data-limit="<?= $c['credit_limit'] ?>" data-is-walkin="<?= $is_walkin_val ?>" <?= $is_walkin_val ? 'selected' : '' ?>>
                                <?= clean_input($c['name']) ?> (<?= clean_input($c['phone']) ?>)
                            </option>
                        <?php endwhile; ?>
                    </select>
                    <div class="small mt-1 text-muted d-flex justify-content-between align-items-center">
                        <span id="customerTypeBadge">Current Khata Due:</span>
                        <span id="customerBalanceBadge" class="fw-bold text-danger"><?= CURRENCY ?> 0.00</span>
                    </div>
                </div>

                <!-- Price Level selection -->
                <div class="mb-3">
                    <label class="form-label small fw-bold">Price Tier</label>
                    <select id="priceTier" class="form-select form-select-sm">
                        <option value="retail">Retail Rate (پرچون)</option>
                        <option value="wholesale">Wholesale Rate (تھوک)</option>
                        <option value="contractor">Contractor Rate (ٹھیکیدار)</option>
                    </select>
                </div>

                <!-- Financial Calculations -->
                <div class="bg-light p-3 rounded mb-3">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Subtotal:</span>
                        <span class="fw-bold fs-6" id="lblSubtotal"><?= CURRENCY ?> 0.00</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted">Discount (<?= CURRENCY ?>):</span>
                        <input type="number" id="txtDiscount" class="form-control form-control-sm text-end" style="width: 110px;" value="0" min="0">
                    </div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold fs-5">Grand Total:</span>
                        <span class="fw-bold fs-4 text-primary" id="lblGrandTotal"><?= CURRENCY ?> 0.00</span>
                    </div>
                </div>

                <!-- Payment Details -->
                <div class="mb-3">
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Payment Method</label>
                            <select id="paymentMethod" class="form-select form-select-sm" data-payment-filter-target="#accountId" data-payment-filter-container="#posAccountWrap">
                                <?= render_payment_method_options($conn, 'cash', true) ?>
                            </select>
                        </div>
                        <div class="col-6" id="posAccountWrap">
                            <label class="form-label small fw-bold">Deposit Account</label>
                            <select id="accountId" class="form-select form-select-sm">
                                <?= render_account_options($conn) ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">Received Amount (<?= CURRENCY ?>)</label>
                    <div class="input-group">
                        <input type="number" id="txtPaidAmount" class="form-control form-control-lg fw-bold text-success" value="0" min="0">
                        <button class="btn btn-outline-secondary" type="button" id="btnExactPaid">Full</button>
                    </div>
                </div>

                <div class="d-flex justify-content-between small text-muted mb-3 px-1">
                    <span id="khataDueRow">Due on Khata: <strong id="lblDueAmount" class="text-danger"><?= CURRENCY ?> 0.00</strong></span>
                    <span>Change: <strong id="lblChangeAmount" class="text-success"><?= CURRENCY ?> 0.00</strong></span>
                </div>

                <!-- Print Format & Checkout Button -->
                <div class="mt-auto">
                    <div class="mb-2">
                        <div class="btn-group w-100 btn-group-sm" role="group">
                            <input type="radio" class="btn-check" name="printFormat" id="fmtThermal" value="thermal" checked>
                            <label class="btn btn-outline-primary" for="fmtThermal"><i class="bi bi-receipt-cutoff me-1"></i> Thermal (80mm)</label>

                            <input type="radio" class="btn-check" name="printFormat" id="fmtA4" value="a4">
                            <label class="btn btn-outline-primary" for="fmtA4"><i class="bi bi-file-earmark-text me-1"></i> A4 Invoice</label>
                        </div>
                    </div>
                    <button class="btn btn-primary w-100 py-3 fw-bold fs-5 shadow" id="btnCheckout">
                        <i class="bi bi-printer-fill me-1"></i> Complete & Print
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
let cart = [];
const catalogProducts = <?= json_encode($all_products) ?>;
let allUnits = <?= json_encode($all_units) ?>;
const preloadQuote = <?= json_encode($preload_quote_data) ?>;
if (preloadQuote && Array.isArray(preloadQuote.items) && preloadQuote.items.length > 0) {
    cart = preloadQuote.items;
    $(function() {
        if (preloadQuote.customer_id) $('#customerId').val(preloadQuote.customer_id).trigger('change');
        if (preloadQuote.discount_amount) $('#txtDiscount').val(preloadQuote.discount_amount);
        renderCart();
    });
}

function addProductFromCard(idx) {
    if (catalogProducts[idx]) {
        addToCart(catalogProducts[idx]);
    }
}

// Category filter click
$('.pos-category-pill').click(function() {
    $('.pos-category-pill').removeClass('active');
    $(this).addClass('active');
    applyGridFilters();
});

// Client-side real-time filter for product grid
function applyGridFilters() {
    const selectedCat = $('.pos-category-pill.active').data('category');
    const term = $('#productSearch').val().trim().toLowerCase();
    let visibleCount = 0;

    $('.pos-product-card').each(function() {
        const $col = $(this).closest('.pos-product-col');
        const catId = $(this).data('category-id');
        const searchData = String($(this).data('search') || '');

        const matchCat = (selectedCat === 'all' || String(selectedCat) === String(catId));
        const matchSearch = (!term || searchData.indexOf(term) !== -1);

        if (matchCat && matchSearch) {
            $col.removeClass('d-none');
            visibleCount++;
        } else {
            $col.addClass('d-none');
        }
    });

    if (visibleCount === 0) {
        $('#noProductsFound').removeClass('d-none');
    } else {
        $('#noProductsFound').addClass('d-none');
    }
    $('#productCountBadge').text(visibleCount + ' Items');
}

// Customer Balance & Walk-in validation Update
function updateCustomerInfo() {
    const opt = $('#customerId option:selected');
    const isWalkin = parseInt(opt.data('is-walkin') || 0) === 1;
    const bal = parseFloat(opt.data('balance') || 0);

    if (isWalkin) {
        $('#customerTypeBadge').html('<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-cash-stack me-1"></i> Cash Only / No Credit (نقد)</span>');
        $('#customerBalanceBadge').text('No Khata');
        $('#khataDueRow').addClass('d-none');
        // Auto-fill full paid amount for walk-in
        let subtotal = 0;
        cart.forEach(i => subtotal += (i.qty * i.price));
        const discount = parseFloat($('#txtDiscount').val()) || 0;
        const grandTotal = Math.max(0, subtotal - discount);
        if (grandTotal > 0) {
            $('#txtPaidAmount').val(grandTotal.toFixed(2));
        }
    } else {
        $('#customerTypeBadge').text('Current Khata Due:');
        $('#customerBalanceBadge').text('<?= CURRENCY ?> ' + bal.toFixed(2));
        $('#khataDueRow').removeClass('d-none');
    }
    recalculateTotals();
}
$('#customerId').on('change', updateCustomerInfo);
updateCustomerInfo();

// Search Product AJAX with debounce & direct click handling
let searchTimeout = null;
let currentProducts = [];

$('#productSearch').on('input', function() {
    // Immediate instant filter on visible product cards in grid
    applyGridFilters();

    clearTimeout(searchTimeout);
    const term = $(this).val().trim();
    if (term.length < 1) {
        $('#searchResults').addClass('d-none').html('');
        currentProducts = [];
        return;
    }

    searchTimeout = setTimeout(function() {
        $.ajax({
            url: '<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(term),
            type: 'GET',
            dataType: 'json',
            success: function(res) {
                if (res.success && res.data.length > 0) {
                    currentProducts = res.data;
                    let html = '';
                    res.data.forEach((p, idx) => {
                        const stockQty = parseFloat(p.stock_qty || 0);
                        const price = parseFloat(p.retail_price || 0);
                        const brandName = p.brand_name ? ` | ${p.brand_name}` : '';
                        const catName = p.category_name ? ` (${p.category_name})` : '';
                        html += `
                            <div class="search-result-item" data-index="${idx}">
                                <div>
                                    <div class="fw-bold">${p.name}</div>
                                    <small class="text-muted font-monospace">${p.code}${brandName}${catName} | Stock: ${stockQty} ${p.unit_name}</small>
                                </div>
                                <div class="text-end">
                                    <span class="badge bg-primary fs-6"><?= CURRENCY ?> ${price.toFixed(2)}</span>
                                </div>
                            </div>
                        `;
                    });
                    $('#searchResults').html(html).removeClass('d-none');
                } else {
                    currentProducts = [];
                    $('#searchResults').html('<div class="p-3 text-muted text-center"><i class="bi bi-info-circle me-1"></i> No matching products found</div>').removeClass('d-none');
                }
            },
            error: function(err) {
                console.error("Search AJAX Error:", err);
            }
        });
    }, 250);
});

// Event delegation for clicking search result items (avoids string escaping errors with quotes/inch marks)
$(document).on('click', '.search-result-item', function() {
    const idx = $(this).data('index');
    if (idx !== undefined && currentProducts[idx]) {
        addToCart(currentProducts[idx]);
    }
});

// Enter key in search input selects the first product if exact or single match
$('#productSearch').on('keydown', function(e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (currentProducts.length > 0) {
            addToCart(currentProducts[0]);
        }
    }
});

// Hide dropdown when clicking outside
$(document).on('click', function(e) {
    if (!$(e.target).closest('#productSearch, #searchResults').length) {
        $('#searchResults').addClass('d-none');
    }
});

$('#clearSearch').click(function() {
    $('#productSearch').val('').focus();
    $('#searchResults').addClass('d-none').html('');
    currentProducts = [];
    applyGridFilters();
});

// Resolve accurate price for any cart item given its selected unit and active price tier
function resolveUnitTierPrice(item, tier) {
    let baseTierPrice = parseFloat(item.base_retail || 0);
    if (tier === 'wholesale') baseTierPrice = parseFloat(item.base_wholesale || item.base_retail || 0);
    if (tier === 'contractor') baseTierPrice = parseFloat(item.base_contractor || item.base_retail || 0);

    if (parseInt(item.unit_id) === parseInt(item.base_unit_id)) {
        return baseTierPrice;
    }

    const au = (item.alt_units || []).find(u => parseInt(u.unit_id) === parseInt(item.unit_id));
    if (au) {
        const factor = parseFloat(au.conversion_factor) || 1;
        if (tier === 'wholesale' && au.wholesale_price !== null && au.wholesale_price !== undefined) {
            return parseFloat(au.wholesale_price);
        }
        if (tier === 'contractor' && au.contractor_price !== null && au.contractor_price !== undefined) {
            return parseFloat(au.contractor_price);
        }
        if (tier === 'retail' && au.unit_price !== null && au.unit_price !== undefined) {
            return parseFloat(au.unit_price);
        }
        return parseFloat((baseTierPrice * factor).toFixed(2));
    }
    return parseFloat((baseTierPrice * (item.conversion_factor || 1)).toFixed(2));
}

// Price Tier Change updates both catalog card price tags and items in cart (respecting each item's selected unit)
$('#priceTier').on('change', function() {
    const tier = $(this).val();
    $('.card-item-price').each(function() {
        const price = parseFloat($(this).data(tier) || $(this).data('retail') || 0);
        $(this).text('<?= CURRENCY ?> ' + price.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    });
    cart.forEach(item => {
        item.price = resolveUnitTierPrice(item, tier);
    });
    renderCart();
});

// Add to Cart & auto-focus Quantity field
function addToCart(product) {
    const tier = $('#priceTier').val();
    const bRet = parseFloat(product.retail_price) || 0;
    const bWho = parseFloat(product.wholesale_price || product.retail_price) || 0;
    const bCon = parseFloat(product.contractor_price || product.retail_price) || 0;

    let targetIdx = cart.findIndex(i => i.product_id === parseInt(product.id) && parseInt(i.unit_id) === parseInt(product.unit_id));

    if (targetIdx !== -1) {
        cart[targetIdx].qty += 1;
    } else {
        const newItem = {
            product_id: parseInt(product.id),
            name: product.name,
            code: product.code,
            base_unit_id: parseInt(product.unit_id),
            base_unit_name: product.unit_name,
            unit_id: parseInt(product.unit_id),
            unit_name: product.unit_name,
            conversion_factor: 1,
            base_retail: bRet,
            base_wholesale: bWho,
            base_contractor: bCon,
            price: bRet,
            qty: 1,
            max_stock: parseFloat(product.stock_qty),
            alt_units: product.alt_units || []
        };
        newItem.price = resolveUnitTierPrice(newItem, tier);
        cart.push(newItem);
        targetIdx = cart.length - 1;
    }

    $('#productSearch').val('');
    $('#searchResults').addClass('d-none');
    applyGridFilters();
    renderCart(targetIdx, 'qty');
}

// Show ONLY this product's Base Unit and its configured Related Units
function buildUnitOptions(item) {
    let opts = `<option value="${item.base_unit_id}" data-factor="1" ${parseInt(item.unit_id) === parseInt(item.base_unit_id) ? 'selected' : ''}>${item.base_unit_name}</option>`;

    if (Array.isArray(item.alt_units)) {
        item.alt_units.forEach(au => {
            const uid = parseInt(au.unit_id);
            const sel = parseInt(item.unit_id) === uid ? 'selected' : '';
            opts += `<option value="${uid}" data-factor="${au.conversion_factor}" ${sel}>${au.unit_name} (×${parseFloat(au.conversion_factor)})</option>`;
        });
    }

    return opts;
}

function renderCart(focusIdx = null, focusField = null) {
    $('#cartItemCount').text(cart.length);
    if (cart.length === 0) {
        const emptyHtml = `
            <tr id="emptyCartRow">
                <td colspan="6" class="text-center py-4 text-muted">
                    <i class="bi bi-cart-x fs-2 d-block mb-1 text-secondary"></i>
                    <?= __('empty_cart') ?>
                </td>
            </tr>
        `;
        $('#cartBody').html(emptyHtml);
        $('#wideCartBody').html(emptyHtml);
        recalculateTotals();
        return;
    }

    let rows = '';
    let wideRows = '';
    const getUnitStep = (uid) => {
        const u = allUnits.find(x => parseInt(x.id) === parseInt(uid));
        if (!u) return 1;
        return parseFloat(u.step_value || (parseInt(u.allow_decimal) === 1 ? 0.1 : 1));
    };

    cart.forEach((item, idx) => {
        const lineTotal = item.qty * item.price;
        const unitOpts = buildUnitOptions(item);
        const qtyStep = getUnitStep(item.unit_id);

        rows += `
            <tr>
                <td>
                    <div class="fw-semibold lh-sm">${item.name}</div>
                    <small class="text-muted font-monospace">${item.code}</small>
                </td>
                <td style="width: 90px;">
                    <input type="number" id="cartQty_${idx}" step="${qtyStep}" min="${qtyStep}" max="${item.max_stock / (item.conversion_factor || 1)}" class="form-control form-control-sm text-center fw-bold px-1" value="${item.qty}" onchange="updateQty(${idx}, this.value)" onkeydown="handleCartKey(event, ${idx}, 'qty')">
                </td>
                <td style="width: 105px;">
                    <select id="cartUnit_${idx}" class="form-select form-select-sm px-1" onchange="updateUnit(${idx}, this)" onkeydown="handleCartKey(event, ${idx}, 'unit')">
                        ${unitOpts}
                    </select>
                </td>
                <td style="width: 95px;">
                    <input type="number" id="cartPrice_${idx}" step="0.5" min="0" class="form-control form-control-sm text-end px-1" value="${item.price}" onchange="updatePrice(${idx}, this.value)" onkeydown="handleCartKey(event, ${idx}, 'price')">
                </td>
                <td class="fw-bold text-end" style="width: 90px;"><?= CURRENCY ?> ${lineTotal.toFixed(2)}</td>
                <td class="text-center" style="width: 32px;">
                    <button class="btn btn-sm btn-link text-danger p-0" onclick="removeItem(${idx})" title="Remove"><i class="bi bi-x-circle fs-5"></i></button>
                </td>
            </tr>
        `;

        wideRows += `
            <tr>
                <td>
                    <div class="fw-bold">${item.name}</div>
                    <small class="text-muted font-monospace">${item.code} | Stock: ${item.max_stock} ${item.base_unit_name}</small>
                </td>
                <td style="width: 120px;">
                    <input type="number" step="${qtyStep}" min="${qtyStep}" class="form-control text-center fw-bold" value="${item.qty}" onchange="updateQty(${idx}, this.value)">
                </td>
                <td style="width: 150px;">
                    <select class="form-select" onchange="updateUnit(${idx}, this)">
                        ${unitOpts}
                    </select>
                </td>
                <td style="width: 130px;">
                    <input type="number" step="0.5" min="0" class="form-control text-end" value="${item.price}" onchange="updatePrice(${idx}, this.value)">
                </td>
                <td class="fw-bold text-end" style="width: 120px;"><?= CURRENCY ?> ${lineTotal.toFixed(2)}</td>
                <td class="text-center" style="width: 45px;">
                    <button class="btn btn-sm btn-outline-danger" onclick="removeItem(${idx})" title="Remove"><i class="bi bi-trash"></i></button>
                </td>
            </tr>
        `;
    });

    $('#cartBody').html(rows);
    $('#wideCartBody').html(wideRows);
    recalculateTotals();

    // Auto-focus requested field and select value for instant typing
    if (focusIdx !== null && focusField) {
        setTimeout(() => {
            const prefix = focusField === 'qty' ? '#cartQty_' : (focusField === 'unit' ? '#cartUnit_' : '#cartPrice_');
            const el = document.querySelector(prefix + focusIdx);
            if (el) {
                el.focus();
                if (typeof el.select === 'function') el.select();
            }
        }, 20);
    }
}

// Keyboard navigation: Qty (Enter) -> Unit (Enter) -> Price (Enter) -> Search Input
function handleCartKey(e, idx, field) {
    if (e.key === 'Enter') {
        e.preventDefault();
        if (field === 'qty') {
            cart[idx].qty = Math.max(0.01, parseFloat(e.target.value) || 1);
            renderCart(idx, 'unit');
        } else if (field === 'unit') {
            const pEl = document.getElementById('cartPrice_' + idx);
            if (pEl) {
                pEl.focus();
                pEl.select();
            }
        } else if (field === 'price') {
            cart[idx].price = Math.max(0, parseFloat(e.target.value) || 0);
            renderCart();
            $('#productSearch').focus();
        }
    }
}

function updateUnit(idx, selectEl) {
    const opt = selectEl.options[selectEl.selectedIndex];
    const unitId = parseInt(selectEl.value);
    const factor = parseFloat(opt.getAttribute('data-factor')) || 1;

    cart[idx].unit_id = unitId;
    cart[idx].unit_name = opt.text.split(' (')[0];
    cart[idx].conversion_factor = factor;
    cart[idx].price = resolveUnitTierPrice(cart[idx], $('#priceTier').val());
    renderCart(idx, 'price');
}

function updateQty(idx, val) {
    cart[idx].qty = Math.max(0.01, parseFloat(val) || 1);
    renderCart();
}

function updatePrice(idx, val) {
    cart[idx].price = Math.max(0, parseFloat(val) || 0);
    renderCart();
}

function removeItem(idx) {
    cart.splice(idx, 1);
    renderCart();
}

$('#btnClearCart').click(function() {
    cart = [];
    renderCart();
});

function recalculateTotals() {
    let subtotal = 0;
    cart.forEach(i => subtotal += (i.qty * i.price));

    const discount = parseFloat($('#txtDiscount').val()) || 0;
    const grandTotal = Math.max(0, subtotal - discount);

    $('#lblSubtotal').text('<?= CURRENCY ?> ' + subtotal.toFixed(2));
    $('#lblGrandTotal').text('<?= CURRENCY ?> ' + grandTotal.toFixed(2));
    $('#wideCartGrandTotal').text('<?= CURRENCY ?> ' + grandTotal.toFixed(2));
    $('#mobileGrandTotal').text('<?= CURRENCY ?> ' + grandTotal.toFixed(2));

    const opt = $('#customerId option:selected');
    const isWalkin = parseInt(opt.data('is-walkin') || 0) === 1;

    // If walk-in and paid amount is blank, 0, or equals previous subtotal, sync to grandTotal
    let paidVal = $('#txtPaidAmount').val();
    if (isWalkin && (paidVal === '' || paidVal === '0' || parseFloat(paidVal) === 0)) {
        if (grandTotal > 0) {
            $('#txtPaidAmount').val(grandTotal.toFixed(2));
        }
    }

    const paid = parseFloat($('#txtPaidAmount').val()) || 0;
    const due = Math.max(0, grandTotal - paid);
    const change = Math.max(0, paid - grandTotal);

    if (isWalkin) {
        if (due > 0.001) {
            $('#lblDueAmount').html('<span class="text-danger fw-bold"><i class="bi bi-exclamation-triangle me-1"></i> Credit Not Allowed</span>');
            $('#khataDueRow').removeClass('d-none');
        } else {
            $('#lblDueAmount').text('<?= CURRENCY ?> 0.00');
            $('#khataDueRow').addClass('d-none');
        }
    } else {
        $('#lblDueAmount').text('<?= CURRENCY ?> ' + due.toFixed(2));
        $('#khataDueRow').removeClass('d-none');
    }
    $('#lblChangeAmount').text('<?= CURRENCY ?> ' + change.toFixed(2));
}

$('#txtDiscount, #txtPaidAmount').on('input', recalculateTotals);

$('#paymentMethod').on('change', function() {
    const accType = $(this).find('option:selected').data('account-type');
    if (accType === 'none') {
        $('#txtPaidAmount').val('0');
        recalculateTotals();
    }
});

$('#btnExactPaid').click(function() {
    let subtotal = 0;
    cart.forEach(i => subtotal += (i.qty * i.price));
    const discount = parseFloat($('#txtDiscount').val()) || 0;
    const grandTotal = Math.max(0, subtotal - discount);
    $('#txtPaidAmount').val(grandTotal.toFixed(2));
    recalculateTotals();
});

// Checkout Submission
$('#btnCheckout').click(function() {
    if (cart.length === 0) {
        alert('Please add items to cart first.');
        return;
    }

    const opt = $('#customerId option:selected');
    const isWalkin = parseInt(opt.data('is-walkin') || 0) === 1;
    const paidAmount = parseFloat($('#txtPaidAmount').val()) || 0;

    let subtotal = 0;
    cart.forEach(i => subtotal += (i.qty * i.price));
    const discount = parseFloat($('#txtDiscount').val()) || 0;
    const grandTotal = Math.max(0, subtotal - discount);

    if (isWalkin && paidAmount < (grandTotal - 0.001)) {
        alert('Walk-in Customer / Cash Sale cannot be on credit (واک ان گاہک کے لیے ادھار ممکن نہیں ہے۔ براہِ کرم پورا کیش درج کریں).\n\nTotal Payable: <?= CURRENCY ?> ' + grandTotal.toFixed(2) + '\nEntered Amount: <?= CURRENCY ?> ' + paidAmount.toFixed(2));
        $('#txtPaidAmount').val(grandTotal.toFixed(2)).focus();
        recalculateTotals();
        return;
    }

    const payload = {
        action: 'create_sale',
        customer_id: $('#customerId').val(),
        discount_amount: parseFloat($('#txtDiscount').val()) || 0,
        paid_amount: parseFloat($('#txtPaidAmount').val()) || 0,
        payment_method: $('#paymentMethod').val(),
        account_id: $('#accountId').val(),
        items: cart
    };

    $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Processing...');

    // Open blank tab synchronously on click so browser popup blocker never blocks the print tab
    const printWin = window.open('', '_blank');

    $.ajax({
        url: '<?= BASE_URL ?>/ajax/sales.php',
        type: 'POST',
        contentType: 'application/json',
        data: JSON.stringify(payload),
        success: function(res) {
            if (res.success) {
                const fmt = $('input[name="printFormat"]:checked').val() || 'thermal';
                const printUrl = (fmt === 'thermal')
                    ? '<?= BASE_URL ?>/modules/sales/thermal.php?id=' + res.data.invoice_id + '&print=true'
                    : '<?= BASE_URL ?>/modules/sales/view.php?id=' + res.data.invoice_id + '&print=true';

                if (printWin && !printWin.closed) {
                    printWin.location.href = printUrl;
                } else {
                    window.open(printUrl, '_blank');
                }

                // Reset POS for next customer
                cart = [];
                $('#txtDiscount').val('0');
                $('#txtPaidAmount').val('0');
                const walkinVal = $('#customerId option[data-is-walkin="1"]').first().val();
                if (walkinVal) $('#customerId').val(walkinVal).trigger('change');
                renderCart();
                $('#btnCheckout').prop('disabled', false).html('<i class="bi bi-printer-fill me-1"></i> Complete & Print');
                $('#productSearch').focus();
            } else {
                if (printWin && !printWin.closed) printWin.close();
                alert('Sale Error: ' + res.message);
                $('#btnCheckout').prop('disabled', false).html('<i class="bi bi-printer-fill me-1"></i> Complete & Print');
            }
        },
        error: function(err) {
            if (printWin && !printWin.closed) printWin.close();
            alert('Server error processing sale.');
            $('#btnCheckout').prop('disabled', false).html('<i class="bi bi-printer-fill me-1"></i> Complete & Print');
        }
    });
});
</script>

<!-- Camera Barcode Scanner Modal with Auto-Align & Zoom -->
<div class="modal fade" id="modalBarcodeScanner" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-dark text-white py-2 px-3 align-items-center">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-camera-fill text-warning fs-5"></i>
                    <h6 class="modal-title fw-bold mb-0">Barcode Scanner</h6>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <!-- Zoom Controller -->
                    <div class="btn-group btn-group-sm" id="scannerZoomGroup">
                        <button type="button" class="btn btn-outline-light btn-sm py-0 px-2" onclick="setScannerZoom(1.0)" id="zoomBtn1">1x</button>
                        <button type="button" class="btn btn-primary btn-sm py-0 px-2 active fw-bold" onclick="setScannerZoom(1.6)" id="zoomBtn16">1.6x Auto</button>
                        <button type="button" class="btn btn-outline-light btn-sm py-0 px-2" onclick="setScannerZoom(2.2)" id="zoomBtn22">2.2x</button>
                        <button type="button" class="btn btn-outline-light btn-sm py-0 px-2" onclick="setScannerZoom(3.0)" id="zoomBtn30">3x</button>
                    </div>
                    <!-- Flashlight Toggle -->
                    <button type="button" class="btn btn-outline-warning btn-sm py-0 px-2 d-none" id="btnToggleTorch" onclick="toggleScannerTorch()" title="Toggle Flashlight">
                        <i class="bi bi-lightning-fill"></i>
                    </button>
                    <button type="button" class="btn-close btn-close-white ms-1" id="btnCloseScanner"></button>
                </div>
            </div>
            <div class="modal-body p-2 bg-dark">
                <div class="scanner-viewport-wrapper" id="scannerViewport">
                    <div id="barcodeReader"></div>
                    <div class="scanner-laser-beam" id="scannerLaser"></div>
                    <div class="scanner-guide-box" id="scannerGuideBox">
                        <div class="scanner-corner scanner-corner-tl"></div>
                        <div class="scanner-corner scanner-corner-tr"></div>
                        <div class="scanner-corner scanner-corner-bl"></div>
                        <div class="scanner-corner scanner-corner-br"></div>
                    </div>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-2 px-1 text-light small">
                    <span id="scanStatus" class="font-monospace text-warning"><i class="bi bi-broadcast me-1"></i>Align barcode within green box...</span>
                    <span class="text-secondary" style="font-size: 0.75rem;" id="zoomStatus">Auto-Zoom: 1.6x</span>
                </div>
            </div>
            <div class="modal-footer bg-dark border-top border-secondary py-1 px-3 justify-content-between">
                <small class="text-secondary" style="font-size: 0.75rem;">Supports EAN-13, Code 128, Code 39 & QR</small>
                <button type="button" class="btn btn-secondary btn-sm" id="btnStopScanner">Cancel & Close</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/html5-qrcode.min.js"></script>
<script>
let html5QrCode = null;
let currentScannerZoom = 1.6;
let scannerTrack = null;
let torchActive = false;

// Open Camera Scanner Modal
$('#btnOpenScanner').click(function() {
    const modalEl = document.getElementById('modalBarcodeScanner');
    const modalInstance = new bootstrap.Modal(modalEl);
    modalInstance.show();

    $('#scanStatus').html('<span class="spinner-border spinner-border-sm me-1"></span> Initializing optical sensor...').removeClass('text-danger text-success').addClass('text-warning');

    if (!html5QrCode) {
        html5QrCode = new Html5Qrcode("barcodeReader", {
            experimentalFeatures: {
                useBarCodeDetectorIfSupported: true
            }
        });
    }

    // Dynamic wide rectangular alignment box optimized for 1D hardware barcodes
    const config = { 
        fps: 25,
        qrbox: function(viewfinderWidth, viewfinderHeight) {
            const w = Math.floor(viewfinderWidth * 0.88);
            const h = Math.floor(Math.min(viewfinderHeight * 0.52, w * 0.44));
            return {
                width: Math.max(220, w),
                height: Math.max(100, h)
            };
        },
        aspectRatio: 1.333
    };

    html5QrCode.start(
        { facingMode: "environment" }, 
        config, 
        onBarcodeSuccess, 
        onBarcodeFailure
    ).then(() => {
        $('#scanStatus').html('<i class="bi bi-check-circle-fill text-success me-1"></i> Sensor active. Center barcode.').removeClass('text-warning').addClass('text-light');
        
        // Access underlying camera video track for native zoom and flashlight
        setTimeout(() => {
            detectAndApplyCapabilities();
        }, 300);
    }).catch(err => {
        console.error("Camera access error:", err);
        $('#scanStatus').html('<i class="bi bi-exclamation-triangle-fill me-1"></i> Camera permission denied or not available.').removeClass('text-warning').addClass('text-danger');
    });
});

function detectAndApplyCapabilities() {
    try {
        const videoEl = document.querySelector('#barcodeReader video');
        if (videoEl && videoEl.srcObject) {
            const tracks = videoEl.srcObject.getVideoTracks();
            if (tracks.length > 0) {
                scannerTrack = tracks[0];
                const caps = scannerTrack.getCapabilities ? scannerTrack.getCapabilities() : {};

                // Torch detection
                if (caps.torch) {
                    $('#btnToggleTorch').removeClass('d-none');
                } else {
                    $('#btnToggleTorch').addClass('d-none');
                }

                // Apply initial Auto-Zoom (1.6x)
                setScannerZoom(1.6);
            }
        }
    } catch (e) {
        console.warn("Camera capabilities detection:", e);
    }
}

function setScannerZoom(zoomVal) {
    currentScannerZoom = zoomVal;
    
    // Update zoom buttons visual state
    $('#scannerZoomGroup button').removeClass('btn-primary active fw-bold').addClass('btn-outline-light');
    if (zoomVal === 1.0) $('#zoomBtn1').addClass('btn-primary active fw-bold').removeClass('btn-outline-light');
    else if (zoomVal === 1.6) $('#zoomBtn16').addClass('btn-primary active fw-bold').removeClass('btn-outline-light');
    else if (zoomVal === 2.2) $('#zoomBtn22').addClass('btn-primary active fw-bold').removeClass('btn-outline-light');
    else if (zoomVal === 3.0) $('#zoomBtn30').addClass('btn-primary active fw-bold').removeClass('btn-outline-light');
    
    $('#zoomStatus').text('Zoom: ' + zoomVal + 'x' + (zoomVal === 1.6 ? ' (Auto)' : ''));

    // 1. Try Hardware Optical/Digital Camera Zoom if supported
    if (scannerTrack && typeof scannerTrack.getCapabilities === 'function') {
        const caps = scannerTrack.getCapabilities();
        if (caps.zoom) {
            const targetZoom = Math.min(Math.max(zoomVal, caps.zoom.min || 1), caps.zoom.max || 3);
            scannerTrack.applyConstraints({
                advanced: [{ zoom: targetZoom }]
            }).catch(e => {
                console.log("Hardware zoom not accepted, falling back to CSS transform");
            });
        }
    }

    // 2. Universal Digital Zoom via CSS Transform (smooth universal fallback for all webcams)
    const videoEl = document.querySelector('#barcodeReader video');
    if (videoEl) {
        videoEl.style.transform = `scale(${zoomVal})`;
        videoEl.style.transformOrigin = 'center center';
    }
}

function toggleScannerTorch() {
    if (!scannerTrack) return;
    try {
        const caps = scannerTrack.getCapabilities ? scannerTrack.getCapabilities() : {};
        if (caps.torch) {
            torchActive = !torchActive;
            scannerTrack.applyConstraints({
                advanced: [{ torch: torchActive }]
            }).then(() => {
                if (torchActive) {
                    $('#btnToggleTorch').addClass('btn-warning text-dark').removeClass('btn-outline-warning');
                } else {
                    $('#btnToggleTorch').removeClass('btn-warning text-dark').addClass('btn-outline-warning');
                }
            });
        }
    } catch (e) {
        console.warn("Torch toggle error:", e);
    }
}

function stopScanner() {
    torchActive = false;
    scannerTrack = null;
    if (html5QrCode && html5QrCode.isScanning) {
        html5QrCode.stop().then(() => {
            bootstrap.Modal.getInstance(document.getElementById('modalBarcodeScanner'))?.hide();
        }).catch(err => {
            bootstrap.Modal.getInstance(document.getElementById('modalBarcodeScanner'))?.hide();
        });
    } else {
        bootstrap.Modal.getInstance(document.getElementById('modalBarcodeScanner'))?.hide();
    }
}

$('#btnCloseScanner, #btnStopScanner').click(stopScanner);

function onBarcodeSuccess(decodedText, decodedResult) {
    $('#scanStatus').html('<i class="bi bi-check-all text-success me-1"></i> Barcode: <strong>' + decodedText + '</strong>').addClass('text-success');
    
    // Play short positive chirp sound feedback
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.frequency.setValueAtTime(880, audioCtx.currentTime); // A5 note
        osc.frequency.setValueAtTime(1174, audioCtx.currentTime + 0.06); // D6 note
        gain.gain.setValueAtTime(0.2, audioCtx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + 0.16);
        osc.start();
        osc.stop(audioCtx.currentTime + 0.16);
    } catch(e) {}

    // Lookup barcode and add directly to cart
    $.get('<?= BASE_URL ?>/ajax/products.php?action=search&term=' + encodeURIComponent(decodedText), function(res) {
        if (res.success && res.data.length > 0) {
            addToCart(res.data[0]);
            stopScanner();
        } else {
            $('#scanStatus').html('<i class="bi bi-x-circle text-danger me-1"></i> Item not found for barcode: ' + decodedText).addClass('text-danger');
        }
    }, 'json');
}

function onBarcodeFailure(error) {
    // Continuous scan attempt frame - silent
}
</script>

<!-- Wide Side Cart Offcanvas Panel -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasCart" style="width: 720px; max-width: 96vw;">
    <div class="offcanvas-header bg-dark text-white py-2 px-3">
        <h6 class="offcanvas-title fw-bold mb-0"><i class="bi bi-cart3 me-2 text-warning"></i>Expanded Invoice Cart</h6>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
    </div>
    <div class="offcanvas-body d-flex flex-column p-0">
        <div class="table-responsive flex-grow-1">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light sticky-top">
                    <tr>
                        <th>Item</th>
                        <th style="width: 120px;" class="text-center">Qty</th>
                        <th style="width: 150px;">Unit</th>
                        <th style="width: 130px;" class="text-end">Price</th>
                        <th style="width: 120px;" class="text-end">Total</th>
                        <th style="width: 45px;"></th>
                    </tr>
                </thead>
                <tbody id="wideCartBody">
                    <tr><td colspan="6" class="text-center py-4 text-muted"><?= __('empty_cart') ?></td></tr>
                </tbody>
            </table>
        </div>
        <div class="border-top p-3 bg-light d-flex justify-content-between align-items-center">
            <div class="fs-5 fw-bold">Grand Total: <span id="wideCartGrandTotal" class="text-primary"><?= CURRENCY ?> 0.00</span></div>
            <button type="button" class="btn btn-primary fw-bold px-4" data-bs-dismiss="offcanvas">Done / Back to Checkout</button>
        </div>
    </div>
</div>

<!-- Quick Add Customer Modal (Real-time Inside POS) -->
<div class="modal fade" id="modalPosQuickCustomer" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-person-plus-fill me-1 text-primary"></i> Add New Customer (نیا گاہک)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Customer Name *</label>
                    <input type="text" id="posNewCustName" class="form-control" placeholder="e.g. Bilal Contractors">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Phone</label>
                        <input type="text" id="posNewCustPhone" class="form-control" placeholder="03xx-xxxxxxx">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Type / Price Tier</label>
                        <select id="posNewCustType" class="form-select">
                            <option value="retail">Retail</option>
                            <option value="wholesale">Wholesale</option>
                            <option value="contractor">Contractor</option>
                        </select>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Credit Limit (<?= CURRENCY ?>)</label>
                        <input type="number" step="0.5" min="0" id="posNewCustLimit" class="form-control" value="0">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Address</label>
                        <input type="text" id="posNewCustAddr" class="form-control" placeholder="Optional">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm px-4" id="btnPosSaveCustomer"><i class="bi bi-save me-1"></i> Save & Select</button>
            </div>
        </div>
    </div>
</div>

<script>
$('#btnPosSaveCustomer').click(function() {
    const name = $('#posNewCustName').val().trim();
    if (!name) { alert('Customer name is required.'); return; }
    $(this).prop('disabled', true).text('Saving...');
    $.post('<?= BASE_URL ?>/ajax/customers.php', {
        action: 'quick_add',
        name: name,
        phone: $('#posNewCustPhone').val().trim(),
        customer_type: $('#posNewCustType').val(),
        credit_limit: $('#posNewCustLimit').val() || 0,
        address: $('#posNewCustAddr').val().trim()
    }, function(res) {
        $('#btnPosSaveCustomer').prop('disabled', false).html('<i class="bi bi-save me-1"></i> Save & Select');
        if (res.success) {
            const c = res.data;
            const label = c.name + (c.phone ? ' (' + c.phone + ')' : ' ()');
            const $opt = $(`<option value="${c.id}" data-balance="0" data-limit="${c.credit_limit}" data-is-walkin="0"></option>`).text(label);
            $('#customerId').append($opt).val(c.id).trigger('change');
            if (c.customer_type) {
                $('#priceTier').val(c.customer_type).trigger('change');
            }
            bootstrap.Modal.getInstance(document.getElementById('modalPosQuickCustomer')).hide();
            $('#posNewCustName, #posNewCustPhone, #posNewCustAddr').val('');
            $('#posNewCustLimit').val('0');
        } else {
            alert('Error: ' + res.message);
        }
    }, 'json');
});
</script>

<!-- Quick Add Custom Unit Modal (Inside POS) -->
<div class="modal fade" id="modalPosQuickUnit" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-rulers me-1 text-primary"></i> Create New Unit of Measurement</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Unit Name (English) *</label>
                    <input type="text" id="posNewUnitName" class="form-control" placeholder="e.g. Dozen, Packet, Centimeter, Roll">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Urdu / Alt Name</label>
                    <input type="text" id="posNewUnitNameUr" class="form-control text-end" placeholder="درجن، پیکٹ">
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Short Code *</label>
                        <input type="text" id="posNewUnitCode" class="form-control font-monospace" placeholder="e.g. dz, pkt, cm">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Step Increment</label>
                        <input type="number" step="0.1" id="posNewUnitStep" class="form-control" value="0.5">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btnPosSaveUnit"><i class="bi bi-save me-1"></i> Save Unit</button>
            </div>
        </div>
    </div>
</div>

<script>
$('#btnPosSaveUnit').click(function() {
    const name = $('#posNewUnitName').val().trim();
    const nameUr = $('#posNewUnitNameUr').val().trim();
    const code = $('#posNewUnitCode').val().trim();
    const step = parseFloat($('#posNewUnitStep').val()) || 0.5;
    if (!name) { alert('Unit name is required.'); return; }

    $.post('<?= BASE_URL ?>/ajax/products.php', {
        action: 'quick_add_unit',
        name: name,
        name_ur: nameUr,
        code: code,
        allow_decimal: 1,
        step_value: step
    }, function(res) {
        if (res.success) {
            allUnits.push({ id: res.data.id, name: res.data.name, name_ur: res.data.name_ur, code: res.data.code, allow_decimal: 1, step_value: step });
            bootstrap.Modal.getInstance(document.getElementById('modalPosQuickUnit')).hide();
            $('#posNewUnitName, #posNewUnitNameUr, #posNewUnitCode').val('');
            renderCart();
            alert('Unit "' + res.data.name + '" added and ready to use!');
        } else {
            alert('Error: ' + res.message);
        }
    }, 'json');
});
</script>

<!-- Mobile Sticky POS Bottom Bar -->
<div class="d-lg-none fixed-bottom bg-white border-top p-2 px-3 shadow-lg d-flex justify-content-between align-items-center" id="mobilePosBar" style="z-index: 1025;">
    <div>
        <small class="text-muted d-block" style="font-size: 0.725rem;">Total Payable (کل بل)</small>
        <span class="fw-bold fs-6 text-primary" id="mobileGrandTotal"><?= CURRENCY ?> 0.00</span>
    </div>
    <div>
        <a href="#paymentCard" class="btn btn-primary btn-sm px-3 fw-bold d-flex align-items-center gap-1">
            <span><?= __('checkout') ?: 'Checkout' ?></span>
            <i class="bi bi-arrow-down-circle"></i>
        </a>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
