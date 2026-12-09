<?php
session_start();
include 'db_connect.php';
header('Content-Type: application/json');

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'customer') {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$order_id = intval($_GET['id'] ?? 0);
$user_id = $_SESSION['user_id'];

// 🔧 KUNIN PATI DELIVERY ADDRESS PARA MABIGYAN NG DESTINATION
$stmt = $conn->prepare("
    SELECT o.rider_lat, o.rider_lng, o.delivery_address 
    FROM orders o 
    WHERE o.id = ? AND o.customer_id = ? AND o.status = 'out_for_delivery'
");
$stmt->bind_param("ii", $order_id, $user_id);
$stmt->execute();
$result = $stmt->get_result()->fetch_assoc();

if ($result) {
    $rider_lat = $result['rider_lat'];
    $rider_lng = $result['rider_lng'];
    $address = $result['delivery_address'];

    // 🔧 GEOCODE THE ADDRESS (Gamit ang Nominatim)
    $dest_lat = null;
    $dest_lng = null;
    
    if ($address) {
        // I-format ang address para madaling hanapin
        $search_address = $address;
        if (strtolower($search_address) == 'san isidro') {
            $search_address .= ', Rodriguez, Rizal';
        }

        $geocode_url = "https://nominatim.openstreetmap.org/search?format=json&q=" . urlencode($search_address) . "&limit=1";
        
        $opts = [
            "http" => [
                "header" => "User-Agent: KylynCafe/1.0\r\n"
            ]
        ];
        $context = stream_context_create($opts);
        $geocode_response = @file_get_contents($geocode_url, false, $context);
        
        if ($geocode_response) {
            $geocode_data = json_decode($geocode_response, true);
            if (!empty($geocode_data)) {
                $dest_lat = $geocode_data[0]['lat'];
                $dest_lng = $geocode_data[0]['lon'];
            }
        }
    }

    // 🔧 IBALIK LAHAT SA JAVASCRIPT
    echo json_encode([
        'rider_lat' => $rider_lat,
        'rider_lng' => $rider_lng,
        'dest_lat' => $dest_lat,
        'dest_lng' => $dest_lng
    ]);
} else {
    echo json_encode([
        'rider_lat' => null, 
        'rider_lng' => null,
        'dest_lat' => null,
        'dest_lng' => null
    ]);
}
?>