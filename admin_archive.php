<?php
session_start();
include 'db_connect.php';
require_once 'archive_helper.php';
require_once 'remit_badge.php';
ensure_archive_schema($conn);

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

function archive_json($arr) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr);
    exit;
}

// ================= ACTIONS =================
if (isset($_POST['restore_archive'])) {
    archive_json(archive_restore($conn, intval($_POST['id'] ?? 0)));
}
if (isset($_POST['purge_archive'])) {
    archive_json(archive_purge($conn, intval($_POST['id'] ?? 0)));
}

// ================= DATA =================
$tabs = [
    'product'    => ['label' => 'Products',  'icon' => 'bx-coffee-togo', 'empty' => 'No archived products.'],
    'addon'      => ['label' => 'Add-ons',   'icon' => 'bx-plus-circle', 'empty' => 'No archived add-ons.'],
    'ingredient' => ['label' => 'Inventory', 'icon' => 'bx-box',         'empty' => 'No archived inventory items.'],
    'expense'    => ['label' => 'Expenses',  'icon' => 'bx-wallet',      'empty' => 'No archived expenses.'],
];

$items = array_fill_keys(array_keys($tabs), []);
$res = $conn->query("SELECT * FROM archived_items ORDER BY archived_at DESC");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        if (isset($items[$r['entity_type']])) $items[$r['entity_type']][] = $r;
    }
}

$activeTab = $_GET['tab'] ?? 'product';
if (!isset($tabs[$activeTab])) $activeTab = 'product';

