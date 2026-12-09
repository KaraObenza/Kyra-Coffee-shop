<?php
session_start();
include 'db_connect.php';
require_once 'losses_setup.php';
require_once 'remit_badge.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}
ensure_losses_table($conn);
$myId = intval($_SESSION['user_id'] ?? 0);

$reasons = [
    'robbery' => 'Robbery / Holdap',
    'lost'    => 'Lost money',
    'stolen'  => 'Stolen',
    'scam'    => 'Scam / Fake payment',
    'other'   => 'Other'
];

function flash($type, $msg) { $_SESSION['loss_flash'] = ['t' => $type, 'm' => $msg]; }

function valid_date($d) {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    return checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) ? $d : '';
}

// ================= DECLARE LOSS =================
if (isset($_POST['declare_loss'])) {
    $ids = array_values(array_filter(array_unique(array_map('intval', (array)($_POST['order_ids'] ?? []))), fn($i) => $i > 0));
    $reason = $_POST['reason'] ?? 'robbery';
    if (!isset($reasons[$reason])) $reason = 'other';
    $notes = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 1000);
    $lossDate = valid_date($_POST['loss_date'] ?? '');
    if ($lossDate === '' || $lossDate > date('Y-m-d')) $lossDate = date('Y-m-d');

    if (!$ids) {
        flash('error', 'Pumili muna ng kahit isang order.');
    } else {
        // COD lang, delivered/completed na (kasama na sa Total Sales), may rider, at wala pang active na loss
        $sel = $conn->prepare("SELECT o.id, o.rider_id, o.total FROM orders o
            WHERE o.id = ? AND o.payment_method = 'COD' AND o.status IN ('delivered','completed') AND o.rider_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM revenue_losses l WHERE l.order_id = o.id AND l.status = 'active')");
        $ins = $conn->prepare("INSERT INTO revenue_losses (order_id, rider_id, amount, reason, notes, loss_date, declared_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $count = 0; $sum = 0.0;
        foreach ($ids as $oid) {
            $sel->bind_param("i", $oid);
            $sel->execute();
            $row = $sel->get_result()->fetch_assoc();
            if (!$row) continue;
            $rid = (int)$row['rider_id']; $amt = (float)$row['total'];
            $ins->bind_param("iidsssi", $oid, $rid, $amt, $reason, $notes, $lossDate, $myId);
            if ($ins->execute()) { $count++; $sum += $amt; }
        }
        if ($count > 0) flash('success', "Na-declare bilang Revenue Loss: $count order(s), ₱" . number_format($sum, 2));
        else flash('error', 'Walang na-declare. Baka na-declare na o hindi eligible ang napili.');
    }
    header("Location: admin_losses.php"); exit;
}

// ================= VOID LOSS (kung nagkamali o naibalik ang pera) =================
if (isset($_POST['void_loss'])) {
    $lid = intval($_POST['loss_id'] ?? 0);
    $stmt = $conn->prepare("UPDATE revenue_losses SET status = 'voided', voided_by = ?, voided_at = NOW() WHERE id = ? AND status = 'active'");
    $stmt->bind_param("ii", $myId, $lid);
    $stmt->execute();
    if ($stmt->affected_rows > 0) flash('success', 'Na-void ang loss record.');
    else flash('error', 'Hindi na-void ang record.');
    header("Location: admin_losses.php"); exit;
}

// ================= DATA =================
$riderFilter = intval($_GET['rider'] ?? 0);
$riderWhere = $riderFilter > 0 ? "AND o.rider_id = $riderFilter" : "";

$eligible = $conn->query("SELECT o.id, o.order_code, o.total, o.updated_at, c.username AS customer, r.username AS rider
    FROM orders o
    JOIN users c ON o.customer_id = c.id
    LEFT JOIN users r ON o.rider_id = r.id
    WHERE o.payment_method = 'COD' AND o.status IN ('delivered','completed') AND o.rider_id IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM revenue_losses l WHERE l.order_id = o.id AND l.status = 'active')
      $riderWhere
    ORDER BY o.updated_at DESC");

$riders = $conn->query("SELECT id, username FROM users WHERE role = 'rider' ORDER BY username");

