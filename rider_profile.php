<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') {
    header("Location: login.html");
    exit;
}

$myId = intval($_SESSION['user_id'] ?? 0);

$userQuery = $conn->query("SELECT * FROM users WHERE id = $myId");
$rider = $userQuery ? $userQuery->fetch_assoc() : null;
if (!$rider) {
    header("Location: login.html");
    exit;
}

// ===== STATS =====
$totalDelivered = (int)($conn->query("SELECT COUNT(*) as c FROM orders WHERE rider_id = $myId AND status = 'delivered'")->fetch_assoc()['c'] ?? 0);
$totalPickups   = (int)($conn->query("SELECT COUNT(*) as c FROM orders WHERE rider_id = $myId")->fetch_assoc()['c'] ?? 0);
$avgRating = 0;
$check_col = $conn->query("SHOW COLUMNS FROM reviews LIKE 'rider_rating'");
if ($check_col && $check_col->num_rows > 0) {
    $rating_res = $conn->query("SELECT AVG(r.rider_rating) as r FROM reviews r JOIN orders o ON r.order_id = o.id WHERE o.rider_id = $myId AND r.rider_rating > 0");
    if ($rating_res) $avgRating = (float)($rating_res->fetch_assoc()['r'] ?? 0);
}

// Mensahe na ipapakita pagka-load ng notification.js
$flash = null;

// ===== HANDLE PROFILE UPDATE =====
if (isset($_POST['update_profile'])) {
    $newName = trim($_POST['username'] ?? '');
    $newEmail = trim($_POST['email'] ?? '');
    $currentPass = $_POST['current_password'] ?? '';
    $newPass = $_POST['new_password'] ?? '';

    $passwordUpdated = false;
    $hashed = '';
    $errorMsg = '';

    if ($newName === '' || $newEmail === '') {
        $errorMsg = "Username and email are required.";
    } elseif (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = "Please enter a valid email address.";
    }

    // Email dapat hindi gamit ng iba
    if ($errorMsg === '') {
        $dup = $conn->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
        $dup->bind_param("si", $newEmail, $myId);
        $dup->execute();
        $dup->store_result();
        if ($dup->num_rows > 0) $errorMsg = "That email is already used by another account.";
        $dup->close();
    }

    // Password change (optional)
    if ($errorMsg === '' && (!empty($currentPass) || !empty($newPass))) {
        if (empty($currentPass) || empty($newPass)) {
            $errorMsg = "Please fill in both Current Password and New Password to change it.";
        } elseif (!password_verify($currentPass, $rider['password'])) {
            $errorMsg = "Incorrect current password.";
        } elseif (strlen($newPass) < 6) {
            $errorMsg = "New password must be at least 6 characters.";
        } else {
            $hashed = password_hash($newPass, PASSWORD_DEFAULT);
            $passwordUpdated = true;
        }
    }

    if ($errorMsg === '') {
        // Image Upload
        $profilePic = $rider['profile_pic'];
        if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/profiles/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['profile_pic']['tmp_name']);
            if (isset($allowed[$mime])) {
                $newFileName = uniqid('rider_') . '.' . $allowed[$mime];
                if (move_uploaded_file($_FILES['profile_pic']['tmp_name'], $uploadDir . $newFileName)) {
                    $profilePic = $uploadDir . $newFileName;
                }
            }
        }

        if ($passwordUpdated) {
            $stmt = $conn->prepare("UPDATE users SET username=?, email=?, password=?, profile_pic=? WHERE id=?");
            $stmt->bind_param("ssssi", $newName, $newEmail, $hashed, $profilePic, $myId);
        } else {
            $stmt = $conn->prepare("UPDATE users SET username=?, email=?, profile_pic=? WHERE id=?");
            $stmt->bind_param("sssi", $newName, $newEmail, $profilePic, $myId);
        }

        if ($stmt->execute()) {
            $_SESSION['username'] = $newName;
            $flash = ['type' => 'success', 'title' => 'Profile Updated!', 'msg' => 'Your changes have been saved.', 'reload' => true];
            $rider = $conn->query("SELECT * FROM users WHERE id = $myId")->fetch_assoc();
        } else {
            $flash = ['type' => 'error', 'title' => 'Update Failed', 'msg' => 'Something went wrong.', 'reload' => false];
        }
        $stmt->close();
    } else {
        $flash = ['type' => 'error', 'title' => 'Oops!', 'msg' => $errorMsg, 'reload' => false];
    }
}

