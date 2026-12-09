<?php
function deductIngredients($conn, $product_id, $size, $qty) {
    // Kunin ang recipe (kasama ang unit ng recipe)
    $stmt = $conn->prepare("SELECT ingredient_id, amount, unit AS recipe_unit FROM product_recipes WHERE product_id = ? AND size = ?");
    if ($stmt) {
        $stmt->bind_param("is", $product_id, $size);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while($recipe = $result->fetch_assoc()) {
            $ingredient_id = $recipe['ingredient_id'];
            $amount = floatval($recipe['amount']);
            $recipe_unit = strtolower(trim($recipe['recipe_unit']));
            
            // Kunin ang current stock at unit ng ingredient
            $ing = $conn->query("SELECT stock, unit, name FROM ingredients WHERE id = $ingredient_id")->fetch_assoc();
            if (!$ing) continue;
            
            $stock = floatval($ing['stock']);
            $stock_unit = strtolower(trim($ing['unit']));
            
            // 🔧 SMART CONVERSION TO BASE UNIT (GRAMS / ML)
            // 1. I-convert ang STOCK to base unit
            $base_stock = $stock;
            if ($stock_unit == 'kilos' || $stock_unit == 'kg') $base_stock = $stock * 1000;
            if ($stock_unit == 'liters' || $stock_unit == 'l') $base_stock = $stock * 1000;
            
            // 2. I-convert ang RECIPE AMOUNT to base unit
            $base_deduct = $amount;
            if ($recipe_unit == 'kilos' || $recipe_unit == 'kg') $base_deduct = $amount * 1000;
            if ($recipe_unit == 'liters' || $recipe_unit == 'l') $base_deduct = $amount * 1000;
            
            // 3. IBawas (base units)
            $new_base_stock = $base_stock - ($base_deduct * $qty);
            
            // 4. I-convert pabalik sa original unit ng stock
            $final_stock = $new_base_stock;
            if ($stock_unit == 'kilos' || $stock_unit == 'kg') $final_stock = $new_base_stock / 1000;
            if ($stock_unit == 'liters' || $stock_unit == 'l') $final_stock = $new_base_stock / 1000;
            
            // I-update ang stock
            $update = $conn->prepare("UPDATE ingredients SET stock = ? WHERE id = ?");
            if ($update) {
                $update->bind_param("di", $final_stock, $ingredient_id);
                $update->execute();
            }
        }
    }
}
?>