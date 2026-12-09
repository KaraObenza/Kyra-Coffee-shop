<?php
/**
 * KYLYN CAFE - INVENTORY HELPERS
 *
 * RULE: ang "base unit" ng lahat ay grams / ml / cc / pcs.
 *  - Ang stock ng ingredient ay nasa unit na nilagay ng admin (kilos, liters, grams, ml, cc, pcs, oz, cups, tsp, mg).
 *  - Ang recipe amount ay may SARILING unit (product_recipes.unit). Kino-convert ito sa base unit
 *    gamit ang to_base() bago ibawas / i-compare.
 *  - Ang custom drink amounts (Build Your Own) ay nasa base unit (g, ml/cc, pcs) na.
 *  - Kapag may babawas, kino-convert muna sa unit ng ingredient (hal. 10g sa kilos = 0.01 kilos).
 *
 * Assumption: 1 g = 1 ml = 1 cc (para sa powders, syrups, at liquids).
 *
 * FLOW NG STOCK:
 *  - Sa checkout (place_order / process_redeem): HINDI binabawasan ang inventory.
 *    Ang "stock plan" ay sine-save lang sa order.
 *  - Kapag in-ACCEPT ang order (update_order_status.php -> preparing): doon binabawasan
 *    ang inventory gamit ang apply_order_stock(). Isang beses lang kada order.
 *  - Kapag na-DECLINE ang order: walang nabawas kaya walang ibabalik.
 *
 * ⚠️ ISANG SOURCE OF TRUTH lang ang unit_factor(). Huwag nang mag-define nito sa ibang file
 *    (hal. manage_recipe.php). I-require_once na lang ang file na ito.
 */

if (!function_exists('unit_factor')) {
    // Ilang base units (g / ml / pcs) ang laman ng 1 unit
    function unit_factor($unit) {
        static $f = [
            // bigat / dami
            'kilos' => 1000, 'kilo' => 1000, 'kg' => 1000,
            'liters' => 1000, 'liter' => 1000, 'l' => 1000,
            'ounces' => 28.3495, 'ounce' => 28.3495, 'oz' => 28.3495,
            'milligrams' => 0.001, 'milligram' => 0.001, 'mg' => 0.001,
            'cups' => 240, 'cup' => 240,
            'teaspoons' => 5, 'teaspoon' => 5, 'tsp' => 5,
            // base units (1:1)
            'grams' => 1, 'gram' => 1, 'g' => 1,
            'ml' => 1, 'cc' => 1,
            'pcs' => 1, 'pc' => 1, 'pieces' => 1, 'piece' => 1,
        ];
        return $f[strtolower(trim((string)$unit))] ?? 1;
    }
}

if (!function_exists('to_base')) {
    // 1 kilos -> 1000, 2 liters -> 2000, 2 teaspoons -> 10, 50 grams -> 50
    function to_base($amount, $unit) {
        return floatval($amount) * unit_factor($unit);
    }
}

if (!function_exists('from_base')) {
    // 10 (grams) -> 0.01 (kilos)
    function from_base($amount_base, $unit) {
        return floatval($amount_base) / unit_factor($unit);
    }
}

if (!function_exists('low_stock_threshold')) {
    // Threshold ng "Low Stock" sa base units
    function low_stock_threshold($unit) {
        $u = strtolower(trim((string)$unit));
        return in_array($u, ['pcs', 'pc', 'pieces', 'piece']) ? 10 : 500;
    }
}

if (!function_exists('format_stock')) {
    function format_stock($stock, $unit) {
        $decimals = unit_factor($unit) > 1 ? 3 : 2;
        return number_format(floatval($stock), $decimals);
    }
}

/**
 * Presyo at limits ng "Build Your Own" drink.
 *  - price       : presyo ng cup size
 *  - powder_max  : max total grams ng powder/flavor
 *  - syrup_max   : max total cc ng syrup
 *  - base_amount : ml na kinukuha sa base (coffee/water/tea) kada drink
 */
if (!function_exists('custom_drink_config')) {
    function custom_drink_config() {
        return [
            'sizes' => [
                'Small'  => ['price' => 39, 'powder_max' => 10, 'syrup_max' => 10, 'base_amount' => 150],
                'Medium' => ['price' => 49, 'powder_max' => 20, 'syrup_max' => 20, 'base_amount' => 200],
                'Large'  => ['price' => 59, 'powder_max' => 30, 'syrup_max' => 30, 'base_amount' => 250],
            ],
            'temperatures' => ['Iced', 'Hot'],
        ];
    }
}

