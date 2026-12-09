<?php
session_start();
include 'db_connect.php';
require_once 'rider_helper.php';
require_once 'remit_badge.php';

// Admin only
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') { header("Location: login.html"); exit; }
ensure_rider_tables($conn);
$isAdmin = $_SESSION['role'] === 'admin';
$myId = (int)($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

$uq = $conn->query("SELECT username, profile_pic FROM users WHERE id = $myId");
$me = $uq ? $uq->fetch_assoc() : null;
$meName = $me['username'] ?? ($isAdmin ? 'Admin' : 'Employee');
$mePic  = $me['profile_pic'] ?? null;
$homeUrl = $isAdmin ? 'admin_dashboard.php' : 'employee_dashboard.php';
$profileUrl = $isAdmin ? 'admin_profile.php' : 'employee_profile.php';

if (isset($_POST['confirm_remit'])) {
    $oid = (int)($_POST['order_id'] ?? 0);
    $raw = trim((string)($_POST['received'] ?? ''));
    $note = mb_substr(trim((string)($_POST['admin_note'] ?? '')), 0, 500);
    $msg = ['error', 'Could not confirm. Please try again.'];
    if (hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? '')) && is_numeric($raw) && $raw >= 0 && $raw <= 99999999) {
        $amt = round((float)$raw, 2);
        $s = $conn->prepare("UPDATE rider_deliveries SET received_amount = ?, admin_note = ?, confirmed_by = ?, confirmed_at = NOW(),
            remit_status = IF(? < expected_amount, 'short', 'confirmed') WHERE order_id = ? AND remit_status = 'pending'");
        $s->bind_param("dsidi", $amt, $note, $myId, $amt, $oid);
        $s->execute();
        if ($s->affected_rows > 0) $msg = ['success', 'Remittance confirmed: ₱' . number_format($amt, 2)];
    }
    $_SESSION['remit_flash'] = $msg;
    header("Location: admin_remittance.php"); exit;
}
$flash = $_SESSION['remit_flash'] ?? null; unset($_SESSION['remit_flash']);

