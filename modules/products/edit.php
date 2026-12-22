<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
require_permission('products');

$id = (int)($_GET['id'] ?? 0);
$stmt = $conn->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $id);
$stmt->execute();
$prod = $stmt->get_result()->fetch_assoc();

if (!$prod) {
    die("Product not found");
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = clean_input($_POST['code']);
    $barcode = clean_input($_POST['barcode']);
    $name = clean_input($_POST['name']);
    $name_ur = clean_input($_POST['name_ur']);
    $category_id = !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null;
    $brand_id = !empty($_POST['brand_id']) ? (int)$_POST['brand_id'] : null;
    $base_unit_id = (int)$_POST['base_unit_id'];
    $cost_price = (float)$_POST['cost_price'];
    $retail_price = (float)$_POST['retail_price'];
    $wholesale_price = (float)$_POST['wholesale_price'];
    $contractor_price = (float)$_POST['contractor_price'];
    $alert_quantity = (float)$_POST['alert_quantity'];
    $rack_location = clean_input($_POST['rack_location']);

    $stmt_up = $conn->prepare("UPDATE products SET code=?, barcode=?, name=?, name_ur=?, category_id=?, brand_id=?, base_unit_id=?, cost_price=?, retail_price=?, wholesale_price=?, contractor_price=?, alert_quantity=?, rack_location=? WHERE id=?");
    $stmt_up->bind_param("ssssiiidddddsi", $code, $barcode, $name, $name_ur, $category_id, $brand_id, $base_unit_id, $cost_price, $retail_price, $wholesale_price, $contractor_price, $alert_quantity, $rack_location, $id);

    if ($stmt_up->execute()) {
        // Save alternate product_units if submitted
        $conn->query("DELETE FROM product_units WHERE product_id = $id");
        if (!empty($_POST['alt_unit_id']) && is_array($_POST['alt_unit_id'])) {
            $pu_stmt = $conn->prepare("INSERT INTO product_units (product_id, unit_id, conversion_factor, unit_price, wholesale_price, contractor_price) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE conversion_factor = VALUES(conversion_factor), unit_price = VALUES(unit_price), wholesale_price = VALUES(wholesale_price), contractor_price = VALUES(contractor_price)");
            foreach ($_POST['alt_unit_id'] as $idx => $u_id) {
                $u_id = (int)$u_id;
                $factor = (float)($_POST['alt_conversion'][$idx] ?? 1);
                $u_price = isset($_POST['alt_unit_price'][$idx]) && $_POST['alt_unit_price'][$idx] !== '' ? (float)$_POST['alt_unit_price'][$idx] : null;
                $u_who = isset($_POST['alt_wholesale_price'][$idx]) && $_POST['alt_wholesale_price'][$idx] !== '' ? (float)$_POST['alt_wholesale_price'][$idx] : null;
                $u_con = isset($_POST['alt_contractor_price'][$idx]) && $_POST['alt_contractor_price'][$idx] !== '' ? (float)$_POST['alt_contractor_price'][$idx] : null;
                if ($u_id > 0 && $u_id !== $base_unit_id && $factor > 0) {
                    $pu_stmt->bind_param("iidddd", $id, $u_id, $factor, $u_price, $u_who, $u_con);
                    $pu_stmt->execute();
                }
            }
        }
        log_audit($conn, 'UPDATE_PRODUCT', $code, "Updated product $name");
        set_flash('success', 'Product updated successfully.');
        header("Location: " . BASE_URL . "/modules/products/index.php");
        exit;
    } else {
        $error = 'Error updating product: ' . $conn->error;
    }
}

$categories = $conn->query("SELECT * FROM categories ORDER BY name ASC");
$brands = $conn->query("SELECT * FROM brands ORDER BY name ASC");
$units = $conn->query("SELECT * FROM units ORDER BY name ASC");
$all_units_arr = [];
while ($ur = $units->fetch_assoc()) {
    $all_units_arr[] = $ur;
}
$product_units_res = $conn->query("SELECT pu.*, u.name as unit_name, u.code as unit_code FROM product_units pu JOIN units u ON pu.unit_id = u.id WHERE pu.product_id = $id ORDER BY pu.id ASC");
$product_units = [];
if ($product_units_res) {
    while ($pur = $product_units_res->fetch_assoc()) {
        $product_units[] = $pur;
    }
}