/**
 * Bawasan ang stock ng ingredient. $amount_base ay nasa grams/ml/cc/pcs.
 * Gamitin LANG sa loob ng transaction (begin_transaction ... commit).
 * Magta-throw ng Exception kapag kulang ang stock (kaya hindi magiging negative).
 */
if (!function_exists('deduct_ingredient_stock')) {
    function deduct_ingredient_stock($conn, $ingredient_id, $amount_base) {
        $ingredient_id = intval($ingredient_id);
        $amount_base = floatval($amount_base);
        if ($ingredient_id <= 0 || $amount_base <= 0) return;

        $stmt = $conn->prepare("SELECT name, stock, unit FROM ingredients WHERE id = ? FOR UPDATE");
        $stmt->bind_param("i", $ingredient_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) throw new RuntimeException("Ingredient not found.");

        $available_base = to_base($row['stock'], $row['unit']);
        if ($available_base + 0.0001 < $amount_base) {
            throw new RuntimeException("Not enough stock for " . $row['name'] . ".");
        }

        // 6 decimals para hindi mawala ang maliliit na bawas kapag kilos/liters ang unit
        $new_stock = round(max(0, floatval($row['stock']) - from_base($amount_base, $row['unit'])), 6);
        $upd = $conn->prepare("UPDATE ingredients SET stock = ? WHERE id = ?");
        $upd->bind_param("di", $new_stock, $ingredient_id);
        $upd->execute();
        $upd->close();
    }
}

/**
 * Bawasan ang ingredient na naka-link sa isang add-on (galing sa Manage Products > Add-ons).
 * $qty = ilang add-on ang inorder.
 */
if (!function_exists('deduct_addon_stock')) {
    function deduct_addon_stock($conn, $addon_id, $qty = 1) {
        $addon_id = intval($addon_id);
        if ($addon_id <= 0) return;

        $stmt = $conn->prepare("SELECT ingredient_id, quantity, unit FROM addons WHERE id = ?");
        $stmt->bind_param("i", $addon_id);
        $stmt->execute();
        $a = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$a || empty($a['ingredient_id'])) return;

        $amount_base = to_base(floatval($a['quantity']) * max(1, intval($qty)), $a['unit']);
        deduct_ingredient_stock($conn, $a['ingredient_id'], $amount_base);
    }
}

/**
 * AUTO-MIGRATION: ginagawa ang mga kailangang columns kapag wala pa.
 *  - ingredients.ingredient_category  (Base / Powder / Syrup / Add-ons)
 *  - ingredients.stock  -> DECIMAL(16,6) para tumanggap ng maliliit na bawas (hal. 0.00005 kilos)
 *  - users.points_redeemed
 *  - orders.stock_plan / orders.stock_deducted  (para sa bawas-sa-accept na flow)
 * Tumatakbo lang isang beses kada request at tahimik kapag nandiyan na lahat.
 */
if (!function_exists('ensure_inventory_schema')) {
    function ensure_inventory_schema($conn) {
        static $done = false;
        if ($done) return;
        $done = true;

        try {
            $r = $conn->query("SHOW COLUMNS FROM ingredients LIKE 'ingredient_category'");
            if ($r && $r->num_rows === 0) {
                $conn->query("ALTER TABLE ingredients ADD COLUMN ingredient_category VARCHAR(20) NULL AFTER ingredient_type");
                // Unang setup lang: ayusin ang mga negative na stock galing sa lumang unit bug
                $conn->query("UPDATE ingredients SET stock = 0 WHERE stock < 0");
            }

            $r = $conn->query("SHOW COLUMNS FROM ingredients LIKE 'stock'");
            if ($r && ($col = $r->fetch_assoc())) {
                if (preg_match('/decimal\(\d+,\s*(\d+)\)/i', $col['Type'], $m) && intval($m[1]) < 6) {
                    $conn->query("ALTER TABLE ingredients MODIFY stock DECIMAL(16,6) NOT NULL DEFAULT 0");
                }
            }

            $r = $conn->query("SHOW COLUMNS FROM users LIKE 'points_redeemed'");
            if ($r && $r->num_rows === 0) {
                $conn->query("ALTER TABLE users ADD COLUMN points_redeemed INT NOT NULL DEFAULT 0");
            }

            // Stock plan ng order (ibabawas lang kapag in-accept)
            $r = $conn->query("SHOW COLUMNS FROM orders LIKE 'stock_plan'");
            if ($r && $r->num_rows === 0) {
                $conn->query("ALTER TABLE orders ADD COLUMN stock_plan LONGTEXT NULL");
            }
            $r = $conn->query("SHOW COLUMNS FROM orders LIKE 'stock_deducted'");
            if ($r && $r->num_rows === 0) {
                $conn->query("ALTER TABLE orders ADD COLUMN stock_deducted TINYINT(1) NOT NULL DEFAULT 0");
            }
        } catch (Throwable $e) {
            error_log("ensure_inventory_schema: " . $e->getMessage());
        }
    }
}

