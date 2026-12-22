<?php
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

check_auth();
if (!has_permission('units') && !has_permission('products')) {
    require_permission('units');
}

$error = '';

// Create Unit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_unit') {
    $name = clean_input($_POST['name'] ?? '');
    $name_ur = clean_input($_POST['name_ur'] ?? '');
    $code = strtolower(clean_input($_POST['code'] ?? ''));
    $allow_decimal = isset($_POST['allow_decimal']) ? 1 : 0;
    $step_value = (float)($_POST['step_value'] ?? 0.5);
    if ($step_value <= 0) $step_value = 0.5;

    if (empty($name) || empty($code)) {
        $error = 'Unit name and short code are required.';
    } else {
        if (empty($name_ur)) $name_ur = $name;
        $chk = $conn->prepare("SELECT id FROM units WHERE code = ? LIMIT 1");
        $chk->bind_param("s", $code);
        $chk->execute();
        if ($chk->get_result()->num_rows > 0) {
            $error = "Unit code '$code' already exists.";
        } else {
            $stmt = $conn->prepare("INSERT INTO units (name, name_ur, code, allow_decimal, step_value) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssid", $name, $name_ur, $code, $allow_decimal, $step_value);
            if ($stmt->execute()) {
                log_audit($conn, 'CREATE_UNIT', $code, "Created unit: $name ($code)");
                set_flash('success', "Unit '$name' created successfully.");
                header("Location: " . BASE_URL . "/modules/units/index.php");
                exit;
            } else {
                $error = 'Database error: ' . $conn->error;
            }
        }
    }
}

// Update Unit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_unit') {
    $unit_id = (int)($_POST['unit_id'] ?? 0);
    $name = clean_input($_POST['name'] ?? '');
    $name_ur = clean_input($_POST['name_ur'] ?? '');
    $code = strtolower(clean_input($_POST['code'] ?? ''));
    $allow_decimal = isset($_POST['allow_decimal']) ? 1 : 0;
    $step_value = (float)($_POST['step_value'] ?? 0.5);
    if ($step_value <= 0) $step_value = 0.5;

    if ($unit_id <= 0 || empty($name) || empty($code)) {
        $error = 'Valid unit ID, name and code are required.';
    } else {
        if (empty($name_ur)) $name_ur = $name;
        $stmt = $conn->prepare("UPDATE units SET name = ?, name_ur = ?, code = ?, allow_decimal = ?, step_value = ? WHERE id = ?");
        $stmt->bind_param("sssidi", $name, $name_ur, $code, $allow_decimal, $step_value, $unit_id);
        if ($stmt->execute()) {
            log_audit($conn, 'UPDATE_UNIT', $code, "Updated unit #$unit_id ($name)");
            set_flash('success', "Unit '$name' updated successfully.");
            header("Location: " . BASE_URL . "/modules/units/index.php");
            exit;
        } else {
            $error = 'Database error: ' . $conn->error;
        }
    }
}

// Delete Unit
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    if (!can_delete_records()) {
        set_flash('error', 'You do not have permission to delete units.');
        header("Location: " . BASE_URL . "/modules/units/index.php");
        exit;
    }
    $del_id = (int)$_GET['id'];
    $used = $conn->query("SELECT COUNT(*) as cnt FROM products WHERE base_unit_id = $del_id")->fetch_assoc()['cnt'];
    if ($used > 0) {
        set_flash('error', "Cannot delete unit: it is assigned as base unit to $used product(s).");
    } else {
        $conn->query("DELETE FROM units WHERE id = $del_id");
        log_audit($conn, 'DELETE_UNIT', "UNIT-$del_id", "Deleted unit #$del_id");
        set_flash('success', 'Unit deleted successfully.');
    }
    header("Location: " . BASE_URL . "/modules/units/index.php");
    exit;
}

$units = $conn->query("SELECT u.*, (SELECT COUNT(*) FROM products p WHERE p.base_unit_id = u.id) as product_count FROM units u ORDER BY u.name ASC");

$page_title = 'Units Management';
include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="fw-bold mb-0"><i class="bi bi-rulers me-1 text-primary"></i> Units Management (یونٹس)</h4>
        <small class="text-muted">Create and manage any measurement unit (Piece, Dozen, Packet, Kg, Meter, Centimeter, Roll, etc.)</small>
    </div>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#modalAddUnit">
        <i class="bi bi-plus-circle me-1"></i> Add Custom Unit
    </button>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger py-2 small"><?= clean_input($error) ?></div>
