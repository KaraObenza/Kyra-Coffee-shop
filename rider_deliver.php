<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
require_once 'rider_helper.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') { header("Location: login.html"); exit; }
$rider_id = (int)($_SESSION['user_id'] ?? 0);
$order_id = (int)($_GET['id'] ?? 0);
ensure_rider_tables($conn);
backfill_active($conn);

$st = $conn->prepare("SELECT o.*, u.username AS customer_name FROM orders o JOIN users u ON o.customer_id = u.id
    WHERE o.id = ? AND o.rider_id = ? AND o.status = 'out_for_delivery'");
$st->bind_param("ii", $order_id, $rider_id);
$st->execute();
$order = $st->get_result()->fetch_assoc();
if (!$order) { header("Location: rider_dashboard.php"); exit; }

$expected = cod_amount($order['payment_method'] ?? 'COD', $order['total']);
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST)) $errors[] = 'Masyadong malaki ang photo. Kumuha ulit.';
    elseif (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) $errors[] = 'Nag-expire ang form. Subukan ulit.';

    $note = mb_substr(trim((string)($_POST['rider_note'] ?? '')), 0, 500);
    $collected = 0.0;
    if ($expected > 0) {
        $raw = trim((string)($_POST['collected'] ?? ''));
        if (!is_numeric($raw) || $raw < 0 || $raw > 99999999) $errors[] = 'Ilagay ang halagang natanggap mo sa customer.';
        else {
            $collected = round((float)$raw, 2);
            if (abs($collected - $expected) >= 0.01 && $note === '') $errors[] = 'Hindi tugma ang halaga. Ilagay ang dahilan sa note.';
        }
    }

    // OPTIONAL: rating ng customer sa phone ng rider
    $rateNow = !empty($_POST['rate_now']);
    $p = (int)($_POST['product_rating'] ?? 0);
    $r = (int)($_POST['rider_rating'] ?? 0);
    $overall = trim((string)($_POST['overall_feedback'] ?? ''));
    if ($rateNow && ($p < 1 || $p > 5 || $r < 1 || $r > 5 || $overall === '')) $errors[] = 'Kumpletuhin ang rating (*) o isara ang rating section.';

    // PHOTO (required)
    $ext = '';
    $f = $_FILES['photo'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) $errors[] = 'Kumuha ng picture ng na-deliver.';
    elseif ($f['size'] > 15 * 1024 * 1024) $errors[] = 'Masyadong malaki ang photo (max 15MB).';
    else {
        $info = @getimagesize($f['tmp_name']);
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $ext = $types[$info['mime'] ?? ''] ?? '';
        if ($ext === '') $errors[] = 'JPG, PNG o WEBP lang na photo ang puwede.';
    }

    if (!$errors) {
        $dir = 'uploads/deliveries/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $path = $dir . 'delivery_' . $order_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $path)) $errors[] = 'Hindi ma-save ang photo.';
    }

    if (!$errors) {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $conn->begin_transaction();
            $status = $rateNow ? 'completed' : 'delivered';   // completed = hindi na magre-review sa sariling account
            $u = $conn->prepare("UPDATE orders SET status = ? WHERE id = ? AND rider_id = ? AND status = 'out_for_delivery'");
            $u->bind_param("sii", $status, $order_id, $rider_id);
            $u->execute();
            if ($u->affected_rows < 1) throw new Exception('Na-update na ang order.');

            $remit = $expected > 0 ? 'pending' : 'none';
            $flag = $rateNow ? 1 : 0;
            $d = $conn->prepare("UPDATE rider_deliveries SET rider_id = ?, delivered_at = NOW(), photo = ?, expected_amount = ?, collected_amount = ?, rider_note = ?, rated_on_rider_phone = ?, remit_status = ? WHERE order_id = ?");
            $d->bind_param("isddsisi", $rider_id, $path, $expected, $collected, $note, $flag, $remit, $order_id);
            $d->execute();

            if ($rateNow) {
                $cid = (int)$order['customer_id'];
                $text = "Product: " . trim((string)($_POST['product_feedback'] ?? '')) . " | Rider: " . trim((string)($_POST['rider_feedback'] ?? '')) . " | Overall: $overall";
                $zero = 0;
                $rv = $conn->prepare("INSERT INTO reviews (order_id, customer_id, rider_id, product_rating, employee_rating, rider_rating, review_text) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $rv->bind_param("iiiiiis", $order_id, $cid, $rider_id, $p, $zero, $r, $text);
                $rv->execute();
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            @unlink($path);
            error_log('rider_deliver: ' . $e->getMessage());
            $errors[] = 'Hindi na-save. Subukan ulit.';
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        if (!$errors) {
            send_order_message($conn, $order_id, 'delivered');
            header("Location: rider_dashboard.php?done=1"); exit;
        }
    }
}
$old = fn($k) => htmlspecialchars((string)($_POST[$k] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Complete Delivery - Kylyn Café</title>
<link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
<style>
*{box-sizing:border-box} body{margin:0;background:#faf7f2;font-family:Poppins,Arial,sans-serif;color:#161515}
.top{background:#161515;color:#CEB180;padding:14px 16px;display:flex;gap:12px;align-items:center;font-weight:700}
.top a{color:#CEB180;font-size:26px;display:flex;text-decoration:none}
main{max-width:520px;margin:0 auto;padding:16px}
.box{background:#fff;border:1px solid #eee5d6;border-radius:16px;padding:16px;margin-bottom:14px}
h3{margin:0 0 10px;font-size:16px} p{margin:4px 0;font-size:14px}
.due{background:#fff3cd;color:#856404;border-radius:12px;padding:14px;text-align:center;margin-top:10px}
.due b{display:block;font-size:30px}
input[type=number],textarea{width:100%;padding:12px;border:1px solid #e5ddd0;border-radius:10px;font:inherit;font-size:16px;margin:6px 0 10px}
.btn{width:100%;padding:14px;border:0;border-radius:12px;font:inherit;font-weight:700;font-size:15px;cursor:pointer;display:flex;justify-content:center;align-items:center;gap:8px}
.cam{background:#0984e3;color:#fff} .rate{background:#fff;border:2px solid #CEB180} .go{background:#00b894;color:#fff} .go:disabled{opacity:.6}
#preview{display:none;width:100%;max-height:340px;object-fit:contain;border-radius:12px;background:#111;margin-bottom:10px}
.req{color:#e74c3c} .err{background:#fdeaea;color:#c0392b;border-radius:12px;padding:12px 16px;margin-bottom:14px;font-size:14px}
.stars{display:flex;gap:6px;margin-bottom:8px} .stars button{background:none;border:0;font-size:36px;color:#ccc;cursor:pointer;padding:0 2px} .stars button.on{color:#f39c12}
#rateBox{display:none;margin-top:14px}
/* Webcam modal (PC) */
#camModal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.9);z-index:3000;flex-direction:column;align-items:center;justify-content:center;gap:14px;padding:16px}
#camModal video{width:100%;max-width:520px;max-height:70vh;border-radius:12px;background:#000}
#camModal .row{display:flex;gap:10px;width:100%;max-width:520px}
#camModal .btn{flex:1}
.snap{background:#00b894;color:#fff} .cancel{background:#fff;color:#161515}
</style>
</head>
<body>
<div class="top"><a href="rider_dashboard.php" aria-label="Back"><i class='bx bx-arrow-back'></i></a> Complete Delivery</div>
<main>
<div class="err" id="err" style="<?= $errors ? '' : 'display:none' ?>"><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
<div class="box">
    <h3><?= htmlspecialchars($order['order_code']) ?></h3>
    <p><b><?= htmlspecialchars($order['customer_name']) ?></b></p>
    <p><?= htmlspecialchars($order['delivery_address'] ?? '') ?></p>
    <div class="due"><?php if ($expected > 0): ?>Amount to collect from customer<b>₱<?= number_format($expected, 2) ?></b><?php else: ?><b>Bayad na</b>Walang sisingilin<?php endif; ?></div>
</div>
<form method="POST" enctype="multipart/form-data" id="form">
    <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
    <div class="box">
        <h3>Proof of delivery<span class="req">*</span></h3>
        <img id="preview" alt="Preview ng delivery">
        <input type="file" name="photo" id="photo" accept="image/*" capture="environment" hidden>
        <button type="button" class="btn cam" id="camBtn"><i class='bx bx-camera'></i> <span id="camText">Open Camera</span></button>
    </div>
    <?php if ($expected > 0): ?>
    <div class="box">
        <h3>Amount recieved from customer<span class="req">*</span></h3>
        <input type="number" name="collected" id="collected" step="0.01" min="0" inputmode="decimal" placeholder="0.00" value="<?= $old('collected') ?>">
        <p>Remit this amount to the admin. (Exclude change)</p>
    </div>
    <?php endif; ?>
    <div class="box">
        <h3>Note <small>(required when the amount don't match)</small></h3>
        <textarea name="rider_note" maxlength="500" rows="2"><?= $old('rider_note') ?></textarea>
    </div>
    <div class="box">
        <button type="button" class="btn rate" id="rateBtn"><i class='bx bx-star'></i> <span id="rateText">Enter Customer Rating(Optional)</span></button>
        <input type="hidden" name="rate_now" id="rateNow" value="">
        <div id="rateBox">
            <p>Hand your phone to the customer. If they enter customer rating here, they won't need to leave a review on their account</p>
            <?php foreach (['product' => 'Product Quality', 'rider' => 'Rider Service'] as $k => $label): ?>
                <h3><?= $label ?> <span class="req">*</span></h3>
                <div class="stars" data-for="<?= $k ?>_rating"><?php for ($i = 1; $i <= 5; $i++): ?><button type="button" data-v="<?= $i ?>" aria-label="<?= $i ?> star">★</button><?php endfor; ?></div>
                <input type="hidden" name="<?= $k ?>_rating" id="<?= $k ?>_rating" value="0">
                <textarea name="<?= $k ?>_feedback" rows="2" placeholder="Feedback (optional)"></textarea>
            <?php endforeach; ?>
            <h3>Overall Experience <span class="req">*</span></h3>
            <textarea name="overall_feedback" id="overall" rows="2"></textarea>
        </div>
    </div>
    <button type="submit" class="btn go" id="go"><i class='bx bx-check-double'></i> Confirm Delivered</button>
</form>
</main>

<!-- WEBCAM MODAL (para sa PC) -->
<div id="camModal">
    <video id="camVideo" autoplay playsinline muted></video>
    <div class="row">
        <button type="button" class="btn cancel" id="camCancel">Cancel</button>
        <button type="button" class="btn snap" id="camSnap"><i class='bx bx-camera'></i> Capture</button>
    </div>
</div>

<script>
const $ = id => document.getElementById(id);
const EXPECTED = <?= json_encode($expected) ?>;

// 📷 CAMERA: phone = native camera (capture), PC = webcam, fallback = file picker
let camStream = null;
const isTouch = matchMedia('(pointer:coarse)').matches;
function closeCam() {
    if (camStream) camStream.getTracks().forEach(t => t.stop());
    camStream = null;
    $('camModal').style.display = 'none';
}
$('camBtn').onclick = async () => {
    if (isTouch || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return $('photo').click();
    try {
        camStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
        $('camVideo').srcObject = camStream;
        $('camModal').style.display = 'flex';
    } catch (e) {
        $('photo').click();   // walang camera/permission: file picker na lang
    }
};
$('camCancel').onclick = closeCam;
$('camSnap').onclick = () => {
    const v = $('camVideo');
    if (!v.videoWidth) return;
    const c = document.createElement('canvas');
    c.width = v.videoWidth; c.height = v.videoHeight;
    c.getContext('2d').drawImage(v, 0, 0);
    c.toBlob(blob => {
        const file = new File([blob], 'delivery.jpg', { type: 'image/jpeg' });
        const dt = new DataTransfer();
        dt.items.add(file);
        $('photo').files = dt.files;
        $('photo').onchange();
        closeCam();
    }, 'image/jpeg', 0.85);
};

$('photo').onchange = () => {
    const f = $('photo').files[0];
    $('preview').style.display = f ? 'block' : 'none';
    if (f) $('preview').src = URL.createObjectURL(f);
    $('camText').textContent = f ? 'Retake Picture' : 'Open Camera';
};
$('rateBtn').onclick = () => {
    const on = !$('rateNow').value;
    $('rateNow').value = on ? '1' : '';
    $('rateBox').style.display = on ? 'block' : 'none';
    $('rateText').textContent = on ? 'Isara (sa sariling account na lang magre-rate)' : 'Mag-rate ang customer dito (Optional)';
};
document.querySelectorAll('.stars').forEach(g => g.querySelectorAll('button').forEach(b => b.onclick = () => {
    $(g.dataset.for).value = b.dataset.v;
    g.querySelectorAll('button').forEach(x => x.classList.toggle('on', +x.dataset.v <= +b.dataset.v));
}));
$('form').onsubmit = e => {
    const m = [];
    if (!$('photo').files.length) m.push('Kumuha ng picture ng na-deliver.');
    if (EXPECTED > 0) {
        const v = $('collected').value;
        if (v === '') m.push('Ilagay ang halagang natanggap mo.');
        else if (Math.abs(v - EXPECTED) >= 0.01 && !document.querySelector('[name=rider_note]').value.trim()) m.push('Hindi tugma ang halaga. Ilagay ang dahilan sa note.');
    }
    if ($('rateNow').value && (+$('product_rating').value < 1 || +$('rider_rating').value < 1 || !$('overall').value.trim())) m.push('Complete the rating (*) or close the rating section');
    if (m.length) { e.preventDefault(); $('err').textContent = m.join(' '); $('err').style.display = 'block'; scrollTo({top: 0, behavior: 'smooth'}); return; }
    $('go').disabled = true;
};
setInterval(() => fetch('rider_ping.php').catch(() => {}), 15000);
</script>
</body>
</html>