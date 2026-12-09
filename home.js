// ================= HELPER =================
const peso = (n) => '₱' + Number(n).toFixed(2);
const PLACEHOLDER_IMG = './Screenshot_20260304_232812_com_tayasui_sketches_MainActivity-removebg-preview.png';

// ================= HOT DEALS: HOVER STYLE =================
// Ginagaya ang hover ng Latest Products (sliding heart + add to cart) para sa Hot Deals.
(function () {
    const style = document.createElement('style');
    style.textContent = `
        .promo .product-container .product-box .image .icons {
            position: absolute; bottom: -8rem; left: 0; right: 0; display: flex;
        }
        .promo .product-container .product-box:hover .image .icons { bottom: 0; }
        .promo .product-container .product-box .image .icons a {
            height: 5rem; line-height: 5rem; background: yellow; font-size: 2rem; color: #fff;
        }
        .promo .product-container .product-box .image .icons a:hover { background: #333; }
        .promo .product-container .product-box .image .icons .fa-heart {
            flex: 0 0 6rem; width: 6rem;
        }
        .promo .product-container .product-box .image .icons .cart-btn {
            flex: 1; width: auto; font-size: 1.6rem; font-weight: 600;
            border-left: .1rem solid #fff7;
        }
    `;
    document.head.appendChild(style);
})();

