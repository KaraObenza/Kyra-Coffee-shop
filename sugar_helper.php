<?php
/**
 * KYLYN CAFE - SUGAR HELPER
 * Hinahanap ang Sugar / Sugar Syrup ingredient sa Inventory (Drinks tab).
 * Ang sugar amount ng customer ay LAGING cc (base unit: 1 cc = 1 ml = 1 g).
 * Kino-convert ng deduct_ingredient_stock() sa unit ng inventory (kilos, liters, etc.).
 * Hal. 5cc na bawas sa 20 kilos = 19.995 kilos.
 */
require_once 'inventory_helper.php';

if (!defined('SUGAR_MAX_CC')) define('SUGAR_MAX_CC', 50);
if (!defined('SUGAR_MAX_G'))  define('SUGAR_MAX_G', SUGAR_MAX_CC); // compatibility

if (!function_exists('find_sugar_ingredient')) {
    function find_sugar_ingredient($conn) {
        static $cache = false;
        if ($cache !== false) return $cache;
        $cache = null;

        $r = $conn->query("SELECT id, name, stock, unit, ingredient_category FROM ingredients
                           WHERE ingredient_type = 'Drink' AND LOWER(name) LIKE '%sugar%'
                           ORDER BY (LOWER(name) = 'sugar syrup') DESC, (LOWER(name) = 'sugar') DESC, id ASC
                           LIMIT 1");
        if ($r && ($row = $r->fetch_assoc())) $cache = $row;
        return $cache;
    }
}

// Laging cc ang unit na nakikita ng customer
if (!function_exists('sugar_unit_label')) {
    function sugar_unit_label($sugarRow = null) { return 'cc'; }
}

if (!function_exists('sugar_max_display')) {
    function sugar_max_display($sugarRow = null) { return SUGAR_MAX_CC; }
}

// Ang amount ay cc na (base unit), kaya 1:1. Ang conversion papunta sa kilos/liters
// ay ginagawa ng deduct_ingredient_stock().
if (!function_exists('sugar_to_base')) {
    function sugar_to_base($sugarRow, $amount) { return floatval($amount); }
}