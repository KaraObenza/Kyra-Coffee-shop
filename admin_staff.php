<?php
session_start();
include 'db_connect.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

$myId = intval($_SESSION['user_id'] ?? 0);
$meQ = $conn->query("SELECT username FROM users WHERE id = $myId");
$meRow = $meQ ? $meQ->fetch_assoc() : null;

// ================= MANAGE STAFF ACTIONS =================

// 1. Reset Password -> gagawa ng BAGONG temporary password (random) at ipapakita sa admin
if (isset($_POST['reset_password'])) {
    $id = intval($_POST['staff_id']);

    // Walang 0/O, 1/l/I para hindi malito kapag binabasa
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $newPass = '';
    for ($i = 0; $i < 8; $i++) $newPass .= $alphabet[random_int(0, strlen($alphabet) - 1)];

    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("UPDATE users SET password = ?, is_first_login = 1 WHERE id = ? AND role IN ('employee', 'rider')");
    $stmt->bind_param("si", $hash, $id);
    $stmt->execute();

    header('Content-Type: application/json; charset=utf-8');
    if ($stmt->affected_rows > 0) echo json_encode(['ok' => true, 'password' => $newPass]);
    else echo json_encode(['ok' => false, 'error' => 'Hindi na-update ang account.']);
    exit;
}

// 2. Toggle Active Status (Deactivate)
if (isset($_POST['toggle_status'])) {
    $id = intval($_POST['staff_id']);
    $current = intval($_POST['current_status']);
    $new = $current ? 0 : 1;
    $conn->query("UPDATE users SET is_verified = $new WHERE id = $id AND role IN ('employee', 'rider')");
    echo "success"; exit;
}

// ================= DATA =================
// Kasama na ang admin; ang sarili mong account ang unang lalabas
$staff = [];
$sr = $conn->query("SELECT * FROM users WHERE role IN ('employee', 'rider', 'admin') ORDER BY (id = $myId) DESC, created_at DESC");
if ($sr) while ($u = $sr->fetch_assoc()) $staff[] = $u;

// Bilang ng na-prepare na orders (general count: walang 'prepared_by' column sa orders)
$ordersPrepared = 0;
$op = $conn->query("SELECT COUNT(*) as c FROM orders WHERE status IN ('ready', 'delivered', 'out_for_delivery')");
if ($op) $ordersPrepared = (int)($op->fetch_assoc()['c'] ?? 0);