$page_title = 'Edit Product';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h4 class="fw-bold mb-0">Edit Product: <?= clean_input($prod['name']) ?></h4>
        <small class="text-muted">SKU: <?= clean_input($prod['code']) ?></small>
    </div>
    <a href="<?= BASE_URL ?>/modules/products/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i> Back to Products
    </a>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger py-2 small"><?= clean_input($error) ?></div>
<?php endif; ?>

<div class="card card-custom">
    <div class="card-body p-4">
        <form method="POST" action="">
            <div class="row g-3">
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold">Product Code / SKU *</label>
                    <input type="text" name="code" class="form-control" value="<?= clean_input($prod['code']) ?>" required>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label small fw-bold">Barcode</label>
                    <input type="text" name="barcode" class="form-control" value="<?= clean_input($prod['barcode']) ?>">
                </div>
                <div class="col-12 col-md-4">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Base Unit *</label>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-bs-toggle="modal" data-bs-target="#modalAddUnit">
                            <i class="bi bi-plus-circle me-1"></i>New Unit
                        </button>
                    </div>
                    <select name="base_unit_id" id="base_unit_id" class="form-select" required>
                        <?php foreach ($all_units_arr as $u): ?>
                            <option value="<?= $u['id'] ?>" <?= $prod['base_unit_id'] == $u['id'] ? 'selected' : '' ?>>
                                <?= clean_input($u['name']) ?> (<?= clean_input($u['name_ur']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Product Name (English) *</label>
                    <input type="text" name="name" class="form-control" value="<?= clean_input($prod['name']) ?>" required>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Product Name (Urdu)</label>
                    <input type="text" name="name_ur" class="form-control text-end" value="<?= clean_input($prod['name_ur']) ?>">
                </div>

                <div class="col-12 col-md-6">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Category</label>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-bs-toggle="modal" data-bs-target="#modalAddCategory">
                            <i class="bi bi-plus-circle me-1"></i>New Category
                        </button>
                    </div>
                    <select name="category_id" id="category_id" class="form-select">
                        <option value="">-- Select Category --</option>
                        <?php while ($c = $categories->fetch_assoc()): ?>
                            <option value="<?= $c['id'] ?>" <?= $prod['category_id'] == $c['id'] ? 'selected' : '' ?>><?= clean_input($c['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small fw-bold mb-0">Brand / Manufacturer</label>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-bs-toggle="modal" data-bs-target="#modalAddBrand">
                            <i class="bi bi-plus-circle me-1"></i>New Brand
                        </button>
                    </div>
                    <select name="brand_id" id="brand_id" class="form-select">
                        <option value="">-- None / Local --</option>
                        <?php while ($b = $brands->fetch_assoc()): ?>
                            <option value="<?= $b['id'] ?>" <?= $prod['brand_id'] == $b['id'] ? 'selected' : '' ?>><?= clean_input($b['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <hr class="my-3">
                <h6 class="fw-bold text-primary mb-2"><i class="bi bi-tag-fill me-1"></i> Minor (Base) Unit Pricing & Inventory Rules</h6>

                <div class="col-12 col-md-3">
                    <label class="form-label small fw-bold">Purchase Cost Price (<?= CURRENCY ?>)</label>
                    <input type="number" step="0.5" name="cost_price" id="baseCostPrice" class="form-control base-price-inp" value="<?= $prod['cost_price'] ?>" required>
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-bold">Retail Price (<?= CURRENCY ?>)</label>
                    <input type="number" step="0.5" name="retail_price" id="baseRetailPrice" class="form-control base-price-inp" value="<?= $prod['retail_price'] ?>" required>
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-bold">Wholesale Price (<?= CURRENCY ?>)</label>
                    <input type="number" step="0.5" name="wholesale_price" id="baseWholesalePrice" class="form-control base-price-inp" value="<?= $prod['wholesale_price'] ?>">
                </div>
                <div class="col-12 col-md-3">
                    <label class="form-label small fw-bold">Contractor Price (<?= CURRENCY ?>)</label>
                    <input type="number" step="0.5" name="contractor_price" id="baseContractorPrice" class="form-control base-price-inp" value="<?= $prod['contractor_price'] ?>">
                </div>

                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Low Stock Alert Level</label>
                    <input type="number" step="0.5" name="alert_quantity" class="form-control" value="<?= $prod['alert_quantity'] ?>">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label small fw-bold">Rack / Yard Location</label>
                    <input type="text" name="rack_location" class="form-control" value="<?= clean_input($prod['rack_location']) ?>">
                </div>

                <!-- Alternate Selling / Purchase Units -->
                <div class="col-12 mt-3">
                    <div class="border rounded p-3 bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                            <div>
                                <h6 class="fw-bold mb-0"><i class="bi bi-rulers me-1 text-primary"></i> Related Major / Alternate Units (میجر یونٹس)</h6>
                                <small class="text-muted">Only units added here (plus Base Unit) appear in POS & Purchase dropdowns. Typing Major rate auto-calculates Minor rate & vice versa.</small>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="addAltUnitRow()">
                                <i class="bi bi-plus-lg me-1"></i> Add Related Unit
                            </button>
                        </div>
                        <div id="altUnitsContainer">
                            <?php foreach ($product_units as $pu):
                                $f = (float)$pu['conversion_factor'];
                                $r_val = $pu['unit_price'] !== null ? (float)$pu['unit_price'] : round($prod['retail_price'] * $f, 2);
                                $w_val = isset($pu['wholesale_price']) && $pu['wholesale_price'] !== null ? (float)$pu['wholesale_price'] : round($prod['wholesale_price'] * $f, 2);
                                $c_val = isset($pu['contractor_price']) && $pu['contractor_price'] !== null ? (float)$pu['contractor_price'] : round($prod['contractor_price'] * $f, 2);
                            ?>
                                <div class="row g-2 align-items-end mb-2 p-2 bg-white border rounded alt-unit-row">
                                    <div class="col-md-3">
                                        <label class="form-label small fw-bold mb-1">Major Unit</label>
                                        <select name="alt_unit_id[]" class="form-select form-select-sm">
                                            <?php foreach ($all_units_arr as $u): ?>
                                                <option value="<?= $u['id'] ?>" <?= $pu['unit_id'] == $u['id'] ? 'selected' : '' ?>><?= clean_input($u['name']) ?> (<?= clean_input($u['code']) ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold mb-1">1 Major = ? Base</label>
                                        <input type="number" step="0.5" min="0.0001" name="alt_conversion[]" class="form-control form-control-sm alt-factor" value="<?= $f ?>" oninput="syncMajorFromBase(this.closest('.alt-unit-row'))" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold mb-1">Retail (<?= CURRENCY ?>)</label>
                                        <input type="number" step="0.5" name="alt_unit_price[]" class="form-control form-control-sm alt-retail" value="<?= $r_val ?>" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'retail')">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold mb-1">Wholesale</label>
                                        <input type="number" step="0.5" name="alt_wholesale_price[]" class="form-control form-control-sm alt-wholesale" value="<?= $w_val ?>" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'wholesale')">
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small fw-bold mb-1">Contractor</label>
                                        <input type="number" step="0.5" name="alt_contractor_price[]" class="form-control form-control-sm alt-contractor" value="<?= $c_val ?>" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'contractor')">
                                    </div>
                                    <div class="col-md-1 text-end">
                                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('.alt-unit-row').remove()"><i class="bi bi-trash"></i></button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            <script>
            function addAltUnitRow() {
                const options = `<?php foreach ($all_units_arr as $u): ?><option value="<?= $u['id'] ?>"><?= clean_input($u['name']) ?> (<?= clean_input($u['code']) ?>)</option><?php endforeach; ?>`;
                const factor = 12;
                const bRet = parseFloat(document.getElementById('baseRetailPrice').value) || 0;
                const bWho = parseFloat(document.getElementById('baseWholesalePrice').value) || 0;
                const bCon = parseFloat(document.getElementById('baseContractorPrice').value) || 0;
                const row = document.createElement('div');
                row.className = 'row g-2 align-items-end mb-2 p-2 bg-white border rounded alt-unit-row';
                row.innerHTML = `
                    <div class="col-md-3">
                        <label class="form-label small fw-bold mb-1">Major Unit</label>
                        <select name="alt_unit_id[]" class="form-select form-select-sm">${options}</select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold mb-1">1 Major = ? Base</label>
                        <input type="number" step="0.5" min="0.0001" name="alt_conversion[]" class="form-control form-control-sm alt-factor" value="${factor}" oninput="syncMajorFromBase(this.closest('.alt-unit-row'))" required>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold mb-1">Retail (<?= CURRENCY ?>)</label>
                        <input type="number" step="0.5" name="alt_unit_price[]" class="form-control form-control-sm alt-retail" value="${(bRet * factor).toFixed(2)}" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'retail')">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold mb-1">Wholesale</label>
                        <input type="number" step="0.5" name="alt_wholesale_price[]" class="form-control form-control-sm alt-wholesale" value="${(bWho * factor).toFixed(2)}" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'wholesale')">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold mb-1">Contractor</label>
                        <input type="number" step="0.5" name="alt_contractor_price[]" class="form-control form-control-sm alt-contractor" value="${(bCon * factor).toFixed(2)}" oninput="syncBaseFromMajor(this.closest('.alt-unit-row'), 'contractor')">
                    </div>
                    <div class="col-md-1 text-end">
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('.alt-unit-row').remove()"><i class="bi bi-trash"></i></button>
                    </div>`;
                document.getElementById('altUnitsContainer').appendChild(row);
            }

            function syncMajorFromBase(row) {
                const f = parseFloat(row.querySelector('.alt-factor').value) || 1;
                const bRet = parseFloat(document.getElementById('baseRetailPrice').value) || 0;
                const bWho = parseFloat(document.getElementById('baseWholesalePrice').value) || 0;
                const bCon = parseFloat(document.getElementById('baseContractorPrice').value) || 0;
                row.querySelector('.alt-retail').value = (bRet * f).toFixed(2);
                row.querySelector('.alt-wholesale').value = (bWho * f).toFixed(2);
                row.querySelector('.alt-contractor').value = (bCon * f).toFixed(2);
            }

            function syncBaseFromMajor(row, tier) {
                const f = parseFloat(row.querySelector('.alt-factor').value) || 1;
                if (f <= 0) return;
                if (tier === 'retail') {
                    const v = parseFloat(row.querySelector('.alt-retail').value) || 0;
                    document.getElementById('baseRetailPrice').value = (v / f).toFixed(2);
                } else if (tier === 'wholesale') {
                    const v = parseFloat(row.querySelector('.alt-wholesale').value) || 0;
                    document.getElementById('baseWholesalePrice').value = (v / f).toFixed(2);
                } else if (tier === 'contractor') {
                    const v = parseFloat(row.querySelector('.alt-contractor').value) || 0;
                    document.getElementById('baseContractorPrice').value = (v / f).toFixed(2);
                }
            }

            document.querySelectorAll('.base-price-inp').forEach(inp => {
                inp.addEventListener('input', () => {
                    document.querySelectorAll('.alt-unit-row').forEach(row => syncMajorFromBase(row));
                });
            });
            </script>

            <div class="mt-4 pt-3 border-top text-end">
                <button type="submit" class="btn btn-primary px-4 fw-semibold">
                    <i class="bi bi-check-lg me-1"></i> Update Product
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Quick Add Unit -->
<div class="modal fade" id="modalAddUnit" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-box-seam me-1 text-primary"></i> Add New Unit of Measurement</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Unit Name (English) *</label>
                    <input type="text" id="quickUnitName" class="form-control" placeholder="e.g. Bundle, Box, Meter, Kilogram" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Unit Name (Urdu)</label>
                    <input type="text" id="quickUnitNameUr" class="form-control text-end" placeholder="مثال: بنڈل، بوری، فٹ">
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label small fw-bold">Unit Code *</label>
                        <input type="text" id="quickUnitCode" class="form-control" placeholder="e.g. bdl, pc, kg">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-bold">Decimal Allowed</label>
                        <select id="quickUnitDecimal" class="form-select">
                            <option value="0">No (Whole numbers)</option>
                            <option value="1">Yes (Fractional, e.g. 2.5 kg)</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btnSaveQuickUnit"><i class="bi bi-save me-1"></i> Save Unit</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Quick Add Category -->
<div class="modal fade" id="modalAddCategory" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-grid me-1 text-primary"></i> Add New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Category Name (English) *</label>
                    <input type="text" id="quickCatName" class="form-control" placeholder="e.g. Electrical Cables & Switches" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Category Name (Urdu)</label>
                    <input type="text" id="quickCatNameUr" class="form-control text-end" placeholder="مثال: الیکٹریکل تاریں اور سوئچز">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btnSaveQuickCat"><i class="bi bi-save me-1"></i> Save Category</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Quick Add Brand -->
<div class="modal fade" id="modalAddBrand" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fs-6 fw-bold"><i class="bi bi-tag me-1 text-primary"></i> Add New Brand / Manufacturer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label small fw-bold">Brand Name (English) *</label>
                    <input type="text" id="quickBrandName" class="form-control" placeholder="e.g. Pak Cables, Fast Cables, Diamond" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Brand Name (Urdu)</label>
                    <input type="text" id="quickBrandNameUr" class="form-control text-end" placeholder="مثال: پاک کیبلز">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="btnSaveQuickBrand"><i class="bi bi-save me-1"></i> Save Brand</button>
            </div>
        </div>
    </div>
</div>

<script>
// Quick Add Unit AJAX
$('#btnSaveQuickUnit').click(function() {
    const name = $('#quickUnitName').val().trim();
    const nameUr = $('#quickUnitNameUr').val().trim();
    const code = $('#quickUnitCode').val().trim();
    const allowDecimal = $('#quickUnitDecimal').val();

    if (!name) {
        alert('Please enter unit name.');
        return;
    }

    $.post('<?= BASE_URL ?>/ajax/products.php', {
        action: 'quick_add_unit',
        name: name,
        name_ur: nameUr,
        code: code,
        allow_decimal: allowDecimal
    }, function(res) {
        if (res.success) {
            const opt = new Option(res.data.name + ' (' + res.data.name_ur + ')', res.data.id, true, true);
            $('#base_unit_id').append(opt).trigger('change');
            bootstrap.Modal.getInstance(document.getElementById('modalAddUnit')).hide();
            $('#quickUnitName').val('');
            $('#quickUnitNameUr').val('');
            $('#quickUnitCode').val('');
        } else {
            alert(res.message);
        }
    }, 'json');
});

// Quick Add Category AJAX
$('#btnSaveQuickCat').click(function() {
    const name = $('#quickCatName').val().trim();
    const nameUr = $('#quickCatNameUr').val().trim();

    if (!name) {
        alert('Please enter category name.');
        return;
    }

    $.post('<?= BASE_URL ?>/ajax/products.php', {
        action: 'quick_add_category',
        name: name,
        name_ur: nameUr
    }, function(res) {
        if (res.success) {
            const opt = new Option(res.data.name, res.data.id, true, true);
            $('#category_id').append(opt).trigger('change');
            bootstrap.Modal.getInstance(document.getElementById('modalAddCategory')).hide();
            $('#quickCatName').val('');
            $('#quickCatNameUr').val('');
        } else {
            alert(res.message);
        }
    }, 'json');
});

// Quick Add Brand AJAX
$('#btnSaveQuickBrand').click(function() {
    const name = $('#quickBrandName').val().trim();
    const nameUr = $('#quickBrandNameUr').val().trim();

    if (!name) {
        alert('Please enter brand name.');
        return;
    }

    $.post('<?= BASE_URL ?>/ajax/products.php', {
        action: 'quick_add_brand',
        name: name,
        name_ur: nameUr
    }, function(res) {
        if (res.success) {
            const opt = new Option(res.data.name, res.data.id, true, true);
            $('#brand_id').append(opt).trigger('change');
            bootstrap.Modal.getInstance(document.getElementById('modalAddBrand')).hide();
            $('#quickBrandName').val('');
            $('#quickBrandNameUr').val('');
        } else {
            alert(res.message);
        }
    }, 'json');
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