$history = $conn->query("SELECT l.*, o.order_code, r.username AS rider, a.username AS admin_name
    FROM revenue_losses l
    LEFT JOIN orders o ON l.order_id = o.id
    LEFT JOIN users r ON l.rider_id = r.id
    LEFT JOIN users a ON l.declared_by = a.id
    ORDER BY l.created_at DESC, l.id DESC");

$tot = $conn->query("SELECT COALESCE(SUM(amount),0) AS s, COUNT(*) AS c FROM revenue_losses WHERE status = 'active'")->fetch_assoc();
$totalLoss = (float)($tot['s'] ?? 0);
$totalCount = (int)($tot['c'] ?? 0);

$flash = $_SESSION['loss_flash'] ?? null;
unset($_SESSION['loss_flash']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Revenue Losses - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        .btn-back { background: #161515; color: #fff; padding: 10px 20px; border-radius: 8px; text-decoration: none; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; font-size: 14px; }
        .btn-back:hover { background: #CEB180; }

        .flash { padding: 12px 16px; border-radius: 10px; font-size: 14px; font-weight: 600; margin-bottom: 18px; display: flex; align-items: center; gap: 8px; }
        .flash.success { background: #e8f8f5; color: #00a383; }
        .flash.error { background: #fdeaea; color: #e74c3c; }

        .loss-summary { display: flex; align-items: center; gap: 15px; background: #fff; border-radius: 15px; padding: 18px 20px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); margin-bottom: 25px; max-width: 420px; }
        .loss-summary .ic { width: 50px; height: 50px; border-radius: 12px; background: #fdeaea; color: #e74c3c; display: flex; align-items: center; justify-content: center; font-size: 26px; flex-shrink: 0; }
        .loss-summary span { font-size: 13px; color: #777; }
        .loss-summary h2 { margin: 4px 0 0; font-size: 26px; color: #e74c3c; }
        .loss-summary small { color: #999; font-size: 11px; }

        .section-card { background: #fff; border-radius: 15px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); margin-bottom: 25px; }
        .section-head { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 6px; }
        .section-head h3 { margin: 0; font-size: 17px; color: #161515; display: flex; align-items: center; gap: 8px; }
        .section-head h3 i { color: #CEB180; font-size: 22px; }
        .hint { font-size: 12px; color: #888; margin: 0 0 14px; }
        .filter-select { padding: 8px 14px; border: 1px solid #e5ddd0; border-radius: 20px; background: #fff; font-family: inherit; font-size: 13px; color: #8a6d3b; font-weight: 600; outline: none; cursor: pointer; }

        .tbl-wrap { overflow-x: auto; }
        .loss-table { width: 100%; border-collapse: collapse; }
        .loss-table th { font-size: 11px; text-transform: uppercase; color: #777; text-align: left; padding: 10px 12px; white-space: nowrap; }
        .loss-table td { padding: 12px; font-size: 13px; border-top: 1px solid #f2f2f2; vertical-align: middle; }
        .loss-table tr.voided td { opacity: .5; }
        .loss-table input[type=checkbox] { width: 17px; height: 17px; accent-color: #CEB180; cursor: pointer; }
        .code { font-weight: 700; color: #CEB180; word-break: break-all; }
        .amt { font-weight: 700; white-space: nowrap; }
        .amt.red { color: #e74c3c; }
        .empty-row td { text-align: center; color: #999; padding: 28px 10px !important; }

        .declare-bar { margin-top: 16px; padding-top: 16px; border-top: 1px dashed #e5ddd0; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end; }
        .declare-bar label { font-size: 11px; font-weight: 700; text-transform: uppercase; color: #777; display: block; margin-bottom: 5px; }
        .declare-bar select, .declare-bar input[type=date], .declare-bar textarea { width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #e5ddd0; border-radius: 10px; font-family: inherit; font-size: 13px; outline: none; background: #fff; }
        .declare-bar select:focus, .declare-bar input:focus, .declare-bar textarea:focus { border-color: #CEB180; }
        .declare-bar textarea { resize: vertical; min-height: 42px; }
        .declare-bar .notes { grid-column: 1 / -1; }
        .sel-info { font-size: 13px; font-weight: 600; color: #555; }
        .sel-info b { color: #e74c3c; }
        .btn-declare { background: #e74c3c; color: #fff; border: none; padding: 12px 20px; border-radius: 10px; font-family: inherit; font-size: 14px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 6px; transition: .2s; }
        .btn-declare:hover:not(:disabled) { background: #c0392b; }
        .btn-declare:disabled { opacity: .45; cursor: not-allowed; }

        .badge-r { display: inline-block; font-size: 11px; font-weight: 700; padding: 3px 10px; border-radius: 20px; white-space: nowrap; background: #fdeaea; color: #e74c3c; }
        .st-active { background: #fdeaea; color: #e74c3c; }
        .st-void { background: #f0f0f0; color: #888; }
        .btn-void { background: #fff; color: #777; border: 1px solid #ddd; border-radius: 8px; padding: 6px 12px; font-family: inherit; font-size: 12px; font-weight: 600; cursor: pointer; }
        .btn-void:hover { background: #161515; color: #fff; border-color: #161515; }
        .note-cell { max-width: 220px; color: #666; word-break: break-word; }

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
            .btn-back { width: 100%; justify-content: center; box-sizing: border-box; }
            .section-card { padding: 15px; }
            .loss-summary { max-width: none; }
            .declare-bar select, .declare-bar input[type=date], .declare-bar textarea { font-size: 16px; }
        }

        /* ===================== ✨ BAGONG DESIGN ===================== */
        .main-content { background: #faf7f2; }
        .topbar { background: linear-gradient(120deg, #161515 0%, #2c2620 60%, #4a3c28 100%); border-radius: 18px; padding: 24px 26px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; box-shadow: 0 10px 28px rgba(22,21,21,0.18); }
        .topbar .topbar-left h1 { color: #fff; margin: 0; }
        .topbar .topbar-left p { color: #d9c9a8; margin: 6px 0 0; }
        .topbar-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn-top { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 11px 20px; border-radius: 12px; border: none; font-family: inherit; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer; transition: transform .2s, box-shadow .2s; white-space: nowrap; }
        .btn-top:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,0.3); }
        .btn-export { background: #CEB180; color: #161515; }
        .btn-view { background: #e74c3c; color: #fff; }
        @media (max-width: 768px) {
            .topbar { padding: 18px; align-items: stretch !important; }
            .topbar-actions { width: 100%; flex-direction: column; }
        }

        .loss-summary, .section-card { border: 1px solid #eee5d6; border-radius: 18px; }
        .loss-summary { border-left: 5px solid #e74c3c; }
        .tbl-wrap { border: 1px solid #f0e9dc; border-radius: 12px; }
        .loss-table th { background: #f8f2e7; color: #8a6d3b; }
        .loss-table tbody tr:hover td { background: #fffaf0; }
        .pager { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-top: 14px; }
        .pager-info { font-size: 12px; color: #888; font-weight: 600; }
        .pager-btns { display: flex; gap: 6px; flex-wrap: wrap; }
        .pager button { min-width: 36px; height: 36px; padding: 0 10px; border: 1px solid #e5ddd0; border-radius: 10px; background: #fff; color: #8a6d3b; font-family: inherit; font-weight: 700; cursor: pointer; }
        .pager button.active { background: #161515; border-color: #161515; color: #CEB180; }
        .pager button:disabled { opacity: .4; cursor: not-allowed; }
        .pager span.dots { align-self: center; color: #aaa; }
    </style>
</head>
<body>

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
            <a href="admin_transactions.php" class="active"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Revenue Losses</h1><p>Declare lost funds (due to robbery, misplacement, or a scam) so that the entry appears in Transactions.</p></div>
            <a href="admin_transactions.php" class="btn-top btn-export"><i class='bx bx-line-chart'></i> Back to Transactions</a>
        </header>

        <?php if ($flash): ?>
            <div class="flash <?= $flash['t'] === 'success' ? 'success' : 'error' ?>">
                <i class='bx <?= $flash['t'] === 'success' ? 'bx-check-circle' : 'bx-error-circle' ?>'></i> <?= htmlspecialchars($flash['m']) ?>
            </div>
        <?php endif; ?>

        <div class="loss-summary">
            <div class="ic"><i class='bx bx-trending-down'></i></div>
            <div>
                <span>Total Revenue Loss (All Time)</span>
                <h2>₱<?= number_format($totalLoss, 2) ?></h2>
                <small><?= $totalCount ?> active record<?= $totalCount === 1 ? '' : 's' ?></small>
            </div>
        </div>

        <!-- DECLARE -->
        <section class="section-card">
            <div class="section-head">
                <h3><i class='bx bx-error'></i> Declare a Loss</h3>
                <form method="GET">
                    <select class="filter-select" name="rider" onchange="this.form.submit()" aria-label="Filter by rider">
                        <option value="0">All riders</option>
                        <?php if ($riders) while ($rd = $riders->fetch_assoc()): ?>
                            <option value="<?= (int)$rd['id'] ?>" <?= $riderFilter === (int)$rd['id'] ? 'selected' : '' ?>><?= htmlspecialchars($rd['username']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </form>
            </div>
            <p class="hint">COD orders that have already been delivered (included in Total Sales). Select the order(s) for which the money collected by the rider has gone missing.</p>

            <form method="POST" id="declareForm">
                <input type="hidden" name="declare_loss" value="1">
                <div class="tbl-wrap">
                    <table class="loss-table">
                        <thead><tr>
                            <th style="width:36px;"><input type="checkbox" id="checkAll" aria-label="Select all"></th>
                            <th>Order</th><th>Rider</th><th>Customer</th><th>Delivered</th><th>Amount</th>
                        </tr></thead>
                        <tbody id="eligibleBody">
                        <?php if ($eligible && $eligible->num_rows > 0): while ($o = $eligible->fetch_assoc()): ?>
                            <tr>
                                <td><input type="checkbox" class="pick" name="order_ids[]" value="<?= (int)$o['id'] ?>" data-amt="<?= htmlspecialchars((string)$o['total'], ENT_QUOTES) ?>"></td>
                                <td><span class="code"><?= htmlspecialchars($o['order_code']) ?></span></td>
                                <td><?= htmlspecialchars($o['rider'] ?? '—') ?></td>
                                <td><?= htmlspecialchars($o['customer']) ?></td>
                                <td><?= date('M d, Y g:i A', strtotime($o['updated_at'])) ?></td>
                                <td class="amt">₱<?= number_format((float)$o['total'], 2) ?></td>
                            </tr>
                        <?php endwhile; else: ?>
                            <tr class="empty-row"><td colspan="6">Walang eligible na order.</td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="pager" id="eligiblePager"></div>

                <div class="declare-bar">
                    <div>
                        <label for="reason">Reason</label>
                        <select name="reason" id="reason">
                            <?php foreach ($reasons as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="lossDate">Date of incident</label>
                        <input type="date" name="loss_date" id="lossDate" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="notes">
                        <label for="notes">Notes (optional)</label>
                        <textarea name="notes" id="notes" maxlength="1000" placeholder="EXP. Rider robbed..,filed police report."></textarea>
                    </div>
                    <div class="sel-info" id="selInfo">Selected: <b>0</b> order(s) · ₱0.00</div>
                    <div>
                        <button type="button" class="btn-declare" id="btnDeclare" onclick="confirmDeclare()" disabled><i class='bx bx-error-circle'></i> Declare as Revenue Loss</button>
                    </div>
                </div>
            </form>
        </section>

        <!-- HISTORY -->
        <section class="section-card">
            <div class="section-head"><h3><i class='bx bx-history'></i> Loss Records</h3></div>
            <div class="tbl-wrap">
                <table class="loss-table">
                    <thead><tr>
                        <th>Date</th><th>Order</th><th>Rider</th><th>Reason</th><th>Notes</th><th>Amount</th><th>By</th><th>Status</th><th></th>
                    </tr></thead>
                    <tbody id="historyBody">
                    <?php if ($history && $history->num_rows > 0): while ($h = $history->fetch_assoc()):
                        $isActive = $h['status'] === 'active'; ?>
                        <tr class="<?= $isActive ? '' : 'voided' ?>">
                            <td><?= date('M d, Y', strtotime($h['loss_date'])) ?></td>
                            <td><span class="code"><?= htmlspecialchars($h['order_code'] ?? ('#' . $h['order_id'])) ?></span></td>
                            <td><?= htmlspecialchars($h['rider'] ?? '—') ?></td>
                            <td><span class="badge-r"><?= htmlspecialchars($reasons[$h['reason']] ?? ucfirst($h['reason'])) ?></span></td>
                            <td class="note-cell"><?= $h['notes'] !== null && $h['notes'] !== '' ? htmlspecialchars($h['notes']) : '—' ?></td>
                            <td class="amt red">₱<?= number_format((float)$h['amount'], 2) ?></td>
                            <td><?= htmlspecialchars($h['admin_name'] ?? '—') ?></td>
                            <td><span class="badge-r <?= $isActive ? 'st-active' : 'st-void' ?>"><?= $isActive ? 'Active' : 'Voided' ?></span></td>
                            <td>
                                <?php if ($isActive): ?>
                                <form method="POST" class="void-form">
                                    <input type="hidden" name="void_loss" value="1">
                                    <input type="hidden" name="loss_id" value="<?= (int)$h['id'] ?>">
                                    <button type="button" class="btn-void" onclick="confirmVoid(this)">Void</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr class="empty-row"><td colspan="9">No loss has been declared yet.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="pager" id="historyPager"></div>
        </section>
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

        // ===== SELECTION =====
        const picks = Array.from(document.querySelectorAll('.pick'));
        const checkAll = document.getElementById('checkAll');
        const btnDeclare = document.getElementById('btnDeclare');
        const money = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        function selected() {
            const on = picks.filter(p => p.checked);
            return { count: on.length, sum: on.reduce((a, p) => a + parseFloat(p.dataset.amt || 0), 0) };
        }
        function refresh() {
            const s = selected();
            document.getElementById('selInfo').innerHTML = 'Selected: <b>' + s.count + '</b> order(s) · ' + money(s.sum);
            btnDeclare.disabled = s.count === 0;
            const page = pagePicks();
            checkAll.checked = page.length > 0 && page.every(p => p.checked);
        }
        picks.forEach(p => p.addEventListener('change', refresh));
        // "Select all" = ang 10 lang na nakikita sa kasalukuyang page
        checkAll.addEventListener('change', () => { pagePicks().forEach(p => p.checked = checkAll.checked); refresh(); });
        function pagePicks() { return picks.filter(p => p.closest('tr').style.display !== 'none'); }

        // ===== PAGINATION (10 bawat page) =====
        function paginate(bodyId, pagerId, onChange) {
            const rows = Array.from(document.querySelectorAll('#' + bodyId + ' tr:not(.empty-row)'));
            const pager = document.getElementById(pagerId);
            const SIZE = 10;
            const pages = Math.max(1, Math.ceil(rows.length / SIZE));
            let current = 1;
            function button(text, page, disabled, active) {
                const b = document.createElement('button');
                b.type = 'button'; b.textContent = text; b.disabled = disabled;
                if (active) b.className = 'active';
                b.addEventListener('click', () => show(page));
                return b;
            }
            function show(n) {
                current = Math.min(pages, Math.max(1, n));
                const start = (current - 1) * SIZE;
                rows.forEach((r, i) => r.style.display = (i >= start && i < start + SIZE) ? '' : 'none');
                const info = document.createElement('div');
                info.className = 'pager-info';
                info.textContent = rows.length
                    ? 'Showing ' + (start + 1) + '–' + Math.min(start + SIZE, rows.length) + ' of ' + rows.length
                    : 'Showing 0 of 0';
                const box = document.createElement('div');
                box.className = 'pager-btns';
                box.appendChild(button('‹ Prev', current - 1, current === 1));
                let last = 0;
                for (let p = 1; p <= pages; p++) {
                    if (p !== 1 && p !== pages && Math.abs(p - current) > 1) continue;
                    if (p - last > 1) { const d = document.createElement('span'); d.className = 'dots'; d.textContent = '…'; box.appendChild(d); }
                    box.appendChild(button(p, p, false, p === current));
                    last = p;
                }
                box.appendChild(button('Next ›', current + 1, current === pages));
                pager.replaceChildren(info, box);
                if (onChange) onChange();
            }
            show(1);
        }
        paginate('eligibleBody', 'eligiblePager', refresh);
        paginate('historyBody', 'historyPager');

        function ask(title, msg, yesText, onYes) {
            if (typeof showNotification !== 'function') { if (confirm(msg)) onYes(); return; }
            showNotification('warning', title, msg, {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: yesText, type: 'primary', action: onYes }
                ]
            });
        }
        function confirmDeclare() {
            const s = selected();
            if (!s.count) return;
            ask('Declare Revenue Loss',
                'I-de-declare bilang Revenue Loss ang ' + s.count + ' order(s) na may kabuuang ' + money(s.sum) + '. Itutuloy?',
                'Yes, Declare', () => document.getElementById('declareForm').submit());
        }
        function confirmVoid(btn) {
            ask('Void Loss Record',
                'Aalisin sa Revenue Loss ang record na ito (hal. nagkamali o naibalik ang pera). Itutuloy?',
                'Yes, Void', () => btn.closest('form').submit());
        }

        // ===== SIDEBAR NOTIF =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php').then(res => res.json()).then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            }).catch(() => {});
        }
        checkSidebarNotif(); setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>