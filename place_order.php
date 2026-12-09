<?php
ini_set('display_errors', 0);
error_reporting(E_ALL);
session_start();
include 'db_connect.php';
header('Content-Type: application/json');
require_once 'inventory_helper.php';   // unit conversion + stock helpers
ensure_inventory_schema($conn);
require_once 'stock_helper.php';
require_once 'sugar_helper.php';

$conn->query("CREATE TABLE IF NOT EXISTS gcash_receipts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_no VARCHAR(20) NOT NULL UNIQUE,
    image_hash CHAR(64) NOT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    user_id INT NOT NULL,
    order_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// ===== CUSTOM DRINK HELPERS (server-side validation, never trust the browser) =====
function po_get_ingredient($conn, $id) {
    $stmt = $conn->prepare("SELECT id, name, ingredient_type, ingredient_category FROM ingredients WHERE id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

// Truncate long text (uses mbstring if available, otherwise substr)
function po_truncate($text, $max) {
    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}

function po_fmt_amount($n) {
    return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.') ?: '0';
}

// Merge duplicate ingredients and check the total against the cup-size limit
function po_pick_amounts($conn, $rows, $category, $limit, $label) {
    $merged = [];
    foreach ((array)$rows as $r) {
        $id  = intval($r['id'] ?? 0);
        $amt = floatval($r['amount'] ?? 0);
        if ($id <= 0 || $amt <= 0) continue;
        $merged[$id] = ($merged[$id] ?? 0) + $amt;
    }
    if (array_sum($merged) > $limit + 0.0001) {
        throw new RuntimeException("Total $label is over the limit for this cup size.");
    }
    $out = [];
    foreach ($merged as $id => $amt) {
        $ing = po_get_ingredient($conn, $id);
        if (!$ing || $ing['ingredient_type'] !== 'Drink' || $ing['ingredient_category'] !== $category) {
            throw new RuntimeException("Invalid $label selected.");
        }
        $out[] = ['id' => $id, 'name' => $ing['name'], 'amount' => $amt];
    }
    return $out;
}

function po_build_custom_drink($conn, $c, $cfg) {
    $size = $c['size'] ?? '';
    if (!isset($cfg['sizes'][$size])) throw new RuntimeException('Invalid cup size.');
    $sc = $cfg['sizes'][$size];

    $temp = $c['temperature'] ?? '';
    if (!in_array($temp, $cfg['temperatures'], true)) throw new RuntimeException('Invalid temperature.');

    // Base (only one)
    $base_id = intval($c['base']['id'] ?? 0);
    $base = $base_id > 0 ? po_get_ingredient($conn, $base_id) : null;
    if (!$base || $base['ingredient_type'] !== 'Drink' || $base['ingredient_category'] !== 'Base') {
        throw new RuntimeException('Please select a valid base for your custom drink.');
    }

    $powders = po_pick_amounts($conn, $c['powders'] ?? [], 'Powder', $sc['powder_max'], 'flavor');
    $syrups  = po_pick_amounts($conn, $c['syrups'] ?? [], 'Syrup', $sc['syrup_max'], 'syrup');

    // Add-ons: price comes from the database (Admin > Manage Products)
    $addon_ids = [];
    $addon_names = [];
    $addon_total = 0;
    foreach ((array)($c['addons'] ?? []) as $a) {
        $aid = intval($a['id'] ?? 0);
        if ($aid <= 0 || isset($addon_ids[$aid])) continue;
        $stmt = $conn->prepare("SELECT name, price FROM addons WHERE id = ?");
        $stmt->bind_param("i", $aid);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) throw new RuntimeException('Invalid add-on selected.');
        $addon_ids[$aid] = true;
        $addon_names[] = $row['name'];
        $addon_total += floatval($row['price']);
    }

    // All deductions are in g / ml / cc
    $deductions = [['id' => $base_id, 'amount' => floatval($sc['base_amount'])]];
    foreach ($powders as $p) $deductions[] = ['id' => $p['id'], 'amount' => $p['amount']];
    foreach ($syrups as $s)  $deductions[] = ['id' => $s['id'], 'amount' => $s['amount']];

    // So staff can see what is in the drink
    $parts = ['Base: ' . $base['name']];
    foreach ($powders as $p) $parts[] = $p['name'] . ' ' . po_fmt_amount($p['amount']) . 'g';
    foreach ($syrups as $s)  $parts[] = $s['name'] . ' ' . po_fmt_amount($s['amount']) . 'cc';
    foreach ($addon_names as $n) $parts[] = 'Add-on: ' . $n;

    return [
        'size'        => $size,
        'temperature' => $temp,
        'unit_price'  => floatval($sc['price']) + $addon_total,
        'deductions'  => $deductions,
        'addon_ids'   => array_keys($addon_ids),
        'summary'     => implode(' | ', $parts)
    ];
}

try {
    if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
        throw new RuntimeException('Unauthorized.');
    }

    $user_id = intval($_SESSION['user_id'] ?? 0);
    $cart = json_decode($_POST['cart'] ?? '[]', true);
    $delivery_fee = max(0, floatval($_POST['delivery_fee'] ?? 0));
    $address = trim($_POST['address'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    $payment_method = trim($_POST['payment_method'] ?? 'COD');
    $phone = trim($_POST['phone'] ?? '');

    if (empty($cart) || !is_array($cart) || empty($address) || empty($phone)) {
        throw new RuntimeException('Missing order details.');
    }

    $cfg = custom_drink_config();

    // Max length of the product_name column (so long custom drink details don't error)
    $name_max = 255;
    $colInfo = $conn->query("SHOW COLUMNS FROM order_items LIKE 'product_name'");
    if ($colInfo && ($ci = $colInfo->fetch_assoc()) && preg_match('/\((\d+)\)/', $ci['Type'], $mm)) {
        $name_max = intval($mm[1]);
    }

    // Sugar ingredient (if present in Inventory)
    $sugarIng = find_sugar_ingredient($conn);
    $sugarUnitLabel = sugar_unit_label($sugarIng);

    // ===== PASS 1: validate the cart, compute prices, build the STOCK PLAN (nothing saved yet) =====
    // The stock plan is deducted from inventory only when the order is ACCEPTED (not here at checkout).
    $lines = [];
    $stock_plan = [];
    $items_total = 0;
    foreach ($cart as $item) {
        $qty  = max(1, intval($item['qty'] ?? 1));
        $name = trim($item['name'] ?? 'Unknown');

        if (!empty($item['custom']) && is_array($item['custom']) && ($item['custom']['type'] ?? '') === 'Drink') {
            // CUSTOM DRINK: price and contents come from the server
            $c = po_build_custom_drink($conn, $item['custom'], $cfg);
            $price = $c['unit_price'] * $qty;
            $display = $name . ' [' . $c['size'] . ', ' . $c['temperature'] . '] ' . $c['summary'];
            $lines[] = [
                'name'  => po_truncate($display, $name_max),
                'price' => $price,
                'qty'   => $qty
            ];

            // Base, flavors, syrups (g/ml/cc)
            foreach ($c['deductions'] as $d) {
                $stock_plan[] = ['t' => 'ing', 'id' => intval($d['id']), 'amt' => floatval($d['amount']) * $qty];
            }
            // Add-ons linked to an ingredient
            foreach ($c['addon_ids'] as $aid) {
                $stock_plan[] = ['t' => 'addon', 'id' => intval($aid), 'qty' => $qty];
            }
        } else {
            // Price comes from the database, not the browser
            $pid = intval($item['productId'] ?? 0);
            $q = $conn->query("SELECT * FROM products WHERE id = $pid");
            $prod = $q ? $q->fetch_assoc() : null;
            if (!$prod) throw new RuntimeException("The product $name is no longer available.");
            $cols = ['X-Small' => 'price_xsmall', 'Small' => 'price_small', 'Medium' => 'price_medium', 'Large' => 'price_large'];
            $sz = $item['size'] ?? 'Small';
            $unit = floatval($prod['price']);
            if (isset($cols[$sz]) && floatval($prod[$cols[$sz]] ?? 0) > 0) $unit = floatval($prod[$cols[$sz]]);
            $unit -= $unit * floatval($prod['discount_percent'] ?? 0) / 100;
            foreach ((array)($item['addons'] ?? []) as $a) {
                $aid = intval($a['id'] ?? 0);
                $aq = $conn->query("SELECT price FROM addons WHERE id = $aid");
                if ($aq && $ar = $aq->fetch_assoc()) $unit += floatval($ar['price']);
            }
            $price = round($unit * $qty, 2);

            // Sugar amount (UI unit): Milk Tea / Fruit Tea only, 0 up to SUGAR_MAX
            $sugar_amt = null;
            if (isset($item['sugar']) && is_numeric($item['sugar'])) {
                $catName = '';
                $cq = $conn->query("SELECT name FROM categories WHERE id = " . intval($prod['category_id'] ?? 0));
                if ($cq && ($cr = $cq->fetch_assoc())) $catName = strtolower($cr['name']);
                if (strpos($catName, 'milk') !== false || strpos($catName, 'fruit') !== false) {
                    $maxSugar = $sugarIng ? sugar_max_display($sugarIng) : SUGAR_MAX_G;
                    $sugar_amt = max(0, min((float)$maxSugar, floatval($item['sugar'])));
                }
            }
            $display = $name;
            if ($sugar_amt !== null) $display .= ' (Sugar: ' . po_fmt_amount($sugar_amt) . $sugarUnitLabel . ')';

            $lines[] = [
                'name'  => po_truncate($display, $name_max),
                'price' => $price,
                'qty'   => $qty
            ];

            // Regular product: deduct based on the size recipe
            $product_id = intval($item['productId'] ?? 0);
            $size = $item['size'] ?? 'Small';
            if ($product_id > 0) {
                $stock_plan[] = ['t' => 'recipe', 'pid' => $product_id, 'size' => (string)$size, 'qty' => $qty];
            }
            // Sugar: convert the UI amount to the ingredient's base unit before deducting
            if ($sugar_amt !== null && $sugar_amt > 0 && $sugarIng) {
                $sugar_base = sugar_to_base($sugarIng, $sugar_amt);
                $stock_plan[] = ['t' => 'ing', 'id' => intval($sugarIng['id']), 'amt' => $sugar_base * $qty];
            }
            // Add-ons linked to an ingredient
            if (isset($item['addons']) && is_array($item['addons'])) {
                foreach ($item['addons'] as $a) {
                    $aid = intval($a['id'] ?? 0);
                    if ($aid > 0) $stock_plan[] = ['t' => 'addon', 'id' => $aid, 'qty' => $qty];
                }
            }
        }
        $items_total += $price;
    }
    $total = round($items_total + $delivery_fee, 2);
    $stock_plan_json = json_encode($stock_plan);

    $order_code = 'KYL-' . strtoupper(uniqid());
    $payment_status = ($payment_method === 'GCash') ? 'For Verification' : 'COD Pending';
    $order_status = 'pending';

    // Only one order at a time to avoid racing on the last stock
    $lock = $conn->query("SELECT GET_LOCK('kylyn_order', 10) AS l");
    if (!$lock || intval($lock->fetch_assoc()['l']) !== 1) throw new RuntimeException('System busy, please try again.');

    $recipes = sh_recipes($conn);
    $available = sh_available($conn, $recipes);
    foreach (sh_need($stock_plan, $recipes, sh_addons($conn)) as $iid => $amt) {
        if ($amt > ($available[$iid] ?? 0) + 0.000001) {
            $why = ($sugarIng && intval($iid) === intval($sugarIng['id']))
                ? 'Not enough sugar stock for your order. Please lower the sugar amount or quantity.'
                : 'Not enough stock for your order. Please lower the quantity.';
            throw new RuntimeException($why);
        }
    }
    foreach ($stock_plan as $s) {
        if ($s['t'] === 'recipe') {
            $size = ($s['size'] === 'Standard' || $s['size'] === '') ? 'Small' : $s['size'];
            if (empty($recipes[$s['pid']][$size])) throw new RuntimeException('One of the items is no longer available.');
        }
    }

    // GCash: receipt required, correct amount, not reused
    $ref_no = preg_replace('/\D/', '', $_POST['ref_no'] ?? '');
    $paid = floatval($_POST['paid_amount'] ?? 0);
    $image_hash = null;
    if ($payment_method === 'GCash') {
        $f = $_FILES['gcash_receipt'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !getimagesize($f['tmp_name'])) throw new RuntimeException('Please upload a photo of your receipt.');
        if (strlen($ref_no) !== 13) throw new RuntimeException('Invalid reference number.');
        if (abs($paid - $total) > 0.009) throw new RuntimeException('The paid amount does not match the total of P' . number_format($total, 2) . '.');
        $image_hash = hash_file('sha256', $f['tmp_name']);
        $st = $conn->prepare("SELECT id FROM gcash_receipts WHERE ref_no = ? OR image_hash = ?");
        $st->bind_param("ss", $ref_no, $image_hash);
        $st->execute();
        if ($st->get_result()->fetch_assoc()) throw new RuntimeException('This receipt or reference number has already been used.');
        $st->close();
    }

    // Upload receipt
    $receipt_path = null;
    if ($payment_method === 'GCash' && isset($_FILES['gcash_receipt']) && $_FILES['gcash_receipt']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/receipts/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);
        $fileExt = strtolower(pathinfo($_FILES['gcash_receipt']['name'], PATHINFO_EXTENSION));
        if (in_array($fileExt, ['jpg', 'jpeg', 'png', 'webp'])) {
            $newFileName = uniqid('rcpt_') . '.' . $fileExt;
            if (move_uploaded_file($_FILES['gcash_receipt']['tmp_name'], $uploadDir . $newFileName)) {
                $receipt_path = $uploadDir . $newFileName;
            }
        }
    }

    $check_col = $conn->query("SHOW COLUMNS FROM orders LIKE 'payment_method'");
    $has_payment_col = ($check_col && $check_col->num_rows > 0);

    // ===== PASS 2: save the order + stock plan (inventory is NOT deducted yet) =====
    $conn->begin_transaction();
    try {
        if ($has_payment_col) {
            $stmt = $conn->prepare("INSERT INTO orders (order_code, customer_id, total, delivery_address, phone, notes, payment_method, payment_status, gcash_receipt, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
            $stmt->bind_param("sidsssssss", $order_code, $user_id, $total, $address, $phone, $notes, $payment_method, $payment_status, $receipt_path, $order_status);
        } else {
            $stmt = $conn->prepare("INSERT INTO orders (order_code, customer_id, total, delivery_address, phone, notes, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
            if (!$stmt) throw new Exception("Prepare failed: " . $conn->error);
            $stmt->bind_param("sidssss", $order_code, $user_id, $total, $address, $phone, $notes, $order_status);
        }

        if (!$stmt->execute()) {
            throw new Exception('DB Error: ' . $stmt->error);
        }

        $order_id = $conn->insert_id;

        // Save the stock plan (deducted on accept)
        $planStmt = $conn->prepare("UPDATE orders SET stock_plan = ?, stock_deducted = 0 WHERE id = ?");
        if (!$planStmt) throw new Exception("Plan Prepare failed: " . $conn->error);
        $planStmt->bind_param("si", $stock_plan_json, $order_id);
        $planStmt->execute();
        $planStmt->close();

        $itemStmt = $conn->prepare("INSERT INTO order_items (order_id, product_name, price, quantity) VALUES (?, ?, ?, ?)");
        if (!$itemStmt) throw new Exception("Item Prepare failed: " . $conn->error);

        foreach ($lines as $ln) {
            $item_name  = $ln['name'];
            $item_price = $ln['price'];
            $item_qty   = $ln['qty'];

            $itemStmt->bind_param("isdi", $order_id, $item_name, $item_price, $item_qty);
            $itemStmt->execute();
        }

        // UPDATE USER TOTAL SPENT AND POINTS (1 point per 50 pesos)
        // Points = floor(total_spent / 50) - already redeemed.
        // (points is set first so the old total_spent is used)
        $up = $conn->prepare("UPDATE users SET points = GREATEST(0, FLOOR((total_spent + ?) / 50) - points_redeemed), total_spent = total_spent + ? WHERE id = ?");
        if (!$up) throw new Exception("User update failed: " . $conn->error);
        $up->bind_param("ddi", $total, $total, $user_id);
        $up->execute();
        $up->close();

        if ($image_hash !== null) {
            $rs = $conn->prepare("INSERT INTO gcash_receipts (ref_no, image_hash, amount, user_id, order_id) VALUES (?, ?, ?, ?, ?)");
            $rs->bind_param("ssdii", $ref_no, $image_hash, $paid, $user_id, $order_id);
            if (!$rs->execute()) throw new Exception('This receipt has already been used.');
            $rs->close();
        }

        $conn->commit();
    } catch (Throwable $inner) {
        $conn->rollback();
        throw $inner;
    }

    echo json_encode(['success' => true, 'order_id' => $order_id]);

} catch (Throwable $e) {
    error_log("Place Order Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>