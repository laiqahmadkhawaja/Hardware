<?php if (isset($_SESSION['user_id'])): ?>
        </main>
    </div>
    <!-- Mobile Sidebar Backdrop -->
    <div class="sidebar-backdrop d-lg-none" id="sidebarBackdrop"></div>
<?php endif; ?>

<script src="<?= BASE_URL ?>/assets/vendor/datatables/jquery.dataTables.min.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>
<script>
// Auto-initialize DataTables on all listing/report tables
$(function() {
    if ($.fn.DataTable) {
        $('table.table-custom:not(.no-datatable), table.datatable:not(.no-datatable)').each(function() {
            const $tbl = $(this);
            if ($tbl.find('thead').length && $tbl.find('tbody').length) {
                // Remove static empty-state colspan row so DataTables handles empty state cleanly
                const $rows = $tbl.find('tbody tr');
                if ($rows.length === 1 && $rows.first().find('td[colspan]').length > 0) {
                    $tbl.find('tbody').empty();
                }
                $tbl.DataTable({
                    pageLength: 25,
                    lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                    order: [],
                    language: {
                        search: "",
                        searchPlaceholder: "Search table..."
                    }
                });
            }
        });
    }
});

// Global Payment Method -> Linked Financial Account filter
window.bindPaymentAccountFilter = function(methodSelector, accountSelector, containerSelector) {
    const $method = $(methodSelector);
    const $account = $(accountSelector);
    if (!$method.length || !$account.length) return;

    function syncAccounts(forceDefault) {
        const $opt = $method.find('option:selected');
        const accType = ($opt.data('account-type') || 'all').toString();
        const defAcc = ($opt.data('default-account') || '').toString();
        const reqAttr = $opt.attr('data-requires-account');
        const reqAcc = reqAttr !== undefined ? parseInt(reqAttr) : 1;
        const $wrap = containerSelector ? $(containerSelector) : $account.closest('[class*="col-"], .mb-3, .mb-2');

        if (reqAcc === 0 || accType === 'none') {
            $wrap.addClass('d-none');
            $account.prop('disabled', true).val('');
            return;
        }

        $wrap.removeClass('d-none');
        $account.prop('disabled', false);

        let firstMatchVal = null;
        let currentVisible = false;
        const curVal = ($account.val() || '').toString();

        $account.find('option').each(function() {
            const $o = $(this);
            const oType = ($o.data('account-type') || '').toString();
            const match = (accType === 'all' || oType === accType);
            $o.prop('hidden', !match).prop('disabled', !match);
            if (match) {
                if (firstMatchVal === null) firstMatchVal = $o.val();
                if ($o.val() === curVal) currentVisible = true;
            }
        });

        if (forceDefault || !currentVisible) {
            if (defAcc && $account.find('option[value="' + defAcc + '"]:not(:disabled)').length) {
                $account.val(defAcc);
            } else if (firstMatchVal !== null) {
                $account.val(firstMatchVal);
            } else {
                $account.val('');
            }
        }
    }

    $method.on('change', function() {
        syncAccounts(true);
    });
    syncAccounts(false);
};

$(function() {
    $('select[data-payment-filter-target]').each(function() {
        const target = $(this).data('payment-filter-target');
        const container = $(this).data('payment-filter-container') || null;
        window.bindPaymentAccountFilter(this, target, container);
    });
});

// Sidebar Toggle & Dismiss on Mobile
(function() {
    const toggle = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('appSidebar');
    const backdrop = document.getElementById('sidebarBackdrop');

    function closeSidebar() {
        sidebar?.classList.remove('show');
        backdrop?.classList.remove('show');
        document.body.style.overflow = '';
    }

    function openSidebar() {
        sidebar?.classList.add('show');
        backdrop?.classList.add('show');
        document.body.style.overflow = 'hidden';
    }

    toggle?.addEventListener('click', function(e) {
        e.stopPropagation();
        if (sidebar?.classList.contains('show')) {
            closeSidebar();
        } else {
            openSidebar();
        }
    });

    backdrop?.addEventListener('click', closeSidebar);

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && sidebar?.classList.contains('show')) {
            closeSidebar();
        }
    });
})();
</script>
</body>
</html>