<?php endif; ?>

<div class="card card-custom">
    <div class="table-responsive">
        <table class="table table-hover table-custom align-middle mb-0">
            <thead>
                <tr>
                    <th>Unit Name</th>
                    <th>Urdu / Alt Name</th>
                    <th>Short Code</th>
                    <th>Qty Step</th>
                    <th>Decimal Allowed</th>
                    <th>Products Using</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($u = $units->fetch_assoc()): ?>
                    <tr>
                        <td class="fw-bold"><?= clean_input($u['name']) ?></td>
                        <td><?= clean_input($u['name_ur']) ?></td>
                        <td><span class="badge bg-light text-dark border font-monospace"><?= clean_input($u['code']) ?></span></td>
                        <td class="font-monospace"><?= (float)($u['step_value'] ?? 0.5) ?></td>
                        <td>
                            <span class="badge <?= $u['allow_decimal'] ? 'bg-success-subtle text-success' : 'bg-secondary-subtle text-secondary' ?>">
                                <?= $u['allow_decimal'] ? 'Yes' : 'No' ?>
                            </span>
                        </td>
                        <td><span class="badge bg-primary-subtle text-primary"><?= (int)$u['product_count'] ?></span></td>
                        <td class="text-end text-nowrap">
                            <?php if (can_edit_records()): ?>
                                <button type="button" class="btn btn-sm btn-light border" onclick='editUnit(<?= json_encode($u) ?>)' title="Edit Unit">
                                    <i class="bi bi-pencil"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (can_delete_records() && (int)$u['product_count'] === 0): ?>
                                <a href="?action=delete&id=<?= $u['id'] ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this unit?')" title="Delete Unit">
                                    <i class="bi bi-trash"></i>
                                </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Unit Modal -->
<div class="modal fade" id="modalAddUnit" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="create_unit">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Add Custom Unit</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Unit Name (English) *</label>
                        <input type="text" name="name" class="form-control" placeholder="e.g. Dozen, Meter, Packet, Centimeter" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Urdu / Secondary Name</label>
                        <input type="text" name="name_ur" class="form-control text-end" placeholder="e.g. درجن، میٹر">
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Short Code *</label>
                            <input type="text" name="code" class="form-control font-monospace" placeholder="e.g. dz, m, pkt, cm" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Input Step Increment</label>
                            <input type="number" step="0.1" min="0.1" name="step_value" class="form-control" value="0.5" required>
                        </div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="allow_decimal" id="addAllowDecimal" checked>
                        <label class="form-check-label small fw-semibold" for="addAllowDecimal">Allow decimal quantities (e.g. 0.5, 1.5, 2.5)</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm px-4">Save Unit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Unit Modal -->
<div class="modal fade" id="modalEditUnit" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="">
                <input type="hidden" name="action" value="update_unit">
                <input type="hidden" name="unit_id" id="editUnitId">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold">Edit Unit</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Unit Name (English) *</label>
                        <input type="text" name="name" id="editUnitName" class="form-control" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Urdu / Secondary Name</label>
                        <input type="text" name="name_ur" id="editUnitNameUr" class="form-control text-end">
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label small fw-bold">Short Code *</label>
                            <input type="text" name="code" id="editUnitCode" class="form-control font-monospace" required>
                        </div>
                        <div class="col-6">
                            <label class="form-label small fw-bold">Input Step Increment</label>
                            <input type="number" step="0.1" min="0.1" name="step_value" id="editUnitStep" class="form-control" required>
                        </div>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="allow_decimal" id="editAllowDecimal">
                        <label class="form-check-label small fw-semibold" for="editAllowDecimal">Allow decimal quantities</label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm px-4">Update Unit</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function editUnit(u) {
    document.getElementById('editUnitId').value = u.id;
    document.getElementById('editUnitName').value = u.name;
    document.getElementById('editUnitNameUr').value = u.name_ur || '';
    document.getElementById('editUnitCode').value = u.code;
    document.getElementById('editUnitStep').value = parseFloat(u.step_value || 0.5);
    document.getElementById('editAllowDecimal').checked = parseInt(u.allow_decimal) === 1;
    new bootstrap.Modal(document.getElementById('modalEditUnit')).show();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
