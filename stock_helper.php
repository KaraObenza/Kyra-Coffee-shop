<?php
require_once __DIR__ . '/inventory_helper.php';
// Stock ng ingredients na BAWAS na ang naka-reserve sa mga pending order (hindi pa na-accept)

function sh_recipes($conn) {
    $recipes = [];
    $q = $conn->query("SELECT product_id, size, ingredient_id, amount FROM product_recipes WHERE amount > 0");
    while ($q && $r = $q->fetch_assoc()) {
        $p = intval($r['product_id']); $i = intval($r['ingredient_id']);
        $recipes[$p][$r['size']][$i] = ($recipes[$p][$r['size']][$i] ?? 0) + floatval($r['amount']);
    }
    return $recipes;
}

// Kabuuang ingredients na kailangan ng stock plan (recipe at custom drink; hindi kasama ang add-ons)
function sh_need($plan, $recipes, $addons = []) {
    $need = [];
    foreach ((array)$plan as $s) {
        if (($s['t'] ?? '') === 'addon') {
            $a = $addons[$s['id']] ?? null;
            if ($a) $need[$a['ing']] = ($need[$a['ing']] ?? 0) + $a['amt'] * $s['qty'];
        } elseif (($s['t'] ?? '') === 'ing') {
            $need[$s['id']] = ($need[$s['id']] ?? 0) + $s['amt'];
        } elseif (($s['t'] ?? '') === 'recipe') {
            $size = $s['size'];
            if ($size === 'Standard' || $size === '') $size = 'Small';
            foreach ($recipes[$s['pid']][$size] ?? [] as $i => $amt) {
                $need[$i] = ($need[$i] ?? 0) + $amt * $s['qty'];
            }
        }
    }
    return $need;
}

// Add-ons na naka-link sa ingredient
function sh_addons($conn) {
    $list = [];
    $q = $conn->query("SELECT id, ingredient_id, quantity, unit FROM addons WHERE ingredient_id IS NOT NULL");
    while ($q && $r = $q->fetch_assoc()) {
        $list[intval($r['id'])] = ['ing' => intval($r['ingredient_id']), 'amt' => to_base($r['quantity'], $r['unit'])];
    }
    return $list;
}

function sh_available($conn, $recipes) {
    $stock = [];
    $q = $conn->query("SELECT id, stock, unit FROM ingredients");
    while ($q && $r = $q->fetch_assoc()) {
        $stock[intval($r['id'])] = to_base($r['stock'], $r['unit']);
    }
    $col = $conn->query("SHOW COLUMNS FROM orders LIKE 'stock_plan'");
    if ($col && $col->num_rows > 0) {
        $addons = sh_addons($conn);
        $q = $conn->query("SELECT stock_plan FROM orders WHERE status = 'pending' AND stock_deducted = 0");
        while ($q && $r = $q->fetch_assoc()) {
            foreach (sh_need(json_decode($r['stock_plan'] ?? '[]', true), $recipes, $addons) as $i => $amt) {
                if (isset($stock[$i])) $stock[$i] = max(0, $stock[$i] - $amt);
            }
        }
    }
    return $stock;
}