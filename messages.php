<?php
session_start();
include 'db_connect.php';
require_once 'remit_badge.php';

// Admin, Employee at Rider ang puwedeng gumamit ng page na ito
$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'employee', 'rider'], true)) {
    header("Location: login.html");
    exit;
}
$isAdmin = ($role === 'admin');
$isRider = ($role === 'rider');
$dashLink = $isAdmin ? 'admin_dashboard.php' : ($isRider ? 'rider_dashboard.php' : 'employee_dashboard.php');

// 💬 Kapag galing sa "Message Customer" button (messages.php?user=ID&order=CODE)
$openUser = null;
if (isset($_GET['user'])) {
    $uid = intval($_GET['user']);
    $r = $conn->query("SELECT id, username, role, profile_pic FROM users WHERE id = $uid");
    if ($r && $r->num_rows > 0) {
        $openUser = $r->fetch_assoc();
    }
}

// Pre-filled na message (hindi auto-send) kung may kasamang order code
$prefill = '';
if ($openUser && isset($_GET['order'])) {
    $code = preg_replace('/[^A-Za-z0-9_\-]/', '', substr($_GET['order'], 0, 60));
    if ($code !== '') {
        $prefill = $isRider
            ? "Hi! This is your Kylyn Café rider regarding your order $code. "
            : "Hi! This is Kylyn Café regarding your order $code. ";
    }
}

$subtitle = $isAdmin ? 'Chat with customers, employees, and riders.'
          : ($isRider ? 'Chat with your customers and the Kylyn team.' : 'Chat with customers and your team.');

