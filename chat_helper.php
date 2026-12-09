<?php
// Helpers para sa chat: delivered status at automated order messages

function chat_schema($conn) {
    $r = $conn->query("SHOW COLUMNS FROM messages LIKE 'is_delivered'");
    if ($r && $r->num_rows === 0) {
        $conn->query("ALTER TABLE messages ADD COLUMN is_delivered TINYINT(1) NOT NULL DEFAULT 0");
        $conn->query("UPDATE messages SET is_delivered = 1 WHERE is_read = 1");
    }
}

// Nakarating na sa device ng receiver
function chat_mark_delivered($conn, $user_id) {
    chat_schema($conn);
    $conn->query("UPDATE messages SET is_delivered = 1 WHERE receiver_id = " . intval($user_id) . " AND is_delivered = 0");
}

function chat_my_id($conn) {
    if (isset($_SESSION['user_id'])) return intval($_SESSION['user_id']);
    if (isset($_SESSION['email'])) {
        $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->bind_param("s", $_SESSION['email']);
        $stmt->execute();
        return intval($stmt->get_result()->fetch_assoc()['id'] ?? 0);
    }
    return 0;
}

// Automated message sa customer. Hindi pipigil sa pag-update ng order kahit mag-error.
// $sender_id: gamitin kapag iba sa naka-login ang dapat na sender (hal. auto-assign)
function send_order_message($conn, $order_id, $event, $sender_id = 0) {
    $texts = [
        'preparing'        => 'Your order has been accepted  #%s. Your order is now preparing',
        'ready'            => 'Your order is now ready #%s. We are waiting for rider to pick up your order.',
        'out_for_delivery' => 'The rider now pickup your order #%s. The rider is out for delivery',
        'delivered'        => 'Your order has been delivered #%s. Thank you for ordering!'
    ];
    $sender = intval($sender_id) > 0 ? intval($sender_id) : chat_my_id($conn);
    if (!isset($texts[$event]) || $sender <= 0) return;
    try {
        $order_id = intval($order_id);
        $q = $conn->query("SELECT order_code, customer_id FROM orders WHERE id = $order_id");
        $o = $q ? $q->fetch_assoc() : null;
        if (!$o || intval($o['customer_id']) === $sender) return;
        $customer = intval($o['customer_id']);
        $text = sprintf($texts[$event], $o['order_code']);
        $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message) VALUES (?, ?, ?)");
        $stmt->bind_param("iis", $sender, $customer, $text);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log("send_order_message: " . $e->getMessage());
    }
}