/* sales_export.js
   "Export PDF" button sa Transactions page.
   Report types: Today's Transactions, Daily, Weekly, Monthly, Custom Range.
   Flow: pumili ng report -> PREVIEW agad ng PDF -> Save PDF o Print.
   May Revenue Loss + Net Revenue sa Summary, Loss/Net sa Breakdown, at "Revenue Losses" table.
   Kinakabit sa button na may id="btnExportPdf" (admin_transactions.php). Sinusunod ang napiling period/range ng page. */
(function () {
    'use strict';

    var CDN_JSPDF = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';
    var CDN_AUTOTABLE = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.8.2/jspdf.plugin.autotable.min.js';

    // ---------- helpers ----------
    function loadScript(src) {
        return new Promise(function (res, rej) {
            var s = document.createElement('script');
            s.src = src; s.onload = res;
            s.onerror = function () { rej(new Error('Hindi ma-load ang PDF library. Check ang internet.')); };
            document.head.appendChild(s);
        });
    }
    var libsPromise = null;
    function loadLibs() {
        if (window.jspdf && window.jspdf.jsPDF && window.jspdf.jsPDF.API.autoTable) return Promise.resolve();
        if (!libsPromise) {
            libsPromise = loadScript(CDN_JSPDF).then(function () { return loadScript(CDN_AUTOTABLE); })
                .catch(function (e) { libsPromise = null; throw e; });
        }
        return libsPromise;
    }

    // Default font ng jsPDF ay walang ₱, kaya "PHP" ang gamit
    function money(n) {
        return 'PHP ' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function pad(n) { return n < 10 ? '0' + n : '' + n; }
    function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }

    // ---------- STYLES ----------
    var css = '\
    .se-fallback-btn{background:#161515;color:#fff;border:none;padding:10px 20px;border-radius:30px;cursor:pointer;font-weight:700;font-family:inherit;font-size:13px;display:inline-flex;align-items:center;gap:6px}\
    .se-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:3500;align-items:center;justify-content:center;padding:16px;backdrop-filter:blur(3px)}\
    .se-overlay.active{display:flex}\
    .se-box{background:#fff;border-radius:16px;width:430px;max-width:100%;max-height:92vh;overflow-y:auto;padding:24px;box-sizing:border-box;box-shadow:0 20px 50px rgba(0,0,0,.2)}\
    .se-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px}\
    .se-head h2{margin:0;font-size:19px;color:#161515}\
    .se-close{background:#f5f5f5;border:none;width:32px;height:32px;border-radius:50%;cursor:pointer;font-size:18px;color:#666;flex-shrink:0}\
    .se-close:hover{background:#e74c3c;color:#fff}\
    .se-sub{font-size:12px;color:#999;margin:0 0 16px}\
    .se-group{margin-bottom:14px}\
    .se-group label{display:block;font-size:13px;font-weight:600;color:#666;margin-bottom:6px}\
    .se-group select,.se-group input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #ddd;border-radius:8px;font-family:inherit;font-size:14px;outline:none}\
    .se-group select:focus,.se-group input:focus{border-color:#CEB180;box-shadow:0 0 0 3px rgba(206,177,128,.15)}\
    .se-row{display:flex;gap:10px}.se-row>div{flex:1;min-width:0}\
    .se-note{font-size:11px;color:#999;margin-top:5px;display:block}\
    .se-err{display:none;background:#fdecea;color:#c0392b;border-radius:8px;padding:10px 12px;font-size:13px;margin-bottom:12px}\
    .se-btn{padding:12px 18px;border-radius:10px;border:none;cursor:pointer;font-weight:700;font-size:14px;font-family:inherit;display:inline-flex;align-items:center;justify-content:center;gap:6px;transition:.2s;white-space:nowrap}\
    .se-btn:disabled{opacity:.5;cursor:wait}\
    .se-preview-btn{width:100%;margin-top:6px;background:#CEB180;color:#fff}.se-preview-btn:hover:not(:disabled){background:#b89d6f}\
    .se-save{background:#CEB180;color:#fff}.se-save:hover:not(:disabled){background:#b89d6f}\
    .se-print{background:#161515;color:#fff}.se-print:hover:not(:disabled){background:#333}\
    .se-ghost{background:#eee;color:#333}.se-ghost:hover:not(:disabled){background:#ddd}\
    /* PREVIEW */\
    .pv-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:3600;align-items:center;justify-content:center;padding:16px;backdrop-filter:blur(3px)}\
    .pv-overlay.active{display:flex}\
    .pv-box{background:#fff;border-radius:16px;width:900px;max-width:100%;height:94vh;height:94dvh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.35)}\
    .pv-head{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:14px 18px;border-bottom:1px solid #eee}\
    .pv-head h3{margin:0;font-size:16px;color:#161515}\
    .pv-head small{display:block;color:#999;font-weight:500;font-size:12px;margin-top:2px}\
    .pv-body{flex:1;background:#525659;position:relative;min-height:0}\
    .pv-body iframe{width:100%;height:100%;border:0;display:block;background:#525659}\
    .pv-fallback{display:none;position:absolute;inset:0;align-items:center;justify-content:center;text-align:center;color:#fff;padding:24px;font-size:14px;line-height:1.6}\
    .pv-foot{display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap;padding:12px 18px;border-top:1px solid #eee;background:#fff}\
    @media(max-width:768px){\
      .se-group select,.se-group input{font-size:16px}\
      .se-overlay{align-items:flex-end;padding:0}.se-box{border-radius:18px 18px 0 0;width:100%}\
      .pv-overlay{padding:0}.pv-box{border-radius:0;height:100vh;height:100dvh}\
      .pv-foot{padding:10px 12px;padding-bottom:calc(10px + env(safe-area-inset-bottom))}\
      .pv-foot .se-btn{flex:1 1 45%;padding:11px 8px;font-size:13px}\
    }';
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);

    // ---------- SETUP MODAL ----------
    var now = new Date();
    var months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var monthOpts = months.map(function (m, i) { return '<option value="' + (i + 1) + '"' + (i === now.getMonth() ? ' selected' : '') + '>' + m + '</option>'; }).join('');
    var yearOpts = '';
    for (var y = now.getFullYear(); y >= now.getFullYear() - 5; y--) yearOpts += '<option value="' + y + '">' + y + '</option>';

    var overlay = document.createElement('div');
    overlay.className = 'se-overlay';
    overlay.innerHTML = '\
    <div class="se-box" role="dialog" aria-modal="true">\
      <div class="se-head"><h2>Export Sales Report</h2><button type="button" class="se-close" id="seClose" aria-label="Close">&times;</button></div>\
      <p class="se-sub">Select a report. You will be able to preview the PDF before saving or printing it.</p>\
      <div class="se-err" id="seErr"></div>\
      <div class="se-group"><label for="seType">Report</label>\
        <select id="seType">\
          <option value="today">Today\'s Transactions</option>\
          <option value="daily">Daily Sales Report</option>\
          <option value="weekly">Weekly Sales Report</option>\
          <option value="monthly">Monthly Sales Report</option>\
          <option value="range">Custom Range (exp. promo period)</option>\
        </select></div>\
      <div class="se-group" id="seDateWrap" style="display:none"><label for="seDate" id="seDateLbl">Date</label>\
        <input type="date" id="seDate"><span class="se-note" id="seDateNote"></span></div>\
      <div class="se-group" id="seMonthWrap" style="display:none"><label>Month</label>\
        <div class="se-row"><div><select id="seMonth">' + monthOpts + '</select></div><div><select id="seYear">' + yearOpts + '</select></div></div></div>\
      <div class="se-group" id="seRangeWrap" style="display:none"><label>Date Range</label>\
        <div class="se-row"><div><input type="date" id="seFrom" aria-label="From"></div><div><input type="date" id="seTo" aria-label="To"></div></div>\
        <span class="se-note">You can use just "From" or just "To." This is great for promo or event periods.</span></div>\
      <button type="button" class="se-btn se-preview-btn" id="sePreview"><i class="bx bx-show"></i> Preview PDF</button>\
    </div>';
    document.body.appendChild(overlay);

    // ---------- PREVIEW MODAL ----------
    var pv = document.createElement('div');
    pv.className = 'pv-overlay';
    pv.innerHTML = '\
    <div class="pv-box" role="dialog" aria-modal="true">\
      <div class="pv-head">\
        <div><h3 id="pvTitle">Preview</h3><small id="pvSub"></small></div>\
        <button type="button" class="se-close" id="pvClose" aria-label="Close">&times;</button>\
      </div>\
      <div class="pv-body">\
        <iframe id="pvFrame" title="PDF Preview"></iframe>\
        <div class="pv-fallback" id="pvFallback"><div><i class="bx bx-file" style="font-size:48px;display:block;margin-bottom:8px"></i>Hindi masi-show ng browser na ito ang PDF preview dito.<br>I-tap ang <strong>Open in New Tab</strong> para makita, o diretso nang <strong>Save PDF</strong>.</div></div>\
      </div>\
      <div class="pv-foot">\
        <button type="button" class="se-btn se-ghost" id="pvBack"><i class="bx bx-left-arrow-alt"></i> Back</button>\
        <button type="button" class="se-btn se-ghost" id="pvOpen"><i class="bx bx-link-external"></i> Open in New Tab</button>\
        <button type="button" class="se-btn se-print" id="pvPrint"><i class="bx bx-printer"></i> Print</button>\
        <button type="button" class="se-btn se-save" id="pvSave"><i class="bx bx-download"></i> Save PDF</button>\
      </div>\
    </div>';
    document.body.appendChild(pv);

    var $ = function (id) { return document.getElementById(id); };
    $('seDate').value = ymd(now);
    $('seDate').max = ymd(now);
    $('seFrom').max = ymd(now);
    $('seTo').max = ymd(now);
    $('seYear').value = now.getFullYear();

    function syncFields() {
        var t = $('seType').value;
        $('seDateWrap').style.display = (t === 'daily' || t === 'weekly') ? '' : 'none';
        $('seMonthWrap').style.display = t === 'monthly' ? '' : 'none';
        $('seRangeWrap').style.display = t === 'range' ? '' : 'none';
        $('seDateLbl').textContent = t === 'weekly' ? 'Any date in the week' : 'Date';
        $('seDateNote').textContent = t === 'weekly' ? 'Kukunin ang buong linggo (Monday - Sunday) ng napiling date.' : '';
    }
    $('seType').addEventListener('change', function () { showErr(''); syncFields(); });
    $('seFrom').addEventListener('change', function () { $('seTo').min = this.value || ''; });
    $('seTo').addEventListener('change', function () { $('seFrom').max = this.value || ymd(now); });
    syncFields();

    function showErr(msg) { var e = $('seErr'); e.textContent = msg; e.style.display = msg ? 'block' : 'none'; }
    function openSetup() { showErr(''); overlay.classList.add('active'); }
    function closeSetup() { overlay.classList.remove('active'); }
    $('seClose').addEventListener('click', closeSetup);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) closeSetup(); });

    // Sundin ang napiling Period / From-To sa Transactions page
    function prefillFromPage() {
        var ps = document.getElementById('periodSelect');
        if (!ps) return;
        var p = ps.value, tp = $('seType');
        if (p === 'today') {
            tp.value = 'today';
        } else if (p === 'week') {
            tp.value = 'weekly'; $('seDate').value = ymd(now);
        } else if (p === 'month') {
            tp.value = 'monthly'; $('seMonth').value = now.getMonth() + 1; $('seYear').value = now.getFullYear();
        } else if (p === 'range') {
            var df = document.getElementById('dateFrom'), dt = document.getElementById('dateTo');
            tp.value = 'range';
            $('seFrom').value = df ? df.value : '';
            $('seTo').value = dt ? dt.value : '';
        } else { // all time
            tp.value = 'range'; $('seFrom').value = ''; $('seTo').value = ymd(now);
        }
        $('seTo').min = $('seFrom').value || '';
        syncFields();
    }
    function openFromButton() { prefillFromPage(); openSetup(); }

    // Button: gamitin yung nasa page (#btnExportPdf), kung wala gumawa ng sarili
    var btn = document.getElementById('btnExportPdf');
    if (!btn) {
        btn = document.createElement('button');
        btn.type = 'button'; btn.className = 'se-fallback-btn';
        btn.innerHTML = "<i class='bx bx-file'></i> Export PDF";
        var topbar = document.querySelector('.topbar');
        if (topbar) topbar.appendChild(btn); else document.body.appendChild(btn);
    }
    btn.addEventListener('click', openFromButton);
    window.openSalesExport = openFromButton;

    // ---------- build request ----------
    function buildQuery() {
        var t = $('seType').value;
        var q = new URLSearchParams({ type: t });
        if (t === 'daily' || t === 'weekly') {
            if (!$('seDate').value) throw new Error('Pumili ng date.');
            q.set('date', $('seDate').value);
        } else if (t === 'monthly') {
            q.set('month', $('seYear').value + '-' + pad(+$('seMonth').value));
        } else if (t === 'range') {
            var f = $('seFrom').value, to = $('seTo').value;
            if (!f && !to) throw new Error('Pumili ng From o To na date.');
            if (f) q.set('date_from', f);
            if (to) q.set('date_to', to);
        }
        return q.toString();
    }

    // ---------- PDF ----------
    function buildPdf(d) {
        var jsPDF = window.jspdf.jsPDF;
        var doc = new jsPDF({ unit: 'pt', format: 'a4' });
        var W = doc.internal.pageSize.getWidth();
        var H = doc.internal.pageSize.getHeight();
        var M = 40;
        var GOLD = [206, 177, 128], DARK = [22, 21, 21], RED = [231, 76, 60];

        // Header
        doc.setFillColor(DARK[0], DARK[1], DARK[2]);
        doc.rect(0, 0, W, 78, 'F');
        doc.setTextColor(255, 250, 160);
        doc.setFont('helvetica', 'bold'); doc.setFontSize(20);
        doc.text('Kylyn Cafe', M, 36);
        doc.setTextColor(GOLD[0], GOLD[1], GOLD[2]);
        doc.setFontSize(11); doc.setFont('helvetica', 'normal');
        doc.text('Sales Report', M, 54);
        doc.setTextColor(255, 255, 255);
        doc.setFontSize(9);
        doc.text('Generated: ' + d.generated_at, W - M, 36, { align: 'right' });
        doc.text('By: ' + d.generated_by, W - M, 50, { align: 'right' });

        // Title
        doc.setTextColor(DARK[0], DARK[1], DARK[2]);
        doc.setFont('helvetica', 'bold'); doc.setFontSize(16);
        doc.text(d.title, M, 108);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(11); doc.setTextColor(110);
        doc.text('Period: ' + d.period_text, M, 126);

        var s = d.summary;
        var y = 142;

        function sectionTitle(text) {
            if (y > H - 110) { doc.addPage(); y = 50; }
            doc.setFont('helvetica', 'bold'); doc.setFontSize(12); doc.setTextColor(DARK[0], DARK[1], DARK[2]);
            doc.text(text, M, y);
            y += 6;
        }
        function table(opts) {
            doc.autoTable(Object.assign({
                startY: y,
                margin: { left: M, right: M },
                theme: 'striped',
                styles: { font: 'helvetica', fontSize: 9, cellPadding: 5, textColor: 50 },
                headStyles: { fillColor: GOLD, textColor: 255, fontStyle: 'bold' },
                alternateRowStyles: { fillColor: [252, 250, 245] }
            }, opts));
            y = doc.lastAutoTable.finalY + 22;
        }

        // ---- Summary (laging may Revenue Loss + Net Revenue) ----
        sectionTitle('Summary');
        var summaryBody = [
            ['Total Sales (Delivered / Completed)', money(s.sales)],
            ['Revenue Loss', (s.loss > 0 ? '- ' : '') + money(s.loss)],
            ['Net Revenue', money(s.net)],
            ['Total Orders', String(s.orders)],
            ['Average Order Value', money(s.average)],
            ['Cancelled Orders', String(s.cancelled)]
        ];
        if (s.best && d.breakdown.length > 1) summaryBody.push(['Best ' + (d.mode === 'month' ? 'Month' : 'Day'), s.best + '  (' + money(s.best_sales) + ')']);
        table({
            body: summaryBody, theme: 'plain',
            columnStyles: { 0: { fontStyle: 'bold', cellWidth: 230 }, 1: { halign: 'right' } },
            styles: { fontSize: 10, cellPadding: 5, textColor: 40, lineColor: [235, 228, 212], lineWidth: { bottom: 0.5 } },
            didParseCell: function (h) {
                if (h.section !== 'body') return;
                var label = h.row.raw && h.row.raw[0];
                if (label === 'Revenue Loss' && s.loss > 0) h.cell.styles.textColor = RED;
                if (label === 'Net Revenue') { h.cell.styles.fontStyle = 'bold'; h.cell.styles.fillColor = [252, 250, 245]; }
            }
        });

        // ---- Breakdown ----
        if (d.breakdown.length) {
            var lbl = { hour: 'Sales by Hour', day: 'Daily Sales Breakdown', month: 'Monthly Sales Breakdown' }[d.mode];
            var first = { hour: 'Time', day: 'Date', month: 'Month' }[d.mode];
            var showLoss = d.mode !== 'hour';   // walang oras ang loss (date lang), kaya sa day/month lang
            sectionTitle(lbl);
            var head, body, foot, cols;
            if (showLoss) {
                head = [[first, 'Orders', 'Sales', 'Revenue Loss', 'Net']];
                body = d.breakdown.map(function (b) {
                    var l = b.loss || 0;
                    return [b.label, b.orders, money(b.sales), l > 0 ? '- ' + money(l) : '-', money(b.sales - l)];
                });
                foot = [['TOTAL', s.orders, money(s.sales), s.loss > 0 ? '- ' + money(s.loss) : '-', money(s.net)]];
                cols = { 1: { halign: 'right' }, 2: { halign: 'right' }, 3: { halign: 'right' }, 4: { halign: 'right' } };
            } else {
                head = [[first, 'Orders', 'Sales']];
                body = d.breakdown.map(function (b) { return [b.label, b.orders, money(b.sales)]; });
                foot = [['TOTAL', s.orders, money(s.sales)]];
                cols = { 1: { halign: 'right' }, 2: { halign: 'right' } };
            }
            table({
                head: head, body: body, foot: foot,
                showFoot: 'lastPage',
                footStyles: { fillColor: DARK, textColor: [255, 250, 160], fontStyle: 'bold' },
                columnStyles: cols,
                headStyles: { fillColor: GOLD, textColor: 255, halign: 'left' },
                didParseCell: function (h) {
                    if (h.section === 'head' && h.column.index > 0) h.cell.styles.halign = 'right';
                    if (h.section === 'foot' && h.column.index > 0) h.cell.styles.halign = 'right';
                    if (showLoss && h.section === 'body' && h.column.index === 3 && h.cell.raw !== '-') h.cell.styles.textColor = RED;
                }
            });
        }

        // ---- Payments ----
        if (d.payments.length) {
            sectionTitle('Sales by Payment Method');
            table({
                head: [['Method', 'Orders', 'Sales']],
                body: d.payments.map(function (p) { return [p.method, p.orders, money(p.sales)]; }),
                columnStyles: { 1: { halign: 'right' }, 2: { halign: 'right' } },
                didParseCell: function (h) { if (h.section === 'head' && h.column.index > 0) h.cell.styles.halign = 'right'; }
            });
        }

        // ---- Top products ----
        if (d.products.length) {
            sectionTitle('Top Selling Products');
            table({
                head: [['#', 'Product', 'Qty Sold']],
                body: d.products.map(function (p, i) { return [i + 1, p.name, p.qty]; }),
                columnStyles: { 0: { cellWidth: 30 }, 2: { halign: 'right', cellWidth: 80 } },
                styles: { font: 'helvetica', fontSize: 9, cellPadding: 5, textColor: 50, overflow: 'linebreak' },
                didParseCell: function (h) { if (h.section === 'head' && h.column.index === 2) h.cell.styles.halign = 'right'; }
            });
        }

        // ---- Revenue losses ----
        sectionTitle('Revenue Losses (' + d.losses.length + ')');
        if (!d.losses.length) {
            doc.setFont('helvetica', 'normal'); doc.setFontSize(10); doc.setTextColor(140);
            doc.text('Walang revenue loss sa napiling panahon.', M, y + 14);
            y += 36;
        } else {
            table({
                head: [['Date', 'Order ID', 'Rider', 'Reason', 'Notes', 'Amount']],
                body: d.losses.map(function (l) { return [l.date, l.code, l.rider, l.reason, l.notes || '-', money(l.amount)]; }),
                foot: [['', '', '', '', 'TOTAL LOSS', money(s.loss)]],
                showFoot: 'lastPage',
                styles: { font: 'helvetica', fontSize: 8, cellPadding: 4, textColor: 50, overflow: 'linebreak' },
                headStyles: { fillColor: RED, textColor: 255, fontStyle: 'bold' },
                footStyles: { fillColor: DARK, textColor: [255, 250, 160], fontStyle: 'bold' },
                alternateRowStyles: { fillColor: [253, 245, 245] },
                columnStyles: {
                    0: { cellWidth: 56 }, 1: { cellWidth: 104 }, 2: { cellWidth: 50 },
                    3: { cellWidth: 62 }, 4: { cellWidth: 'auto' }, 5: { halign: 'right', cellWidth: 62 }
                },
                didParseCell: function (h) {
                    if ((h.section === 'head' || h.section === 'foot') && h.column.index === 5) h.cell.styles.halign = 'right';
                    if (h.section === 'body' && h.column.index === 5) h.cell.styles.textColor = RED;
                }
            });
        }

        // ---- Transactions ----
        doc.addPage(); y = 50;
        sectionTitle('Transactions (' + d.transactions.length + ')');
        if (!d.transactions.length) {
            doc.setFont('helvetica', 'normal'); doc.setFontSize(10); doc.setTextColor(140);
            doc.text('Walang transactions sa napiling panahon.', M, y + 14);
        } else {
            table({
                head: [['Order ID', 'Date', 'Customer', 'Items', 'Payment', 'Status', 'Total']],
                body: d.transactions.map(function (t) { return [t.code, t.date, t.customer, t.items, t.payment, t.status, money(t.total)]; }),
                foot: [['', '', '', '', '', 'TOTAL', money(s.sales)]],
                showFoot: 'lastPage',
                styles: { font: 'helvetica', fontSize: 7.5, cellPadding: 3.5, textColor: 50, overflow: 'linebreak' },
                footStyles: { fillColor: DARK, textColor: [255, 250, 160], fontStyle: 'bold' },
                // Mas malapad ang Order ID para hindi na naka-wrap (hal. KYL-REDEEM-6AFC02D7173B)
                columnStyles: {
                    0: { cellWidth: 104 }, 1: { cellWidth: 58 }, 2: { cellWidth: 46 },
                    3: { cellWidth: 'auto' }, 4: { cellWidth: 40 }, 5: { cellWidth: 46 },
                    6: { halign: 'right', cellWidth: 58 }
                },
                didParseCell: function (h) {
                    if ((h.section === 'head' || h.section === 'foot') && h.column.index === 6) h.cell.styles.halign = 'right';
                }
            });
            if (d.truncated) {
                doc.setFontSize(8); doc.setTextColor(140);
                doc.text('Note: Unang 5,000 transactions lang ang nakalista. Kasama pa rin sa totals ang lahat.', M, y - 10);
            }
        }

        // Footer / page numbers
        var pages = doc.getNumberOfPages();
        for (var i = 1; i <= pages; i++) {
            doc.setPage(i);
            doc.setDrawColor(230); doc.line(M, H - 34, W - M, H - 34);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(8); doc.setTextColor(150);
            doc.text('Kylyn Cafe - ' + d.title + ' (' + d.period_text + ')', M, H - 20);
            doc.text('Page ' + i + ' of ' + pages, W - M, H - 20, { align: 'right' });
        }
        return doc;
    }

    function fileName(d) {
        var base = { today: 'todays-transactions', daily: 'daily-sales', weekly: 'weekly-sales', monthly: 'monthly-sales', range: 'sales-report' }[d.type] || 'sales-report';
        return 'kylyn-' + base + '-' + (d.from === d.to ? d.from : d.from + '_to_' + d.to) + '.pdf';
    }

    // ---------- PREVIEW ----------
    var current = { doc: null, data: null, url: null };

    function clearCurrent() {
        if (current.url) URL.revokeObjectURL(current.url);
        current = { doc: null, data: null, url: null };
        $('pvFrame').src = 'about:blank';
    }

    function showPreview(doc, d) {
        clearCurrent();
        current.doc = doc;
        current.data = d;
        current.url = URL.createObjectURL(doc.output('blob'));

        $('pvTitle').textContent = d.title;
        var sub = d.period_text + '  •  ' + d.summary.orders + ' orders  •  ' + money(d.summary.sales);
        if (d.summary.loss > 0) sub += '  •  Loss ' + money(d.summary.loss) + '  •  Net ' + money(d.summary.net);
        sub += '  •  ' + doc.getNumberOfPages() + ' page(s)';
        $('pvSub').textContent = sub;

        var canEmbed = navigator.pdfViewerEnabled !== false;
        $('pvFrame').style.display = canEmbed ? '' : 'none';
        $('pvFallback').style.display = canEmbed ? 'none' : 'flex';
        if (canEmbed) $('pvFrame').src = current.url + '#toolbar=1&navpanes=0';

        closeSetup();
        pv.classList.add('active');
    }

    function closePreview() { pv.classList.remove('active'); clearCurrent(); }
    function backToSetup() { pv.classList.remove('active'); clearCurrent(); openSetup(); }

    $('pvClose').addEventListener('click', closePreview);
    $('pvBack').addEventListener('click', backToSetup);
    pv.addEventListener('click', function (e) { if (e.target === pv) closePreview(); });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (pv.classList.contains('active')) closePreview(); else closeSetup();
    });

    $('pvOpen').addEventListener('click', function () {
        if (current.url) window.open(current.url, '_blank');
    });
    $('pvSave').addEventListener('click', function () {
        if (current.doc) current.doc.save(fileName(current.data));
    });
    $('pvPrint').addEventListener('click', function () {
        if (!current.doc) return;
        var url = URL.createObjectURL(current.doc.output('blob'));
        var f = document.createElement('iframe');
        f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
        f.src = url;
        f.onload = function () {
            try { f.contentWindow.focus(); f.contentWindow.print(); }
            catch (e) { window.open(url, '_blank'); }
        };
        document.body.appendChild(f);
        setTimeout(function () { URL.revokeObjectURL(url); f.remove(); }, 120000);
    });

    // ---------- generate preview ----------
    var busy = false;
    $('sePreview').addEventListener('click', function () {
        if (busy) return;
        var query;
        try { query = buildQuery(); } catch (e) { showErr(e.message); return; }
        showErr('');
        busy = true;
        var b = $('sePreview'), html = b.innerHTML;
        b.disabled = true;
        b.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Preparing...";

        Promise.all([
            fetch('export_sales_report.php?' + query, { credentials: 'same-origin' }).then(function (r) { return r.json(); }),
            loadLibs()
        ]).then(function (res) {
            var d = res[0];
            if (!d.ok) throw new Error(d.error || 'May error sa report.');
            showPreview(buildPdf(d), d);
        }).catch(function (e) {
            showErr(e.message || 'May error. Subukan ulit.');
        }).then(function () {
            busy = false;
            b.disabled = false;
            b.innerHTML = html;
        });
    });
})();