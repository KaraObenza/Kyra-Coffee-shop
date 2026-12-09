<?php
// =====================================================================
// ARCHIVE HELPER
// Ginagamit ng lahat ng pages na may "Archive" (dating Delete).
// Ang item ay inililipat sa table na `archived_items` (may snapshot ng buong data),
// kaya puwede itong i-restore anumang oras sa admin_archive.php.
// =====================================================================

function ensure_archive_schema($conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS archived_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entity_type VARCHAR(20) NOT NULL,
        original_id INT NOT NULL,
        item_name VARCHAR(255) NOT NULL,
        item_data LONGTEXT NOT NULL,
        archived_by VARCHAR(100) NULL,
        archived_at DATETIME NOT NULL,
        INDEX idx_entity (entity_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Anong table / column ang kinukuha para sa bawat klase ng item
// related = mga row sa ibang table na kasama ng item (hal. recipes ng product)
function archive_config() {
    return [
        'product' => [
            'table' => 'products', 'name' => 'name', 'where' => '', 'label' => 'Product',
            'related' => [
                ['table' => 'product_recipes', 'fk' => 'product_id', 'other_fk' => 'ingredient_id', 'other_table' => 'ingredients'],
            ],
        ],
        'addon' => [
            'table' => 'addons', 'name' => 'name', 'where' => '', 'label' => 'Add-on',
            'related' => [],
        ],
        'ingredient' => [
            'table' => 'ingredients', 'name' => 'name', 'where' => '', 'label' => 'Inventory Item',
            'related' => [
                ['table' => 'product_recipes', 'fk' => 'ingredient_id', 'other_fk' => 'product_id', 'other_table' => 'products'],
            ],
        ],
        'expense' => [
            'table' => 'expenses', 'name' => 'title', 'where' => '', 'label' => 'Expense',
            'related' => [],
        ],
        'staff' => [
            'table' => 'users', 'name' => 'username', 'where' => "role IN ('employee','rider')", 'label' => 'Staff Account',
            'related' => [],
        ],
    ];
}

// Prepared statement runner: nag-throw ng Exception kapag may error
function archive_run($conn, $sql, $types = '', $params = []) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) throw new Exception($conn->error);
    if ($types !== '') $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new Exception($err);
    }
    return $stmt;
}

function archive_insert_row($conn, $table, $row) {
    $cols = [];
    $vals = [];
    foreach ($row as $k => $v) {
        $cols[] = '`' . str_replace('`', '', $k) . '`';
        $vals[] = is_array($v) ? json_encode($v) : $v;
    }
    $ph = implode(',', array_fill(0, count($cols), '?'));
    $stmt = archive_run($conn, "INSERT INTO `$table` (" . implode(',', $cols) . ") VALUES ($ph)", str_repeat('s', count($cols)), $vals);
    $stmt->close();
}

function archive_friendly_error($e) {
    $m = $e->getMessage();
    if (stripos($m, 'foreign key') !== false) return "This item is still used by other records, so it can't be archived.";
    if (stripos($m, 'duplicate') !== false) return 'A record with the same unique value (e.g. email) already exists.';
    return 'Something went wrong. Please try again.';
}

// ---------------------------------------------------------------------
// ARCHIVE: ilipat ang item sa archive at alisin sa original table
// return ['ok' => bool, 'error' => string]
// ---------------------------------------------------------------------
function archive_entity($conn, $type, $id, $by = '') {
    $cfg = archive_config();
    if (!isset($cfg[$type])) return ['ok' => false, 'error' => 'Unknown item type.'];
    $c = $cfg[$type];
    $id = intval($id);
    if ($id <= 0) return ['ok' => false, 'error' => 'Invalid item.'];
    ensure_archive_schema($conn);

    try {
        $sql = "SELECT * FROM `{$c['table']}` WHERE id = ?" . ($c['where'] !== '' ? " AND {$c['where']}" : '');
        $stmt = archive_run($conn, $sql, 'i', [$id]);
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) return ['ok' => false, 'error' => 'Item not found (baka na-archive na).'];

        // Kunin ang mga kasamang rows (hal. recipes)
        $related = [];
        foreach ($c['related'] as $rel) {
            $rs = archive_run($conn, "SELECT * FROM `{$rel['table']}` WHERE `{$rel['fk']}` = ?", 'i', [$id]);
            $rows = [];
            $res = $rs->get_result();
            while ($r = $res->fetch_assoc()) $rows[] = $r;
            $rs->close();
            $related[$rel['table']] = $rows;
        }

        $snapshot = json_encode(['row' => $row, 'related' => $related], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $name = mb_substr((string)($row[$c['name']] ?? ('#' . $id)), 0, 255);
        $by = mb_substr((string)$by, 0, 100);

        $conn->begin_transaction();
        $ins = archive_run($conn,
            "INSERT INTO archived_items (entity_type, original_id, item_name, item_data, archived_by, archived_at) VALUES (?, ?, ?, ?, ?, NOW())",
            'sisss', [$type, $id, $name, $snapshot, $by]);
        $ins->close();

        foreach ($c['related'] as $rel) {
            $d = archive_run($conn, "DELETE FROM `{$rel['table']}` WHERE `{$rel['fk']}` = ?", 'i', [$id]);
            $d->close();
        }

        $del = archive_run($conn, "DELETE FROM `{$c['table']}` WHERE id = ?", 'i', [$id]);
        $affected = $del->affected_rows;
        $del->close();
        if ($affected < 1) throw new Exception('Nothing deleted');

        $conn->commit();
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) {}
        return ['ok' => false, 'error' => archive_friendly_error($e)];
    }
}

