<?php
session_start();
include 'db_connect.php';
require_once 'chat_helper.php';
require_once 'rider_helper.php';
header('Content-Type: application/json');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'rider') { echo json_encode(['ok' => false]); exit; }
$rid = (int)$_SESSION['user_id'];
session_write_close();

ensure_rider_tables($conn);
rider_seen($conn, $rid);
auto_assign($conn);

$ids = [];
$q = $conn->query("SELECT id FROM orders WHERE rider_id = $rid AND status = 'out_for_delivery' ORDER BY id");
while ($q && $r = $q->fetch_assoc()) $ids[] = (int)$r['id'];
echo json_encode(['ok' => true, 'active' => implode(',', $ids)]);