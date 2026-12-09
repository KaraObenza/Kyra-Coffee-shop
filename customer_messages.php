<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    header("Location: login.html");
    exit;
}

$user_id = $_SESSION['user_id'] ?? 0;

// Count Unread Messages
$unreadQuery = $conn->query("SELECT COUNT(*) as total FROM messages WHERE receiver_id = $user_id AND is_read = 0");
$unreadCount = $unreadQuery->fetch_assoc()['total'] ?? 0;

// Count Wishlist Items
$wishQuery = $conn->query("SELECT COUNT(*) as total FROM wishlists WHERE user_id = $user_id");
$wishlistCount = $wishQuery->fetch_assoc()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap');
        :root { --main-color: #CEB180; --yellow: yellow; --dark: #161515; --bg: #f5f5f5; --text: #333; --gray: #777; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Outfit', sans-serif; }
        body { background: var(--bg); color: var(--text); }
        html { font-size: 62.5%; }

        /* HEADER */
        header.cust-header {
            background: var(--dark); padding: 2rem 9%; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 1000; box-shadow: 0 .5rem 1rem rgba(0,0,0,0.5);
        }
        header.cust-header .logo { font-size: 3rem; font-weight: 700; color: rgb(255, 250, 160); text-decoration: none; }
        header.cust-header .logo span { color: var(--main-color); }
        
        header #toggler { display: none; }
        header .fa-bars { font-size: 3rem; color: var(--main-color); border-radius: .5rem; padding: .5rem; cursor: pointer; border: .1rem solid rgba(255,255,255,0.3); display: none; }
        
        .cust-nav { display: flex; align-items: center; gap: 2rem; }
        .cust-nav a { font-size: 2rem; color: var(--main-color); display: flex; align-items: center; gap: 0.5rem; text-decoration: none; position: relative; }
        .cust-nav a:hover, .cust-nav a.active { color: var(--yellow); }
        
        /* NAV BADGE */
        .nav-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }

        .cust-actions { display: flex; align-items: center; gap: 1.5rem; }
        .cart-icon { position: relative; font-size: 2.5rem; color: var(--main-color); text-decoration: none; }
        .cart-badge { position: absolute; top: -5px; right: -10px; background: #e74c3c; color: #fff; font-size: 1.2rem; font-weight: 700; width: 20px; height: 20px; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        
        /* LOGOUT BUTTON */
        .logout-btn { 
            display: flex; align-items: center; justify-content: center; 
            background: transparent; border: none; cursor: pointer; padding: 0; 
            color: var(--main-color); font-size: 2.5rem; transition: 0.3s;
        }
        .logout-btn:hover { color: var(--yellow); }

        /* CHAT LAYOUT */
        .main-content { padding: 2rem 9%; height: calc(100vh - 80px); }
        .chat-layout { display: flex; height: 100%; background: #fff; border-radius: 15px; box-shadow: 0 4px 20px rgba(0,0,0,0.08); overflow: hidden; border: 1px solid #eee; }
        .chat-sidebar { width: 320px; border-right: 1px solid #eee; display: flex; flex-direction: column; background: #fff; flex-shrink: 0; }
        .chat-sidebar-header { padding: 20px; border-bottom: 1px solid #eee; }
        .chat-sidebar-header h2 { margin: 0 0 15px 0; font-size: 20px; color: var(--text); display: flex; justify-content: space-between; align-items: center; }
        
        .search-container { position: relative; display: flex; gap: 5px; }
        .search-container input { width: 100%; padding: 10px 15px 10px 35px; border: 1px solid #ddd; border-radius: 20px; font-size: 1.4rem; outline: none; background: #fafafa; }
        .search-container input:focus { border-color: var(--main-color); background: #fff; }
        .search-container i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #999; }
        
        .user-list { flex: 1; overflow-y: auto; }
        .user-item { display: flex; align-items: center; gap: 15px; padding: 15px 20px; cursor: pointer; border-bottom: 1px solid #f5f5f5; transition: 0.2s; }
        .user-item:hover, .user-item.active { background: #f5efe2; }
        .user-avatar { width: 45px; height: 45px; border-radius: 50%; background: var(--dark); color: var(--yellow); display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; overflow: hidden; flex-shrink: 0; }
        .user-info h4 { margin: 0; font-size: 15px; color: var(--text); }
        .user-info span { font-size: 12px; color: #999; text-transform: capitalize; }
        .no-chats { text-align: center; color: #999; padding: 20px; font-size: 1.4rem; }
        .unread-badge { background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto; }

        .chat-main { flex: 1; display: flex; flex-direction: column; background: #fff; min-width: 0; }
        .chat-main-header { padding: 15px 25px; border-bottom: 1px solid #eee; display: flex; align-items: center; gap: 15px; background: #fff; }
        .chat-main-header h3 { margin: 0; font-size: 16px; color: var(--text); }
        .chat-messages { flex: 1; padding: 25px; overflow-y: auto; display: flex; flex-direction: column; gap: 15px; background: #fafafa; }
        
        .msg-wrapper { display: flex; flex-direction: column; max-width: 65%; }
        .msg-sent { align-self: flex-end; align-items: flex-end; }
        .msg-received { align-self: flex-start; align-items: flex-start; }
        .msg-bubble { padding: 12px 18px; border-radius: 20px; font-size: 1.5rem; line-height: 1.4; position: relative; word-wrap: break-word; }
        .msg-sent .msg-bubble { background: var(--main-color); color: #fff; border-bottom-right-radius: 4px; }
        .msg-received .msg-bubble { background: #fff; color: var(--text); border-bottom-left-radius: 4px; border: 1px solid #eee; }
        .msg-image { max-width: 250px; border-radius: 10px; margin-top: 8px; cursor: pointer; }
        
        .msg-options { font-size: 11px; color: #999; margin-top: 5px; display: flex; gap: 10px; opacity: 0; transition: 0.2s; cursor: pointer; }
        .msg-wrapper:hover .msg-options { opacity: 1; }
        .msg-options span:hover { color: #e74c3c; text-decoration: underline; }
        
        .chat-input-area { padding: 20px; background: #fff; border-top: 1px solid #eee; display: flex; align-items: center; gap: 10px; }
        .chat-input-area input[type="text"] { flex: 1; padding: 12px 20px; border: 1px solid #ddd; border-radius: 30px; outline: none; font-family: inherit; background: #fafafa; font-size: 1.4rem; min-width: 0; }
        .chat-input-area input[type="text"]:focus { border-color: var(--main-color); background: #fff; }
        .chat-input-area input[type="file"] { display: none; }
        .btn-icon { background: none; border: none; font-size: 24px; cursor: pointer; color: var(--main-color); flex-shrink: 0; }
        .btn-send { background: var(--dark); color: var(--yellow); border: none; padding: 12px 20px; border-radius: 30px; cursor: pointer; font-weight: 600; font-size: 1.4rem; flex-shrink: 0; }

        /* MODALS */
        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(22, 21, 21, .75); backdrop-filter: blur(5px); display: flex; align-items: center; justify-content: center; z-index: 9999; opacity: 0; visibility: hidden; transition: .3s; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        
        .modal-box { 
            background: #fff; width: 90%; max-width: 400px; border-radius: 2rem; 
            padding: 4rem 3rem 3rem; border-top: .6rem solid var(--yellow); 
            transform: scale(.9); transition: .3s; text-align: center; position: relative; 
        }
        .modal-overlay.active .modal-box { transform: scale(1); }
        
        /* ITO YUNG X BUTTON SA MODAL */
        .modal-close-x { 
            position: absolute; top: 1.5rem; right: 1.8rem; 
            font-size: 2.5rem; color: #bbb; cursor: pointer; 
            background: none; border: none; padding: 0;
            display: flex; align-items: center; justify-content: center;
        }
        .modal-close-x:hover { color: #e74c3c; }

        .modal-icon-wrapper { display: flex; align-items: center; justify-content: center; width: 8rem; height: 8rem; margin: 0 auto 2rem; border-radius: 50%; background: #161515; color: #f39c12; font-size: 3.5rem; border: .3rem dashed #f39c12; }
        .modal-box h2 { font-size: 2.5rem; color: var(--text); margin-bottom: 1rem; font-weight: 700; }
        .modal-box p { font-size: 1.6rem; color: #777; margin-bottom: 2.5rem; line-height: 1.5; }
        
        .modal-buttons { display: flex; gap: 1.2rem; flex-direction: column; }
        .modal-btn { display: block; width: 100%; padding: 1.3rem; border-radius: 5rem; font-size: 1.6rem; font-weight: 600; cursor: pointer; text-align: center; transition: 0.2s; text-decoration: none; border: none; }
        .btn-outline { background: transparent; border: 0.2rem solid var(--text); color: var(--text); }
        .btn-outline:hover { background: #f5f5f5; }
        /* WALANG UNDERLINE DITO */
        .btn-dark { background: var(--text); color: #fff; border: 0.2rem solid var(--text); text-decoration: none; }
        .btn-dark:hover { background: #333; }

        /* RESPONSIVE */
        @media (max-width: 768px) {
            header .fa-bars { display: block; }
            header .cust-nav { position: absolute; top: 100%; left: 0; right: 0; background: #333; border-top: .1rem solid rgba(255,255,255,0.1); clip-path: polygon(0 0, 100% 0, 100% 0, 0 0); flex-direction: column; padding: 1rem; transition: clip-path 0.3s ease; z-index: 1000; }
            header #toggler:checked ~ .cust-nav { clip-path: polygon(0 0, 100% 0, 100% 100%, 0 100%); }
            header .cust-nav a { margin: 1.5rem; padding: 1.5rem; background: #141313; display: block; text-align: center; width: 100%; justify-content: center; }
            
            .main-content { padding: 1rem; height: calc(100vh - 70px); }
            .chat-layout { flex-direction: column; }
            .chat-sidebar { width: 100%; height: 100%; border-right: none; }
            .chat-main { display: none; height: 100%; }
            .chat-layout.show-chat .chat-sidebar { display: none; }
            .chat-layout.show-chat .chat-main { display: flex; }
            
            .chat-input-area { padding: 10px; gap: 8px; }
            .btn-send { padding: 10px 15px; }
            .msg-wrapper { max-width: 85%; }
        }
    </style>
</head>
<body>

    <header class="cust-header">
        <input type="checkbox" id="toggler">
        <label for="toggler" class="fas fa-bars"></label>
        <a href="customer_dashboard.php" class="logo">Kylyn <span>Cafe</span></a>
        
        <nav class="cust-nav">
            <a href="menu.html"><i class='bx bx-coffee'></i> Menu</a>
            <a href="customer_orders.php"><i class='bx bx-receipt'></i> My Orders</a>
            
            <a href="wishlist.php">
                <i class='bx bx-heart'></i> Wishlist
                <?php if($wishlistCount > 0): ?>
                    <span class='nav-badge'><?= $wishlistCount ?></span>
                <?php endif; ?>
            </a>
            
            <a href="customer_messages.php" class="active">
                <i class='bx bx-message-dots'></i> Messages
                <?php if($unreadCount > 0): ?>
                    <span class='nav-badge'><?= $unreadCount ?></span>
                <?php endif; ?>
            </a>
            
            <a href="customer_profile.php"><i class='bx bx-user'></i> Profile</a>
        </nav>

        <div class="cust-actions">
            <a href="customer_cart.php" class="cart-icon">
                <i class='bx bx-cart'></i>
                <span class="cart-badge" id="cartBadge" style="display:none;">0</span>
            </a>
            
            <!-- ITO YUNG ICON NA HINDI KO GINALAW -->
            <button class="logout-btn" onclick="openLogoutModal()" title="Logout">
                <i class='bx bx-exit'></i>
            </button>
        </div>
    </header>

    <main class="main-content">
        <div class="chat-layout" id="chatLayout">
            <div class="chat-sidebar">
                <div class="chat-sidebar-header">
                    <h2>Inbox</h2>
                    <div class="search-container">
                        <i class='bx bx-search'></i>
                        <input type="text" id="searchUser" placeholder="Search name..." onkeyup="searchUsers()">
                    </div>
                </div>
                <div class="user-list" id="chatUserList">
                    <!-- Dynamic Users dito -->
                </div>
            </div>

            <div class="chat-main">
                <div class="chat-main-header" id="chatHeader" style="display: none;">
                    <button onclick="backToList()" style="background:none; border:none; font-size: 24px; margin-right: 10px; cursor: pointer; display: none;" id="backBtn"><i class='bx bx-arrow-back'></i></button>
                    <div class="user-avatar" id="chatAvatar" style="width: 35px; height: 35px; font-size: 14px;">A</div>
                    <h3 id="chatWithName">Select a user</h3>
                </div>
                
                <div class="chat-messages" id="chatMessages">
                    <div style="margin: auto; text-align: center; color: #999;">
                        <i class='bx bx-message-rounded-dots' style="font-size: 60px; color: #ddd;"></i>
                        <p style="font-size: 1.5rem;">Select a conversation to start messaging.</p>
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

    <!-- 🔧 LOGOUT CONFIRMATION MODAL (MAY EKIS AT WALANG UNDERLINE) -->
    <div class="modal-overlay" id="logoutModal">
        <div class="modal-box">
            <!-- ETO YUNG EKIS -->
            <button class="modal-close-x" onclick="closeLogoutModal()"><i class='bx bx-x'></i></button>
            
            <div class="modal-icon-wrapper">
                <i class='bx bx-error'></i>
            </div>
            <h2>Confirm Logout</h2>
            <p>Are you sure you want to log out of your account?</p>
            
            <div class="modal-buttons">
                <button onclick="closeLogoutModal()" class="modal-btn btn-outline">Cancel</button>
                <!-- GINAWANG BUTTON PARA WALANG UNDERLINE -->
                <button onclick="window.location.href='logout.php'" class="modal-btn btn-dark">Yes, Log Out</button>
            </div>
        </div>
    </div>

    <script src="notification.js"></script>
    <script>
        let currentChatWith = 0;
        let chatInterval = null;
        let searchTimeout = null;
        
        const urlParams = new URLSearchParams(window.location.search);
        const startChatId = urlParams.get('chat');

        // --- LOGOUT MODAL LOGIC ---
        function openLogoutModal() { document.getElementById('logoutModal').classList.add('active'); }
        function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
        document.getElementById('logoutModal').addEventListener('click', function(e) {
            if (e.target === this) closeLogoutModal();
        });

        // --- CHAT LOGIC ---
        function loadUsers(search = '') {
            fetch(`get_users.php?search=${encodeURIComponent(search)}`)
            .then(res => res.json())
            .then(users => {
                const list = document.getElementById('chatUserList');
                list.innerHTML = '';
                
                if(users.length === 0 && !startChatId) {
                    list.innerHTML = '<div class="no-chats">No messages yet. Use the search bar to find someone!</div>';
                    return;
                }

                users.forEach(u => {
                    const firstLetter = u.username.charAt(0).toUpperCase();
                    const avatarContent = u.profile_pic ? `<img src="${u.profile_pic}" style="width: 100%; height: 100%; object-fit: cover;">` : firstLetter;
                    const badge = u.unread > 0 ? `<span class="unread-badge">${u.unread}</span>` : '';
                    
                    list.innerHTML += `
                        <div class="user-item" id="user-item-${u.id}" onclick="openChat(${u.id}, '${u.username}', '${u.profile_pic || ''}')">
                            <div class="user-avatar">${avatarContent}</div>
                            <div class="user-info" style="flex: 1;">
                                <h4>${u.username}</h4>
                                <span>${u.role}</span>
                            </div>
                            ${badge}
                        </div>
                    `;
                });
            });
        }

        function searchUsers() {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(() => {
                loadUsers(document.getElementById('searchUser').value.trim());
            }, 300);
        }

        function openChat(id, name, pic = '') {
            currentChatWith = id;
            document.querySelectorAll('.user-item').forEach(el => el.classList.remove('active'));
            if(document.getElementById(`user-item-${id}`)) {
                document.getElementById(`user-item-${id}`).classList.add('active');
            }
            
            document.getElementById('chatLayout').classList.add('show-chat');
            document.getElementById('backBtn').style.display = (window.innerWidth <= 768) ? 'block' : 'none';

            document.getElementById('chatHeader').style.display = 'flex';
            document.getElementById('chatWithName').textContent = name;
            
            const headerAvatar = document.getElementById('chatAvatar');
            if (pic) {
                headerAvatar.innerHTML = `<img src="${pic}" style="width: 100%; height: 100%; object-fit: cover;">`;
            } else {
                headerAvatar.textContent = name.charAt(0).toUpperCase();
            }

            document.getElementById('chatInputArea').style.display = 'flex';
            
            clearChatBadge(id);
            loadMessages();
            if(chatInterval) clearInterval(chatInterval);
            chatInterval = setInterval(loadMessages, 2000);
        }

        function backToList() {
            document.getElementById('chatLayout').classList.remove('show-chat');
            document.getElementById('backBtn').style.display = 'none';
            clearInterval(chatInterval);
            currentChatWith = 0;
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
            if(currentChatWith === 0) return;
            const requestedFor = currentChatWith;
            const seen = chatIsVisible() ? 1 : 0;
            fetch(`get_messages.php?chat_with=${requestedFor}&seen=${seen}`)
            .then(res => res.json())
            .then(messages => {
                if (requestedFor !== currentChatWith) return;
                if (seen && window.refreshUnread) window.refreshUnread();
                const box = document.getElementById('chatMessages');
                const isScrolledToBottom = box.scrollHeight - box.clientHeight <= box.scrollTop + 50;
                
                if (messages.length === 0) {
                    box.innerHTML = '<div style="margin: auto; color: #999; font-size: 14px;">No messages yet. Say hi!</div>';
                    return;
                }

                const lastSentId = (messages.filter(x => x.sender_id != currentChatWith && x.is_deleted == 0).pop() || {}).id;
                box.innerHTML = '';
                messages.forEach(m => {
                    const isSent = m.sender_id != currentChatWith; 
                    const time = new Date(m.created_at).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});
                    
                    let content = '';
                    if(m.is_deleted == 1) {
                        content = `<span style="font-style: italic; opacity: 0.7;">🚫 This message was unsent.</span>`;
                    } else {
                        if(m.message) content += `<div>${m.message}</div>`;
                        if(m.image_path) content += `<img src="${m.image_path}" class="msg-image" onclick="window.open(this.src)">`;
                    }

                    let options = '';
                    if(m.is_deleted == 0) {
                        if (isSent) {
                            options = `
                                <div class="msg-options">
                                    ${m.message ? `<span onclick="editMessage(${m.id}, '${m.message.replace(/'/g, "\\'")}')">Edit</span>` : ''}
                                    <span onclick="unsendMessage(${m.id})" style="color: #e74c3c;">Unsend</span>
                                    <span onclick="removeForMe(${m.id})" style="color: #999;">Remove</span>
                                </div>
                            `;
                        } else {
                            options = `
                                <div class="msg-options">
                                    <span onclick="removeForMe(${m.id})" style="color: #999;">Remove</span>
                                </div>
                            `;
                        }
                    }

                    box.innerHTML += `
                        <div class="msg-wrapper ${isSent ? 'msg-sent' : 'msg-received'}">
                            <div class="msg-bubble">${content}</div>
                            <div style="font-size: 11px; color: #999; margin-top: 5px;">${time}</div>
                            ${m.id == lastSentId ? `<div style="font-size: 11px; color: ${m.is_read == 1 ? '#0984e3' : '#999'}; font-weight: 600;">${m.is_read == 1 ? '✓✓ Seen' : (m.is_delivered == 1 ? '✓✓ Delivered' : '✓ Sent')}</div>` : ''}
                            ${options}
                        </div>
                    `;
                });
                
                if (isScrolledToBottom) box.scrollTop = box.scrollHeight;
            });
        }

        function sendMessage() {
            const input = document.getElementById('chatInput');
            const msg = input.value.trim();
            if (!msg || currentChatWith === 0) return;
            input.value = '';
            
            const fd = new FormData();
            fd.append('receiver_id', currentChatWith);
            fd.append('message', msg);

            fetch('send_message.php', { method: 'POST', body: fd })
            .then(() => {
                loadMessages();
                document.getElementById('chatMessages').scrollTop = document.getElementById('chatMessages').scrollHeight;
            });
        }

        function uploadImage(event) {
            if (currentChatWith === 0) return;
            const file = event.target.files[0];
            if (!file) return;

            const fd = new FormData();
            fd.append('receiver_id', currentChatWith);
            fd.append('chat_image', file);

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

        function editMessage(id, oldMsg) {
            const newMsg = prompt("Edit Message:", oldMsg);
            if (newMsg === null || newMsg.trim() === '' || newMsg === oldMsg) return;

            const fd = new FormData();
            fd.append('message_id', id);
            fd.append('new_message', newMsg.trim());
            fd.append('action', 'edit');

            fetch('manage_message.php', { method: 'POST', body: fd })
            .then(() => loadMessages());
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

        function updateCartBadge() {
            const cart = JSON.parse(localStorage.getItem('kylyn_cart') || '[]');
            const badge = document.getElementById('cartBadge');
            if (badge) {
                const count = cart.reduce((sum, i) => sum + (i.qty || 0), 0);
                badge.textContent = count;
                badge.style.display = count > 0 ? 'flex' : 'none';
            }
        }

        window.addEventListener('load', () => {
            loadUsers();
            updateCartBadge();
            
            if(startChatId) {
                fetch(`get_user_info.php?id=${startChatId}`)
                .then(res => res.json())
                .then(data => {
                    if (data && data.username) {
                        openChat(data.id, data.username, data.profile_pic || '');
                    } else {
                        openChat(startChatId, 'User ' + startChatId, '');
                    }
                })
                .catch(() => {
                    openChat(startChatId, 'User ' + startChatId, '');
                });
            }
        });
    </script>
</body>
</html>