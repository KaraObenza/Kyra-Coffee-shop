<?php
session_start();
include 'db_connect.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}

// ================= AUTO-ADD BLOCK COLUMNS (isang beses lang tatakbo) =================
$blockCols = [
    'is_blocked'     => "TINYINT(1) NOT NULL DEFAULT 0",
    'block_reason'   => "TEXT NULL",
    'block_evidence' => "TEXT NULL",
    'blocked_at'     => "DATETIME NULL",
];
foreach ($blockCols as $col => $def) {
    $chk = $conn->query("SHOW COLUMNS FROM users LIKE '$col'");
    if ($chk && $chk->num_rows === 0) $conn->query("ALTER TABLE users ADD COLUMN $col $def");
}

define('EVIDENCE_DIR', __DIR__ . '/uploads/block_evidence/');
define('EVIDENCE_URL', 'uploads/block_evidence/');

function json_out($arr) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($arr);
    exit;
}

// ================= BLOCK CUSTOMER =================
if (isset($_POST['block_user'])) {
    $id = intval($_POST['user_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');

    if ($id <= 0) json_out(['ok' => false, 'error' => 'Invalid customer.']);
    if (mb_strlen($reason) < 5) json_out(['ok' => false, 'error' => 'Please enter a reason (at least 5 characters).']);
    if (mb_strlen($reason) > 500) json_out(['ok' => false, 'error' => 'Reason is too long (max 500 characters).']);

    $chk = $conn->prepare("SELECT id FROM users WHERE id = ? AND role = 'customer'");
    $chk->bind_param("i", $id);
    $chk->execute();
    $chk->store_result();
    if ($chk->num_rows === 0) json_out(['ok' => false, 'error' => 'Customer not found.']);
    $chk->close();

    // --- Evidence uploads (required) ---
    if (empty($_FILES['evidence']['name'][0])) json_out(['ok' => false, 'error' => 'Evidence is required. Please upload at least 1 file.']);

    $saved = [];
    $cleanup = function () use (&$saved) { foreach ($saved as $f) @unlink(EVIDENCE_DIR . $f); };

    if (!empty($_FILES['evidence']['name'][0])) {
        $count = count($_FILES['evidence']['name']);
        if ($count > 3) json_out(['ok' => false, 'error' => 'Maximum of 3 evidence files only.']);

        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if (!is_dir(EVIDENCE_DIR)) @mkdir(EVIDENCE_DIR, 0755, true);

        for ($i = 0; $i < $count; $i++) {
            $err = $_FILES['evidence']['error'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) { $cleanup(); json_out(['ok' => false, 'error' => 'Upload failed. Each file must be 2MB or less.']); }
            if ($_FILES['evidence']['size'][$i] > 2 * 1024 * 1024) { $cleanup(); json_out(['ok' => false, 'error' => 'Each file must be 2MB or less.']); }

            $tmp = $_FILES['evidence']['tmp_name'][$i];
            $mime = $finfo->file($tmp);
            if (!isset($allowed[$mime])) { $cleanup(); json_out(['ok' => false, 'error' => 'Only JPG, PNG, WEBP, GIF or PDF files are allowed.']); }

            $name = bin2hex(random_bytes(10)) . '.' . $allowed[$mime];
            if (!move_uploaded_file($tmp, EVIDENCE_DIR . $name)) { $cleanup(); json_out(['ok' => false, 'error' => 'Could not save the uploaded file.']); }
            $saved[] = $name;
        }
    }

    if (!$saved) json_out(['ok' => false, 'error' => 'Evidence is required. Please upload at least 1 file.']);

    $evidenceJson = $saved ? json_encode($saved) : null;
    $stmt = $conn->prepare("UPDATE users SET is_blocked = 1, block_reason = ?, block_evidence = ?, blocked_at = NOW() WHERE id = ? AND role = 'customer'");
    $stmt->bind_param("ssi", $reason, $evidenceJson, $id);
    $stmt->execute();

    if ($stmt->errno) { $cleanup(); json_out(['ok' => false, 'error' => 'Database error. Please try again.']); }
    json_out(['ok' => true]);
}

// ================= UNBLOCK CUSTOMER =================
if (isset($_POST['unblock_user'])) {
    $id = intval($_POST['user_id'] ?? 0);

    $q = $conn->prepare("SELECT block_evidence FROM users WHERE id = ? AND role = 'customer'");
    $q->bind_param("i", $id);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$row) json_out(['ok' => false, 'error' => 'Customer not found.']);

    $files = json_decode($row['block_evidence'] ?? '[]', true) ?: [];
    foreach ($files as $f) @unlink(EVIDENCE_DIR . basename($f));

    $stmt = $conn->prepare("UPDATE users SET is_blocked = 0, block_reason = NULL, block_evidence = NULL, blocked_at = NULL WHERE id = ? AND role = 'customer'");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    json_out(['ok' => true]);
}

