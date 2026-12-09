<?php
// review_widget.php
// Shared ng admin_dashboard.php at employee_dashboard.php
// Kailangan: naka-define na sa page ang parseReviewImages()

// "Product: a | Employee: b | Rider: c | Overall: d"  ->  ['Product'=>'a', ...]
function rw_parse_text($text) {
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

function rw_stars($n) {
    $n = max(0, min(5, (int)$n));
    $h = '';
    for ($i = 1; $i <= 5; $i++) {
        $h .= "<i class='bx bxs-star" . ($i <= $n ? '' : ' off') . "'></i>";
    }
    return $h;
}

// Automated quick replies depende sa rating
function rw_quick_replies($avg, $name) {
    $first = trim(explode(' ', trim((string)$name))[0] ?? '');
    $hi = $first !== '' ? ", $first" : '';
    if ($avg >= 4) {
        return [
            "Salamat po sa magandang review$hi! 😊 Balik po kayo ulit!",
            "Maraming salamat po sa suporta sa Kylyn Cafe! ☕",
            "Na-appreciate po namin ang feedback ninyo. Salamat po!"
        ];
    }
    if ($avg === 3) {
        return [
            "Salamat po sa feedback$hi. Pagbubutihin pa po namin ang serbisyo.",
            "Salamat po sa review! Sana po ay makapag-serve ulit kami nang mas maganda.",
            "Salamat po sa pagsabi, malaking tulong po ito para mag-improve kami."
        ];
    }
    return [
        "Pasensya na po sa abala$hi. Aayusin po namin agad ito.",
        "Pasensya na po sa naging karanasan ninyo. Maaari po ba kayong mag-message sa amin para maayos namin?",
        "Salamat po sa feedback. Seseryosohin po namin ito para hindi na maulit."
    ];
}

function renderReviewCard($r, $imgCol, $canReply = true) {
    $id = (int)($r['id'] ?? 0);
    $ratings = [
        'Product'  => (int)($r['product_rating'] ?? 0),
        'Employee' => (int)($r['employee_rating'] ?? 0),
        'Rider'    => (int)($r['rider_rating'] ?? 0),
    ];
    $given = array_filter($ratings, fn($v) => $v > 0);
    $avg = $given ? (int)round(array_sum($given) / count($given)) : 0;

    // Comments
    $raw = trim((string)($r['review_text'] ?? ''));
    $parts = rw_parse_text($raw);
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

    // Avatar, larawan, petsa
    $pic = $r['reviewer_pic'] ?? '';
    $hasPic = ($pic !== '' && file_exists($pic));
    $images = $imgCol ? parseReviewImages($r[$imgCol] ?? '') : [];
    $when = !empty($r['created_at']) ? date('M d, Y', strtotime($r['created_at'])) : '';
    $username = (string)($r['username'] ?? 'Customer');

    // Reply
    $replyText = trim((string)($r['reply_text'] ?? ''));
    $hasReply = $replyText !== '';
    $roleLabel = (($r['replied_role'] ?? '') === 'admin') ? 'Admin' : 'Employee';
    $replyMeta = $roleLabel;
    if (!empty($r['replier_name'])) $replyMeta .= ' · ' . $r['replier_name'];
    if (!empty($r['replied_at']))   $replyMeta .= ' · ' . date('M d, Y', strtotime($r['replied_at']));
    ?>
    <div class="review-item" data-id="<?= $id ?>">
        <div class="review-top">
            <?php if ($hasPic): ?>
                <img src="<?= htmlspecialchars($pic) ?>" alt="" class="review-avatar">
            <?php else: ?>
                <div class="review-avatar initials"><?= htmlspecialchars(strtoupper(substr($username, 0, 1))) ?></div>
            <?php endif; ?>
            <div class="review-user">
                <strong><?= htmlspecialchars($username) ?></strong>
                <small><?= htmlspecialchars($when) ?></small>
            </div>
            <div class="review-side">
                <div class="review-stars"><?= rw_stars($avg) ?></div>
                <?php if ($canReply): ?>
                    <?php if ($hasReply): ?>
                        <span class="rv-replied"><i class='bx bx-check-double'></i> Replied</span>
                    <?php else: ?>
                        <button type="button" class="rv-reply-btn"><i class='bx bx-reply'></i> Reply</button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <p class="review-text">
            <?php if ($summary !== ''): ?>"<?= htmlspecialchars($summary) ?>"<?php else: ?><span class="rv-nocomment">No written comment</span><?php endif; ?>
        </p>

        <?php if (!empty($images)): ?>
            <div class="review-images">
                <?php foreach ($images as $img): ?>
                    <img src="<?= htmlspecialchars($img) ?>" alt="Review photo" onclick="openLightbox(this.src)" onerror="this.style.display='none'">
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- LALABAS PAG NA-CLICK -->
        <div class="rv-detail">
            <?php
            $rowsShown = 0;
            foreach ($ratings as $label => $val):
                $cmt = $parts ? $parts[$label] : '';
                if ($val <= 0 && $cmt === '') continue;
                $rowsShown++;
            ?>
                <div class="rv-row">
                    <div class="rv-label"><?= htmlspecialchars($label === 'Employee' ? 'Staff' : $label) ?></div>
                    <div class="rv-rowbody">
                        <div class="rv-big"><?= rw_stars($val) ?></div>
                        <?php if ($cmt !== ''): ?><p><?= htmlspecialchars($cmt) ?></p><?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if ($rowsShown === 0): ?>
                <p class="rv-nocomment">No detailed ratings.</p>
            <?php endif; ?>
            <?php if ($overall !== ''): ?>
                <div class="rv-overall"><b><?= $parts ? 'Overall' : 'Comment' ?>:</b> <?= htmlspecialchars($overall) ?></div>
            <?php endif; ?>

            <?php if ($canReply || $hasReply): ?>
            <div class="rv-reply-area">
                <div class="rv-reply-view" data-text="<?= htmlspecialchars($replyText) ?>" <?= $hasReply ? '' : 'hidden' ?>>
                    <div class="rv-reply-label"><i class='bx bx-reply'></i> <span class="rv-reply-meta"><?= htmlspecialchars($replyMeta) ?></span></div>
                    <p class="rv-reply-text"><?= htmlspecialchars($replyText) ?></p>
                    <?php if ($canReply): ?><button type="button" class="rv-edit"><i class='bx bx-edit'></i> Edit reply</button><?php endif; ?>
                </div>

                <?php if ($canReply): ?>
                <div class="rv-reply-form" <?= $hasReply ? 'hidden' : '' ?>>
                    <div class="rv-chips">
                        <?php foreach (rw_quick_replies($avg, $username) as $q): ?>
                            <button type="button" class="rv-chip" data-text="<?= htmlspecialchars($q, ENT_QUOTES) ?>"><?= htmlspecialchars($q) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <textarea class="rv-input" rows="3" maxlength="500" placeholder="Write a reply or pick a quick reply above..."></textarea>
                    <div class="rv-form-actions">
                        <button type="button" class="rv-cancel">Cancel</button>
                        <button type="button" class="rv-send"><i class='bx bx-send'></i> Send reply</button>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <small class="rv-hint">Click to see full ratings</small>
    </div>
    <?php
}

// Isang beses lang tawagin per page (CSS + JS)
function reviewWidgetAssets() {
    ?>
<style>
    .review-item [hidden] { display: none !important; }
    .review-item { cursor: pointer; transition: border-color .2s, box-shadow .2s, background .2s; }
    .review-item:hover { border-color: #CEB180; box-shadow: 0 4px 14px rgba(0,0,0,.06); }
    .review-item.open { border-color: #CEB180; background: #fff; cursor: default; }
    .review-item.open .review-text, .review-item.open .rv-hint { display: none; }
    .review-side { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; }
    .rv-reply-btn { background: #fdf6e3; color: #8a6d3b; border: 1px solid #e5ddd0; border-radius: 20px; padding: 3px 12px; font-size: 11px; font-weight: 600; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: .2s; }
    .rv-reply-btn:hover { background: #CEB180; color: #fff; border-color: #CEB180; }
    .rv-replied { font-size: 11px; font-weight: 600; color: #00b894; display: inline-flex; align-items: center; gap: 3px; }
    .rv-nocomment { color: #aaa; font-style: italic; font-size: 13px; }
    .rv-hint { display: block; margin-top: 8px; font-size: 11px; color: #bbb; }

    .rv-detail { display: none; margin-top: 12px; padding-top: 12px; border-top: 1px dashed #e5ddd0; }
    .review-item.open .rv-detail { display: block; }
    .rv-row { display: flex; align-items: flex-start; gap: 12px; padding: 8px 0; }
    .rv-label { width: 64px; flex-shrink: 0; font-size: 11px; font-weight: 700; color: #8a6d3b; text-transform: uppercase; letter-spacing: .5px; padding-top: 6px; }
    .rv-rowbody { flex: 1; min-width: 0; }
    .rv-big { font-size: 22px; color: #e67e22; white-space: nowrap; line-height: 1.2; }
    .rv-big .off { color: #ddd; }
    .rv-row p { margin: 3px 0 0; font-size: 13px; color: #666; font-style: italic; word-break: break-word; }
    .rv-overall { margin-top: 6px; padding: 10px 12px; background: #fdf6e3; border-radius: 8px; font-size: 13px; color: #555; word-break: break-word; }

    .rv-reply-area { margin-top: 14px; padding-top: 12px; border-top: 1px dashed #e5ddd0; }
    .rv-reply-view { background: #f0faf7; border-left: 3px solid #00b894; border-radius: 8px; padding: 10px 12px; }
    .rv-reply-label { font-size: 11px; font-weight: 700; color: #00997a; display: flex; align-items: center; gap: 5px; }
    .rv-reply-text { margin: 6px 0; font-size: 13px; color: #444; font-style: normal !important; word-break: break-word; white-space: pre-wrap; }
    .rv-edit { background: none; border: 0; color: #8a6d3b; font-size: 12px; font-weight: 600; font-family: inherit; cursor: pointer; padding: 0; display: inline-flex; align-items: center; gap: 4px; }
    .rv-edit:hover { text-decoration: underline; }
    .rv-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }
    .rv-chip { background: #fff; border: 1px solid #e5ddd0; color: #6b5a3a; border-radius: 16px; padding: 6px 12px; font-size: 12px; font-family: inherit; text-align: left; cursor: pointer; transition: .2s; }
    .rv-chip:hover { background: #CEB180; border-color: #CEB180; color: #fff; }
    .rv-input { width: 100%; box-sizing: border-box; border: 1px solid #e5ddd0; border-radius: 10px; padding: 10px 12px; font-family: inherit; font-size: 13px; resize: vertical; outline: none; }
    .rv-input:focus { border-color: #CEB180; }
    .rv-form-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 8px; }
    .rv-cancel, .rv-send { border-radius: 20px; padding: 7px 16px; font-size: 12px; font-weight: 600; font-family: inherit; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; }
    .rv-cancel { background: #fff; border: 1px solid #ddd; color: #777; }
    .rv-send { background: #CEB180; border: 1px solid #CEB180; color: #fff; }
    .rv-send:hover { background: #b89d6f; }
    .rv-send:disabled { opacity: .6; cursor: wait; }

    @media (max-width: 768px) {
        .review-side { width: 100%; padding-left: 54px; box-sizing: border-box; flex-direction: row; justify-content: space-between; align-items: center; }
        .review-side .review-stars { width: auto; padding-left: 0; }
        .rv-label { width: 56px; }
    }
</style>
<script>
(function () {
    function showView(card) {
        card.querySelector('.rv-reply-view').hidden = false;
        card.querySelector('.rv-reply-form').hidden = true;
    }
    function showForm(card, editing) {
        const view = card.querySelector('.rv-reply-view');
        const form = card.querySelector('.rv-reply-form');
        const ta = card.querySelector('.rv-input');
        if (!form) return;
        if (editing) ta.value = view.dataset.text || '';
        view.hidden = true;
        form.hidden = false;
        ta.focus();
    }

    function applyReply(card, d) {
        const view = card.querySelector('.rv-reply-view');
        view.dataset.text = d.reply_text;
        view.querySelector('.rv-reply-meta').textContent = d.meta;
        view.querySelector('.rv-reply-text').textContent = d.reply_text;
        showView(card);
        const b = card.querySelector('.rv-reply-btn');
        if (b) {
            const s = document.createElement('span');
            s.className = 'rv-replied';
            s.innerHTML = "<i class='bx bx-check-double'></i> Replied";
            b.replaceWith(s);
        }
    }

    function sendReply(card) {
        const ta = card.querySelector('.rv-input');
        const btn = card.querySelector('.rv-send');
        const text = ta.value.trim();
        if (!text) { ta.focus(); return; }
        btn.disabled = true;
        const fd = new FormData();
        fd.append('id', card.dataset.id);
        fd.append('reply', text);
        fetch('reply_review.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (!d.ok) throw new Error(d.error || 'Hindi na-send ang reply.');
                applyReply(card, d);
            })
            .catch(err => alert(err.message || 'Hindi na-send ang reply.'))
            .finally(() => { btn.disabled = false; });
    }

    document.addEventListener('click', function (e) {
        const card = e.target.closest('.review-item');
        if (!card) return;

        const chip = e.target.closest('.rv-chip');
        if (chip) {
            const ta = card.querySelector('.rv-input');
            ta.value = chip.dataset.text;
            ta.focus();
            return;
        }
        if (e.target.closest('.rv-send'))   { sendReply(card); return; }
        if (e.target.closest('.rv-edit'))   { showForm(card, true); return; }
        if (e.target.closest('.rv-cancel')) {
            const view = card.querySelector('.rv-reply-view');
            if (view.dataset.text) showView(card); else card.classList.remove('open');
            return;
        }
        if (e.target.closest('.rv-reply-btn')) {
            card.classList.add('open');
            const ta = card.querySelector('.rv-input');
            if (ta) ta.focus();
            return;
        }
        if (e.target.closest('.review-images, .rv-reply-area, a, button, textarea')) return;
        card.classList.toggle('open');
    });
})();
</script>
    <?php
}