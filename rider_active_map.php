<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
require_once 'rider_helper.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') {
    header("Location: login.html");
    exit;
}

$rider_id = $_SESSION['user_id'] ?? 0;
$order_id = intval($_GET['id'] ?? 0);

$stmt = $conn->prepare("SELECT o.*, u.username as customer_name, u.id as customer_id FROM orders o JOIN users u ON o.customer_id = u.id WHERE o.id = ? AND o.rider_id = ?");
$stmt->bind_param("ii", $order_id, $rider_id);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();

if (!$order) die("Order not found.");

$due = cod_amount($order['payment_method'] ?? 'COD', $order['total']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Navigation - Kylyn Café</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="notification.css">
    <link href="https://unpkg.com/maplibre-gl@3.3.1/dist/maplibre-gl.css" rel="stylesheet" />
    <style>
        :root {
            --green: #0f9d58;
            --green-dark: #0b7d46;
            --gold: #CEB180;
            --ink: #1f2430;
            --muted: #6b7280;
            --line: #eceef2;
            --bg: #ffffff;
            --radius: 20px;
            --gap: 14px;
            --safe-top: env(safe-area-inset-top, 0px);
            --safe-bottom: env(safe-area-inset-bottom, 0px);
        }
        * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
        html, body { margin: 0; height: 100%; }
        body {
            font-family: 'Poppins', sans-serif; background: #111; color: var(--ink);
            height: 100vh; height: 100dvh; overflow: hidden;
        }
        #map { position: absolute; inset: 0; z-index: 1; }

        /* ---------- TOP NAV CARD ---------- */
        .nav-header {
            position: absolute; z-index: 1000;
            top: calc(var(--gap) + var(--safe-top)); left: var(--gap); right: var(--gap);
            background: linear-gradient(135deg, var(--green), var(--green-dark));
            color: #fff; padding: 14px 18px; border-radius: var(--radius);
            display: flex; align-items: center; gap: 14px;
            box-shadow: 0 12px 30px rgba(0,0,0,.35);
        }
        .nav-icon {
            flex: none; width: 52px; height: 52px; border-radius: 16px;
            background: rgba(255,255,255,.18); display: grid; place-items: center;
        }
        .nav-icon i { font-size: 34px; }
        .nav-info { min-width: 0; flex: 1; }
        .nav-info h2 {
            margin: 0; font-size: 18px; font-weight: 700; line-height: 1.25;
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .nav-info p { margin: 3px 0 0; font-size: 13px; color: #d4f2e0; }
        .nav-chips { display: flex; gap: 6px; margin-top: 8px; flex-wrap: wrap; }
        .chip {
            background: rgba(255,255,255,.2); padding: 3px 10px; border-radius: 999px;
            font-size: 12px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;
        }

        /* ---------- FLOATING MAP BUTTONS ---------- */
        .map-fabs {
            position: absolute; z-index: 900; right: var(--gap);
            bottom: calc(var(--card-h, 230px) + var(--gap) + var(--safe-bottom) + 14px);
            display: flex; flex-direction: column; gap: 10px;
            transition: bottom .25s ease;
        }
        .fab {
            width: 46px; height: 46px; border-radius: 50%; border: 0; background: #fff; color: var(--ink);
            display: grid; place-items: center; font-size: 24px; cursor: pointer;
            box-shadow: 0 6px 18px rgba(0,0,0,.25);
        }
        .fab:active { transform: scale(.94); }
        .fab.active { background: var(--green); color: #fff; }

        /* ---------- BOTTOM CARD ---------- */
        .bottom-card {
            position: absolute; z-index: 1000;
            left: var(--gap); right: var(--gap); bottom: calc(var(--gap) + var(--safe-bottom));
            background: var(--bg); border-radius: 24px; padding: 18px;
            box-shadow: 0 -6px 30px rgba(0,0,0,.2);
            display: flex; flex-direction: column; gap: 14px;
        }
        .card-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
        .order-code {
            font-size: 12px; font-weight: 700; color: #8a6f3d; background: #f6efe1;
            padding: 4px 12px; border-radius: 999px; letter-spacing: .3px;
        }
        .status-pill {
            font-size: 12px; font-weight: 600; color: var(--green);
            display: inline-flex; align-items: center; gap: 5px;
        }
        .status-pill::before {
            content: ''; width: 8px; height: 8px; border-radius: 50%; background: var(--green);
            animation: pulse 1.6s infinite;
        }
        @keyframes pulse { 0%{box-shadow:0 0 0 0 rgba(15,157,88,.5)} 100%{box-shadow:0 0 0 9px rgba(15,157,88,0)} }

        .customer-row { display: flex; align-items: center; gap: 12px; }
        .avatar {
            flex: none; width: 44px; height: 44px; border-radius: 50%;
            background: var(--gold); color: #fff; display: grid; place-items: center;
            font-weight: 700; font-size: 18px; text-transform: uppercase;
        }
        .customer-name { font-size: 16px; font-weight: 700; margin: 0; }
        .customer-sub { font-size: 12px; color: var(--muted); margin: 0; }

        .info-list { display: grid; gap: 10px; }
        .info-row { display: flex; gap: 10px; align-items: flex-start; font-size: 13.5px; line-height: 1.4; }
        .info-row i { font-size: 20px; color: var(--gold); flex: none; margin-top: 1px; }
        .info-row small { display: block; font-size: 11px; color: var(--muted); font-weight: 500; text-transform: uppercase; letter-spacing: .4px; }
        .info-row a { color: inherit; text-decoration: none; font-weight: 600; }
        .info-row span.val { font-weight: 600; word-break: break-word; }

        .action-buttons { display: flex; gap: 10px; }
        .btn {
            border: 0; border-radius: 14px; padding: 15px; font-family: inherit; font-size: 15px; font-weight: 700;
            cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px;
            transition: transform .1s ease, filter .2s ease;
        }
        .btn:active { transform: scale(.97); }
        .btn i { font-size: 20px; }
        .btn-message { flex: 1; background: #f1f3f6; color: var(--ink); position: relative; }
        .btn-deliver { flex: 2; background: #00b894; color: #fff; box-shadow: 0 8px 18px rgba(0,184,148,.35); }
        .btn-deliver:hover { filter: brightness(1.05); }

        /* ---------- CHAT PANEL (map stays alive underneath) ---------- */
        .chat-backdrop {
            position: fixed; inset: 0; z-index: 1900; background: rgba(0,0,0,.35);
            opacity: 0; pointer-events: none; transition: opacity .25s ease;
        }
        .chat-panel {
            position: fixed; z-index: 2000; background: #fff; display: flex; flex-direction: column;
            overflow: hidden; box-shadow: 0 -10px 40px rgba(0,0,0,.3);
            /* mobile: bottom sheet */
            left: 0; right: 0; bottom: 0; height: 88vh; height: 88dvh;
            border-radius: 24px 24px 0 0;
            transform: translateY(105%); transition: transform .3s cubic-bezier(.22,.8,.3,1);
        }
        body.chat-open .chat-panel { transform: translateY(0); }
        body.chat-open .chat-backdrop { opacity: 1; pointer-events: auto; }

        .chat-head {
            flex: none; display: flex; align-items: center; gap: 12px; padding: 14px 16px;
            border-bottom: 1px solid var(--line);
        }
        .chat-head .avatar { width: 38px; height: 38px; font-size: 16px; }
        .chat-head .title { flex: 1; min-width: 0; }
        .chat-head .title b { display: block; font-size: 15px; }
        .chat-head .title span { font-size: 12px; color: var(--muted); }
        .chat-close {
            width: 38px; height: 38px; border-radius: 50%; border: 0; background: #f1f3f6;
            font-size: 22px; cursor: pointer; display: grid; place-items: center;
        }
        .chat-body { position: relative; flex: 1; background: #f7f8fa; }
        .chat-body iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; background: #fff; }
        .chat-loading {
            position: absolute; inset: 0; display: grid; place-items: center; color: var(--muted); font-size: 14px;
        }

        /* ---------- RIDER MARKER ---------- */
        .rider-marker { width: 46px; height: 46px; position: relative; }
        .rider-marker .pulse {
            position: absolute; inset: 0; border-radius: 50%; background: rgba(0,123,255,.25);
            animation: ring 2s infinite;
        }
        .rider-marker .dot {
            position: absolute; inset: 11px; border-radius: 50%; background: #007bff;
            border: 4px solid #fff; box-shadow: 0 4px 12px rgba(0,0,0,.4);
        }
        @keyframes ring { 0%{transform:scale(.5);opacity:1} 100%{transform:scale(1.4);opacity:0} }
        .dest-marker {
            width: 38px; height: 38px; border-radius: 50% 50% 50% 0; transform: rotate(-45deg);
            background: #e53935; border: 3px solid #fff; box-shadow: 0 6px 14px rgba(0,0,0,.4);
            display: grid; place-items: center;
        }
        .dest-marker::after { content: ''; width: 12px; height: 12px; border-radius: 50%; background: #fff; }

        /* ---------- DESKTOP / TABLET ---------- */
        @media (min-width: 768px) {
            .nav-header { left: var(--gap); right: auto; width: 400px; }
            .bottom-card { left: var(--gap); right: auto; width: 400px; }
            .map-fabs { right: var(--gap); bottom: calc(var(--gap) + 20px); }
            /* chat becomes a right-side drawer */
            .chat-panel {
                left: auto; right: 0; top: 0; bottom: 0; height: 100%; width: 420px;
                border-radius: 0; transform: translateX(105%);
            }
            body.chat-open .chat-panel { transform: translateX(0); }
            .chat-backdrop { background: rgba(0,0,0,.15); }
        }

        /* small phones / short screens */
        @media (max-width: 380px) {
            .nav-info h2 { font-size: 16px; }
            .bottom-card { padding: 14px; }
            .btn { padding: 13px; font-size: 14px; }
        }
        @media (max-height: 560px) and (orientation: landscape) {
            .nav-header { width: 340px; padding: 10px 14px; }
            .nav-chips { display: none; }
            .bottom-card { width: 340px; padding: 12px; gap: 10px; }
            .info-list { gap: 6px; }
            .customer-sub { display: none; }
            .chat-panel { width: 360px; }
        }
    </style>
</head>
<body>

    <div id="map"></div>

    <!-- TOP: navigation info -->
    <div class="nav-header">
        <div class="nav-icon"><i class='bx bx-navigation'></i></div>
        <div class="nav-info">
            <h2 id="navInstruction">Getting the location...</h2>
            <p id="navSub">Finding the route</p>
            <div class="nav-chips">
                <span class="chip"><i class='bx bx-ruler'></i> <span id="chipDist">-- km</span></span>
                <span class="chip"><i class='bx bx-time-five'></i> <span id="chipTime">-- min</span></span>
            </div>
        </div>
    </div>

    <!-- Map controls -->
    <div class="map-fabs">
        <button class="fab active" id="btnFollow" title="Follow me" aria-label="Follow my location"><i class='bx bx-current-location'></i></button>
        <button class="fab" id="btnFit" title="Show full route" aria-label="Show full route"><i class='bx bx-fullscreen'></i></button>
    </div>

    <!-- BOTTOM: order card -->
    <div class="bottom-card" id="bottomCard">
        <div class="card-top">
            <span class="order-code"><?= htmlspecialchars($order['order_code']) ?></span>
            <span class="status-pill">On the way</span>
        </div>

        <div class="customer-row">
            <div class="avatar"><?= htmlspecialchars(mb_substr($order['customer_name'], 0, 1)) ?></div>
            <div>
                <p class="customer-name"><?= htmlspecialchars($order['customer_name']) ?></p>
                <p class="customer-sub">Customer</p>
            </div>
        </div>

        <div class="info-list">
            <div class="info-row">
                <i class='bx bx-map'></i>
                <div><small>Deliver to</small><span class="val"><?= htmlspecialchars($order['delivery_address']) ?></span></div>
            </div>
            <div class="info-row">
                <i class='bx bx-phone'></i>
                <div><small>Contact</small><a href="tel:<?= htmlspecialchars($order['phone']) ?>"><?= htmlspecialchars($order['phone']) ?></a></div>
            </div>
        </div>

        <div class="info-row">
            <i class='bx bx-money'></i>
            <div><small>Collect from customer</small><span class="val"><?= $due > 0 ? '₱' . number_format($due, 2) : 'Bayad na' ?></span></div>
        </div>

        <div class="action-buttons">
            <button type="button" class="btn btn-message" id="btnMessage">
                <i class='bx bx-message-rounded-dots'></i> Message
            </button>
            <a href="rider_deliver.php?id=<?= (int)$order_id ?>" class="btn btn-deliver" style="text-decoration:none;">
                <i class='bx bx-check-double'></i> Delivered
            </a>
        </div>
    </div>

    <!-- CHAT PANEL: loads messages.php in an iframe, map keeps running behind it -->
    <div class="chat-backdrop" id="chatBackdrop"></div>
    <aside class="chat-panel" id="chatPanel" aria-hidden="true">
        <div class="chat-head">
            <div class="avatar"><?= htmlspecialchars(mb_substr($order['customer_name'], 0, 1)) ?></div>
            <div class="title">
                <b><?= htmlspecialchars($order['customer_name']) ?></b>
                <span><?= htmlspecialchars($order['order_code']) ?></span>
            </div>
            <button class="chat-close" id="chatClose" aria-label="Close chat"><i class='bx bx-x'></i></button>
        </div>
        <div class="chat-body">
            <div class="chat-loading" id="chatLoading">Loading chat...</div>
            <iframe id="chatFrame" title="Messages" data-src="messages.php?user=<?= (int)$order['customer_id'] ?>&embed=1"></iframe>
        </div>
    </aside>

    <script src="https://unpkg.com/maplibre-gl@3.3.1/dist/maplibre-gl.js"></script>
    <script src="notification.js"></script>
    <script>
        /* ================= CHAT PANEL ================= */
        const chatFrame = document.getElementById('chatFrame');
        const chatLoading = document.getElementById('chatLoading');
        let chatLoaded = false;

        function openChat() {
            if (!chatLoaded) {            // load once, keep it alive afterwards
                chatFrame.src = chatFrame.dataset.src;
                chatFrame.addEventListener('load', () => chatLoading.style.display = 'none', { once: true });
                chatLoaded = true;
            }
            document.body.classList.add('chat-open');
            document.getElementById('chatPanel').setAttribute('aria-hidden', 'false');
        }
        function closeChat() {
            document.body.classList.remove('chat-open');
            document.getElementById('chatPanel').setAttribute('aria-hidden', 'true');
        }
        document.getElementById('btnMessage').addEventListener('click', openChat);
        document.getElementById('chatClose').addEventListener('click', closeChat);
        document.getElementById('chatBackdrop').addEventListener('click', closeChat);
        document.addEventListener('keydown', e => { if (e.key === 'Escape') closeChat(); });

        /* keep floating buttons above the bottom card on mobile */
        const card = document.getElementById('bottomCard');
        function syncCardHeight() {
            document.documentElement.style.setProperty('--card-h', card.offsetHeight + 'px');
        }
        syncCardHeight();
        new ResizeObserver(syncCardHeight).observe(card);

        /* ================= MAP ================= */
        const map = new maplibregl.Map({
            container: 'map',
            style: 'https://tiles.openfreemap.org/styles/liberty',
            center: [120.9842, 14.5995],
            zoom: 16,
            pitch: 60,
            antialias: true
        });
        map.addControl(new maplibregl.NavigationControl({ showCompass: true, showZoom: false }), 'top-right');

        let customerAddress = <?= json_encode($order['delivery_address']) ?>;
        if (customerAddress.toLowerCase().includes("san isidro") && !customerAddress.toLowerCase().includes("rizal")) {
            customerAddress += ", Rodriguez, Rizal";
        }

        let riderMarker = null, destMarker = null;
        let destLat = null, destLng = null;
        let follow = true;
        let lastRouteAt = 0, lastRoutePos = null, lastSaveAt = 0;
        let routeCoords = [];

        const btnFollow = document.getElementById('btnFollow');
        function setFollow(v) { follow = v; btnFollow.classList.toggle('active', v); }
        btnFollow.addEventListener('click', () => {
            setFollow(true);
            if (riderMarker) map.easeTo({ center: riderMarker.getLngLat(), zoom: 17, pitch: 60, duration: 800 });
        });
        document.getElementById('btnFit').addEventListener('click', () => {
            if (!routeCoords.length) return;
            setFollow(false);
            const b = routeCoords.reduce((bb, c) => bb.extend(c), new maplibregl.LngLatBounds(routeCoords[0], routeCoords[0]));
            const padBottom = window.innerWidth >= 768 ? 60 : card.offsetHeight + 40;
            map.fitBounds(b, { padding: { top: 170, bottom: padBottom, left: 40, right: 40 }, pitch: 0, duration: 900 });
        });
        map.on('dragstart', () => setFollow(false));

        function distMeters(a, b) {
            const R = 6371000, toRad = x => x * Math.PI / 180;
            const dLat = toRad(b[1] - a[1]), dLng = toRad(b[0] - a[0]);
            const h = Math.sin(dLat/2)**2 + Math.cos(toRad(a[1])) * Math.cos(toRad(b[1])) * Math.sin(dLng/2)**2;
            return 2 * R * Math.asin(Math.sqrt(h));
        }

        function drawRoute(lng, lat) {
            fetch(`https://router.project-osrm.org/route/v1/driving/${lng},${lat};${destLng},${destLat}?overview=full&geometries=geojson`)
                .then(r => r.json())
                .then(d => {
                    if (!d.routes || !d.routes.length) return;
                    const route = d.routes[0];
                    routeCoords = route.geometry.coordinates;
                    document.getElementById('chipDist').innerText = `${(route.distance / 1000).toFixed(1)} km`;
                    document.getElementById('chipTime').innerText = `${Math.max(1, Math.round(route.duration / 60))} min`;
                    document.getElementById('navInstruction').innerText = `Go to ${customerAddress.split(',')[0]}`;
                    document.getElementById('navSub').innerText = 'Sundan ang asul na ruta';

                    const geo = { type: 'Feature', properties: {}, geometry: route.geometry };
                    if (map.getSource('route-source')) {
                        map.getSource('route-source').setData(geo);
                    } else {
                        map.addSource('route-source', { type: 'geojson', data: geo });
                        map.addLayer({ id: 'route-casing', type: 'line', source: 'route-source',
                            layout: { 'line-join': 'round', 'line-cap': 'round' },
                            paint: { 'line-color': '#ffffff', 'line-width': 12 } });
                        map.addLayer({ id: 'route-layer', type: 'line', source: 'route-source',
                            layout: { 'line-join': 'round', 'line-cap': 'round' },
                            paint: { 'line-color': '#007bff', 'line-width': 7 } });
                    }
                })
                .catch(err => console.log('Routing error:', err));
        }

        function onPosition(pos) {
            const lat = pos.coords.latitude, lng = pos.coords.longitude;

            if (riderMarker) {
                riderMarker.setLngLat([lng, lat]);
            } else {
                const el = document.createElement('div');
                el.className = 'rider-marker';
                el.innerHTML = '<div class="pulse"></div><div class="dot"></div>';
                riderMarker = new maplibregl.Marker({ element: el }).setLngLat([lng, lat]).addTo(map);
                map.jumpTo({ center: [lng, lat], zoom: 17 });
            }

            if (follow) map.easeTo({ center: [lng, lat], duration: 800 });

            // re-route only if first time, or moved 30m+, and at most every 8s
            const now = Date.now();
            if (!lastRoutePos || (now - lastRouteAt > 8000 && distMeters(lastRoutePos, [lng, lat]) > 30)) {
                lastRouteAt = now; lastRoutePos = [lng, lat];
                drawRoute(lng, lat);
            }

            // save location to DB every 5s
            if (now - lastSaveAt > 5000) {
                lastSaveAt = now;
                const fd = new FormData();
                fd.append('order_id', <?= (int)$order_id ?>);
                fd.append('lat', lat);
                fd.append('lng', lng);
                fetch('update_rider_location.php', { method: 'POST', body: fd }).catch(() => {});
            }
        }

        function onGpsError(err) {
            console.log('GPS Error:', err);
            document.getElementById('navInstruction').innerText = 'GPS not available';
            document.getElementById('navSub').innerText = 'I-on ang location permission';
        }

        // Geocode customer address, then start live tracking
        fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(customerAddress)}`)
            .then(r => { if (!r.ok) throw new Error('Geocoding failed'); return r.json(); })
            .then(data => {
                if (!data || !data.length) {
                    document.getElementById('navInstruction').innerText = 'Address not found';
                    document.getElementById('navSub').innerText = 'Hindi mahanap ang address';
                    return;
                }
                destLat = parseFloat(data[0].lat);
                destLng = parseFloat(data[0].lon);

                const el = document.createElement('div');
                el.className = 'dest-marker';
                destMarker = new maplibregl.Marker({ element: el, anchor: 'bottom' })
                    .setLngLat([destLng, destLat]).addTo(map);

                if (navigator.geolocation) {
                    navigator.geolocation.watchPosition(onPosition, onGpsError,
                        { enableHighAccuracy: true, maximumAge: 2000, timeout: 15000 });
                } else {
                    onGpsError('Geolocation unsupported');
                }
            })
            .catch(err => {
                console.error('Geocoding Error:', err);
                document.getElementById('navInstruction').innerText = 'Address not found';
            });
    </script>
</body>
</html>