// ================= RENDER LATEST PRODUCTS =================
async function loadProducts() {
    const container = document.getElementById('productContainer');
    if (!container) return;
    try {
        const res = await fetch('get_products.php?category=all');
        if (!res.ok) throw new Error("PHP not running");
        
        const products = await res.json();
        const available = products.filter(p => Number(p.is_available) === 1).slice(0, 6);

        if (!available.length) {
            container.innerHTML = '<p style="text-align:center;width:100%;color:#999;padding:20px;">No products available right now.</p>';
            return;
        }

        container.innerHTML = available.map(p => {
            const orig = Number(p.price);
            const disc = Number(p.discount_percent) || 0;
            const finalPrice = disc > 0 ? orig - (orig * disc / 100) : orig;
            const img = p.image_path || PLACEHOLDER_IMG;

            return `
                <div class="product-box">
                    ${disc > 0 ? `<span class="discount">-${disc}%</span>` : ''}
                    <div class="image">
                        <img src="${img}" alt="${p.name}">
                        <div class="icons">
                            <a href="#" class="fas fa-heart" data-action="wishlist"></a>
                            <a href="#" class="cart-btn" data-action="cart">add to cart</a>
                            <a href="#" class="fas fa-share"></a>
                        </div>
                    </div>
                    <div class="product-content">
                        <h3>${p.name}</h3>
                        <div class="price">
                            ${peso(finalPrice)}
                            ${disc > 0 ? `<span>${peso(orig)}</span>` : ''}
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        bindProductClicks();
    } catch (err) {
        console.error('Error loading products:', err);
        container.innerHTML = '<p style="text-align:center;width:100%;color:#999;">Failed to load products. Make sure you are running via XAMPP.</p>';
    }
}

// Heart at add to cart: popup (openModal galing sa modal.js). Sakop ang Latest Products at Hot Deals.
function bindProductClicks() {
    document.querySelectorAll('#productContainer .fa-heart, #promoContainer .fa-heart').forEach(el => {
        el.addEventListener('click', (e) => { e.preventDefault(); openModal('wishlist'); });
    });
    document.querySelectorAll('#productContainer .cart-btn, #promoContainer .cart-btn').forEach(el => {
        el.addEventListener('click', (e) => { e.preventDefault(); openModal('cart'); });
    });
}

// ================= RENDER PROMO =================
async function loadPromos() {
    const container = document.getElementById('promoContainer');
    if (!container) return;
    try {
        const res = await fetch('get_products.php?category=all');
        if (!res.ok) throw new Error("PHP not running");
        const products = await res.json();

        const promos = products.filter(p => 
            Number(p.is_available) === 1 && Number(p.discount_percent) > 0
        ).sort((a, b) => Number(b.discount_percent) - Number(a.discount_percent));

        if (!promos.length) {
            container.innerHTML = '<p style="text-align:center;width:100%;color:#999;padding:20px;grid-column:1/-1;">No promos available at the moment. Stay tuned! 🎉</p>';
            return;
        }

        container.innerHTML = promos.slice(0, 6).map(p => {
            const orig = Number(p.price);
            const disc = Number(p.discount_percent);
            const newPrice = orig - (orig * disc / 100);
            const img = p.image_path || PLACEHOLDER_IMG;

            return `
                <div class="product-box">
                    <span class="discount">-${disc}%</span>
                    <div class="image">
                        <img src="${img}" alt="${p.name}">
                        <div class="icons">
                            <a href="#" class="fas fa-heart" data-action="wishlist"></a>
                            <a href="#" class="cart-btn" data-action="cart">add to cart</a>
                        </div>
                    </div>
                    <div class="product-content">
                        <h3>${p.name}</h3>
                        <div class="price">
                            ${peso(newPrice)} <span>${peso(orig)}</span>
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        bindProductClicks();
    } catch (err) {
        console.error('Error loading promos:', err);
        container.innerHTML = '<p style="text-align:center;width:100%;color:#999;">Failed to load promos.</p>';
    }
}

// ================= REVIEWS SLIDER =================
let reviewIndex = 0;
let totalReviews = 0;
let reviewGalleries = [];
let reviewData = [];

async function loadReviews() {
    const track = document.getElementById('reviewTrack');
    if (!track) return;
    try {
        const res = await fetch('get_reviews.php');
        if (!res.ok) throw new Error("PHP not running");
        const reviews = await res.json();
        totalReviews = reviews.length;

        if (!totalReviews) {
            track.innerHTML = '<p style="text-align:center;width:100%;color:#999;padding:30px;">No reviews yet. Be the first to leave a review! ⭐</p>';
            return;
        }

        // Mga larawan ng bawat review (para sa lightbox)
        reviewGalleries = reviews.map(r => Array.isArray(r.images) ? r.images : []);
        // Buong data ng review (para sa details popup)
        reviewData = reviews;

        track.innerHTML = reviews.map((r, idx) => {
            const stars = Number(r.rating) || 5;
            // 🔧 INAYOS: Ginawang #f1c40f (soft yellow) ang stars
            const starHTML = [1,2,3,4,5].map(i =>
                `<i class="fas fa-star" style="${i <= stars ? 'color: #f1c40f;' : 'color: #ddd;'}"></i>`
            ).join('');
            // Profile picture ng customer (placeholder lang kung wala o hindi ma-load)
            const img = r.profile_image || PLACEHOLDER_IMG;
            const name = r.customer_name || 'Customer';
            const images = reviewGalleries[idx];
            const text = (r.comment || '').trim();
            const comment = text || (images.length ? '' : 'Great service!');

            // Mga larawang in-upload sa review (hanggang 4 ang nakikita, may "+N" kung mas marami)
            const shown = images.slice(0, 4);
            const extra = images.length - shown.length;
            const photosHTML = shown.length ? `
                <div class="review-photos">
                    ${shown.map((src, i) => `
                        <button type="button" class="review-photo" data-review="${idx}" data-index="${i}" aria-label="View photo ${i + 1}">
                            <img src="${escapeAttr(src)}" alt="Review photo" loading="lazy" onerror="this.closest('.review-photo').style.display='none'">
                            ${(i === shown.length - 1 && extra > 0) ? `<span class="review-photo-more">+${extra}</span>` : ''}
                        </button>
                    `).join('')}
                </div>` : '';

            return `
                <div class="review-box" data-idx="${idx}" style="cursor:pointer;">
                    <div class="rating-star">${starHTML}</div>
                    ${comment ? `<p>${escapeHtml(comment)}</p>` : ''}
                    ${photosHTML}
                    <div class="customer">
                        <img src="${escapeAttr(img)}" alt="${escapeAttr(name)}" onerror="this.onerror=null;this.src='${PLACEHOLDER_IMG}'">
                        <div class="customer-info">
                            <h3>${escapeHtml(name)}</h3>
                            <span>Verified Customer</span>
                        </div>
                    </div>
                    ${r.reply ? '<span class="review-replied"><i class="fas fa-reply"></i> Replied by Kylyn Cafe</span>' : ''}
                    <small class="review-more">Click to see full ratings</small>
                    <span class="fas fa-quote-right"></span>
                </div>
            `;
        }).join('');

        buildDots();
        updateReviewSlider();
    } catch (err) {
        console.error('Error loading reviews:', err);
        track.innerHTML = '<p style="text-align:center;width:100%;color:#999;">Failed to load reviews.</p>';
    }
}

function escapeHtml(str) {
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// Para sa laman ng attribute (src, alt) - may escape rin ang quotes
function escapeAttr(str) {
    return String(str).replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}

// ================= REVIEW PHOTO LIGHTBOX =================
let lbList = [];
let lbIndex = 0;
let lbEl = null;

function ensureLightbox() {
    if (lbEl) return lbEl;
    lbEl = document.createElement('div');
    lbEl.className = 'review-lightbox';
    lbEl.innerHTML = `
        <button type="button" class="lb-btn lb-close" aria-label="Close"><i class="fas fa-times"></i></button>
        <button type="button" class="lb-btn lb-prev" aria-label="Previous photo"><i class="fas fa-chevron-left"></i></button>
        <img src="" alt="Review photo">
        <button type="button" class="lb-btn lb-next" aria-label="Next photo"><i class="fas fa-chevron-right"></i></button>
        <span class="lb-count"></span>
    `;
    document.body.appendChild(lbEl);

    lbEl.addEventListener('click', e => { if (e.target === lbEl) closeLightbox(); });
    lbEl.querySelector('.lb-close').addEventListener('click', closeLightbox);
    lbEl.querySelector('.lb-prev').addEventListener('click', () => stepLightbox(-1));
    lbEl.querySelector('.lb-next').addEventListener('click', () => stepLightbox(1));
    document.addEventListener('keydown', e => {
        if (!lbEl.classList.contains('show')) return;
        if (e.key === 'Escape') closeLightbox();
        if (e.key === 'ArrowLeft') stepLightbox(-1);
        if (e.key === 'ArrowRight') stepLightbox(1);
    });
    return lbEl;
}

function showLightboxImage() {
    lbEl.querySelector('img').src = lbList[lbIndex];
    lbEl.querySelector('.lb-count').textContent = lbList.length > 1 ? `${lbIndex + 1} / ${lbList.length}` : '';
    lbEl.classList.toggle('single', lbList.length <= 1);
}
function openLightbox(reviewIdx, imgIdx) {
    lbList = reviewGalleries[reviewIdx] || [];
    if (!lbList.length) return;
    lbIndex = imgIdx || 0;
    ensureLightbox();
    showLightboxImage();
    lbEl.classList.add('show');
}
function stepLightbox(dir) {
    lbIndex = (lbIndex + dir + lbList.length) % lbList.length;
    showLightboxImage();
}
function closeLightbox() {
    if (lbEl) lbEl.classList.remove('show');
}

// ================= REVIEW DETAILS MODAL =================
let rmEl = null;

function rmStars(n) {
    return [1,2,3,4,5].map(i => `<i class="fas fa-star ${i <= n ? 'on' : ''}"></i>`).join('');
}

function ensureReviewModal() {
    if (rmEl) return rmEl;
    rmEl = document.createElement('div');
    rmEl.className = 'review-modal';
    rmEl.innerHTML = `
        <div class="rm-box" role="dialog" aria-modal="true">
            <button type="button" class="rm-close" aria-label="Close"><i class="fas fa-times"></i></button>
            <div class="rm-body"></div>
        </div>`;
    document.body.appendChild(rmEl);
    rmEl.addEventListener('click', e => {
        if (e.target === rmEl || e.target.closest('.rm-close')) { closeReviewModal(); return; }
        const ph = e.target.closest('.review-photo');
        if (ph) openLightbox(Number(ph.dataset.review), Number(ph.dataset.index));
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && rmEl.classList.contains('show') && !(lbEl && lbEl.classList.contains('show'))) closeReviewModal();
    });
    return rmEl;
}

function openReviewModal(idx) {
    const r = reviewData[idx];
    if (!r) return;
    ensureReviewModal();

    const d = r.details || {};
    const rows = [['product', 'Product'], ['employee', 'Staff'], ['rider', 'Rider']].map(([k, label]) => {
        const x = d[k];
        if (!x || (!x.rating && !x.comment)) return '';
        return `
            <div class="rm-row">
                <div class="rm-label">${label}</div>
                <div class="rm-rowbody">
                    <div class="rm-stars">${rmStars(Number(x.rating) || 0)}</div>
                    ${x.comment ? `<p>${escapeHtml(x.comment)}</p>` : ''}
                </div>
            </div>`;
    }).join('');

    const images = reviewGalleries[idx] || [];
    const photos = images.length ? `
        <div class="review-photos">
            ${images.map((src, i) => `
                <button type="button" class="review-photo" data-review="${idx}" data-index="${i}">
                    <img src="${escapeAttr(src)}" alt="Review photo" onerror="this.closest('.review-photo').style.display='none'">
                </button>`).join('')}
        </div>` : '';

    let when = '';
    try {
        when = new Date(String(r.created_at).replace(' ', 'T')).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' });
    } catch (e) {}

    const avatar = r.profile_image || PLACEHOLDER_IMG;
    const reply = r.reply ? `
        <div class="rm-reply">
            <strong><i class="fas fa-reply"></i> Reply from Kylyn Cafe ${escapeHtml(r.reply.role)}</strong>
            <p>${escapeHtml(r.reply.text)}</p>
            ${r.reply.at ? `<small>${escapeHtml(r.reply.at)}</small>` : ''}
        </div>` : '';

    rmEl.querySelector('.rm-body').innerHTML = `
        <div class="rm-head">
            <img src="${escapeAttr(avatar)}" alt="" onerror="this.onerror=null;this.src='${PLACEHOLDER_IMG}'">
            <div>
                <h3>${escapeHtml(r.customer_name || 'Customer')}</h3>
                <small>${escapeHtml(when)}</small>
            </div>
            <div class="rm-stars rm-avg">${rmStars(Number(r.rating) || 0)}</div>
        </div>
        ${rows}
        ${r.overall_comment ? `<div class="rm-overall"><b>Overall:</b> ${escapeHtml(r.overall_comment)}</div>` : ''}
        ${photos}
        ${reply}`;

    rmEl.classList.add('show');
}

function closeReviewModal() {
    if (rmEl) rmEl.classList.remove('show');
}

function getVisibleCount() {
    if (window.innerWidth < 600) return 1;
    if (window.innerWidth < 991) return 2;
    return 3;
}

function getTotalPages() {
    const visible = getVisibleCount();
    return Math.max(1, Math.ceil(totalReviews / visible));
}

function buildDots() {
    const dots = document.getElementById('revDots');
    if (!dots) return;
    dots.innerHTML = '';
    const pages = getTotalPages();
    for (let i = 0; i < pages; i++) {
        const span = document.createElement('span');
        if (i === reviewIndex) span.classList.add('active');
        span.addEventListener('click', () => {
            reviewIndex = i;
            updateReviewSlider();
        });
        dots.appendChild(span);
    }
}

function updateReviewSlider() {
    const track = document.getElementById('reviewTrack');
    if (!track) return;
    
    const boxes = track.querySelectorAll('.review-box');
    if (!boxes.length) return;

    const pages = getTotalPages();
    if (reviewIndex >= pages) reviewIndex = 0;
    if (reviewIndex < 0) reviewIndex = pages - 1;

    // Kunin ang exact width ng unang card
    const boxWidth = boxes[0].offsetWidth;
    
    // Kunin ang gap (naka-set sa CSS na 2rem, which is 20px)
    const gap = 20; 
    
    // Compute kung ilang cards ang nakikita (1, 2, o 3)
    const visible = getVisibleCount();
    
    // Yung exact movement ay (width ng card + gap) * (kung pang-ilan na slide)
    // Hindi na natin imumultiply sa visible kasi nag-aadjust na yung width ng card sa CSS
    const moveBy = (boxWidth + gap) * visible;
    
    track.style.transform = `translateX(-${reviewIndex * moveBy}px)`;

    const dots = document.querySelectorAll('#revDots span');
    dots.forEach((d, i) => d.classList.toggle('active', i === reviewIndex));
}

function moveReview(dir) {
    reviewIndex += dir;
    const pages = getTotalPages();
    if (reviewIndex >= pages) reviewIndex = 0;
    if (reviewIndex < 0) reviewIndex = pages - 1;
    updateReviewSlider();
}

setInterval(() => {
    // Huwag mag-slide habang nakabukas ang details popup
    if (rmEl && rmEl.classList.contains('show')) return;
    if (totalReviews > getVisibleCount()) moveReview(1);
}, 6000);

function attachSwipe() {
    const track = document.getElementById('reviewTrack');
    if (!track) return;

    // Pindot sa larawan -> lightbox. Pindot sa review -> details popup
    track.addEventListener('click', e => {
        const btn = e.target.closest('.review-photo');
        if (btn) { openLightbox(Number(btn.dataset.review), Number(btn.dataset.index)); return; }
        const box = e.target.closest('.review-box');
        if (box) openReviewModal(Number(box.dataset.idx));
    });

    let startX = 0;
    track.addEventListener('touchstart', e => { startX = e.touches[0].clientX; });
    track.addEventListener('touchend', e => {
        const diff = startX - e.changedTouches[0].clientX;
        if (Math.abs(diff) > 50) moveReview(diff > 0 ? 1 : -1);
    });
}

window.addEventListener('load', () => {
    loadProducts();
    loadPromos();
    loadReviews();
    attachSwipe();
});

window.addEventListener('resize', () => {
    buildDots();
    updateReviewSlider();
});