// ================= DATA =================
$customers = [];
$res = $conn->query("SELECT u.*, (SELECT COUNT(*) FROM orders o WHERE o.customer_id = u.id) AS total_orders
                     FROM users u WHERE u.role = 'customer' ORDER BY u.created_at DESC");
if ($res) while ($u = $res->fetch_assoc()) $customers[] = $u;

$blockedCount = 0;
foreach ($customers as $c) if (!empty($c['is_blocked'])) $blockedCount++;
$totalCount = count($customers);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers - Kylyn Café</title>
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

        /* ===== TOOLBAR (search + filters) ===== */
        .toolbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
        .filters { display: flex; gap: 10px; overflow-x: auto; padding-bottom: 4px; -webkit-overflow-scrolling: touch; }
        .f-btn { padding: 9px 18px; background: #fff; border: 1px solid #ddd; border-radius: 30px; cursor: pointer; font-weight: 600; color: #666; transition: 0.3s; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px; font-family: inherit; font-size: 13px; }
        .f-btn:hover { background: #f5efe2; }
        .f-btn.active { background: #CEB180; color: #fff; border-color: #CEB180; box-shadow: 0 4px 10px rgba(206,177,128,0.3); }
        .f-btn .count { background: rgba(0,0,0,0.08); border-radius: 20px; padding: 1px 8px; font-size: 11px; }
        .f-btn.active .count { background: rgba(255,255,255,0.3); }
        .search-box { position: relative; min-width: 240px; }
        .search-box i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #aaa; font-size: 18px; }
        .search-box input { width: 100%; box-sizing: border-box; padding: 10px 14px 10px 38px; border: 1px solid #ddd; border-radius: 30px; font-family: inherit; font-size: 13px; outline: none; background: #fff; transition: 0.2s; }
        .search-box input:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.2); }

        /* ===== TABLE ===== */
        .card { overflow-x: auto; }
        .cust-table { width: 100%; border-collapse: collapse; }
        .cust-table th { font-size: 11px; text-transform: uppercase; color: #777; text-align: left; padding: 12px 14px; white-space: nowrap; }
        .cust-table td { padding: 14px; font-size: 13px; border-top: 1px solid #f2f2f2; vertical-align: middle; }
        .cust-table tr.is-blocked td:not([data-label="Action"]) { background: #fffafa; }
        .cust-table tr.is-blocked td:first-child { box-shadow: inset 3px 0 0 #e74c3c; }

        .clickable-name { cursor: pointer; color: #161515; font-weight: 700; text-decoration: underline; text-decoration-color: transparent; transition: 0.3s; }
        .clickable-name:hover { color: #CEB180; text-decoration-color: #CEB180; }

        .st { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 700; padding: 4px 10px; border-radius: 20px; white-space: nowrap; }
        .st i { font-size: 14px; }
        .st-on { background: #e8f8f5; color: #00b894; }
        .st-pending { background: #fff3cd; color: #b26a00; }
        .st-off { background: #fdeaea; color: #e74c3c; }

        .btn-act { display: inline-flex; align-items: center; gap: 5px; padding: 7px 14px; border-radius: 8px; border: 1px solid transparent; font-family: inherit; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; transition: 0.2s; white-space: nowrap; }
        .btn-act i { font-size: 15px; }
        .btn-act.block { background: #fff; color: #e74c3c; border-color: #f3c4c0; }
        .btn-act.block:hover { background: #e74c3c; color: #fff; border-color: #e74c3c; }
        .btn-act.unblock { background: #e8f8f5; color: #00a383; border-color: #b9e8dd; }
        .btn-act.unblock:hover { background: #00b894; color: #fff; border-color: #00b894; }

        .no-results td { text-align: center; color: #999; padding: 30px !important; }

        /* ===== BLOCK MODAL ===== */
        .bm-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.55); backdrop-filter: blur(2px); display: none; align-items: center; justify-content: center; z-index: 3000; padding: 16px; }
        .bm-overlay.active { display: flex; }
        .bm-box { background: #fff; width: 100%; max-width: 480px; max-height: 92vh; overflow-y: auto; border-radius: 18px; padding: 24px; box-sizing: border-box; box-shadow: 0 20px 50px rgba(0,0,0,0.25); animation: bmIn .25s ease; }
        @keyframes bmIn { from { opacity: 0; transform: translateY(12px) scale(.98); } to { opacity: 1; transform: none; } }
        .bm-head { display: flex; align-items: center; gap: 12px; margin-bottom: 6px; }
        .bm-icon { width: 44px; height: 44px; border-radius: 50%; background: #fdeaea; color: #e74c3c; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0; }
        .bm-head h3 { margin: 0; font-size: 18px; color: #161515; }
        .bm-sub { margin: 0 0 16px; font-size: 13px; color: #777; }
        .bm-sub strong { color: #161515; }
        .bm-label { display: block; font-size: 12px; font-weight: 700; text-transform: uppercase; color: #777; margin: 14px 0 6px; }
        .bm-label .req { color: #e74c3c; font-size: 15px; margin-left: 2px; }
        .bm-label small { text-transform: none; font-weight: 500; color: #aaa; }
        .bm-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
        .bm-chip { background: #f5efe2; border: none; color: #7a6540; padding: 5px 11px; border-radius: 20px; font-family: inherit; font-size: 12px; font-weight: 600; cursor: pointer; transition: .2s; }
        .bm-chip:hover { background: #CEB180; color: #fff; }
        .bm-box textarea { width: 100%; box-sizing: border-box; min-height: 90px; resize: vertical; padding: 12px; border: 1px solid #ddd; border-radius: 10px; font-family: inherit; font-size: 14px; outline: none; transition: .2s; }
        .bm-box textarea:focus { border-color: #CEB180; box-shadow: 0 0 0 3px rgba(206,177,128,0.2); }
        .bm-count { text-align: right; font-size: 11px; color: #aaa; margin-top: 3px; }
        .bm-drop { border: 2px dashed #d9cdb5; border-radius: 12px; background: #fcfaf5; padding: 18px; text-align: center; color: #8a7a58; cursor: pointer; transition: .2s; font-size: 13px; }
        .bm-drop:hover, .bm-drop.over { background: #f5efe2; border-color: #CEB180; }
        .bm-drop i { font-size: 30px; display: block; margin-bottom: 4px; color: #CEB180; }
        .bm-drop small { display: block; color: #aaa; margin-top: 3px; }
        .bm-files { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 10px; }
        .bm-file { position: relative; width: 78px; height: 78px; border-radius: 10px; overflow: hidden; border: 1px solid #eee; background: #f7f7f7; display: flex; align-items: center; justify-content: center; }
        .bm-file img { width: 100%; height: 100%; object-fit: cover; }
        .bm-file .pdf { font-size: 11px; font-weight: 700; color: #e74c3c; text-align: center; padding: 4px; }
        .bm-file .pdf i { display: block; font-size: 26px; }
        .bm-file button { position: absolute; top: 3px; right: 3px; width: 20px; height: 20px; border-radius: 50%; border: none; background: rgba(0,0,0,0.65); color: #fff; font-size: 12px; line-height: 1; cursor: pointer; display: flex; align-items: center; justify-content: center; }
        .bm-warn { margin-top: 16px; background: #fff6e5; border: 1px solid #f5d9a8; color: #a86400; border-radius: 10px; padding: 10px 12px; font-size: 12px; display: flex; gap: 8px; align-items: flex-start; }
        .bm-warn i { font-size: 16px; margin-top: 1px; }
        .bm-actions { display: flex; gap: 10px; margin-top: 18px; }
        .bm-actions button { flex: 1; padding: 12px; border-radius: 10px; border: none; font-family: inherit; font-weight: 700; font-size: 14px; cursor: pointer; transition: .2s; display: inline-flex; align-items: center; justify-content: center; gap: 6px; }
        .bm-cancel { background: #f0f0f0; color: #555; }
        .bm-cancel:hover { background: #e4e4e4; }
        .bm-submit { background: #e74c3c; color: #fff; }
        .bm-submit:hover { background: #c0392b; }
        .bm-submit:disabled { opacity: .6; cursor: not-allowed; }

        /* ===== PROFILE POPUP CONTENT ===== */
        .prof { text-align: left; font-size: 14px; line-height: 1.7; background: #fafafa; padding: 14px 16px; border-radius: 10px; margin-top: 10px; }
        .prof p { margin: 0 0 4px; }
        .prof .blk { margin-top: 10px; padding-top: 10px; border-top: 1px dashed #e0d6c2; }
        .prof .blk .why { color: #c0392b; }
        .prof .ev { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; }
        .prof .ev a { width: 64px; height: 64px; border-radius: 8px; overflow: hidden; border: 1px solid #eee; display: flex; align-items: center; justify-content: center; background: #fff; text-decoration: none; color: #e74c3c; font-size: 11px; font-weight: 700; }
        .prof .ev img { width: 100%; height: 100%; object-fit: cover; }

        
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

            .toolbar { flex-direction: column-reverse; align-items: stretch; }
            .search-box { min-width: 0; width: 100%; }

            /* Table -> cards */
            .card { padding: 12px !important; background: transparent !important; box-shadow: none !important; }
            .cust-table, .cust-table tbody, .cust-table tr, .cust-table td { display: block; width: 100%; box-sizing: border-box; }
            .cust-table thead { display: none; }
            .cust-table tr { background: #fff; border: 1px solid #eee; border-radius: 14px; padding: 12px 14px; margin-bottom: 12px; }
            .cust-table tr.is-blocked { border-color: #f3c4c0; }
            .cust-table tr.is-blocked td:first-child { box-shadow: none; }
            .cust-table tr.is-blocked td:not([data-label="Action"]) { background: transparent; }
            .cust-table td { border: none; padding: 5px 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; text-align: right; }
            .cust-table td::before { content: attr(data-label); font-size: 11px; font-weight: 700; text-transform: uppercase; color: #999; flex-shrink: 0; text-align: left; }
            .cust-table td[data-label="Email"], .cust-table td[data-label="Address"] { word-break: break-word; }
            .cust-table td[data-label="Action"] { display: block; padding-top: 10px; margin-top: 6px; border-top: 1px dashed #eee; }
            .cust-table td[data-label="Action"]::before { display: none; }
            .cust-table td[data-label="Action"] .btn-act { width: 100%; justify-content: center; padding: 11px 8px; }
            .cust-table tr.no-results td { display: block; text-align: center; }
            .cust-table tr.no-results td::before { display: none; }

            .bm-box { padding: 20px 18px; }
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
            <a href="admin_users.php" class="active"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Customer Accounts</h1><p>List of all registered customers. Block accounts that violate the rules.</p></div>
        </header>

        <div class="toolbar">
            <div class="filters">
                <button type="button" class="f-btn active" data-filter="all">All <span class="count"><?= $totalCount ?></span></button>
                <button type="button" class="f-btn" data-filter="active"><i class='bx bx-check-circle'></i> Active <span class="count"><?= $totalCount - $blockedCount ?></span></button>
                <button type="button" class="f-btn" data-filter="blocked"><i class='bx bx-block'></i> Blocked <span class="count"><?= $blockedCount ?></span></button>
            </div>
            <div class="search-box">
                <i class='bx bx-search'></i>
                <input type="text" id="searchInput" placeholder="Search name, email, address..." autocomplete="off">
            </div>
        </div>

        <div class="card">
            <table class="cust-table" id="custTable">
                <thead>
                    <tr><th>Customer Name</th><th>Email</th><th>Address</th><th>Verified?</th><th>Status</th><th>Date Joined</th><th>Action</th></tr>
                </thead>
                <tbody>
                <?php if (!$customers): ?>
                    <tr class="empty-row"><td colspan="7" style="text-align:center; color:#999; padding:30px;">No customers found.</td></tr>
                <?php else: foreach ($customers as $u):
                    $uid = intval($u['id']);
                    $blocked = !empty($u['is_blocked']) ? 1 : 0;
                    $evidence = json_decode($u['block_evidence'] ?? '[]', true) ?: [];
                ?>
                    <tr class="<?= $blocked ? 'is-blocked' : '' ?>" data-status="<?= $blocked ? 'blocked' : 'active' ?>">
                        <td data-label="Name">
                            <span class="clickable-name"
                                data-act="profile"
                                data-name="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                data-email="<?= htmlspecialchars($u['email'] ?? '', ENT_QUOTES) ?>"
                                data-address="<?= htmlspecialchars($u['address'] ?? 'N/A', ENT_QUOTES) ?>"
                                data-orders="<?= intval($u['total_orders']) ?>"
                                data-blocked="<?= $blocked ?>"
                                data-reason="<?= htmlspecialchars($u['block_reason'] ?? '', ENT_QUOTES) ?>"
                                data-blocked-at="<?= !empty($u['blocked_at']) ? date('M d, Y h:i A', strtotime($u['blocked_at'])) : '' ?>"
                                data-evidence="<?= htmlspecialchars(json_encode($evidence), ENT_QUOTES) ?>">
                                <?= htmlspecialchars($u['username']) ?>
                            </span>
                        </td>
                        <td data-label="Email"><?= htmlspecialchars($u['email'] ?? '') ?></td>
                        <td data-label="Address"><?= htmlspecialchars($u['address'] ?? '—') ?></td>
                        <td data-label="Verified?">
                            <?php if (!empty($u['is_verified'])): ?>
                                <span class="st st-on"><i class='bx bx-badge-check'></i> Verified</span>
                            <?php else: ?>
                                <span class="st st-pending"><i class='bx bx-time-five'></i> Unverified</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Status">
                            <?php if ($blocked): ?>
                                <span class="st st-off"><i class='bx bx-block'></i> Blocked</span>
                            <?php else: ?>
                                <span class="st st-on"><i class='bx bx-check-circle'></i> Active</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Date Joined"><?= date('M d, Y', strtotime($u['created_at'])) ?></td>
                        <td data-label="Action">
                            <?php if ($blocked): ?>
                                <button type="button" class="btn-act unblock" data-act="unblock" data-id="<?= $uid ?>" data-name="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"><i class='bx bx-lock-open-alt'></i> Unblock</button>
                            <?php else: ?>
                                <button type="button" class="btn-act block" data-act="block" data-id="<?= $uid ?>" data-name="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"><i class='bx bx-block'></i> Block</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="no-results" id="noResults" style="display:none;"><td colspan="7">No customers match your search.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>

    <!-- BLOCK MODAL -->
    <div class="bm-overlay" id="blockModal">
        <div class="bm-box" role="dialog" aria-modal="true" aria-labelledby="bmTitle">
            <div class="bm-head">
                <div class="bm-icon"><i class='bx bx-block'></i></div>
                <h3 id="bmTitle">Block Customer</h3>
            </div>
            <p class="bm-sub">You are about to block <strong id="bmName"></strong>.</p>

            <label class="bm-label" for="bmReason">Reason for blocking <span class="req">*</span></label>
            <div class="bm-chips">
                <button type="button" class="bm-chip" data-reason="Fake or prank orders.">Fake orders</button>
                <button type="button" class="bm-chip" data-reason="Abusive or rude behavior toward staff/riders.">Abusive behavior</button>
                <button type="button" class="bm-chip" data-reason="Repeated non-payment or refusal to receive orders.">Non-payment</button>
                <button type="button" class="bm-chip" data-reason="Suspicious or fraudulent activity on this account.">Fraud</button>
            </div>
            <textarea id="bmReason" maxlength="500" placeholder="Explain why this account is being blocked..."></textarea>
            <div class="bm-count"><span id="bmCount">0</span>/500</div>

            <label class="bm-label">Evidence <span class="req">*</span> <small>(required — photos or PDF, max 3 files, 2MB each)</small></label>
            <div class="bm-drop" id="bmDrop">
                <i class='bx bx-cloud-upload'></i>
                Tap to upload or drag &amp; drop files here
                <small>JPG, PNG, WEBP, GIF, PDF</small>
            </div>
            <input type="file" id="bmFile" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" multiple hidden>
            <div class="bm-files" id="bmFiles"></div>

            <div class="bm-warn"><i class='bx bx-info-circle'></i><span>The customer will not be able to log in and will see this reason when they try.</span></div>

            <div class="bm-actions">
                <button type="button" class="bm-cancel" id="bmCancel">Cancel</button>
                <button type="button" class="bm-submit" id="bmSubmit"><i class='bx bx-block'></i> Block Account</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script>
        const EVIDENCE_URL = <?= json_encode(EVIDENCE_URL) ?>;
        const MAX_FILES = 3, MAX_SIZE = 2 * 1024 * 1024;
        const ALLOWED = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

        const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
        function fail(msg) { showNotification('error', 'Error', msg || 'Something went wrong. Please try again.'); }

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

        // ===== SEARCH + FILTER =====
        let currentFilter = 'all';
        function applyFilters(reset) {
            const q = document.getElementById('searchInput').value.trim().toLowerCase();
            const matched = [];
            document.querySelectorAll('#custTable tbody tr[data-status]').forEach(tr => {
                const okFilter = currentFilter === 'all' || tr.dataset.status === currentFilter;
                const okSearch = !q || tr.textContent.toLowerCase().includes(q);
                const show = okFilter && okSearch;
                tr.style.display = show ? '' : 'none';
                if (show) matched.push(tr);
            });
            paginate(document.getElementById('custTable'), matched, 'custPage', reset === true);
            const shown = matched.length;
            const nr = document.getElementById('noResults');
            if (nr) nr.style.display = shown ? 'none' : '';
        }
        document.getElementById('searchInput').addEventListener('input', () => applyFilters(true));
        document.querySelectorAll('.f-btn').forEach(btn => btn.addEventListener('click', () => {
            document.querySelectorAll('.f-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            currentFilter = btn.dataset.filter;
            applyFilters(true);
        }));
        if (document.querySelector('#custTable tr[data-status]')) applyFilters();

        // ===== PROFILE POPUP =====
        function viewCustomer(d) {
            showNotification('info', `${d.name}'s Profile`, 'Customer Details', {
                buttons: [{ text: 'Close', type: 'secondary', action: 'close' }]
            });

            let blockedHtml = '';
            if (d.blocked === '1') {
                let ev = [];
                try { ev = JSON.parse(d.evidence || '[]'); } catch (e) {}
                const evHtml = ev.length ? `<div class="ev">${ev.map(f => {
                    const url = EVIDENCE_URL + encodeURIComponent(f);
                    return /\.pdf$/i.test(f)
                        ? `<a href="${url}" target="_blank" rel="noopener"><span>PDF</span></a>`
                        : `<a href="${url}" target="_blank" rel="noopener"><img src="${url}" alt="Evidence"></a>`;
                }).join('')}</div>` : '';
                blockedHtml = `<div class="blk">
                    <p><strong>Status:</strong> <span class="why">Blocked</span>${d.blockedAt ? ' · ' + esc(d.blockedAt) : ''}</p>
                    <p><strong>Reason:</strong> ${esc(d.reason)}</p>
                    ${evHtml ? '<p><strong>Evidence:</strong></p>' + evHtml : ''}
                </div>`;
            }

            const m = document.getElementById('notifMessage');
            if (m) m.innerHTML = `<div class="prof">
                <p><strong>Email:</strong> ${esc(d.email)}</p>
                <p><strong>Address:</strong> ${esc(d.address)}</p>
                <p><strong>Total Orders:</strong> ${esc(d.orders)}</p>
                ${blockedHtml}
            </div>`;
        }

        // ===== BLOCK MODAL =====
        let blockTarget = null;
        let blockFiles = [];
        const bm = document.getElementById('blockModal');
        const bmReason = document.getElementById('bmReason');
        const bmFile = document.getElementById('bmFile');
        const bmDrop = document.getElementById('bmDrop');
        const bmFilesEl = document.getElementById('bmFiles');
        const bmSubmit = document.getElementById('bmSubmit');

        function openBlock(id, name) {
            blockTarget = id;
            blockFiles = [];
            document.getElementById('bmName').textContent = name;
            bmReason.value = '';
            document.getElementById('bmCount').textContent = '0';
            renderFiles();
            bmSubmit.disabled = false;
            bm.classList.add('active');
            document.body.classList.add('no-scroll');
            setTimeout(() => bmReason.focus(), 100);
        }
        function closeBlock() {
            bm.classList.remove('active');
            document.body.classList.remove('no-scroll');
            blockFiles.forEach(f => f._url && URL.revokeObjectURL(f._url));
            blockFiles = [];
            blockTarget = null;
        }

        bmReason.addEventListener('input', () => { document.getElementById('bmCount').textContent = bmReason.value.length; });
        document.querySelectorAll('.bm-chip').forEach(c => c.addEventListener('click', () => {
            bmReason.value = c.dataset.reason;
            document.getElementById('bmCount').textContent = bmReason.value.length;
            bmReason.focus();
        }));
        document.getElementById('bmCancel').addEventListener('click', closeBlock);
        bm.addEventListener('click', e => { if (e.target === bm) closeBlock(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && bm.classList.contains('active')) closeBlock(); });

        // --- Files ---
        function addFiles(list) {
            for (const f of list) {
                if (blockFiles.length >= MAX_FILES) { fail(`Maximum of ${MAX_FILES} files only.`); break; }
                if (!ALLOWED.includes(f.type)) { fail(`"${f.name}" is not allowed. Use JPG, PNG, WEBP, GIF or PDF.`); continue; }
                if (f.size > MAX_SIZE) { fail(`"${f.name}" is bigger than 2MB.`); continue; }
                if (f.type.startsWith('image/')) f._url = URL.createObjectURL(f);
                blockFiles.push(f);
            }
            renderFiles();
        }
        function renderFiles() {
            bmFilesEl.innerHTML = '';
            blockFiles.forEach((f, i) => {
                const wrap = document.createElement('div');
                wrap.className = 'bm-file';
                wrap.innerHTML = f._url
                    ? `<img src="${f._url}" alt="">`
                    : `<div class="pdf"><i class='bx bxs-file-pdf'></i>PDF</div>`;
                const x = document.createElement('button');
                x.type = 'button'; x.innerHTML = '&times;'; x.setAttribute('aria-label', 'Remove file');
                x.addEventListener('click', () => {
                    if (f._url) URL.revokeObjectURL(f._url);
                    blockFiles.splice(i, 1);
                    renderFiles();
                });
                wrap.appendChild(x);
                bmFilesEl.appendChild(wrap);
            });
        }
        bmDrop.addEventListener('click', () => bmFile.click());
        bmFile.addEventListener('change', () => { addFiles(bmFile.files); bmFile.value = ''; });
        ['dragenter', 'dragover'].forEach(ev => bmDrop.addEventListener(ev, e => { e.preventDefault(); bmDrop.classList.add('over'); }));
        ['dragleave', 'drop'].forEach(ev => bmDrop.addEventListener(ev, e => { e.preventDefault(); bmDrop.classList.remove('over'); }));
        bmDrop.addEventListener('drop', e => addFiles(e.dataTransfer.files));

        // --- Submit ---
        bmSubmit.addEventListener('click', () => {
            const reason = bmReason.value.trim();
            if (reason.length < 5) {
                showNotification('warning', 'Reason Required', 'Please enter the reason for blocking this customer.');
                return;
            }
            if (blockFiles.length === 0) {
                showNotification('warning', 'Evidence Required', 'Please upload at least 1 evidence file.');
                return;
            }
            const fd = new FormData();
            fd.append('block_user', 1);
            fd.append('user_id', blockTarget);
            fd.append('reason', reason);
            blockFiles.forEach(f => fd.append('evidence[]', f));

            bmSubmit.disabled = true;
            fetch('admin_users.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => {
                    if (!d.ok) { bmSubmit.disabled = false; fail(d.error); return; }
                    closeBlock();
                    showNotification('success', 'Customer Blocked', 'This customer can no longer log in.', {
                        buttons: [{ text: 'OK', type: 'primary', action: () => window.location.reload() }]
                    });
                })
                .catch(() => { bmSubmit.disabled = false; fail('Upload failed. Try smaller files or check your connection.'); });
        });

        // ===== UNBLOCK =====
        function confirmUnblock(id, name) {
            showNotification('info', 'Unblock Account', `Allow ${name} to log in again? The saved reason and evidence will be removed.`, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Yes, Unblock', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('unblock_user', 1);
                        fd.append('user_id', id);
                        fetch('admin_users.php', { method: 'POST', body: fd })
                            .then(r => r.json())
                            .then(d => { if (d.ok) window.location.reload(); else fail(d.error); })
                            .catch(() => fail('Cannot reach the server.'));
                    }}
                ]
            });
        }

        // ===== BUTTON HANDLER =====
        document.addEventListener('click', e => {
            const el = e.target.closest('[data-act]');
            if (!el) return;
            const act = el.dataset.act;
            if (act === 'profile') viewCustomer({
                name: el.dataset.name, email: el.dataset.email, address: el.dataset.address,
                orders: el.dataset.orders, blocked: el.dataset.blocked, reason: el.dataset.reason,
                blockedAt: el.dataset.blockedAt, evidence: el.dataset.evidence
            });
            else if (act === 'block') openBlock(+el.dataset.id, el.dataset.name);
            else if (act === 'unblock') confirmUnblock(+el.dataset.id, el.dataset.name);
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