$memberSince = !empty($rider['created_at']) ? date('M Y', strtotime($rider['created_at'])) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Kylyn Café</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="admin.css">
    <link rel="stylesheet" href="notification.css">
    <style>
        /* ===== SIDEBAR (kapareho ng admin / employee) ===== */
        .sidebar-brand { color: rgb(255, 250, 160); display: flex; align-items: center; gap: 10px; }
        .sidebar-brand span { color: #CEB180; }
        .sidebar-brand img { width: 35px; height: 35px; object-fit: contain; }
        button.logout-link { background: transparent; border: none; width: 100%; text-align: left; cursor: pointer; font-family: inherit; font-size: 14px; font-weight: 500; display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #ff7675; transition: all 0.3s ease; border-left: 3px solid transparent; margin-top: 20px; }
        button.logout-link:hover { background: rgba(255,118,117,0.1); color: #fff; border-left-color: #ff7675; transform: translateX(5px); }
        button.logout-link i { font-size: 20px; transition: all 0.3s ease; }
        button.logout-link:hover i { transform: scale(1.2) rotate(-10deg); color: #ff7675; }

        /* ===== PROFILE LAYOUT ===== */
        .profile-container { display: grid; grid-template-columns: 340px 1fr; gap: 28px; margin-top: 20px; align-items: start; }

        .profile-card { background: #fff; border-radius: 18px; text-align: center; box-shadow: 0 4px 18px rgba(0,0,0,0.06); overflow: hidden; }
        .pc-banner { height: 100px; background: linear-gradient(135deg, #161515 0%, #3a3226 55%, #CEB180 100%); position: relative; }
        .pc-banner::after { content: ""; position: absolute; right: -30px; top: -40px; width: 130px; height: 130px; border-radius: 50%; background: rgba(255,250,160,0.12); }
        .pc-body { padding: 0 28px 32px; }

        .avatar-wrap { position: relative; width: 130px; height: 130px; margin: -65px auto 16px; }
        .profile-img-box { width: 130px; height: 130px; border-radius: 50%; background: #fafafa; overflow: hidden; border: 5px solid #fff; box-shadow: 0 0 0 3px #CEB180, 0 8px 20px rgba(0,0,0,0.15); display: flex; align-items: center; justify-content: center; }
        .profile-img-box img { width: 100%; height: 100%; object-fit: cover; }
        .profile-img-box i { font-size: 80px; color: #ddd; }
        .avatar-edit { position: absolute; right: 2px; bottom: 4px; width: 38px; height: 38px; border-radius: 50%; background: #161515; color: rgb(255,250,160); border: 3px solid #fff; display: flex; align-items: center; justify-content: center; font-size: 18px; cursor: pointer; transition: .25s; }
        .avatar-edit:hover { background: #CEB180; color: #fff; transform: scale(1.08); }
        .avatar-note { display: none; font-size: 12px; color: #00a383; background: #e8f8f5; border-radius: 20px; padding: 4px 12px; margin: -4px auto 14px; width: fit-content; }
        .avatar-note.show { display: block; }

        .profile-card h2 { color: #161515; margin: 0 0 4px; font-size: 24px; font-weight: 700; word-break: break-word; }
        .profile-card .email { color: #777; font-size: 14px; margin: 0 0 14px; word-break: break-all; }
        .role-badge { display: inline-flex; align-items: center; gap: 5px; background: #161515; color: rgb(255,250,160); font-size: 12px; font-weight: 700; padding: 5px 14px; border-radius: 20px; margin-bottom: 22px; }
        .role-badge i { font-size: 15px; color: #CEB180; }

        .stat-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .stat { background: #f5efe2; border-radius: 12px; padding: 14px 10px; }
        .stat h3 { font-size: 22px; color: #161515; margin: 0 0 2px; }
        .stat h3 .bx { color: #e67e22; font-size: 20px; vertical-align: -2px; }
        .stat small { font-size: 11px; color: #7a6540; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; }

        /* Right: Edit Card */
        .edit-card { background: #fff; border-radius: 18px; padding: 30px; box-shadow: 0 4px 18px rgba(0,0,0,0.06); }
        .section-title { display: flex; align-items: center; gap: 10px; color: #161515; font-size: 17px; font-weight: 700; margin: 0 0 20px; padding-bottom: 14px; border-bottom: 1px solid #eee; }
        .section-title .ico { width: 34px; height: 34px; border-radius: 10px; background: #f5efe2; color: #CEB180; display: flex; align-items: center; justify-content: center; font-size: 19px; }
        .section-title small { font-weight: 500; color: #999; font-size: 12px; margin-left: 4px; }
        .section-gap { margin-top: 34px; }

        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-size: 12px; color: #8a7a58; margin-bottom: 7px; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; }
        .form-control { width: 100%; box-sizing: border-box; padding: 13px 15px; border: 1px solid #e6e6e6; border-radius: 10px; font-family: inherit; font-size: 14px; outline: none; transition: 0.3s; background: #fafafa; color: #333; }
        .form-control:focus { border-color: #CEB180; background: #fff; box-shadow: 0 0 0 4px rgba(206, 177, 128, 0.15); }

        .pw-wrap { position: relative; }
        .pw-wrap .form-control { padding-right: 50px; }
        .toggle-password { position: absolute; right: 7px; top: 50%; transform: translateY(-50%); width: 36px; height: 36px; display: flex; align-items: center; justify-content: center; font-size: 22px; color: #999; cursor: pointer; border-radius: 50%; transition: .2s; user-select: none; }
        .toggle-password:hover { color: #161515; background: #f0ebe0; }

        .form-actions { display: flex; justify-content: flex-end; margin-top: 28px; padding-top: 20px; border-top: 1px dashed #e5e5e5; }
        .btn-save { background: #161515; color: #fff; border: none; padding: 14px 30px; border-radius: 10px; cursor: pointer; font-weight: 600; font-family: inherit; transition: 0.3s; display: inline-flex; align-items: center; gap: 8px; font-size: 14px; }
        .btn-save i { font-size: 19px; }
        .btn-save:hover { background: #CEB180; transform: translateY(-2px); box-shadow: 0 8px 18px rgba(206,177,128,0.4); }

        /* ===== MOBILE HEADER & DRAWER ===== */
        .mobile-header { display: none; background: #161515; padding: 12px 16px; justify-content: space-between; align-items: center; position: fixed; top: 0; left: 0; width: 100%; box-sizing: border-box; z-index: 1001; box-shadow: 0 2px 10px rgba(0,0,0,0.3); }
        .mobile-header .logo {
            margin-right: 110px;
        }
        .mobile-header .logo { color: rgb(255,250,160); font-size: 20px; font-weight: 700; display: flex; align-items: center; gap: 10px; text-decoration: none; }
        .mobile-header .logo span { color: #CEB180; }
        .mobile-header .logo img { width: 30px; height: 30px; object-fit: contain; }
        .mobile-menu-btn { background: #2a2a2a; border: 1px solid #444; border-radius: 8px; color: #CEB180; font-size: 24px; cursor: pointer; padding: 5px 10px; display: flex; align-items: center; justify-content: center; }
        .sidebar-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 1999; backdrop-filter: blur(2px); }
        .sidebar-overlay.active { display: block; }
        body.no-scroll { overflow: hidden; }

        @media (max-width: 1100px) { .profile-container { grid-template-columns: 300px 1fr; gap: 20px; } }
        @media (max-width: 900px) { .profile-container { grid-template-columns: 1fr; } }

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

            .profile-container { margin-top: 10px; }
            .pc-body { padding: 0 20px 26px; }
            .edit-card { padding: 22px 18px; }
            .form-row { grid-template-columns: 1fr; gap: 0; }
            .form-control { font-size: 16px; }
        }
    </style>
</head>
<body>

    <!-- MOBILE HEADER (Hamburger Menu) -->
    <div class="mobile-header">
        <button class="mobile-menu-btn" onclick="toggleSidebar()" aria-label="Toggle menu"><i class='bx bx-menu'></i></button>  
        <a href="rider_dashboard.php" class="logo">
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
            <a href="rider_dashboard.php"><i class='bx bxs-dashboard'></i> Dashboard</a>
            <a href="rider_activity.php"><i class='bx bx-history'></i> Activity Log</a>
            <a href="messages.php" id="nav-messages"><i class='bx bx-message-dots'></i> Messages <span id="sidebar-msg-badge" style="display:none; background:#e74c3c; color:#fff; font-size:11px; padding:2px 6px; border-radius:10px; margin-left:auto;"></span></a>

            <div class="menu-label" style="margin-top: 20px;">ACCOUNT</div>
            <a href="rider_profile.php" class="active"><i class='bx bx-user-circle'></i> My Profile</a>

            <button type="button" onclick="confirmLogout()" class="logout-link"><i class='bx bx-log-out'></i> Logout</button>
        </div>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <h1>My Profile</h1>
                <p>Manage your personal information and security.</p>
            </div>
        </header>

        <div class="profile-container">
            <!-- LEFT: PROFILE CARD -->
            <div class="profile-card">
                <div class="pc-banner"></div>
                <div class="pc-body">
                    <div class="avatar-wrap">
                        <div class="profile-img-box" id="avatarBox">
                            <?php if (!empty($rider['profile_pic'])): ?>
                                <img src="<?= htmlspecialchars($rider['profile_pic']) ?>" alt="Profile">
                            <?php else: ?>
                                <i class='bx bxs-user'></i>
                            <?php endif; ?>
                        </div>
                        <label for="profilePicInput" class="avatar-edit" title="Change photo"><i class='bx bxs-camera'></i></label>
                    </div>
                    <div class="avatar-note" id="avatarNote"><i class='bx bx-check'></i> New photo selected. Click Save Changes.</div>

                    <h2><?= htmlspecialchars($rider['username']) ?></h2>
                    <p class="email"><?= htmlspecialchars($rider['email']) ?></p>
                    <div class="role-badge"><i class='bx bx-cycling'></i> Rider</div>

                    <div class="stat-row">
                        <div class="stat">
                            <h3><?= $totalPickups ?></h3>
                            <small>Pick Ups</small>
                        </div>
                        <div class="stat">
                            <h3><?= $totalDelivered ?></h3>
                            <small>Deliveries</small>
                        </div>
                        <div class="stat">
                            <h3><?= number_format($avgRating, 1) ?> <i class='bx bxs-star'></i></h3>
                            <small>My Rating</small>
                        </div>
                        <div class="stat">
                            <h3><?= $memberSince ? htmlspecialchars($memberSince) : '—' ?></h3>
                            <small>Member Since</small>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT: EDIT FORM -->
            <div class="edit-card">
                <form method="POST" enctype="multipart/form-data">
                    <input type="file" name="profile_pic" id="profilePicInput" accept="image/jpeg,image/png,image/webp" hidden>

                    <div class="section-title">
                        <span class="ico"><i class='bx bx-user'></i></span> Edit Profile Details
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="username">Username</label>
                            <input type="text" id="username" name="username" class="form-control" value="<?= htmlspecialchars($rider['username']) ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="email">Email Address</label>
                            <input type="email" id="email" name="email" class="form-control" value="<?= htmlspecialchars($rider['email']) ?>" required>
                        </div>
                    </div>

                    <div class="section-title section-gap">
                        <span class="ico"><i class='bx bx-lock-alt'></i></span> Change Password <small>(Optional)</small>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="current_password">Current Password</label>
                            <div class="pw-wrap">
                                <input type="password" id="current_password" name="current_password" class="form-control" placeholder="Enter current password" autocomplete="current-password">
                                <i class='bx bx-show toggle-password' data-target="current_password" role="button" aria-label="Show or hide password"></i>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="new_password">New Password</label>
                            <div class="pw-wrap">
                                <input type="password" id="new_password" name="new_password" class="form-control" placeholder="At least 6 characters" autocomplete="new-password">
                                <i class='bx bx-show toggle-password' data-target="new_password" role="button" aria-label="Show or hide password"></i>
                            </div>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" name="update_profile" class="btn-save">
                            <i class='bx bx-save'></i> Save Changes
                        </button>
                    </div>
                </form>
            </div>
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

        // ===== PROFILE PHOTO PREVIEW =====
        document.getElementById('profilePicInput').addEventListener('change', function () {
            const file = this.files[0];
            if (!file) return;
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
                this.value = '';
                showNotification('warning', 'Invalid File', 'Please choose a JPG, PNG or WEBP image.');
                return;
            }
            if (file.size > 2 * 1024 * 1024) {
                this.value = '';
                showNotification('warning', 'File Too Large', 'Please choose an image that is 2MB or smaller.');
                return;
            }
            const box = document.getElementById('avatarBox');
            box.innerHTML = '';
            const img = document.createElement('img');
            img.src = URL.createObjectURL(file);
            img.alt = 'Preview';
            box.appendChild(img);
            document.getElementById('avatarNote').classList.add('show');
        });

        // ===== MESSAGE MULA SA SERVER (success / error) =====
        <?php if ($flash): ?>
        (function () {
            const f = <?= json_encode($flash, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
            if (f.reload) {
                showNotification(f.type, f.title, f.msg, {
                    buttons: [{ text: 'OK', type: 'primary', action: () => { window.location.href = 'rider_profile.php'; } }]
                });
            } else {
                showNotification(f.type, f.title, f.msg);
            }
        })();
        <?php endif; ?>

        // ===== SIDEBAR MESSAGE BADGE =====
        function checkSidebarNotif() {
            fetch('get_unread_count.php').then(res => res.json()).then(data => {
                const badge = document.getElementById('sidebar-msg-badge');
                if (badge) {
                    if (data.total > 0) { badge.textContent = data.total; badge.style.display = 'inline-block'; }
                    else { badge.style.display = 'none'; }
                }
            }).catch(() => {});
        }
        checkSidebarNotif();
        setInterval(checkSidebarNotif, 5000);
    </script>
</body>
</html>