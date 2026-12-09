<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') {
    exit;
}

$order_id = intval($_POST['order_id']);
$lat = floatval($_POST['lat']);
$lng = floatval($_POST['lng']);
$rider_id = $_SESSION['user_id'];

$conn->query("UPDATE orders SET rider_lat = $lat, rider_lng = $lng WHERE id = $order_id AND rider_id = $rider_id");
?>