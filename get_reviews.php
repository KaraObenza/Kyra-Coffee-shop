<?php
header('Content-Type: application/json; charset=utf-8');
error_reporting(0); // Itago muna ang errors para hindi mag-crash ang JSON

include 'db_connect.php';

// ---------- HELPERS ----------

// Pangalan na pang-public: "Kyra Santos" -> "Kyra S."  (iwas ilabas ang buong pangalan / email)
function public_name($raw) {
    $raw = trim((string)$raw);
    if ($raw === '') return 'Customer';
    if (strpos($raw, '@') !== false) $raw = strstr($raw, '@', true);   // email -> bago ang @
    $parts = preg_split('/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) return 'Customer';
    if (count($parts) > 1) {
        $last = end($parts);
        $initial = function_exists('mb_substr') ? mb_substr($last, 0, 1, 'UTF-8') : substr($last, 0, 1);
        return $parts[0] . ' ' . strtoupper($initial) . '.';
    }
    return $parts[0];
}

// Ligtas na path ng larawan: http(s) link, o file na nasa server. Kung hindi, walang laman.
function safe_media($p) {
    $p = trim((string)$p);
    if ($p === '' || preg_match('/^\s*(javascript|data|vbscript):/i', $p)) return '';
    if (preg_match('#^https?://#i', $p)) return $p;
    if (strpos($p, '..') !== false) return '';
    $local = __DIR__ . '/' . ltrim(str_replace('\\', '/', $p), '/');
    return is_file($local) ? $p : '';
}

// Ang column ay pwedeng JSON array ["a.jpg","b.jpg"] o "a.jpg,b.jpg"
function parse_images($val) {
    $val = trim((string)$val);
    if ($val === '') return [];
    if ($val[0] === '[') {
        $arr = json_decode($val, true);
        $list = is_array($arr) ? $arr : [];
    } else {
        $list = preg_split('/[,|;]+/', $val);
    }
    $out = [];
    foreach ($list as $p) {
        $p = safe_media($p);
        if ($p !== '') $out[] = $p;
    }
    return $out;
}

// "Product: a | Employee: b | Rider: c | Overall: d" -> array (o null kung ibang format)
function parse_parts($text) {
    $out = ['Product' => '', 'Employee' => '', 'Rider' => '', 'Overall' => ''];
    $found = false;
    foreach (explode('|', (string)$text) as $part) {
        if (preg_match('/^\s*(Product|Employee|Rider|Overall)\s*:\s*(.*)$/is', $part, $m)) {
            $out[ucfirst(strtolower($m[1]))] = trim($m[2]);
            $found = true;
        }
    }
    return $found ? $out : null;
}

// ---------- HANAPIN ANG IMAGE COLUMN NG REVIEWS (image / photo / etc.) ----------
$imgCol = null;
$cols = $conn->query("SHOW COLUMNS FROM reviews");
if ($cols) {
    while ($c = $cols->fetch_assoc()) {
        if (preg_match('/image|img|photo|picture|attachment|media/i', $c['Field'])) {
            $imgCol = $c['Field'];
            break;
        }
    }
}

// Isama rin ang reviews na larawan lang ang laman (walang text)
$cond = "COALESCE(review_text, '') != ''";
if ($imgCol) {
    $cond = "(COALESCE(review_text, '') != '' OR COALESCE(`$imgCol`, '') != '')";
}

$result = $conn->query("SELECT * FROM reviews WHERE $cond ORDER BY created_at DESC LIMIT 15");

$reviews = [];
$userCache = [];

if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $cust_id = (int)$row['customer_id'];

        // Hanapin ang user (isang beses lang kada customer)
        if (!array_key_exists($cust_id, $userCache)) {
            $info = ['name' => 'Customer', 'pic' => ''];
            $userQuery = $conn->query("SELECT * FROM users WHERE id = $cust_id LIMIT 1");
            if ($userQuery && $userQuery->num_rows > 0) {
                $user = $userQuery->fetch_assoc();

                foreach (['name', 'fullname', 'username'] as $f) {
                    if (!empty($user[$f])) { $info['name'] = public_name($user[$f]); break; }
                }
                foreach (['profile_pic', 'profile_image'] as $f) {
                    if (!empty($user[$f])) {
                        $pic = safe_media($user[$f]);
                        if ($pic !== '') { $info['pic'] = $pic; break; }
                    }
                }
            }
            $userCache[$cust_id] = $info;
        }

        // Ratings
        $pr = (int)$row['product_rating'];
        $er = (int)$row['employee_rating'];
        $rr = (int)$row['rider_rating'];
        $ratings = array_filter([$pr, $er, $rr], fn($v) => $v > 0);
        $avg = count($ratings) > 0 ? round(array_sum($ratings) / count($ratings)) : 5;

        // Comments (hiwalay na Product / Employee / Rider / Overall)
        $raw = trim((string)$row['review_text']);
        $parts = parse_parts($raw);
        if ($parts) {
            $overall = $parts['Overall'];
            $summary = $overall;
            if ($summary === '') {
                foreach (['Product', 'Employee', 'Rider'] as $k) {
                    if ($parts[$k] !== '') { $summary = $parts[$k]; break; }
                }
            }
        } else {
            $overall = $raw;
            $summary = $raw;
        }

        // Reply ng admin / employee
        $replyText = trim((string)($row['reply_text'] ?? ''));
        $reply = null;
        if ($replyText !== '') {
            $reply = [
                'text' => $replyText,
                'role' => (($row['replied_role'] ?? '') === 'admin') ? 'Admin' : 'Employee',
                'at'   => !empty($row['replied_at']) ? date('M d, Y', strtotime($row['replied_at'])) : ''
            ];
        }

        $reviews[] = [
            'id'              => $row['id'],
            'customer_name'   => $userCache[$cust_id]['name'],
            'profile_image'   => $userCache[$cust_id]['pic'] !== '' ? $userCache[$cust_id]['pic'] : null,
            'rating'          => $avg,
            'comment'         => $summary,
            'overall_comment' => $overall,
            'details'         => [
                'product'  => ['rating' => $pr, 'comment' => $parts['Product']  ?? ''],
                'employee' => ['rating' => $er, 'comment' => $parts['Employee'] ?? ''],
                'rider'    => ['rating' => $rr, 'comment' => $parts['Rider']    ?? ''],
            ],
            'reply'           => $reply,
            'images'          => $imgCol ? parse_images($row[$imgCol] ?? '') : [],
            'created_at'      => $row['created_at']
        ];
    }
}

echo json_encode($reviews);
$conn->close();
?>