<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
include 'db_connect.php';
require_once 'stock_helper.php';
require_once 'sugar_helper.php';

// AUTO-SETUP: add the X-Small price column if missing
$chk = $conn->query("SHOW COLUMNS FROM products LIKE 'price_xsmall'");
if ($chk && $chk->num_rows === 0) {
    $conn->query("ALTER TABLE products ADD COLUMN price_xsmall DECIMAL(10,2) NULL DEFAULT NULL AFTER price");
}

$category = $_GET['category'] ?? 'all';

$baseQuery = "
    SELECT p.id, p.name, p.description, p.price, p.price_xsmall, p.price_small, p.price_medium, p.price_large,
           p.image_path, p.discount_percent, p.promo_text, p.stock, p.is_available,
           c.name AS category, c.icon AS cat_icon
    FROM products p
    JOIN categories c ON p.category_id = c.id
    WHERE 1=1
";

if ($category === 'all' || empty($category)) {
    $stmt = $conn->prepare($baseQuery . " ORDER BY c.name ASC, p.name ASC");
} elseif (strtolower($category) === 'promos') {
    $stmt = $conn->prepare($baseQuery . " AND p.discount_percent > 0 ORDER BY p.discount_percent DESC");
} else {
    $stmt = $conn->prepare($baseQuery . " AND c.name = ? ORDER BY p.name ASC");
    $stmt->bind_param("s", $category);
}

$stmt->execute();
$result = $stmt->get_result();

// Recipes and available stock (pending orders already deducted)
$recipes  = sh_recipes($conn);
$ingStock = sh_available($conn, $recipes);

// SUGAR: available amount in base unit (cc). Always shown to the customer in cc.
$sugarInfo = null;
$sugarRow  = find_sugar_ingredient($conn);
if ($sugarRow) {
    $sid   = intval($sugarRow['id']);
    $avail = isset($ingStock[$sid]) ? floatval($ingStock[$sid]) : to_base($sugarRow['stock'], $sugarRow['unit']);

    $sugarInfo = [
        'id'        => $sid,
        'name'      => $sugarRow['name'],
        'available' => max(0, $avail),            // cc (base unit)
        'max'       => sugar_max_display($sugarRow),
        'unit'      => sugar_unit_label($sugarRow),   // 'cc'
        'is_syrup'  => true
    ];
}

$sizeCols = [
    'X-Small' => 'price_xsmall',
    'Small'   => 'price_small',
    'Medium'  => 'price_medium',
    'Large'   => 'price_large'
];

$products = [];
while ($row = $result->fetch_assoc()) {
    $pid = intval($row['id']);

    // Sizes that have a price. If none, only 'Small' (legacy product)
    $offered = [];
    foreach ($sizeCols as $sizeName => $col) {
        if (isset($row[$col]) && floatval($row[$col]) > 0) $offered[] = $sizeName;
    }
    if (empty($offered)) $offered = ['Small'];

    $sizeStock   = [];
    $sizeRecipes = [];
    $anyInStock  = false;

    foreach ($offered as $sizeName) {
        $servings = null;
        $need = $recipes[$pid][$sizeName] ?? [];
        foreach ($need as $iid => $amount) {
            $s = (int) floor(($ingStock[$iid] ?? 0) / $amount + 0.000001);
            $servings = ($servings === null) ? $s : min($servings, $s);
        }
        $servings = max(0, $servings ?? 0);   // no recipe = 0

        $sizeStock[$sizeName] = $servings;

        $list = [];
        foreach ($need as $iid => $amount) {
            $list[] = ['id' => $iid, 'amount' => $amount, 'stock' => $ingStock[$iid] ?? 0];
        }
        $sizeRecipes[$sizeName] = $list;

        if ($servings > 0) $anyInStock = true;
    }

    // Whole product is out of stock only when ALL sizes are out
    $row['is_available'] = $anyInStock ? 1 : 0;
    $row['size_stock']   = $sizeStock;
    $row['size_recipes'] = $sizeRecipes;
    $row['sugar_info']   = $sugarInfo;

    $products[] = $row;
}

echo json_encode($products);
$stmt->close();
$conn->close();