function render_staff_rows($conn, $list, $ordersPrepared, $myId) {
    if (!$list) {
        echo "<tr class='empty'><td colspan='5' style='text-align:center; color:#999; padding:30px;'>No staff found.</td></tr>";
        return;
    }
    $labels = ['admin' => 'Admin', 'rider' => 'Rider', 'employee' => 'Employee'];
    $icons  = ['admin' => 'bx-shield-quarter', 'rider' => 'bx-cycling', 'employee' => 'bx-id-card'];

    foreach ($list as $u) {
        $role = isset($labels[$u['role']]) ? $u['role'] : 'employee';
        $label = $labels[$role];
        $uid = intval($u['id']);
        $isMe = ($uid === $myId);
        $verified = !empty($u['is_verified']) ? 1 : 0;

        if ($role === 'rider') {
            $r = $conn->query("SELECT COUNT(*) as c FROM orders WHERE rider_id = $uid AND status = 'delivered'");
            $stat1 = $r ? (int)($r->fetch_assoc()['c'] ?? 0) : 0;
            $stat2 = '5.0';   // Placeholder: wala pang rider reviews
        } elseif ($role === 'employee') {
            $stat1 = $ordersPrepared;
            $stat2 = 'N/A';
        } else {
            $stat1 = 'N/A';
            $stat2 = 'N/A';
        }
        ?>
        <tr class="staff-row <?= $verified ? '' : 'suspended' ?>">
            <td data-label="Name">
                <span class="name-wrap">
                    <span class="clickable-name" data-act="profile" data-name="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>" data-role="<?= $label ?>" data-s1="<?= htmlspecialchars((string)$stat1, ENT_QUOTES) ?>" data-s2="<?= htmlspecialchars((string)$stat2, ENT_QUOTES) ?>">
                        <?= htmlspecialchars($u['username']) ?>
                    </span>
                    <?php if ($isMe): ?><span class="you-tag">You</span><?php endif; ?>
                </span>
            </td>
            <td data-label="Email" class="email-cell"><?= htmlspecialchars($u['email'] ?? '') ?></td>
            <td data-label="Role">
                <span class="role <?= $role ?>"><i class='bx <?= $icons[$role] ?>'></i> <?= $label ?></span>
            </td>
            <td data-label="Status">
                <?php if (!$verified): ?>
                    <span class="st st-off"><i class='bx bx-block'></i> Deactivate </span>
                <?php elseif ($role !== 'admin' && !empty($u['is_first_login'])): ?>
                    <span class="st st-pending"><i class='bx bx-time-five'></i> Pending Password</span>
                <?php else: ?>
                    <span class="st st-on"><i class='bx bx-check-circle'></i> Active</span>
                <?php endif; ?>
            </td>
            <td data-label="Actions">
                <div class="acts">
                    <?php if ($isMe): ?>
                        <a href="admin_profile.php" class="btn-act msg"><i class='bx bx-user-circle'></i> My Profile</a>
                    <?php elseif ($role === 'admin'): ?>
                        <a href="messages.php?user=<?= $uid ?>" class="btn-act msg"><i class='bx bx-message-rounded-dots'></i> Message</a>
                    <?php else: ?>
                        <a href="messages.php?user=<?= $uid ?>" class="btn-act msg"><i class='bx bx-message-rounded-dots'></i> Message</a>
                        <button type="button" class="btn-act reset" data-act="reset" data-id="<?= $uid ?>" data-name="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"><i class='bx bx-key'></i> Reset Password</button>
                        <button type="button" class="btn-act <?= $verified ? 'suspend' : 'activate' ?>" data-act="status" data-id="<?= $uid ?>" data-verified="<?= $verified ?>"><i class='bx <?= $verified ? 'bx-block' : 'bx-check' ?>'></i> <?= $verified ? 'Deactivate' : 'Activate' ?></button>
                    <?php endif; ?>
                </div>
            </td>
        </tr>
        <?php
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Accounts - Kylyn Café</title>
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

        /* ===== ROLE BADGE ===== */
        .role { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 20px; white-space: nowrap; }
        .role i { font-size: 14px; }
        .role.employee { background: #f1e9db; color: #8a6d3b; }
        .role.rider { background: #e3f2fd; color: #0984e3; }
        .role.admin { background: #161515; color: rgb(255, 250, 160); }

        /* ===== "YOU" TAG ===== */
        .name-wrap { display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .you-tag { display: inline-block; background: #CEB180; color: #fff; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 20px; vertical-align: middle; }

        .btn-create { background: #CEB180; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; font-size: 14px; }
        .btn-create:hover { background: #b89d6f; }

        /* ===== TABLE ===== */
        .card { overflow-x: auto; }
        .staff-table { width: 100%; border-collapse: collapse; }
        .staff-table th { font-size: 11px; text-transform: uppercase; color: #777; text-align: left; padding: 12px 14px; }
        .staff-table td { padding: 14px; font-size: 13px; border-top: 1px solid #f2f2f2; vertical-align: middle; }
        .staff-table tr.suspended td:not([data-label="Actions"]) { opacity: .5; }

        .clickable-name { cursor: pointer; color: #161515; font-weight: 700; text-decoration: underline; text-decoration-color: transparent; transition: 0.3s; }
        .clickable-name:hover { color: #CEB180; text-decoration-color: #CEB180; }

        .st { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 20px; white-space: nowrap; }
        .st i { font-size: 14px; }
        .st-on { background: #e8f8f5; color: #00b894; }
        .st-pending { background: #fff3cd; color: #b26a00; }
        .st-off { background: #fdeaea; color: #e74c3c; }

        .acts { display: flex; flex-wrap: wrap; gap: 6px; }
        .btn-act { display: inline-flex; align-items: center; gap: 5px; padding: 7px 12px; border-radius: 8px; border: 1px solid transparent; font-family: inherit; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; transition: 0.2s; white-space: nowrap; }
        .btn-act i { font-size: 15px; }
        .btn-act.msg { background: #161515; color: #fff; }
        .btn-act.msg:hover { background: #CEB180; }
        .btn-act.reset { background: #fff6e5; color: #c77700; border-color: #f5d9a8; }
        .btn-act.reset:hover { background: #f39c12; color: #fff; border-color: #f39c12; }
        .btn-act.suspend { background: #fff; color: #e74c3c; border-color: #f3c4c0; }
        .btn-act.suspend:hover { background: #e74c3c; color: #fff; border-color: #e74c3c; }
        .btn-act.activate { background: #e8f8f5; color: #00a383; border-color: #b9e8dd; }
        .btn-act.activate:hover { background: #00b894; color: #fff; border-color: #00b894; }
        /* Password box sa reset popup */
        .pw-box { margin-top: 12px; display: flex; align-items: center; justify-content: center; gap: 10px; flex-wrap: wrap; }
        .pw-code { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 22px; font-weight: 700; letter-spacing: 2px; background: #f5efe2; color: #161515; padding: 10px 16px; border-radius: 10px; user-select: all; }
        .pw-copy { background: #161515; color: #fff; border: none; border-radius: 8px; padding: 9px 14px; cursor: pointer; font-family: inherit; font-weight: 600; font-size: 13px; display: inline-flex; align-items: center; gap: 5px; }
        .pw-copy:hover { background: #CEB180; }
        .pw-note { font-size: 12px; color: #888; margin-top: 10px; }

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
            .btn-create { width: 100%; justify-content: center; box-sizing: border-box; }

            /* Table -> cards */
            .card { padding: 12px !important; background: transparent !important; box-shadow: none !important; }
            .staff-table, .staff-table tbody, .staff-table tr, .staff-table td { display: block; width: 100%; box-sizing: border-box; }
            .staff-table thead { display: none; }
            .staff-table tr { background: #fff; border: 1px solid #eee; border-radius: 14px; padding: 12px 14px; margin-bottom: 12px; }
            .staff-table td { border: none; padding: 5px 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
            .staff-table td::before { content: attr(data-label); font-size: 11px; font-weight: 700; text-transform: uppercase; color: #999; flex-shrink: 0; }
            .staff-table td[data-label="Actions"] { display: block; padding-top: 10px; margin-top: 6px; border-top: 1px dashed #eee; }
            .staff-table td[data-label="Actions"]::before { display: none; }
            .email-cell { word-break: break-all; text-align: right; }
            .staff-table tr.empty { text-align: center; }
            .staff-table tr.empty td { display: block; }
            .staff-table tr.empty td::before { display: none; }
            .acts { display: grid; grid-template-columns: 1fr 1fr; }
            .btn-act { justify-content: center; padding: 10px 8px; }
            .acts .msg { grid-column: 1 / -1; }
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
            <a href="admin_staff.php" class="active"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Employee Management</h1><p>Monitor, reset, or deactivate staff accounts.</p></div>
            <a href="admin_create_user.php" class="btn-create"><i class='bx bx-plus'></i> Create Account</a>
        </header>

        <div class="card">
            <table class="staff-table">
                <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody><?php render_staff_rows($conn, $staff, $ordersPrepared, $myId); ?></tbody>
            </table>
        </div>
    </main>

    <script src="notification.js"></script>
    <script>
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

        const staffTable = document.querySelector('.staff-table');
        paginate(staffTable, Array.from(staffTable.querySelectorAll('tr.staff-row')), 'staffPage');

        const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
        function post(data) {
            const fd = new FormData();
            Object.keys(data).forEach(k => fd.append(k, data[k]));
            return fetch('admin_staff.php', { method: 'POST', body: fd });
        }
        function fail(msg) { showNotification('error', 'Error', msg || 'May error. Subukan ulit.'); }

        // ===== PROFILE POPUP =====
        function viewProfile(username, role, stat1, stat2) {
            const statsHtml = role === 'Admin'
                ? `<p>Administrator account</p>`
                : role === 'Employee'
                    ? `<p><strong>Orders Prepared:</strong> ${esc(stat1)}</p>`
                    : `<p><strong>Deliveries Completed:</strong> ${esc(stat1)}</p><p><strong>Average Rating:</strong> ⭐ ${esc(stat2)} / 5</p>`;

            showNotification('info', `${username}'s Profile`, `Role: ${role}`, {
                buttons: [{ text: 'Close', type: 'secondary', action: 'close' }]
            });
            setTimeout(() => { const m = document.getElementById('notifMessage'); if (m) m.innerHTML = statsHtml; }, 50);
        }

        // ===== RESET PASSWORD (gagawa ng bagong password) =====
        function confirmReset(id, username) {
            showNotification('warning', 'Reset Password', `Gagawa ng BAGONG temporary password para kay ${username}. Hindi na gagana ang luma niyang password. Ipapakita ito sa iyo para maibigay mo sa kanya.`, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Reset', type: 'primary', action: () => {
                        post({ reset_password: 1, staff_id: id })
                            .then(r => r.json())
                            .then(d => {
                                if (!d.ok) { fail(d.error); return; }
                                showResetResult(username, d.password);
                            })
                            .catch(() => fail('Hindi ma-reach ang server.'));
                    }}
                ]
            });
        }

        function showResetResult(username, password) {
            // Maliit na delay para mapalitan ang naunang popup
            setTimeout(() => {
                showNotification('success', 'Password Reset', `Bagong password ni ${username}:`, {
                    buttons: [{ text: 'Done', type: 'primary', action: () => window.location.reload() }]
                });
                setTimeout(() => {
                    const m = document.getElementById('notifMessage');
                    if (!m) return;
                    m.innerHTML = `<div>Bagong password ni <strong>${esc(username)}</strong>:</div>
                        <div class="pw-box"><span class="pw-code">${esc(password)}</span>
                        <button type="button" class="pw-copy" id="pwCopy"><i class='bx bx-copy'></i> Copy</button></div>
                        <div class="pw-note">Ibigay ito sa kanya. Papalitan niya ito sa susunod na login. Hindi na ito makikita ulit.</div>`;
                    const btn = document.getElementById('pwCopy');
                    if (btn) btn.addEventListener('click', () => {
                        const done = () => { btn.innerHTML = "<i class='bx bx-check'></i> Copied"; };
                        if (navigator.clipboard) navigator.clipboard.writeText(password).then(done).catch(() => {});
                        else done();
                    });
                }, 60);
            }, 200);
        }

        // ===== DEACTIVATE / ACTIVATE =====
        function toggleStatus(id, currentStatus) {
            const action = currentStatus ? 'Deactivate' : 'Activate';
            showNotification('info', `${action} Account`, `Are you sure you want to ${action.toLowerCase()} this account?`, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: `Yes, ${action}`, type: 'primary', action: () => {
                        post({ toggle_status: 1, staff_id: id, current_status: currentStatus })
                            .then(r => r.text()).then(t => { if (t.trim() === 'success') window.location.reload(); else fail(); })
                            .catch(() => fail('Hindi ma-reach ang server.'));
                    }}
                ]
            });
        }

        // ===== BUTTON HANDLER (data attributes, safe sa quotes sa pangalan) =====
        document.addEventListener('click', e => {
            const el = e.target.closest('[data-act]');
            if (!el) return;
            const act = el.dataset.act;
            if (act === 'profile') viewProfile(el.dataset.name, el.dataset.role, el.dataset.s1, el.dataset.s2);
            else if (act === 'reset') confirmReset(+el.dataset.id, el.dataset.name);
            else if (act === 'status') toggleStatus(+el.dataset.id, +el.dataset.verified);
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