// ---------------------------------------------------------------------
// RESTORE: ibalik ang item mula sa archive
// return ['ok' => bool, 'error' => string, 'note' => string]
// ---------------------------------------------------------------------
function archive_restore($conn, $archiveId) {
    $cfg = archive_config();
    ensure_archive_schema($conn);
    $archiveId = intval($archiveId);

    try {
        $stmt = archive_run($conn, "SELECT * FROM archived_items WHERE id = ?", 'i', [$archiveId]);
        $arch = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$arch) return ['ok' => false, 'error' => 'Archived item not found.', 'note' => ''];

        $type = $arch['entity_type'];
        if (!isset($cfg[$type])) return ['ok' => false, 'error' => 'Unknown item type.', 'note' => ''];
        $c = $cfg[$type];

        $data = json_decode($arch['item_data'], true);
        $row = $data['row'] ?? null;
        if (!is_array($row) || !isset($row['id'])) return ['ok' => false, 'error' => 'Archived data is corrupted.', 'note' => ''];

        // May kapareho na bang ID?
        $chk = archive_run($conn, "SELECT id FROM `{$c['table']}` WHERE id = ?", 'i', [$row['id']]);
        $exists = $chk->get_result()->num_rows > 0;
        $chk->close();
        if ($exists) return ['ok' => false, 'error' => 'An item with the same ID already exists.', 'note' => ''];

        // Staff: dapat hindi pa gamit ang email
        if ($type === 'staff' && !empty($row['email'])) {
            $em = archive_run($conn, "SELECT id FROM users WHERE email = ?", 's', [$row['email']]);
            $taken = $em->get_result()->num_rows > 0;
            $em->close();
            if ($taken) return ['ok' => false, 'error' => 'Another account already uses this email, so it cannot be restored.', 'note' => ''];
        }

        $conn->begin_transaction();
        archive_insert_row($conn, $c['table'], $row);

        $skipped = 0;
        foreach ($c['related'] as $rel) {
            $rows = $data['related'][$rel['table']] ?? [];
            foreach ($rows as $r) {
                unset($r['id']);
                if (!empty($rel['other_fk']) && isset($r[$rel['other_fk']])) {
                    $o = archive_run($conn, "SELECT id FROM `{$rel['other_table']}` WHERE id = ?", 'i', [$r[$rel['other_fk']]]);
                    $ok = $o->get_result()->num_rows > 0;
                    $o->close();
                    if (!$ok) { $skipped++; continue; }
                }
                archive_insert_row($conn, $rel['table'], $r);
            }
        }

        $d = archive_run($conn, "DELETE FROM archived_items WHERE id = ?", 'i', [$archiveId]);
        $d->close();
        $conn->commit();

        $note = $skipped > 0 ? "$skipped recipe link(s) were skipped because the linked item no longer exists." : '';
        return ['ok' => true, 'error' => '', 'note' => $note];
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $e2) {}
        return ['ok' => false, 'error' => archive_friendly_error($e), 'note' => ''];
    }
}

// PERMANENT DELETE mula sa archive
function archive_purge($conn, $archiveId) {
    ensure_archive_schema($conn);
    try {
        $s = archive_run($conn, "DELETE FROM archived_items WHERE id = ?", 'i', [intval($archiveId)]);
        $n = $s->affected_rows;
        $s->close();
        return $n > 0 ? ['ok' => true, 'error' => ''] : ['ok' => false, 'error' => 'Item not found.'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Something went wrong. Please try again.'];
    }
}

// Maikling description ng archived item para sa archive page (HTML-safe)
function archive_summary($type, $data) {
    $row = $data['row'] ?? [];
    $rel = $data['related'] ?? [];
    $thumb = null;
    $detail = '';
    $esc = function ($v) { return htmlspecialchars((string)$v); };

    switch ($type) {
        case 'product':
            $detail = 'Base price ₱' . number_format((float)($row['price'] ?? 0), 2);
            $rc = count($rel['product_recipes'] ?? []);
            if ($rc > 0) $detail .= ' · ' . $rc . ' recipe item' . ($rc > 1 ? 's' : '');
            $img = $row['image_path'] ?? '';
            if ($img && strpos($img, 'uploads/') === 0 && strpos($img, '..') === false) $thumb = $img;
            break;
        case 'addon':
            $detail = '₱' . number_format((float)($row['price'] ?? 0), 2);
            break;
        case 'ingredient':
            $t = $row['ingredient_type'] ?? 'Material';
            $cat = $row['ingredient_category'] ?? '';
            $detail = $t . ($cat ? ' · ' . $cat : '') . ' · Stock: ' . rtrim(rtrim(number_format((float)($row['stock'] ?? 0), 2, '.', ''), '0'), '.') . ' ' . ($row['unit'] ?? '');
            break;
        case 'expense':
            $detail = '₱' . number_format((float)($row['amount'] ?? 0), 2) . ' · ' . ($row['expense_date'] ?? '');
            break;
        case 'staff':
            $detail = ($row['email'] ?? '') . ' · ' . ucfirst($row['role'] ?? '');
            break;
    }
    return ['detail' => $esc($detail), 'thumb' => $thumb];
}