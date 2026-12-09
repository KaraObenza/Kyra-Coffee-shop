<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
include 'db_connect.php';

function out($arr, $code = 200) {
    http_response_code($code);
    echo json_encode($arr);
    exit;
}

$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['admin', 'employee'], true)) {
    out(['ok' => false, 'error' => 'Hindi ka pwedeng mag-reply.'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    out(['ok' => false, 'error' => 'Invalid request.'], 405);
}

$reviewId = intval($_POST['id'] ?? 0);
$reply    = trim((string)($_POST['reply'] ?? ''));
$myId     = intval($_SESSION['user_id'] ?? 0);

if ($reviewId <= 0) out(['ok' => false, 'error' => 'Invalid review.'], 400);
if ($reply === '')  out(['ok' => false, 'error' => 'Walang laman ang reply.'], 400);

$reply = function_exists('mb_substr') ? mb_substr($reply, 0, 500, 'UTF-8') : substr($reply, 0, 500);

// Check kung may ganitong review
$chk = $conn->prepare("SELECT id FROM reviews WHERE id = ?");
$chk->bind_param('i', $reviewId);
$chk->execute();
$chk->store_result();
if ($chk->num_rows === 0) out(['ok' => false, 'error' => 'Hindi nahanap ang review.'], 404);
$chk->close();

// I-save ang reply
$stmt = $conn->prepare("UPDATE reviews SET reply_text = ?, replied_by = ?, replied_role = ?, replied_at = NOW() WHERE id = ?");
$stmt->bind_param('sisi', $reply, $myId, $role, $reviewId);
if (!$stmt->execute()) out(['ok' => false, 'error' => 'Hindi na-save ang reply.'], 500);
$stmt->close();

// Pangalan ng nag-reply
$name = '';
$u = $conn->prepare("SELECT username FROM users WHERE id = ?");
$u->bind_param('i', $myId);
$u->execute();
$u->bind_result($name);
$u->fetch();
$u->close();

$roleLabel = ($role === 'admin') ? 'Admin' : 'Employee';
$meta = $roleLabel . ($name !== '' ? ' · ' . $name : '') . ' · ' . date('M d, Y');

out(['ok' => true, 'reply_text' => $reply, 'meta' => $meta]);