$base = "FROM rider_deliveries d JOIN orders o ON o.id = d.order_id LEFT JOIN users r ON r.id = d.rider_id LEFT JOIN users a ON a.id = d.confirmed_by";
function page_rows($conn, $base, $where, $order, $key) {
    $total = (int)$conn->query("SELECT COUNT(*) c $base WHERE $where")->fetch_assoc()['c'];
    $pages = max(1, (int)ceil($total / 10));
    $page = min($pages, max(1, (int)($_GET[$key] ?? 1)));
    $offset = ($page - 1) * 10;
    $res = $conn->query("SELECT d.*, o.order_code, r.username rider, a.username confirmer $base WHERE $where ORDER BY $order LIMIT 10 OFFSET $offset");
    return [$res->fetch_all(MYSQLI_ASSOC), $page, $pages, $total];
}
function pager($key, $page, $pages, $total) {
    $link = function ($p, $t) use ($key) { $q = $_GET; $q[$key] = $p; return '<a href="?' . htmlspecialchars(http_build_query($q)) . '">' . $t . '</a>'; };
    $from = $total ? ($page - 1) * 10 + 1 : 0; $to = min($page * 10, $total);
    return '<div class="pager-wrap"><div class="pager-info">Showing <strong>' . $from . '–' . $to . '</strong> of <strong>' . $total . '</strong> records</div>'
        . ($pages > 1 ? '<div class="pager">' . ($page > 1 ? $link($page - 1, '« Prev') : '<span class="dis">« Prev</span>')
        . '<span class="cur">' . $page . '</span>' . ($page < $pages ? $link($page + 1, 'Next »') : '<span class="dis">Next »</span>') . '</div>' : '') . '</div>';
}
$pending = page_rows($conn, $base, "d.remit_status = 'pending'", "d.delivered_at ASC", 'p');
$history = page_rows($conn, $base, "d.remit_status IN ('confirmed','short')", "d.confirmed_at DESC", 'h');
$sum = $conn->query("SELECT COALESCE(SUM(CASE WHEN remit_status='pending' THEN collected_amount END),0) p,
    COALESCE(SUM(CASE WHEN remit_status<>'pending' AND DATE(confirmed_at)=CURDATE() THEN received_amount END),0) c,
    COALESCE(SUM(CASE WHEN remit_status='short' THEN expected_amount-received_amount END),0) s FROM rider_deliveries")->fetch_assoc();
$h = fn($v) => htmlspecialchars((string)$v);
$peso = fn($v) => '₱' . number_format((float)$v, 2);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rider Remittance - Kylyn Café</title>
<link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="notification.css">
<style>
    .mobile-header .logo {
            margin-right: 110px;
        }
.mobile-header{display:none;background:#161515;padding:12px 16px;justify-content:space-between;align-items:center;position:fixed;top:0;left:0;width:100%;box-sizing:border-box;z-index:1001;box-shadow:0 2px 10px rgba(0,0,0,.3)}
.mobile-header .logo{color:rgb(255,250,160);font-size:20px;font-weight:700;display:flex;align-items:center;gap:10px;text-decoration:none}
.mobile-header .logo span{color:#CEB180}.mobile-header .logo img{width:30px;height:30px;object-fit:contain}
.mobile-menu-btn{background:#2a2a2a;border:1px solid #444;border-radius:8px;color:#CEB180;font-size:24px;cursor:pointer;padding:5px 10px;display:flex;align-items:center;justify-content:center}
.sidebar-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:1999;backdrop-filter:blur(2px)}
.sidebar-overlay.active{display:block}body.no-scroll{overflow:hidden}
button.logout-link{background:transparent;border:none;width:100%;text-align:left;cursor:pointer;font-family:inherit;font-size:14px;font-weight:500;display:flex;align-items:center;gap:12px;padding:12px 25px;color:#ff7675;transition:all .3s;border-left:3px solid transparent;margin-top:20px}
button.logout-link:hover{background:rgba(255,118,117,.1);color:#fff;border-left-color:#ff7675;transform:translateX(5px)}
button.logout-link i{font-size:20px}
.sidebar-brand{color:rgb(255,250,160);display:flex;align-items:center;gap:10px}.sidebar-brand span{color:#CEB180}.sidebar-brand img{width:35px;height:35px;object-fit:contain}

.main-content{background:#faf7f2}
.topbar{background:linear-gradient(120deg,#161515 0%,#2c2620 60%,#4a3c28 100%);border-radius:18px;padding:24px 26px;margin-bottom:24px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:16px;box-shadow:0 10px 28px rgba(22,21,21,.18)}
.topbar .topbar-left h1{color:#fff;margin:0}.topbar .topbar-left p{color:#d9c9a8;margin:6px 0 0}
.topbar-profile{text-decoration:none;display:flex;align-items:center;gap:10px;background:#fff;padding:5px 15px 5px 20px;border-radius:30px;box-shadow:0 2px 10px rgba(0,0,0,.05);transition:.3s}
.topbar-profile:hover{transform:translateY(-2px)}.topbar-profile span{font-weight:600;color:#161515}
.topbar-pic{width:35px;height:35px;border-radius:50%;object-fit:cover;border:2px solid #CEB180}

.stats-grid{grid-template-columns:repeat(auto-fit,minmax(220px,1fr));margin-bottom:24px}
.stat-icon.red{background:#fdeaea;color:#e74c3c}
.stat-card{border:1px solid #eee5d6;border-radius:16px;position:relative;overflow:hidden;animation:riseIn .6s ease both}
.stat-card::before{content:'';position:absolute;left:0;top:0;right:0;height:4px;background:#f39c12}
.stat-card:nth-child(2)::before{background:#00b894}.stat-card:nth-child(3)::before{background:#e74c3c}
.stat-card h2.red{color:#e74c3c}.stat-card h2.green{color:#00a383}
@keyframes riseIn{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}

.flash-msg{padding:12px 16px;border-radius:12px;margin-bottom:18px;font-weight:600;font-size:14px;background:#e8f8f5;color:#00a383;border:1px solid #bfeee3}
.flash-msg.error{background:#fdeaea;color:#c0392b;border-color:#f5c6c0}

.table-card{background:#fff;border:1px solid #eee5d6;border-radius:18px;padding:8px 18px 18px;box-shadow:0 4px 15px rgba(0,0,0,.03);margin-bottom:24px}
.table-title{display:flex;align-items:center;gap:8px;font-size:16px;font-weight:700;color:#333;padding:14px 0 6px}.table-title i{color:#CEB180;font-size:20px}
.table-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}
table.history-table{width:100%;border-collapse:collapse}
.history-table th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.4px;color:#999;padding:14px 12px;border-bottom:1px solid #f0ebe0;white-space:nowrap}
.history-table td{padding:14px 12px;font-size:13px;color:#444;border-bottom:1px solid #f7f3ea;vertical-align:middle}
.history-table tbody tr:hover{background:#fcfaf5}
.history-table .code{font-weight:700;color:#CEB180;white-space:nowrap}
.history-table .date{color:#999;font-size:12px;white-space:nowrap}
.num{font-variant-numeric:tabular-nums;white-space:nowrap;font-weight:700;color:#161515}
.red{color:#e74c3c;font-weight:700}.green{color:#00a383;font-weight:700}
.history-table small{color:#999;font-weight:400}
.proof-link{display:inline-flex;align-items:center;gap:4px;background:#e3f2fd;color:#007bff;padding:5px 10px;border-radius:20px;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap}
.remit-form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
.remit-form input{padding:9px 14px;border:1px solid #e5ddd0;border-radius:20px;background:#fff;font-family:inherit;font-size:13px;color:#444;outline:none;width:140px}
.remit-form input:focus{border-color:#CEB180}
.btn-confirm{background:#00b894;color:#fff;border:none;padding:10px 18px;border-radius:30px;cursor:pointer;font-weight:700;font-family:inherit;font-size:13px;display:inline-flex;align-items:center;gap:5px}
.btn-confirm:hover{background:#00a383}
.badge{padding:5px 12px;border-radius:20px;font-size:11px;font-weight:700;text-transform:uppercase;white-space:nowrap;display:inline-block}
.badge.ok{background:#e8f8f5;color:#00a383}.badge.short{background:rgba(231,76,60,.15);color:#e74c3c}.badge.over{background:#fff4e5;color:#e67e22}
.empty{text-align:center;color:#999;padding:40px 10px}
.pager-wrap{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-top:18px}
.pager-info{font-size:13px;color:#999}.pager{display:flex;align-items:center;gap:6px}
.pager a,.pager span{padding:8px 14px;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;background:#fff;color:#8a6d3b;border:1px solid #e5ddd0}
.pager a:hover{background:#f5efe2}.pager .cur{background:#CEB180;color:#fff;border-color:#CEB180}.pager .dis{opacity:.4}

/* CUSTOM MODAL */
.modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
.modal-overlay.active { opacity: 1; visibility: visible; }
.modal-box { background: #fff; width: 90%; max-width: 400px; border-radius: 2rem; padding: 4rem 3rem 3rem; border-top: .6rem solid var(--main-color); transform: scale(.9); transition: .3s; text-align: center; position: relative; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
.modal-overlay.active .modal-box { transform: scale(1); }
.modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
.modal-box h2 { font-size: 2.5rem; color: #333; margin-bottom: 1rem; font-weight: 700; }
.modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
.modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
.modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; border: none; }
.btn-outline { background: transparent; border: 0.2rem solid #333; color: #333; }
.btn-outline:hover { background: #f5f5f5; }
.btn-dark { background: #00b894; color: #fff; border: 0.2rem solid #00b894; }
.btn-dark:hover { background: #00a383; }

@media (max-width:768px){
.sidebar{position:fixed!important;top:0!important;left:0!important;width:260px!important;max-width:82vw!important;height:100dvh!important;overflow-y:auto!important;padding-bottom:30px!important;box-sizing:border-box;transform:translateX(-100%);transition:transform .3s;z-index:2000!important}
.sidebar.active{transform:none;box-shadow:4px 0 25px rgba(0,0,0,.4)}
.sidebar-brand{font-size:22px!important;justify-content:flex-start!important;padding:22px 25px!important}.sidebar-brand span{display:inline!important}
.sidebar-menu{padding:0 0 20px!important}
.sidebar-menu a{font-size:14px!important;justify-content:flex-start!important;text-align:left!important;padding:12px 25px!important;gap:12px!important}
.sidebar-menu a i{font-size:20px!important;margin:0!important}
.menu-label{display:block!important;font-size:11px!important;text-align:left!important;padding:0 25px!important}
.mobile-header{display:flex}
.main-content{margin-left:0!important;padding:15px!important;padding-top:80px!important;width:100%!important;box-sizing:border-box;overflow-x:hidden}
.topbar{padding:18px;flex-direction:column;align-items:flex-start}.topbar-left h1{font-size:22px}
.stats-grid{grid-template-columns:1fr!important;gap:12px!important}
.table-card{padding:4px 12px 14px}.history-table{min-width:760px}.pager-wrap{justify-content:center}
}
</style>
</head>
<body>
<div class="mobile-header">
    <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>
    <a href="<?= $homeUrl ?>" class="logo"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></a>
    
</div>
<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand"><img src="./logo.png" alt="Kylyn Logo">Kylyn<span>Cafe</span></div>
    <div class="sidebar-menu">
        <div class="menu-label">MAIN MENU</div>
        <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
        <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
        <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
        <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
        <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
        <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
        <?= remit_link($conn, true) ?>
        <a href="messages.php"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none;background:#e74c3c;color:#fff;font-size:11px;padding:2px 6px;border-radius:10px;margin-left:auto;"></span></a>
        <div class="menu-label" style="margin-top:20px;">MANAGEMENT</div>
        <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
        <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
        <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
        <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
        <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
    </div>
</aside>

<main class="main-content">
    <header class="topbar">
        <div class="topbar-left"><h1>Rider Remittance</h1><p>Count and confirm the money returned by the riders.</p></div>
        <a href="<?= $profileUrl ?>" class="topbar-profile">
            <span><?= $h($meName) ?></span>
            <?php if ($mePic): ?><img src="<?= $h($mePic) ?>" alt="Profile" class="topbar-pic"><?php else: ?><i class='bx bx-user-circle' style="font-size:32px;color:#CEB180;"></i><?php endif; ?>
        </a>
    </header>

    <?php if ($flash): ?><div class="flash-msg <?= $flash[0] === 'error' ? 'error' : '' ?>"><?= $h($flash[1]) ?></div><?php endif; ?>

    <section class="stats-grid">
        <div class="stat-card"><div class="stat-icon" style="background:#fff4e5;color:#f39c12;"><i class='bx bx-time-five'></i></div>
            <div class="stat-data"><span>Unconfirmed</span><h2><?= $peso($sum['p']) ?></h2></div></div>
        <div class="stat-card"><div class="stat-icon green"><i class='bx bx-check-circle'></i></div>
            <div class="stat-data"><span>Received today</span><h2 class="green"><?= $peso($sum['c']) ?></h2></div></div>
        <div class="stat-card"><div class="stat-icon red"><i class='bx bx-trending-down'></i></div>
            <div class="stat-data"><span>Total short</span><h2 class="red"><?= $peso($sum['s']) ?></h2></div></div>
    </section>

    <div class="table-card">
        <div class="table-title"><i class='bx bx-time-five'></i> Pending Remittance</div>
        <div class="table-wrap"><table class="history-table">
            <thead><tr><th>Delivered</th><th>Order</th><th>Rider</th><th>Expected</th><th>Rider says</th><th>Proof</th><th>Confirm received amount</th></tr></thead>
            <tbody>
            <?php foreach ($pending[0] as $x): ?>
            <tr>
                <td class="date"><?= date('M d, g:i A', strtotime($x['delivered_at'])) ?></td>
                <td class="code"><?= $h($x['order_code']) ?></td>
                <td><?= $h($x['rider']) ?></td>
                <td class="num"><?= $peso($x['expected_amount']) ?></td>
                <td class="num <?= $x['collected_amount'] < $x['expected_amount'] ? 'red' : '' ?>"><?= $peso($x['collected_amount']) ?><?= $x['rider_note'] ? '<br><small>' . $h($x['rider_note']) . '</small>' : '' ?></td>
                <td><a class="proof-link" href="<?= $h($x['photo']) ?>" target="_blank"><i class='bx bx-image'></i> View photo</a><?= $x['rated_on_rider_phone'] ? '<br><small>Rated on rider\'s phone</small>' : '' ?></td>
                <td>
                    <form method="POST" class="remit-form" id="remit-form-<?= (int)$x['order_id'] ?>">
                        <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
                        <input type="hidden" name="order_id" value="<?= (int)$x['order_id'] ?>">
                        <input type="number" name="received" step="0.01" min="0" required placeholder="Counted ₱">
                        <input name="admin_note" maxlength="500" placeholder="Note">
                        <button type="button" class="btn-confirm" onclick="openRemitModal(<?= (int)$x['order_id'] ?>)"><i class='bx bx-check'></i> Confirm</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (!$pending[0]): ?><div class="empty">No pending remittances. ☕</div><?php endif; ?>
        <?= pager('p', $pending[1], $pending[2], $pending[3]) ?>
    </div>

    <div class="table-card">
        <div class="table-title"><i class='bx bx-history'></i> History</div>
        <div class="table-wrap"><table class="history-table">
            <thead><tr><th>Confirmed</th><th>Order</th><th>Rider</th><th>Expected</th><th>Received</th><th>Status</th><th>Confirmed by</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach ($history[0] as $x): $diff = $x['received_amount'] - $x['expected_amount']; ?>
            <tr>
                <td class="date"><?= date('M d, g:i A', strtotime($x['confirmed_at'])) ?></td>
                <td class="code"><?= $h($x['order_code']) ?></td>
                <td><?= $h($x['rider']) ?></td>
                <td class="num"><?= $peso($x['expected_amount']) ?></td>
                <td class="num"><?= $peso($x['received_amount']) ?></td>
                <td><?php if ($diff < -0.004): ?><span class="badge short">Short <?= $peso(-$diff) ?></span>
                    <?php elseif ($diff > 0.004): ?><span class="badge over">Over <?= $peso($diff) ?></span>
                    <?php else: ?><span class="badge ok">Complete</span><?php endif; ?></td>
                <td><?= $h($x['confirmer']) ?></td><td><?= $h($x['admin_note']) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (!$history[0]): ?><div class="empty">No history yet.</div><?php endif; ?>
        <?= pager('h', $history[1], $history[2], $history[3]) ?>
    </div>
</main>

<!-- CUSTOM CONFIRM MODAL -->
<div class="modal-overlay" id="remitModal">
    <div class="modal-box">
        <div class="modal-icon-wrapper"><i class='bx bx-money'></i></div>
        <h2>Confirm Remittance?</h2>
        <p>Have you counted the money? This action cannot be undone once confirmed.</p>
        <div class="modal-buttons">
            <button type="button" onclick="closeRemitModal()" class="modal-btn btn-outline">Cancel</button>
            <button type="button" onclick="submitRemitForm()" class="modal-btn btn-dark">Yes, Confirm</button>
        </div>
    </div>
</div>

<script src="notification.js"></script>
<script>
function toggleSidebar(){const o=document.getElementById('sidebar').classList.toggle('active');document.getElementById('sidebarOverlay').classList.toggle('active',o);document.body.classList.toggle('no-scroll',o)}
function closeSidebar(){document.getElementById('sidebar').classList.remove('active');document.getElementById('sidebarOverlay').classList.remove('active');document.body.classList.remove('no-scroll')}
document.querySelectorAll('#sidebar a').forEach(a=>a.addEventListener('click',closeSidebar));
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeSidebar()});
window.addEventListener('resize',()=>{if(window.innerWidth>768)closeSidebar()});
if(typeof confirmLogout!=='function'){window.confirmLogout=function(){if(confirm('Are you sure you want to log out?'))window.location.href='logout.php'}}
function checkSidebarNotif(){fetch('get_unread_count.php').then(r=>r.json()).then(d=>{const b=document.getElementById('sidebar-msg-badge');if(b){if(d.total>0){b.textContent=d.total;b.style.display='inline-block'}else b.style.display='none'}}).catch(()=>{})}
checkSidebarNotif();setInterval(checkSidebarNotif,5000);

// MODAL LOGIC
let currentFormId = null;

function openRemitModal(formId) {
    const form = document.getElementById('remit-form-' + formId);
    // Basic validation before opening modal
    const amountInput = form.querySelector('input[name="received"]');
    if (!amountInput.value || parseFloat(amountInput.value) < 0) {
        alert('Please enter the counted amount first.');
        amountInput.focus();
        return;
    }
    
    currentFormId = formId;
    document.getElementById('remitModal').classList.add('active');
}

function closeRemitModal() {
    document.getElementById('remitModal').classList.remove('active');
    currentFormId = null;
}

function submitRemitForm() {
    if (currentFormId) {
        document.getElementById('remit-form-' + currentFormId).submit();
    }
}
</script>
</body>
</html>