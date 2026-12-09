<?php
include 'db_connect.php';
header('Content-Type: application/json');

$list = [];
$res = $conn->query("SELECT id, name FROM categories ORDER BY id ASC");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $list[] = $row;
    }
}
echo json_encode($list);