function render_archive_rows($list, $type, $emptyText) {
    ?>
    <div class="card">
        <table class="arch-table">
            <thead><tr><th>Item</th><th>Details</th><th>Archived On</th><th>Archived By</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($list as $a):
                $data = json_decode($a['item_data'], true) ?: [];
                $s = archive_summary($type, $data);
                $name = $a['item_name'];
            ?>
                <tr class="arch-row" data-search="<?= htmlspecialchars(strtolower($name . ' ' . strip_tags($s['detail']))) ?>">
                    <td data-label="Item">
                        <div class="item-cell">
                            <?php if ($s['thumb']): ?>
                                <img src="<?= htmlspecialchars($s['thumb']) ?>" class="thumb" alt="">
                            <?php endif; ?>
                            <strong><?= htmlspecialchars($name) ?></strong>
                        </div>
                    </td>
                    <td data-label="Details"><?= $s['detail'] ?></td>
                    <td data-label="Archived On"><?= date('M d, Y h:i A', strtotime($a['archived_at'])) ?></td>
                    <td data-label="Archived By"><?= htmlspecialchars($a['archived_by'] ?: '—') ?></td>
                    <td data-label="Actions">
                        <div class="acts">
                            <button type="button" class="btn-act restore" data-act="restore" data-id="<?= intval($a['id']) ?>" data-name="<?= htmlspecialchars($name, ENT_QUOTES) ?>"><i class='bx bx-undo'></i> Restore</button>
                            <button type="button" class="btn-act purge" data-act="purge" data-id="<?= intval($a['id']) ?>" data-name="<?= htmlspecialchars($name, ENT_QUOTES) ?>"><i class='bx bx-trash'></i> Delete Forever</button>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
                <tr class="empty-row" style="<?= $list ? 'display:none;' : '' ?>">
                    <td colspan="5" data-default="<?= htmlspecialchars($emptyText) ?>"><?= htmlspecialchars($emptyText) ?></td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Archive - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng ibang pages) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }

        /* ===== TABS ===== */
        .tabs-container { display: flex; gap: 10px; margin-bottom: 16px; overflow-x: auto; padding-bottom: 5px; -webkit-overflow-scrolling: touch; }
        .tab-btn { padding: 10px 20px; background: #fff; border: 1px solid #ddd; border-radius: 30px; cursor: pointer; font-weight: 600; color: #666; transition: 0.3s; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px; font-family: inherit; font-size: 14px; }
        .tab-btn:hover { background: #f5efe2; }
        .tab-btn.active { background: #CEB180; color: #fff; border-color: #CEB180; box-shadow: 0 4px 10px rgba(206,177,128,0.3); }
        .tab-btn .count { background: rgba(0,0,0,0.08); border-radius: 20px; padding: 1px 8px; font-size: 11px; }
        .tab-btn.active .count { background: rgba(255,255,255,0.3); }
        .tab-content { display: none; }
        .tab-content.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        /* ===== TOOLBAR ===== */
        .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
        .info-note { display: inline-flex; align-items: center; gap: 8px; background: #f5efe2; color: #7a6540; border-radius: 10px; padding: 9px 14px; font-size: 12px; line-height: 1.4; }
        .info-note i { font-size: 17px; color: #CEB180; flex-shrink: 0; }
        .search-box { position: relative; min-width: 260px; }
        .search-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #aaa; font-size: 18px; }
        .search-box input { width: 100%; box-sizing: border-box; padding: 10px 14px 10px 38px; border: 1px solid #ddd; border-radius: 30px; font-family: inherit; font-size: 13px; outline: none; background: #fff; transition: 0.2s; }
        .search-box input:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.2); }

        /* ===== TABLE ===== */
        .card { overflow-x: auto; }
        .arch-table { width: 100%; border-collapse: collapse; }
        .arch-table th { font-size: 11px; text-transform: uppercase; color: #777; text-align: left; padding: 12px 14px; white-space: nowrap; }
        .arch-table td { padding: 14px; font-size: 13px; border-top: 1px solid #f2f2f2; vertical-align: middle; }
        .arch-table tr.empty-row td { text-align: center; color: #999; padding: 34px; }
        .item-cell { display: flex; align-items: center; gap: 10px; }
        .thumb { width: 40px; height: 40px; border-radius: 6px; object-fit: cover; border: 1px solid #eee; flex-shrink: 0; }

        .acts { display: flex; flex-wrap: wrap; gap: 6px; }
        .btn-act { display: inline-flex; align-items: center; gap: 5px; padding: 7px 12px; border-radius: 8px; border: 1px solid transparent; font-family: inherit; font-size: 12px; font-weight: 600; cursor: pointer; transition: 0.2s; white-space: nowrap; }
        .btn-act i { font-size: 15px; }
        .btn-act.restore { background: #e8f8f5; color: #00a383; border-color: #b9e8dd; }
        .btn-act.restore:hover { background: #00b894; color: #fff; border-color: #00b894; }
        .btn-act.purge { background: transparent; color: #999; }
        .btn-act.purge:hover { background: #fdeaea; color: #e74c3c; }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 768px) {
            .sidebar { position: fixed !important; top: 0 !important; left: 0 !important; width: 260px !important; max-width: 82vw !important; height: 100vh !important; height: 100dvh !important; overflow-y: auto !important; overflow-x: hidden !important; padding-bottom: 30px !important; box-sizing: border-box; transform: translateX(-100%); transition: transform 0.3s ease; z-index: 2000 !important; -webkit-overflow-scrolling: touch; }
            .sidebar.active { transform: translateX(0); box-shadow: 4px 0 25px rgba(0,0,0,0.4); }
            .sidebar-brand { font-size: 22px !important; justify-content: flex-start !important; padding: 22px 25px !important; }
            .sidebar-brand span { display: inline !important; }
            .sidebar-menu { padding: 0 0 20px !important; }
            .sidebar-menu a { font-size: 14px !important; justify-content: flex-start !important; text-align: left !important; padding: 12px 25px !important; gap: 12px !important; }
            .sidebar-menu a i { font-size: 20px !important; margin: 0 !important; }
            .menu-label { display: block !important; font-size: 11px !important; text-align: left !important; padding: 0 25px !important; }
            button.logout-link { padding: 12px 25px !important; }

            .mobile-header { display: flex; }
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 80px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }
            .topbar { flex-direction: column !important; align-items: flex-start !important; gap: 12px; }
            .topbar-left h1 { font-size: 22px; }
            .topbar-left p { font-size: 13px; }

            .toolbar { flex-direction: column; align-items: stretch; }
            .search-box { min-width: 0; width: 100%; }
            .search-box input { font-size: 16px; }

            /* Table -> cards */
            .card { padding: 12px !important; background: transparent !important; box-shadow: none !important; }
            .arch-table, .arch-table tbody, .arch-table tr, .arch-table td { display: block; width: 100%; box-sizing: border-box; }
            .arch-table thead { display: none; }
            .arch-table tr { background: #fff; border: 1px solid #eee; border-radius: 14px; padding: 12px 14px; margin-bottom: 12px; }
            .arch-table td { border: none; padding: 5px 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; text-align: right; }
            .arch-table td::before { content: attr(data-label); font-size: 11px; font-weight: 700; text-transform: uppercase; color: #999; flex-shrink: 0; text-align: left; }
            .arch-table td[data-label="Item"] { justify-content: flex-start; padding-bottom: 8px; margin-bottom: 4px; border-bottom: 1px dashed #eee; text-align: left; }
            .arch-table td[data-label="Item"]::before { display: none; }
            .arch-table td[data-label="Actions"] { display: block; padding-top: 10px; margin-top: 6px; border-top: 1px dashed #eee; }
            .arch-table td[data-label="Actions"]::before { display: none; }
            .arch-table tr.empty-row td { display: block; text-align: center; }
            .arch-table tr.empty-row td::before { display: none; }
            .acts { display: grid; grid-template-columns: 1fr 1fr; }
            .btn-act { justify-content: center; padding: 10px 8px; }
        }
        /* ===== PAGINATION ===== */
        .pager { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-top: 15px; position: sticky; left: 0; }
        .pager-info { font-size: 12px; color: #888; }
        .pager-btns { display: flex; gap: 5px; flex-wrap: wrap; }
        .pager-btns button { min-width: 34px; height: 34px; padding: 0 10px; border: 1px solid #ddd; background: #fff; color: #666; border-radius: 8px; cursor: pointer; font-family: inherit; font-size: 13px; font-weight: 600; transition: 0.2s; }
        .pager-btns button:hover:not(:disabled):not(.active) { background: #f5efe2; }
        .pager-btns button.active { background: #CEB180; border-color: #CEB180; color: #fff; }
        .pager-btns button:disabled { opacity: 0.4; cursor: default; }
        .pager-dots { align-self: center; color: #999; padding: 0 3px; }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
        <a href="admin_dashboard.php" class="logo">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </a>
        
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="./logo.png" alt="Kylyn Logo">
            Kylyn<span>Cafe</span>
        </div>
        <div class="sidebar-menu">
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php" class="active"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Archive</h1><p>Items you archived. Restore them anytime or delete them for good.</p></div>
        </header>

        <div class="tabs-container">
            <?php foreach ($tabs as $key => $t): ?>
                <button type="button" class="tab-btn <?= $key === $activeTab ? 'active' : '' ?>" data-tab="<?= $key ?>" onclick="openTab(event, '<?= $key ?>')">
                    <i class='bx <?= $t['icon'] ?>'></i> <?= $t['label'] ?> <span class="count"><?= count($items[$key]) ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="toolbar">
            <div class="info-note"><i class='bx bx-info-circle'></i><span>Restoring brings the item back exactly as it was. "Delete Forever" cannot be undone.</span></div>
            <div class="search-box">
                <i class='bx bx-search'></i>
                <input type="text" id="searchInput" placeholder="Search archived items..." autocomplete="off">
            </div>
        </div>

        <?php foreach ($tabs as $key => $t): ?>
            <div id="tab-<?= $key ?>" class="tab-content <?= $key === $activeTab ? 'active' : '' ?>">
                <?php render_archive_rows($items[$key], $key, $t['empty']); ?>
            </div>
        <?php endforeach; ?>
    </main>

    <script src="notification.js"></script>
    <script>
        let currentTab = <?= json_encode($activeTab) ?>;

        // ===== MOBILE SIDEBAR =====
        function toggleSidebar() {
            const open = document.getElementById('sidebar').classList.toggle('active');
            document.getElementById('sidebarOverlay').classList.toggle('active', open);
            document.body.classList.toggle('no-scroll', open);
        }
        function closeSidebar() {
            document.getElementById('sidebar').classList.remove('active');
            document.getElementById('sidebarOverlay').classList.remove('active');
            document.body.classList.remove('no-scroll');
        }
        document.querySelectorAll('#sidebar a').forEach(a => a.addEventListener('click', closeSidebar));
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSidebar(); });
        window.addEventListener('resize', () => { if (window.innerWidth > 768) closeSidebar(); });
        if (typeof confirmLogout !== 'function') {
            window.confirmLogout = function () { if (confirm('Are you sure you want to log out?')) window.location.href = 'logout.php'; };
        }

        // ===== PAGINATION (10 bawat page) =====
        // rows = mga row na pasok sa search / filter; reset = bumalik sa page 1
        function paginate(table, rows, key, reset) {
            const PER_PAGE = 10;
            let pager = table.nextElementSibling;
            if (!pager || !pager.classList.contains('pager')) {
                pager = document.createElement('div');
                pager.className = 'pager';
                table.after(pager);
            }
            let page = 1;
            try { if (!reset) page = parseInt(sessionStorage.getItem(key), 10) || 1; } catch (e) {}

            function button(label, target, disabled, active) {
                const b = document.createElement('button');
                b.type = 'button';
                b.textContent = label;
                b.disabled = disabled;
                if (active) b.className = 'active';
                b.addEventListener('click', () => show(target));
                return b;
            }

            function show(p) {
                const total = Math.max(1, Math.ceil(rows.length / PER_PAGE));
                page = Math.min(Math.max(p, 1), total);
                try { sessionStorage.setItem(key, page); } catch (e) {}

                const start = (page - 1) * PER_PAGE;
                const end = Math.min(start + PER_PAGE, rows.length);
                rows.forEach((r, i) => r.style.display = (i >= start && i < end) ? '' : 'none');

                // Walang pager kung 10 pababa lang
                pager.style.display = rows.length > PER_PAGE ? '' : 'none';

                const info = document.createElement('span');
                info.className = 'pager-info';
                info.textContent = 'Showing ' + (start + 1) + '-' + end + ' of ' + rows.length;

                const btns = document.createElement('div');
                btns.className = 'pager-btns';
                btns.appendChild(button('Prev', page - 1, page === 1));
                let last = 0;
                for (let n = 1; n <= total; n++) {
                    if (n !== 1 && n !== total && Math.abs(n - page) > 1) continue;
                    if (n - last > 1) {
                        const dots = document.createElement('span');
                        dots.className = 'pager-dots';
                        dots.textContent = '...';
                        btns.appendChild(dots);
                    }
                    btns.appendChild(button(n, n, false, n === page));
                    last = n;
                }
                btns.appendChild(button('Next', page + 1, page === total));
                pager.replaceChildren(info, btns);
            }
            show(page);
        }

        // ===== TABS + SEARCH =====
        function openTab(evt, name) {
            currentTab = name;
            document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
            document.getElementById('tab-' + name).classList.add('active');
            evt.currentTarget.classList.add('active');
            applySearch();
        }

        function applySearch(reset) {
            const q = document.getElementById('searchInput').value.trim().toLowerCase();
            const pane = document.getElementById('tab-' + currentTab);
            const rows = pane.querySelectorAll('tr.arch-row');
            const matched = [];
            rows.forEach(tr => {
                const show = !q || tr.dataset.search.includes(q);
                tr.style.display = show ? '' : 'none';
                if (show) matched.push(tr);
            });
            paginate(pane.querySelector('.arch-table'), matched, 'archPage-' + currentTab, reset === true);
            const visible = matched.length;
            const empty = pane.querySelector('tr.empty-row');
            const cell = empty.querySelector('td');
            if (visible === 0) {
                cell.textContent = rows.length === 0 ? cell.dataset.default : 'No items match your search.';
                empty.style.display = '';
            } else {
                empty.style.display = 'none';
            }
        }
        document.getElementById('searchInput').addEventListener('input', () => applySearch(true));
        applySearch();

        // ===== ACTIONS =====
        function post(data) {
            const fd = new FormData();
            Object.keys(data).forEach(k => fd.append(k, data[k]));
            return fetch('admin_archive.php', { method: 'POST', body: fd });
        }
        function fail(msg) { showNotification('error', 'Error', msg || 'Something went wrong. Please try again.'); }
        function reloadTab() { window.location.href = 'admin_archive.php?tab=' + encodeURIComponent(currentTab); }

        function confirmRestore(id, name) {
            showNotification('info', 'Restore Item', `Restore "${name}"? It will go back to where it came from.`, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Restore', type: 'primary', action: () => {
                        post({ restore_archive: 1, id: id })
                            .then(r => r.json())
                            .then(d => {
                                if (!d.ok) { fail(d.error); return; }
                                showNotification('success', 'Restored!', d.note || `"${name}" has been restored.`, {
                                    buttons: [{ text: 'OK', type: 'primary', action: reloadTab }]
                                });
                            })
                            .catch(() => fail('Cannot reach the server.'));
                    }}
                ]
            });
        }

        function confirmPurge(id, name) {
            showNotification('error', 'Delete Forever', `Permanently delete "${name}"? This cannot be undone.`, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Delete Forever', type: 'primary', action: () => {
                        post({ purge_archive: 1, id: id })
                            .then(r => r.json())
                            .then(d => { if (d.ok) reloadTab(); else fail(d.error); })
                            .catch(() => fail('Cannot reach the server.'));
                    }}
                ]
            });
        }

        document.addEventListener('click', e => {
            const el = e.target.closest('[data-act]');
            if (!el) return;
            if (el.dataset.act === 'restore') confirmRestore(+el.dataset.id, el.dataset.name);
            else if (el.dataset.act === 'purge') confirmPurge(+el.dataset.id, el.dataset.name);
        });

        // ===== SIDEBAR NOTIF =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php').then(res => res.json()).then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            }).catch(err => console.log("Notif error:", err));
        }
        checkSidebarNotif(); setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>