$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== MOBILE HEADER & SIDEBAR DRAWER ===== */
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo { color: rgb(255, 250, 160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; }
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }

        /* ===== CHAT LAYOUT ===== */
        .chat-layout { display: flex; height: calc(100vh - 120px); background: #fff; border-radius: 15px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); overflow: hidden; border: 1px solid #eee; }
        .chat-sidebar { width: 320px; flex-shrink: 0; border-right: 1px solid #eee; display: flex; flex-direction: column; background: #fff; min-height: 0; }
        .chat-sidebar-header { padding: 20px; border-bottom: 1px solid #eee; }
        .chat-sidebar-header h2 { margin: 0 0 15px 0; font-size: 20px; color: #161515; display: flex; justify-content: space-between; align-items: center; }

        .search-container { position: relative; display: flex; gap: 5px; }
        .search-container input { width: 100%; padding: 10px 15px 10px 35px; border: 1px solid #ddd; border-radius: 20px; font-size: 13px; outline: none; transition: 0.3s; background: #fafafa; }
        .search-container input:focus { border-color: #CEB180; background: #fff; }
        .search-container i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #999; }

        .user-list { flex: 1; overflow-y: auto; min-height: 0; }
        .user-item { display: flex; align-items: center; gap: 15px; padding: 15px 20px; cursor: pointer; border-bottom: 1px solid #f5f5f5; transition: 0.2s; }
        .user-item:hover, .user-item.active { background: #f5efe2; }
        .user-avatar { width: 45px; height: 45px; flex-shrink: 0; border-radius: 50%; background: #161515; color: yellow; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; overflow: hidden; }
        .user-info { min-width: 0; flex: 1; }
        .user-info h4 { margin: 0; font-size: 15px; color: #333; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .user-info span { font-size: 12px; color: #999; text-transform: capitalize; }
        .no-chats { text-align: center; color: #999; padding: 20px; font-size: 13px; }
        .unread-badge { background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto; }

        .chat-main { flex: 1; min-width: 0; min-height: 0; display: flex; flex-direction: column; background: #fff; }
        .chat-main-header { padding: 15px 25px; border-bottom: 1px solid #eee; display: flex; align-items: center; gap: 15px; background: #fff; }
        .chat-main-header h3 { margin: 0; font-size: 16px; color: #333; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .chat-back { display: none; background: #f5f5f5; border: none; border-radius: 50%; width: 36px; height: 36px; flex-shrink: 0; align-items: center; justify-content: center; font-size: 22px; color: #161515; cursor: pointer; }
        .chat-messages { flex: 1; min-height: 0; padding: 25px; overflow-y: auto; display: flex; flex-direction: column; gap: 15px; background: #fafafa; }

        .msg-wrapper { display: flex; flex-direction: column; max-width: 65%; }
        .msg-sent { align-self: flex-end; align-items: flex-end; }
        .msg-received { align-self: flex-start; align-items: flex-start; }
        .msg-bubble { padding: 12px 18px; border-radius: 20px; font-size: 14px; line-height: 1.4; position: relative; word-wrap: break-word; overflow-wrap: anywhere; max-width: 100%; box-sizing: border-box; }
        .msg-sent .msg-bubble { background: #CEB180; color: #fff; border-bottom-right-radius: 4px; }
        .msg-received .msg-bubble { background: #fff; color: #333; border-bottom-left-radius: 4px; border: 1px solid #eee; }
        .msg-image { max-width: 250px; width: 100%; border-radius: 10px; margin-top: 8px; cursor: pointer; display: block; }
        .msg-options { font-size: 11px; color: #999; margin-top: 5px; display: flex; gap: 10px; opacity: 0; transition: 0.2s; cursor: pointer; }
        .msg-wrapper:hover .msg-options { opacity: 1; }
        .msg-options span:hover { color: #e74c3c; text-decoration: underline; }

        .chat-input-area { padding: 20px; background: #fff; border-top: 1px solid #eee; display: flex; align-items: center; gap: 15px; }
        .chat-input-area input[type="text"] { flex: 1; min-width: 0; padding: 15px 20px; border: 1px solid #ddd; border-radius: 30px; outline: none; font-family: inherit; background: #fafafa; transition: 0.3s; }
        .chat-input-area input[type="text"]:focus { border-color: #CEB180; background: #fff; }
        .chat-input-area input[type="file"] { display: none; }
        .btn-icon { background: none; border: none; font-size: 26px; cursor: pointer; color: #CEB180; transition: 0.3s; flex-shrink: 0; }
        .btn-icon:hover { color: #161515; }
        .btn-send { background: #161515; color: yellow; border: none; padding: 15px 30px; border-radius: 30px; cursor: pointer; font-weight: 600; transition: 0.3s; flex-shrink: 0; }
        .btn-send:hover { background: #CEB180; color: #fff; }

        /* ===== RESPONSIVE (MOBILE) ===== */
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
            .main-content { margin-left: 0 !important; padding: 10px !important; padding-top: 70px !important; width: 100% !important; box-sizing: border-box; overflow-x: hidden; }
            .topbar { display: none !important; }

            .chat-layout { height: calc(100vh - 85px); height: calc(100dvh - 85px); border-radius: 12px; }
            .chat-sidebar { width: 100%; border-right: none; }
            .chat-main { display: none; width: 100%; }
            .chat-layout.chat-open .chat-sidebar { display: none; }
            .chat-layout.chat-open .chat-main { display: flex; }
            .chat-back { display: flex; }

            .chat-sidebar-header { padding: 15px; }
            .chat-sidebar-header h2 { margin-bottom: 12px; font-size: 18px; }
            .search-container input { font-size: 16px; }
            .user-item { padding: 12px 15px; gap: 12px; }

            .chat-main-header { padding: 10px 12px; gap: 10px; }
            .chat-messages { padding: 15px 12px; gap: 12px; }
            .msg-wrapper { max-width: 85%; }
            .msg-bubble { padding: 10px 14px; }
            .msg-image { max-width: 200px; }
            .msg-options { opacity: 1; }

            .chat-input-area { padding: 10px; gap: 8px; }
            .chat-input-area input[type="text"] { padding: 12px 16px; font-size: 16px; }
            .btn-icon { font-size: 24px; }
            .btn-send { padding: 12px 18px; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu">
            <i class='bx bx-menu'></i>
        </button>
        <a href="<?= $dashLink ?>" class="logo">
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
            <?php if ($isRider): ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="rider_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="rider_activity.php"><i class='bx bx-history'></i> Activity Log</a>
            <a href="messages.php" class="active"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="rider_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <?php elseif (!$isAdmin): ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="employee_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="employee_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="employee_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="messages.php" class="active"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="employee_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <?php else: ?>
            <div class="menu-label">MAIN MENU</div>
            <a href="admin_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="admin_orders.php"><i class='bx bx-receipt'></i> Manage Orders</a>
            <a href="admin_order_history.php"><i class='bx bx-history'></i> Order History</a>
            <a href="admin_products.php"><i class='bx bx-package'></i> Manage Products</a>
            <a href="inventory.php"><i class='bx bx-box'></i> Inventory</a>
            <a href="admin_transactions.php"><i class='bx bx-line-chart'></i> Transactions</a>
            <?= remit_link($conn) ?>
            <a href="messages.php" class="active"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>
            <?php endif; ?>

            <button type="button" onclick="confirmLogout()" class="logout-link">
                <i class='bx bx-log-out'></i> Logout
            </button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left"><h1>Messages</h1><p><?= htmlspecialchars($subtitle) ?></p></div>
        </header>

        <div class="chat-layout" id="chatLayout">
            <div class="chat-sidebar">
                <div class="chat-sidebar-header">
                    <h2>Inbox </h2>
                    <div class="search-container">
                        <i class='bx bx-search'></i>
                        <input type="text" id="searchUser" placeholder="Search name or role..." onkeyup="searchUsers()">
                    </div>
                </div>
                <div class="user-list" id="chatUserList">
                    <!-- Dynamic Users dito -->
                </div>
            </div>

            <div class="chat-main">
                <div class="chat-main-header" id="chatHeader" style="display: none;">
                    <button type="button" class="chat-back" onclick="closeChat()" aria-label="Back to inbox"><i class='bx bx-arrow-back'></i></button>
                    <div class="user-avatar" id="chatAvatar" style="width: 35px; height: 35px; font-size: 14px;">A</div>
                    <h3 id="chatWithName">Select a user</h3>
                </div>

                <div class="chat-messages" id="chatMessages">
                    <div style="margin: auto; text-align: center; color: #999;">
                        <i class='bx bx-message-rounded-dots' style="font-size: 60px; color: #ddd;"></i>
                        <p>Select a conversation to start messaging.</p>
                    </div>
                </div>

                <div class="chat-input-area" id="chatInputArea" style="display: none;">
                    <input type="file" id="chatFileInput" accept="image/*" onchange="uploadImage(event)">
                    <button class="btn-icon" onclick="document.getElementById('chatFileInput').click()"><i class='bx bx-image-add'></i></button>
                    <input type="text" id="chatInput" placeholder="Type a message..." onkeypress="handleEnter(event)">
                    <button class="btn-send" onclick="sendMessage()">Send</button>
                </div>
            </div>
        </div>
    </main>

    <script src="notification.js"></script>
    <script>
        // ===== MOBILE SIDEBAR =====
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebarOverlay');
            const isOpen = sidebar.classList.toggle('active');
            overlay.classList.toggle('active', isOpen);
            document.body.classList.toggle('no-scroll', isOpen);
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
            window.confirmLogout = function () {
                if (confirm("Are you sure you want to log out?")) window.location.href = 'logout.php';
            };
        }

        // ===== DATA MULA SA "Message Customer" BUTTON (kung meron) =====
        const OPEN_USER = <?= json_encode($openUser, $jsonFlags) ?>;
        const PREFILL   = <?= json_encode($prefill, $jsonFlags) ?>;

        let currentChatWith = 0;
        let chatInterval = null;
        let searchTimeout = null;
        let scrollNext = false;
        const msgCache = {};

        // Pang-escape ng text bago ilagay sa innerHTML (iwas XSS)
        function esc(v) {
            return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        // Notif Count
        function checkNotif() {
            fetch('get_unread_count.php')
            .then(res => res.json())
            .then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (!badge) return;
                if (data.total > 0) {
                    badge.textContent = data.total;
                    badge.style.display = 'inline-block';
                } else {
                    badge.style.display = 'none';
                }
            })
            .catch(() => {});
        }
        setInterval(checkNotif, 5000);
        checkNotif();

        function highlightActive() {
            document.querySelectorAll('.user-item').forEach(el => {
                el.classList.toggle('active', currentChatWith !== 0 && Number(el.dataset.id) === currentChatWith);
            });
        }

        function userItemHTML(u) {
            const firstLetter = esc((u.username || '?').charAt(0).toUpperCase());
            const avatarContent = u.profile_pic
                ? `<img src="${esc(u.profile_pic)}" style="width: 100%; height: 100%; object-fit: cover;">`
                : firstLetter;
            const badge = u.unread > 0 ? `<span class="unread-badge">${esc(u.unread)}</span>` : '';
            return `
                <div class="user-item" id="user-item-${Number(u.id)}" data-id="${Number(u.id)}" data-name="${esc(u.username)}" data-pic="${esc(u.profile_pic || '')}">
                    <div class="user-avatar">${avatarContent}</div>
                    <div class="user-info">
                        <h4>${esc(u.username)}</h4>
                        <span>${esc(u.role)}</span>
                    </div>
                    ${badge}
                </div>
            `;
        }

        function loadUsers(search = '') {
            fetch(`get_users.php?search=${encodeURIComponent(search)}`)
            .then(res => res.json())
            .then(users => {
                const list = document.getElementById('chatUserList');
                users = Array.isArray(users) ? users : [];

                // Ipakita sa taas ang customer na galing sa Message button kahit wala pa silang chat
                if (!search && OPEN_USER && !users.some(u => Number(u.id) === Number(OPEN_USER.id))) {
                    users.unshift({ id: OPEN_USER.id, username: OPEN_USER.username, role: OPEN_USER.role, profile_pic: OPEN_USER.profile_pic, unread: 0 });
                }

                if (users.length === 0) {
                    list.innerHTML = '<div class="no-chats">No messages yet. Use the search bar to find someone!</div>';
                    return;
                }

                list.innerHTML = users.map(userItemHTML).join('');
                highlightActive();
            })
            .catch(() => {});
        }

        // Click sa user sa listahan (delegated, safe sa kahit anong pangalan)
        document.getElementById('chatUserList').addEventListener('click', e => {
            const item = e.target.closest('.user-item');
            if (!item) return;
            openChat(Number(item.dataset.id), item.dataset.name, item.dataset.pic || '');
        });

        function searchUsers() {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                const query = document.getElementById('searchUser').value.trim();
                loadUsers(query);
            }, 300);
        }

        function openChat(id, name, pic = '') {
            currentChatWith = Number(id);
            scrollNext = true;
            highlightActive();

            document.getElementById('chatLayout').classList.add('chat-open');
            document.getElementById('chatHeader').style.display = 'flex';
            document.getElementById('chatWithName').textContent = name;

            const headerAvatar = document.getElementById('chatAvatar');
            headerAvatar.innerHTML = '';
            if (pic) {
                const img = document.createElement('img');
                img.src = pic;
                img.style.cssText = 'width: 100%; height: 100%; object-fit: cover;';
                headerAvatar.appendChild(img);
            } else {
                headerAvatar.textContent = (name || '?').charAt(0).toUpperCase();
            }

            document.getElementById('chatInputArea').style.display = 'flex';

            clearChatBadge(id);
            loadMessages();
            if (chatInterval) clearInterval(chatInterval);
            chatInterval = setInterval(loadMessages, 2000);
            checkNotif();
        }

        // Back button (mobile): balik sa inbox
        function closeChat() {
            document.getElementById('chatLayout').classList.remove('chat-open');
            if (chatInterval) { clearInterval(chatInterval); chatInterval = null; }
            currentChatWith = 0;
            highlightActive();
            loadUsers(document.getElementById('searchUser').value.trim());
        }

        // Nakikita ba talaga ang chat? (para tama ang "Seen")
        function chatIsVisible() {
            if (document.hidden) return false;
            try {
                if (window.frameElement && !window.parent.document.body.classList.contains('chat-open')) return false;
            } catch (e) {}
            return true;
        }

        // Tanggalin agad ang number sa chat na binuksan
        function clearChatBadge(id) {
            const badge = document.querySelector(`#user-item-${Number(id)} .unread-badge`);
            if (badge) badge.remove();
        }

        // May bagong message: i-refresh ang inbox
        window.addEventListener('chat:new', () => {
            loadUsers(document.getElementById('searchUser').value.trim());
        });

        function loadMessages() {
            if (currentChatWith === 0) return;
            const requestedFor = currentChatWith;
            const seen = chatIsVisible() ? 1 : 0;
            fetch(`get_messages.php?chat_with=${requestedFor}&seen=${seen}`)
            .then(res => res.json())
            .then(messages => {
                if (requestedFor !== currentChatWith) return;
                const box = document.getElementById('chatMessages');
                const isScrolledToBottom = scrollNext || (box.scrollHeight - box.clientHeight <= box.scrollTop + 50);
                scrollNext = false;

                if (!Array.isArray(messages) || messages.length === 0) {
                    box.innerHTML = '<div style="margin: auto; color: #999; font-size: 14px;">No messages yet. Say hi!</div>';
                    return;
                }

                const lastSentId = (messages.filter(x => x.sender_id != currentChatWith && x.is_deleted == 0).pop() || {}).id;
                if (seen && window.refreshUnread) window.refreshUnread();

                const html = messages.map(m => {
                    const isSent = m.sender_id != currentChatWith;
                    const time = new Date(m.created_at).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
                    msgCache[m.id] = m.message || '';

                    let content = '';
                    if (m.is_deleted == 1) {
                        content = `<span style="font-style: italic; opacity: 0.7;">🚫 This message was unsent.</span>`;
                    } else {
                        if (m.message) content += `<div>${esc(m.message)}</div>`;
                        if (m.image_path) content += `<img src="${esc(m.image_path)}" class="msg-image" onclick="window.open(this.src)">`;
                    }

                    let options = '';
                    if (m.is_deleted == 0) {
                        const mid = Number(m.id);
                        if (isSent) {
                            options = `
                                <div class="msg-options">
                                    ${m.message ? `<span onclick="editMessage(${mid})">Edit</span>` : ''}
                                    <span onclick="unsendMessage(${mid})" style="color: #e74c3c;">Unsend</span>
                                    <span onclick="removeForMe(${mid})" style="color: #999;">Remove</span>
                                </div>
                            `;
                        } else {
                            options = `
                                <div class="msg-options">
                                    <span onclick="removeForMe(${mid})" style="color: #999;">Remove</span>
                                </div>
                            `;
                        }
                    }

                    return `
                        <div class="msg-wrapper ${isSent ? 'msg-sent' : 'msg-received'}">
                            <div class="msg-bubble">${content}</div>
                            <div style="font-size: 11px; color: #999; margin-top: 5px;">${esc(time)}</div>
                            ${m.id == lastSentId ? `<div style="font-size: 11px; color: ${m.is_read == 1 ? '#0984e3' : '#999'}; font-weight: 600;">${m.is_read == 1 ? '✓✓ Seen' : (m.is_delivered == 1 ? '✓✓ Delivered' : '✓ Sent')}</div>` : ''}
                            ${options}
                        </div>
                    `;
                }).join('');

                box.innerHTML = html;
                if (isScrolledToBottom) box.scrollTop = box.scrollHeight;
            })
            .catch(() => {});
        }

        function sendMessage() {
            const input = document.getElementById('chatInput');
            const msg = input.value.trim();
            if (!msg || currentChatWith === 0) return;
            input.value = '';

            const fd = new FormData();
            fd.append('receiver_id', currentChatWith);
            fd.append('message', msg);

            scrollNext = true;
            fetch('send_message.php', { method: 'POST', body: fd })
            .then(() => loadMessages());
        }

        function uploadImage(event) {
            if (currentChatWith === 0) return;
            const file = event.target.files[0];
            if (!file) return;

            const fd = new FormData();
            fd.append('receiver_id', currentChatWith);
            fd.append('chat_image', file);

            scrollNext = true;
            fetch('send_message.php', { method: 'POST', body: fd })
            .then(() => {
                event.target.value = '';
                loadMessages();
            });
        }

        function unsendMessage(id) {
            showNotification('warning', 'Unsend Message', 'Do you want to unsend this message for everyone?', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Unsend', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('message_id', id);
                        fd.append('action', 'unsend');
                        fetch('manage_message.php', { method: 'POST', body: fd }).then(() => loadMessages());
                    }}
                ]
            });
        }

        function editMessage(id) {
            const oldMsg = msgCache[id] || '';
            customPrompt("Edit Message", "Update your message below:", oldMsg, (newMsg) => {
                if (newMsg === oldMsg) return;

                const fd = new FormData();
                fd.append('message_id', id);
                fd.append('new_message', newMsg);
                fd.append('action', 'edit');

                fetch('manage_message.php', { method: 'POST', body: fd })
                .then(() => loadMessages());
            });
        }

        function removeForMe(id) {
            showNotification('warning', 'Remove Message', 'Remove this message for you?', {
                buttons: [
                    { text: 'Cancel', type: 'secondary', action: 'close' },
                    { text: 'Remove', type: 'primary', action: () => {
                        const fd = new FormData();
                        fd.append('message_id', id);
                        fd.append('action', 'delete_for_me');
                        fetch('manage_message.php', { method: 'POST', body: fd }).then(() => loadMessages());
                    }}
                ]
            });
        }

        function handleEnter(e) {
            if (e.key === 'Enter') { e.preventDefault(); sendMessage(); }
        }

        loadUsers();

        // Galing sa Message button: buksan agad ang chat ng customer
        if (OPEN_USER) {
            openChat(Number(OPEN_USER.id), OPEN_USER.username, OPEN_USER.profile_pic || '');
            if (PREFILL) {
                const inp = document.getElementById('chatInput');
                inp.value = PREFILL;
                if (window.matchMedia('(hover: hover)').matches) inp.focus();
            }
        }
    </script>
</body>
</html>