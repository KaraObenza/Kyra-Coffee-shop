<?php
// Gumagawa ng `revenue_losses` table kung wala pa (hindi mo na kailangang mag-import ng SQL)
function ensure_losses_table($conn) {
    $conn->query("CREATE TABLE IF NOT EXISTS `revenue_losses` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `order_id` int(11) NOT NULL,
        `rider_id` int(11) DEFAULT NULL,
        `amount` decimal(10,2) NOT NULL,
        `reason` varchar(50) NOT NULL DEFAULT 'robbery',
        `notes` text DEFAULT NULL,
        `loss_date` date NOT NULL,
        `status` enum('active','voided') NOT NULL DEFAULT 'active',
        `declared_by` int(11) DEFAULT NULL,
        `voided_by` int(11) DEFAULT NULL,
        `voided_at` datetime DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_order` (`order_id`),
        KEY `idx_rider` (`rider_id`),
        KEY `idx_loss_date` (`loss_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}