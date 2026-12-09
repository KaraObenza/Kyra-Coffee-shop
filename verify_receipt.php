<?php
session_start();
header('Content-Type: application/json');
include 'db_connect.php';

function out($ok, $msg = '') { echo json_encode(['ok' => $ok, 'message' => $msg]); exit; }

if (($_SESSION['role'] ?? '') !== 'customer') out(false, 'Mag-login muna.');

$conn->query("CREATE TABLE IF NOT EXISTS gcash_receipts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ref_no VARCHAR(20) NOT NULL UNIQUE,
    image_hash CHAR(64) NOT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    user_id INT NOT NULL,
    order_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$ref    = preg_replace('/\D/', '', $_POST['ref_no'] ?? '');
$amount = floatval($_POST['amount'] ?? 0);
$file   = $_FILES['receipt'] ?? null;

if (!$file || $file['error'] !== UPLOAD_ERR_OK || !getimagesize($file['tmp_name'])) out(false, 'Hindi valid na larawan ang resibo.');
if (strlen($ref) !== 13) out(false, 'Dapat 13 digits ang reference number.');

$hash = hash_file('sha256', $file['tmp_name']);

$stmt = $conn->prepare("SELECT ref_no FROM gcash_receipts WHERE ref_no = ? OR image_hash = ?");
$stmt->bind_param("ss", $ref, $hash);
$stmt->execute();
if ($row = $stmt->get_result()->fetch_assoc()) {
    out(false, $row['ref_no'] === $ref ? 'Nagamit na ang reference number na ito.' : 'Nagamit na ang larawan ng resibong ito.');
}

out(true);