/**
 * Bawasan ang stock base sa RECIPE ng product (per size) x quantity.
 * ✅ FIX: ginagamit na ang unit ng recipe (product_recipes.unit), kaya ang "2 tsp" ay 10 base units na.
 * Ang size na hindi X-Small/Small/Medium/Large (hal. "Standard") ay gagamit ng Small recipe kung walang exact match.
 * Gamitin sa loob ng transaction.
 */
if (!function_exists('deduct_recipe_stock')) {
    function deduct_recipe_stock($conn, $product_id, $size, $qty = 1) {
        $product_id = intval($product_id);
        $qty = max(1, intval($qty));
        if ($product_id <= 0) return;

        $valid_sizes = ['X-Small', 'Small', 'Medium', 'Large'];
        $size = (string)$size;

        $stmt = $conn->prepare("SELECT ingredient_id, amount, unit FROM product_recipes WHERE product_id = ? AND size = ?");
        $stmt->bind_param("is", $product_id, $size);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        if (empty($rows) && !in_array($size, $valid_sizes, true)) {
            $fallback = 'Small';
            $stmt = $conn->prepare("SELECT ingredient_id, amount, unit FROM product_recipes WHERE product_id = ? AND size = ?");
            $stmt->bind_param("is", $product_id, $fallback);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        }

        foreach ($rows as $r) {
            $amount_base = to_base($r['amount'], $r['unit']) * $qty;
            deduct_ingredient_stock($conn, intval($r['ingredient_id']), $amount_base);
        }
    }
}

/**
 * ✅ BAGO: pinakamaliit na recipe amount (sa BASE unit) na gumagamit ng isang ingredient.
 * Gamitin ito sa inventory.php (inv_row_info) para tama ang "Max Servings" kahit magkaiba ang unit ng recipe.
 */
if (!function_exists('min_recipe_amount_base')) {
    function min_recipe_amount_base($conn, $ingredient_id) {
        $ingredient_id = intval($ingredient_id);
        if ($ingredient_id <= 0) return 0;

        $min = 0;
        $r = $conn->query("SELECT amount, unit FROM product_recipes WHERE ingredient_id = $ingredient_id AND amount > 0");
        if ($r) {
            while ($row = $r->fetch_assoc()) {
                $b = to_base($row['amount'], $row['unit']);
                if ($b > 0 && ($min == 0 || $b < $min)) $min = $b;
            }
        }
        return $min;
    }
}

/**
 * I-update ang is_available ng product kapag wala nang sapat na ingredients.
 * ✅ FIX: kino-convert na ang recipe amount (r.unit) at ang stock (i.unit) sa base bago i-compare.
 */
