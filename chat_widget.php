<!-- ================= CHAT WIDGET (IG STYLE) ================= -->
<style>
    /* Full Screen Overlay */
    .chat-overlay {
        position: fixed; top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(0,0,0,0.6); backdrop-filter: blur(5px);
        z-index: 99998; display: none; opacity: 0; transition: 0.3s;
    }
    .chat-overlay.active { display: block; opacity: 1; }

    /* Main Chat Container */
    .chat-container {
        position: fixed; top: 50%; left: 50%; transform: translate(-50%, -50%) scale(0.9);
        width: 900px; height: 600px; background: #fff; border-radius: 15px;
        box-shadow: 0 20px 50px rgba(0,0,0,0.2); z-index: 99999;
        display: none; opacity: 0; transition: 0.3s;
        overflow: hidden;
    }
    .chat-container.active { display: flex; opacity: 1; transform: translate(-50%, -50%) scale(1); }

    /* Left Sidebar (User List) */
    .chat-sidebar {
        width: 300px; border-right: 1px solid #eee; display: flex; flex-direction: column;
        background: #fff;
    }
    .chat-sidebar-header {
        padding: 20px; border-bottom: 1px solid #eee; display: flex; justify-content: space-between; align-items: center;
    }
    .chat-sidebar-header h2 { font-size: 18px; margin: 0; color: #333; }
    .chat-close-btn { background: none; border: none; font-size: 24px; cursor: pointer; color: #999; }
    
    .user-list { flex: 1; overflow-y: auto; }
    .user-item {
        display: flex; align-items: center; gap: 12px; padding: 15px 20px;
        cursor: pointer; transition: 0.2s; border-bottom: 1px solid #fafafa;
    }
    .user-item:hover, .user-item.active { background: #f5efe2; }
    .user-avatar {
        width: 45px; height: 45px; border-radius: 50%; background: #161515; color: yellow;
        display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 18px; overflow: hidden;
    }
    .user-info h4 { margin: 0; font-size: 14px; color: #333; }
    .user-info span { font-size: 12px; color: #999; text-transform: capitalize; }
    .unread-badge-widget { background: #e74c3c; color: #fff; font-size: 11px; padding: 2px 6px; border-radius: 10px; margin-left: auto; }

    /* Right Main Chat Area */
    .chat-main { flex: 1; display: flex; flex-direction: column; background: #fafafa; }
    
    .chat-main-header {
        padding: 15px 20px; background: #fff; border-bottom: 1px solid #eee;
        display: flex; align-items: center; gap: 10px;
    }
    .chat-main-header h3 { margin: 0; font-size: 16px; color: #333; }
    
    .chat-messages { flex: 1; padding: 20px; overflow-y: auto; display: flex; flex-direction: column; gap: 15px; }
    
    /* Message Bubbles */
    .msg-wrapper { display: flex; flex-direction: column; max-width: 70%; }
    .msg-sent { align-self: flex-end; align-items: flex-end; }
    .msg-received { align-self: flex-start; align-items: flex-start; }

    .msg-bubble {
        padding: 10px 15px; border-radius: 15px; font-size: 14px; line-height: 1.4; position: relative;
        word-wrap: break-word;
    }
    .msg-sent .msg-bubble { background: #CEB180; color: #fff; border-bottom-right-radius: 2px; }
    .msg-received .msg-bubble { background: #fff; color: #333; border-bottom-left-radius: 2px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); }
    
    /* Image sa Chat */
    .msg-image { max-width: 200px; border-radius: 10px; margin-top: 5px; cursor: pointer; }

    /* Options (Edit/Unsend) */
    .msg-options { font-size: 12px; color: #999; margin-top: 4px; display: flex; gap: 8px; opacity: 0; transition: 0.2s; cursor: pointer; }
    .msg-wrapper:hover .msg-options { opacity: 1; }
    .msg-options span:hover { color: #e74c3c; text-decoration: underline; }
    
    /* Chat Input */
    .chat-input-area {
        padding: 15px 20px; background: #fff; border-top: 1px solid #eee;
        display: flex; align-items: center; gap: 10px;
    }
    .chat-input-area input[type="text"] {
        flex: 1; padding: 12px 20px; border: 1px solid #ddd; border-radius: 30px;
        outline: none; font-family: inherit;
    }
    .chat-input-area input[type="file"] { display: none; }
    .btn-icon {
        background: none; border: none; font-size: 24px; cursor: pointer; color: #CEB180;
        transition: 0.3s;
    }
    .btn-icon:hover { color: #161515; }
    .btn-send {
        background: #161515; color: yellow; border: none; padding: 12px 25px;
        border-radius: 30px; cursor: pointer; font-weight: 600; transition: 0.3s;
    }
    .btn-send:hover { background: #CEB180; color: #fff; }
</style>

<!-- Floating Button -->
<button class="chat-fab" onclick="toggleChat()" style="position: fixed; bottom: 30px; right: 30px; width: 60px; height: 60px; border-radius: 50%; background: #161515; color: yellow; border: none; font-size: 30px; cursor: pointer; z-index: 9999; box-shadow: 0 10px 20px rgba(0,0,0,0.2); display: flex; align-items: center; justify-content: center; transition: 0.3s;">
    <i class='bx bx-message-dots'></i>
    <span id="widget-unread-badge" style="display: none; position: absolute; top: 0; right: 0; background: #e74c3c; color: #fff; font-size: 12px; padding: 2px 6px; border-radius: 10px; font-weight: bold;"></span>
</button>

<!-- Overlay -->
<div class="chat-overlay" id="chatOverlay" onclick="toggleChat()"></div>

<!-- Chat Container -->
<div class="chat-container" id="chatContainer">
    
    <!-- SIDEBAR -->
    <div class="chat-sidebar">
        <div class="chat-sidebar-header">
            <h2><i class='bx bx-chat'></i> Messages</h2>
            <button class="chat-close-btn" onclick="toggleChat()"><i class='bx bx-x'></i></button>
        </div>
        <div class="user-list" id="chatUserList">
            <!-- Dynamic Users -->
        </div>
    </div>

    <!-- MAIN CHAT -->
    <div class="chat-main">
        <div class="chat-main-header" id="chatHeader" style="display: none;">
            <div class="user-avatar" id="chatAvatar" style="width: 35px; height: 35px; font-size: 14px;">A</div>
            <h3 id="chatWithName">Select a user</h3>
        </div>
        
        <div class="chat-messages" id="chatMessages">
            <div style="margin: auto; text-align: center; color: #999;">
                <i class='bx bx-message-rounded-dots' style="font-size: 50px; color: #ddd;"></i>
                <p>Select a conversation to start messaging.</p>
            </div>
        </div>

        <div class="chat-input-area" id="chatInputArea" style="display: none;">
            <!-- Hidden File Input -->
            <input type="file" id="chatFileInput" accept="image/*" onchange="uploadImage(event)">
            <button class="btn-icon" onclick="document.getElementById('chatFileInput').click()"><i class='bx bx-image-add'></i></button>
            
            <input type="text" id="chatInput" placeholder="Type a message..." onkeypress="handleEnter(event)">
            <button class="btn-send" onclick="sendMessage()">Send</button>
        </div>
    </div>
</div>

<script>
    let currentChatWith = 0;
    let chatInterval = null;

    function toggleChat() {
        const container = document.getElementById('chatContainer');
        const overlay = document.getElementById('chatOverlay');
        container.classList.toggle('active');
        overlay.classList.toggle('active');
        if (container.classList.contains('active')) loadUsers();
    }

    function loadUsers() {
        fetch('get_users.php')
        .then(res => res.json())
        .then(users => {
            const list = document.getElementById('chatUserList');
            list.innerHTML = '';
            users.forEach(u => {
                const firstLetter = u.username.charAt(0).toUpperCase();
                
                // DYNAMIC PROFILE PIC
                const avatarContent = u.profile_pic 
                    ? `<img src="${u.profile_pic}" style="width: 100%; height: 100%; object-fit: cover;">` 
                    : firstLetter;

                const badge = u.unread > 0 ? `<span class="unread-badge-widget">${u.unread}</span>` : '';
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

    function openChat(id, name, pic = '') {
        currentChatWith = id;
        
        document.querySelectorAll('.user-item').forEach(el => el.classList.remove('active'));
        if(document.getElementById(`user-item-${id}`)) {
            document.getElementById(`user-item-${id}`).classList.add('active');
        }
        
        document.getElementById('chatHeader').style.display = 'flex';
        document.getElementById('chatWithName').textContent = name;
        
        // DYNAMIC PROFILE PIC SA HEADER
        const headerAvatar = document.getElementById('chatAvatar');
        if (pic) {
            headerAvatar.innerHTML = `<img src="${pic}" style="width: 100%; height: 100%; object-fit: cover;">`;
        } else {
            headerAvatar.textContent = name.charAt(0).toUpperCase();
        }

        document.getElementById('chatInputArea').style.display = 'flex';
        
        loadMessages();
        if(chatInterval) clearInterval(chatInterval);
        chatInterval = setInterval(loadMessages, 2000);
    }

    function loadMessages() {
        if(currentChatWith === 0) return;
        
        fetch(`get_messages.php?chat_with=${currentChatWith}`)
        .then(res => res.json())
        .then(messages => {
            const box = document.getElementById('chatMessages');
            const isScrolledToBottom = box.scrollHeight - box.clientHeight <= box.scrollTop + 50;
            
            if (messages.length === 0) {
                box.innerHTML = '<div style="margin: auto; color: #999; font-size: 13px;">No messages yet. Say hi!</div>';
                return;
            }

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
                                ${m.message ? `<span onclick="editMessage(${m.id}, '${m.message}')">Edit</span>` : ''}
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
                        <div style="font-size: 10px; color: #999; margin-top: 3px;">${time}</div>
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
        customPrompt("Edit Message", "Update your message below:", oldMsg, (newMsg) => {
            if (newMsg === oldMsg) return;
            const fd = new FormData();
            fd.append('message_id', id);
            fd.append('new_message', newMsg);
            fd.append('action', 'edit');
            fetch('manage_message.php', { method: 'POST', body: fd }).then(() => loadMessages());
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

    // ============ NOTIF CHECK FOR WIDGET ============
    function checkWidgetNotif() {
        fetch('get_unread_count.php')
        .then(res => res.json())
        .then(data => {
            const badge = document.getElementById('widget-unread-badge');
            if(badge) {
                if(data.total > 0) {
                    badge.textContent = data.total;
                    badge.style.display = 'block';
                } else {
                    badge.style.display = 'none';
                }
            }
        });
    }
    
    setInterval(checkWidgetNotif, 5000);
    checkWidgetNotif();
</script>