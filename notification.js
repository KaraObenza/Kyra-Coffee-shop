// ================= NOTIFICATION MODAL =================

(function() {
    // Create overlay HTML kung wala pa
    if (!document.getElementById('notifOverlay')) {
        const overlayHTML = `
            <div class="notif-overlay" id="notifOverlay">
                <div class="notif-box">
                    <button class="notif-close" id="notifClose">✕</button>
                    <div class="notif-icon" id="notifIcon">
                        <i class="bx bx-info-circle"></i>
                    </div>
                    <h3 class="notif-title" id="notifTitle">Title</h3>
                    <p class="notif-message" id="notifMessage">Message</p>
                    <div class="notif-buttons" id="notifButtons"></div>
                </div>
            </div>
        `;
        document.body.insertAdjacentHTML('beforeend', overlayHTML);
    }

    const overlay = document.getElementById('notifOverlay');
    const iconEl = document.getElementById('notifIcon');
    const titleEl = document.getElementById('notifTitle');
    const messageEl = document.getElementById('notifMessage');
    const buttonsEl = document.getElementById('notifButtons');
    const closeBtn = document.getElementById('notifClose');

    const icons = {
        success: 'bx bx-check-circle',
        error: 'bx bx-x-circle',
        warning: 'bx bx-error',
        info: 'bx bx-info-circle',
        loading: null
    };

    window.showNotification = function(type, title, message, options = {}) {
        buttonsEl.innerHTML = '';
        iconEl.className = 'notif-icon ' + type;
        
        if (type === 'loading') {
            iconEl.innerHTML = '';
            iconEl.className = 'notif-spinner';
        } else {
            iconEl.innerHTML = `<i class="${icons[type] || icons.info}"></i>`;
        }

        titleEl.textContent = title || '';
        messageEl.textContent = message || '';
        closeBtn.style.display = type === 'loading' ? 'none' : 'block';

        const buttons = options.buttons || [{ text: 'OK', type: 'primary', action: 'close' }];
        
        buttons.forEach(btn => {
            const btnEl = document.createElement('button');
            btnEl.className = 'notif-btn notif-btn-' + (btn.type || 'primary');
            btnEl.textContent = btn.text;
            btnEl.addEventListener('click', () => {
                if (btn.action === 'close') {
                    closeNotification();
                } else if (typeof btn.action === 'function') {
                    btn.action();
                } else if (typeof btn.action === 'string') {
                    window.location.href = btn.action;
                }
            });
            buttonsEl.appendChild(btnEl);
        });

        overlay.classList.add('active');
    };

    window.closeNotification = function() {
        overlay.classList.remove('active');
    };

    closeBtn.addEventListener('click', closeNotification);

    overlay.addEventListener('click', (e) => {
        if (e.target === overlay) closeNotification();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeNotification();
    });

    // ================= AUTO-PARSE alert() FROM PHP =================
    window.alert = function(message) {
        let type = 'info';
        let cleanMessage = message;

        if (message.includes('✅') || message.toLowerCase().includes('success')) {
            type = 'success';
            cleanMessage = message.replace(/✅/g, '').trim();
        } else if (message.includes('❌') || message.toLowerCase().includes('fail') || message.toLowerCase().includes('error')) {
            type = 'error';
            cleanMessage = message.replace(/❌/g, '').trim();
        } else if (message.toLowerCase().includes('incorrect') || message.toLowerCase().includes('invalid') || message.toLowerCase().includes('expired')) {
            type = 'warning';
        }

        const parts = cleanMessage.split('\n\n');
        const title = parts.length > 1 ? 'Notice' : '';
        const msg = parts.join('\n\n');

        showNotification(type, title, msg);
    };

        // ================= CUSTOM PROMPT (EDIT MESSAGE) =================
    window.customPrompt = function(title, message, defaultValue, callback) {
        // Gumawa ng overlay
        let overlay = document.createElement('div');
        overlay.className = 'notif-overlay active';
        overlay.style.zIndex = '99999';
        
        overlay.innerHTML = `
            <div class="notif-box" style="max-width: 400px;">
                <div class="notif-icon info" style="background: #f5efe2; color: #CEB180; border: 2px dashed #CEB180;">
                    <i class="bx bx-edit"></i>
                </div>
                <h3 class="notif-title" style="font-size: 20px;">${title}</h3>
                <p class="notif-message" style="font-size: 14px;">${message}</p>
                
                <input type="text" id="customPromptInput" value="${defaultValue}" style="width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 8px; font-family: inherit; margin-bottom: 20px; outline: none; font-size: 14px;">
                
                <div class="notif-buttons" style="display: flex; gap: 10px; justify-content: center;">
                    <button class="notif-btn notif-btn-secondary" id="promptCancel" style="width: auto; padding: 10px 25px;">Cancel</button>
                    <button class="notif-btn notif-btn-primary" id="promptSave" style="width: auto; padding: 10px 25px;">Save Changes</button>
                </div>
            </div>
        `;
        
        document.body.appendChild(overlay);
        const input = document.getElementById('customPromptInput');
        input.focus();
        input.setSelectionRange(input.value.length, input.value.length); // Ilagay cursor sa dulo

        // Actions
        document.getElementById('promptCancel').onclick = () => overlay.remove();
        document.getElementById('promptSave').onclick = () => {
            const val = input.value.trim();
            if (val !== "") {
                callback(val);
                overlay.remove();
            }
        };
        
        // Enter key to save
        input.addEventListener('keypress', (e) => {
            if (e.key === 'Enter') {
                document.getElementById('promptSave').click();
            }
        });
    };
    
        // ================= LOGOUT CONFIRMATION FUNCTION =================
    window.confirmLogout = function() {
        showNotification('warning', 'Confirm Logout', 'Are you sure you want to log out of your account?', {
            buttons: [
                { 
                    text: 'Cancel', 
                    type: 'secondary', 
                    action: 'close' 
                },
                { 
                    text: 'Yes, Log Out', 
                    type: 'primary', 
                    action: () => {
                        window.location.href = 'logout.php';
                    }
                }
            ]
        });
    };
})();
// ================= MESSAGE NOTIFICATIONS: badge + "ting" =================
(function() {
    let audio = null;

    // Pinapayagan lang ng browser ang tunog pagkatapos ng unang click / pindot
    function unlock() {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        if (!audio) audio = new Ctx();
        if (audio.state === 'suspended') audio.resume();
    }
    document.addEventListener('pointerdown', unlock);
    document.addEventListener('keydown', unlock);

    function ting() {
        unlock();
        if (!audio || audio.state !== 'running') return;
        [[1046.5, 0], [1568, 0.11]].forEach(([freq, delay]) => {
            const osc = audio.createOscillator();
            const gain = audio.createGain();
            const start = audio.currentTime + delay;
            osc.type = 'sine';
            osc.frequency.value = freq;
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(0.25, start + 0.015);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.45);
            osc.connect(gain).connect(audio.destination);
            osc.start(start);
            osc.stop(start + 0.5);
        });
    }
    window.playTing = ting;

    function setBadge(total) {
        const targets = [
            { link: '.cust-nav a[href="customer_messages.php"]', cls: 'nav-badge', show: 'flex', css: '' },
            { link: '.sidebar-menu a[href="messages.php"]', cls: '', show: 'inline-block', css: 'background:#e74c3c;color:#fff;font-size:11px;padding:2px 6px;border-radius:10px;margin-left:auto;' }
        ];
        targets.forEach(t => {
            const link = document.querySelector(t.link);
            if (!link) return;
            let badge = link.querySelector('span');
            if (!badge) {
                if (!total) return;
                badge = document.createElement('span');
                badge.className = t.cls;
                badge.style.cssText = t.css;
                link.appendChild(badge);
            }
            badge.textContent = total;
            badge.style.display = total > 0 ? t.show : 'none';
        });
    }

    let previous = null;
    function check() {
        fetch('get_unread_count.php', { cache: 'no-store' })
            .then(res => res.json())
            .then(data => {
                if (!data.user) return;
                setBadge(data.total);

                const key = 'kylyn_last_msg_' + data.user;
                let last = null;
                try { last = localStorage.getItem(key); } catch (e) {}
                if (data.latest > Number(last || 0)) {
                    if (last !== null || previous !== null) ting();
                    try { localStorage.setItem(key, data.latest); } catch (e) {}
                } else if (last === null) {
                    try { localStorage.setItem(key, 0); } catch (e) {}
                }
                if (previous !== null && previous !== data.latest) window.dispatchEvent(new Event('chat:new'));
                previous = data.latest;
            })
            .catch(() => {});
    }

    window.refreshUnread = check;
    check();
    setInterval(check, 3000);
})();