if (!function_exists('refresh_product_availability')) {
    function refresh_product_availability($conn, $product_id) {
        $product_id = intval($product_id);
        if ($product_id <= 0) return;

        $q = $conn->query("SELECT price_xsmall, price_small, price_medium, price_large FROM products WHERE id = $product_id");
        $p = $q ? $q->fetch_assoc() : null;
        if (!$p) return;

        $cols = ['X-Small' => 'price_xsmall', 'Small' => 'price_small', 'Medium' => 'price_medium', 'Large' => 'price_large'];
        $offered = [];
        foreach ($cols as $size => $col) if (floatval($p[$col] ?? 0) > 0) $offered[] = $size;
        if (empty($offered)) $offered = ['Small'];

        $sizes = [];   // [size] = may sapat pa ba
        $r = $conn->query("SELECT r.size, r.amount, r.unit AS r_unit, i.stock, i.unit AS i_unit
                           FROM product_recipes r
                           JOIN ingredients i ON r.ingredient_id = i.id
                           WHERE r.product_id = $product_id AND r.amount > 0");
        if (!$r || $r->num_rows === 0) return;
        while ($row = $r->fetch_assoc()) {
            $needed_base    = to_base($row['amount'], $row['r_unit']);
            $available_base = to_base($row['stock'], $row['i_unit']);
            $ok = $available_base + 0.0001 >= $needed_base;
            $sizes[$row['size']] = ($sizes[$row['size']] ?? true) && $ok;
        }

        $available = 0;
        foreach ($offered as $size) if (!empty($sizes[$size])) $available = 1;
        $conn->query("UPDATE products SET is_available = $available WHERE id = $product_id");
    }
}

/**
 * ✅ BAGO: i-refresh ang availability ng LAHAT ng product na gumagamit ng isang ingredient.
 * Tawagin ito sa inventory.php pagkatapos ng add/edit ng ingredient (restock), para bumalik
 * sa "available" ang mga product na naubusan dati.
 */
if (!function_exists('refresh_availability_for_ingredient')) {
    function refresh_availability_for_ingredient($conn, $ingredient_id) {
        $ingredient_id = intval($ingredient_id);
        if ($ingredient_id <= 0) return;

        $ids = [];
        $r = $conn->query("SELECT DISTINCT product_id FROM product_recipes WHERE ingredient_id = $ingredient_id");
        if ($r) while ($row = $r->fetch_assoc()) $ids[] = intval($row['product_id']);

        foreach ($ids as $pid) refresh_product_availability($conn, $pid);
    }
}

/**
 * BAWASAN ANG INVENTORY NG ISANG ORDER (tawagin kapag in-accept).
 *
 * Binabasa ang orders.stock_plan (JSON) na sine-save ng place_order.php / process_redeem.php:
 *   {"t":"recipe","pid":12,"size":"Small","qty":2}   -> bawas base sa recipe (may unit conversion na)
 *   {"t":"ing","id":5,"amt":150}                      -> bawas ng ingredient (amt ay BASE: g/ml/cc/pcs)
 *   {"t":"addon","id":3,"qty":2}                      -> bawas ng ingredient na naka-link sa add-on
 *
 * - Isang beses lang: kapag stock_deducted = 1 na, wala nang gagawin.
 * - Lumang orders na walang stock_plan (nabawasan na sa checkout) ay hindi ginagalaw.
 * - All-or-nothing: kapag kulang ang kahit isang ingredient, walang mababawas at
 *   magta-throw ng RuntimeException ("Not enough stock for ...").
 *
 * $manage_tx = true  -> ang function na ang nagbe-begin/commit/rollback ng transaction.
 * $manage_tx = false -> kung ang caller (hal. update_order_status.php) ay may sariling
 *                       transaction na; hindi na magko-commit nang maaga ang function na ito.
 */
if (!function_exists('apply_order_stock')) {
    function apply_order_stock($conn, $order_id, $manage_tx = true) {
        $order_id = intval($order_id);
        if ($order_id <= 0) return;

        $product_ids = [];

        if ($manage_tx) $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("SELECT stock_plan, stock_deducted FROM orders WHERE id = ? FOR UPDATE");
            $stmt->bind_param("i", $order_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row || intval($row['stock_deducted']) === 1 || empty($row['stock_plan'])) {
                if ($manage_tx) $conn->commit();
                return;
            }

            $plan = json_decode($row['stock_plan'], true);
            if (!is_array($plan)) {
                if ($manage_tx) $conn->commit();
                return;
            }

            foreach ($plan as $p) {
                $type = $p['t'] ?? '';
                if ($type === 'recipe') {
                    $pid = intval($p['pid'] ?? 0);
                    deduct_recipe_stock($conn, $pid, $p['size'] ?? 'Small', intval($p['qty'] ?? 1));
                    if ($pid > 0) $product_ids[$pid] = true;
                } elseif ($type === 'ing') {
                    deduct_ingredient_stock($conn, intval($p['id'] ?? 0), floatval($p['amt'] ?? 0));
                } elseif ($type === 'addon') {
                    deduct_addon_stock($conn, intval($p['id'] ?? 0), intval($p['qty'] ?? 1));
                }
            }

            $mark = $conn->prepare("UPDATE orders SET stock_deducted = 1 WHERE id = ?");
            $mark->bind_param("i", $order_id);
            $mark->execute();
            $mark->close();

            if ($manage_tx) $conn->commit();
        } catch (Throwable $e) {
            if ($manage_tx) $conn->rollback();
            throw $e;
        }

        // Pagkatapos ng commit: i-update ang availability ng mga product na nagalaw
        foreach (array_keys($product_ids) as $pid) {
            refresh_product_availability($conn, $pid);
        }
    }
}