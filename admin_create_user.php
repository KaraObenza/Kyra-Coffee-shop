<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.html");
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <!-- Siguraduhing naka-link ang admin.css para sa Sidebar -->
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng ibang pages) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        /* ===== MAIN CONTENT ===== */
        .main-content {
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            overflow: hidden;
            min-height: 100vh;
            box-sizing: border-box;
        }

        /* Background Fluid Design */
        .bg-fluid {
            position: absolute;
            top: -20%;
            left: -10%;
            width: 60%;
            height: 140%;
            background: linear-gradient(135deg, rgba(206, 177, 128, 0.2), rgba(229, 200, 150, 0.1));
            border-radius: 0 50% 50% 0;
            z-index: 0;
            pointer-events: none;
        }
        .bg-fluid-2 {
            position: absolute;
            bottom: -25%;
            right: -10%;
            width: 40%;
            height: 70%;
            background: linear-gradient(315deg, rgba(206, 177, 128, 0.15), rgba(229, 200, 150, 0.05));
            border-radius: 50% 0 0 50%;
            z-index: 0;
            pointer-events: none;
        }

        /* ===== FORM CARD ===== */
        .form-card {
            position: relative;
            background: #fff;
            width: 100%;
            max-width: 460px;
            padding: 40px;
            border-radius: 24px;
            box-shadow: 0 15px 40px rgba(0,0,0,0.08);
            z-index: 1;
            box-sizing: border-box;
            border-top: 5px solid #CEB180;
            animation: cardIn .45s ease;
        }
        @keyframes cardIn { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: none; } }

        .form-header { text-align: center; margin-bottom: 28px; }

        .form-icon {
            width: 72px;
            height: 72px;
            background: #161515;
            color: rgb(255, 250, 160);
            border: 3px dashed #CEB180;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 32px;
            margin: 0 auto 15px;
            box-shadow: 0 8px 20px rgba(22,21,21,0.2);
        }

        .form-header h2 { font-size: 26px; color: #161515; margin: 0 0 5px; }
        .form-header p { color: #777; font-size: 14px; margin: 0; }

        /* ===== INPUTS ===== */
        .field-label { display: block; font-size: 12px; font-weight: 700; text-transform: uppercase; color: #8a7a58; margin: 0 0 7px 3px; letter-spacing: .3px; }
        .input-group { position: relative; margin-bottom: 18px; }

        .input-group > i.lead {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 20px;
            color: #CEB180;
            pointer-events: none;
            transition: .3s;
        }
        .input-group:focus-within > i.lead { color: #161515; }

        .input-group input,
        .input-group select {
            width: 100%;
            box-sizing: border-box;
            padding: 15px 15px 15px 45px;
            border: 1px solid #eee;
            border-radius: 12px;
            font-size: 15px;
            font-family: inherit;
            background: #fafafa;
            color: #333;
            transition: 0.3s;
            outline: none;
            appearance: none;
            -webkit-appearance: none;
        }
        .input-group input.has-toggle,
        .input-group select { padding-right: 45px; }
        .input-group select { cursor: pointer; }
        .input-group select:invalid { color: #999; }

        .input-group input:focus,
        .input-group select:focus {
            border-color: #CEB180;
            background: #fff;
            box-shadow: 0 0 0 4px rgba(206, 177, 128, 0.15);
        }

        /* Eye toggle (kapareho ng login) */
        .toggle-password {
            position: absolute;
            right: 8px;
            top: 50%;
            transform: translateY(-50%);
            width: 38px;
            height: 38px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            color: #999;
            cursor: pointer;
            border-radius: 50%;
            transition: .2s;
            user-select: none;
        }
        .toggle-password:hover { color: #161515; background: #f0ebe0; }

        .select-arrow {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 22px;
            color: #999;
            pointer-events: none;
        }

        .hint {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            background: #f5efe2;
            color: #7a6540;
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 12px;
            line-height: 1.5;
            margin: 2px 0 6px;
        }
        .hint i { font-size: 16px; margin-top: 1px; color: #CEB180; }

        .btn-submit {
            width: 100%;
            padding: 15px;
            background: #CEB180;
            color: #fff;
            border: none;
            border-radius: 12px;
            font-size: 16px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: 0.3s;
            margin-top: 14px;
        }
        .btn-submit i { font-size: 22px; transition: .3s; }
        .btn-submit:hover:not(:disabled) {
            background: #161515;
            color: rgb(255, 250, 160);
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.12);
        }
        .btn-submit:hover:not(:disabled) i { transform: translateX(4px); }
        .btn-submit:disabled { opacity: .7; cursor: not-allowed; }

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
            .main-content { margin-left: 0 !important; padding: 15px !important; padding-top: 85px !important; padding-bottom: 30px !important; width: 100% !important; min-height: 100vh; min-height: 100dvh; align-items: flex-start; }
            .bg-fluid { width: 90%; }
            .bg-fluid-2 { display: none; }
            .form-card { padding: 28px 20px; border-radius: 20px; max-width: 520px; }
            .form-icon { width: 62px; height: 62px; font-size: 28px; }
            .form-header { margin-bottom: 22px; }
            .form-header h2 { font-size: 22px; }
            /* 16px para hindi mag-zoom ang iOS kapag nag-focus sa input */
            .input-group input, .input-group select { font-size: 16px; }
        }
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

    <!-- SIDEBAR -->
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
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">MANAGEMENT</div>
            <a href="admin_staff.php"><i class='bx bx-group'></i> Staff (Employee/Rider)</a>
            <a href="admin_users.php"><i class='bx bx-user'></i> Customers</a>
            <a href="admin_create_user.php" class="active"><i class='bx bx-user-plus'></i> Create Account</a>
            <a href="admin_archive.php"><i class='bx bx-archive'></i> Archive</a>
            <a href="admin_profile.php"><i class='bx bx-user-circle'></i> My Profile</a>

            <!-- LOGOUT BUTTON NA MAY CUSTOM MODAL -->
            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="main-content">
        <div class="bg-fluid"></div>
        <div class="bg-fluid-2"></div>

        <div class="form-card">
            <div class="form-header">
                <div class="form-icon">
                    <i class='bx bx-user-plus'></i>
                </div>
                <h2>Create Account</h2>
                <p>Add a new Employee or Rider</p>
            </div>

            <form id="createForm" autocomplete="off">
                <label class="field-label" for="username">Username</label>
                <div class="input-group">
                    <i class='bx bx-user lead'></i>
                    <input type="text" name="username" id="username" placeholder="Enter username" autocomplete="off" required>
                </div>

                <label class="field-label" for="email">Email</label>
                <div class="input-group">
                    <i class='bx bx-envelope lead'></i>
                    <input type="email" name="email" id="email" placeholder="Email Address (Gmail)" autocomplete="off" required>
                </div>

                <label class="field-label" for="password">Default Password</label>
                <div class="input-group">
                    <i class='bx bx-lock-alt lead'></i>
                    <input type="password" name="password" id="password" class="has-toggle" placeholder="Default Password" autocomplete="new-password" required>
                    <i class='bx bx-show toggle-password' data-target="password" role="button" aria-label="Show or hide password"></i>
                </div>

                <label class="field-label" for="role">Role</label>
                <div class="input-group">
                    <i class='bx bx-briefcase lead'></i>
                    <select name="role" id="role" required>
                        <option value="" disabled selected>Select Role</option>
                        <option value="employee">Employee</option>
                        <option value="rider">Rider</option>
                    </select>
                    <i class='bx bx-chevron-down select-arrow'></i>
                </div>

                <div class="hint"><i class='bx bx-info-circle'></i><span>Give the email and default password to the staff member so they can log in.</span></div>

                <button type="submit" id="createBtn" class="btn-submit">
                    Create Account <i class='bx bx-right-arrow-alt'></i>
                </button>
            </form>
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

        // ===== SHOW / HIDE PASSWORD =====
        document.querySelectorAll('.toggle-password').forEach(icon => {
            icon.addEventListener('click', function () {
                const input = document.getElementById(this.dataset.target);
                if (input.type === 'password') {
                    input.type = 'text';
                    this.classList.remove('bx-show');
                    this.classList.add('bx-hide');
                } else {
                    input.type = 'password';
                    this.classList.remove('bx-hide');
                    this.classList.add('bx-show');
                }
            });
        });

        // ===== CREATE ACCOUNT =====
        document.getElementById('createForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const btn = document.getElementById('createBtn');
            btn.disabled = true;
            btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Creating...";

            fetch('create_account.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.text()).then(data => {
                btn.disabled = false;
                btn.innerHTML = "Create Account <i class='bx bx-right-arrow-alt'></i>";

                const temp = document.createElement('div');
                temp.innerHTML = data;
                const scripts = temp.querySelectorAll('script');
                if (scripts.length > 0) eval(scripts[0].textContent);

                if (data.includes("Account Created")) {
                    this.reset();
                    // Ibalik sa hidden ang password pagkatapos mag-reset
                    const pw = document.getElementById('password');
                    const eye = document.querySelector('.toggle-password');
                    pw.type = 'password';
                    if (eye) { eye.classList.remove('bx-hide'); eye.classList.add('bx-show'); }
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = "Create Account <i class='bx bx-right-arrow-alt'></i>";
                showNotification('error', 'Connection Error', 'Please try again.');
            });
        });

        // Auto-update yung Notif sa Sidebar
        function checkSidebarNotif() {
            fetch('get_unread_count.php')
            .then(res => res.json())
            .then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) {
                        badge.textContent = data.total;
                        badge.style.display = 'inline-block';
                    } else {
                        badge.style.display = 'none';
                    }
                }
            })
            .catch(err => console.log("Notif error:", err));
        }
        checkSidebarNotif();
        setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>