<?php
// Bilang ng remittance na hindi pa na-confirm (para sa sidebar badge)
function pending_remit_count($conn) {
    $r = @$conn->query("SELECT COUNT(*) AS c FROM rider_deliveries WHERE remit_status = 'pending'");
    return $r ? (int)$r->fetch_assoc()['c'] : 0;
}
// Buong sidebar link na may number kapag may kailangang i-remit
function remit_link($conn, $active = false) {
    $n = pending_remit_count($conn);
    $badge = $n > 0 ? '<span style="background:#e74c3c;color:#fff;font-size:11px;padding:2px 7px;border-radius:10px;margin-left:auto;font-weight:700;">' . $n . '</span>' : '';
    return '<a href="admin_remittance.php"' . ($active ? ' class="active"' : '') . '><i class=\'bx bx-money\'></i> Rider Remittance ' . $badge . '</a>';
}