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
