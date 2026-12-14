/* ==========================================================================
 * sayyar_print.js — محرك الطباعة الحرارية لشاي سيّار (الإصدار 2)
 * --------------------------------------------------------------------------
 * • يرسم الإيصال كصورة (Canvas) بخط عربي صحيح واتجاه من اليمين لليسار،
 *   ثم يحوّله لأوامر ESC/POS نقطية (GS v 0) — فيُطبع العربي والشعار بشكل سليم
 *   على أي طابعة حرارية مهما كان دعمها للغة العربية.
 * • يرسل الطباعة إلى:
 *     - برنامج الطباعة المحلي (كمبيوتر الكاشير) ← طابعات الكابل والواي فاي
 *     - تطبيق RawBT (أجهزة أندرويد)
 * ========================================================================== */
(function (global) {
    'use strict';

    const STORAGE_KEY = 'sayyar_printer_settings';
    const DEFAULT_AGENT_URL = 'http://127.0.0.1:40213';
    const DEFAULT_TOKEN = 'sayyar-print-bridge-2026-change-me';
    const FONT_FAMILY = "'Tajawal', 'Segoe UI', Tahoma, Arial, sans-serif";
    const RIAL_SRC = 'Ro/RO.svg'; // رمز الريال العُماني الرسمي

    // ---------------------------------------------------------------- الإعدادات
    function getSettings() {
        let s = null;
        try { s = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null'); } catch (e) { s = null; }
        s = s || {};
        return {
            method: s.method || 'browser',           // local_bridge | rawbt | browser
            role: s.role || 'cashier',
            agent_url: s.agent_url || DEFAULT_AGENT_URL,
            token: s.token || DEFAULT_TOKEN,
            widths: Object.assign({ cashier: 80, kitchen: 80, waiter: 80 }, s.widths || {}),
            rawbt_width: s.rawbt_width || 80,
            rawbt_tickets: s.rawbt_tickets !== false, // طباعة بونات المطبخ/النادل على نفس طابعة RawBT
            print_logo: s.print_logo !== false,
            print_qr: s.print_qr !== false,
            fallback_browser: s.fallback_browser !== false
        };
    }

    function saveSettings(partial) {
        const merged = Object.assign(getSettings(), partial || {});
        try { localStorage.setItem(STORAGE_KEY, JSON.stringify(merged)); return true; } catch (e) { return false; }
    }

    // ---------------------------------------------------------------- برنامج الطباعة المحلي
    async function agentCall(action, data, opts) {
        const st = getSettings();
        const timeoutMs = (opts && opts.timeout) || 20000;
        const ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = ctrl ? setTimeout(() => ctrl.abort(), timeoutMs) : null;
        try {
            const res = await fetch(st.agent_url.replace(/\/+$/, '') + '/?action=' + encodeURIComponent(action), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(Object.assign({ token: st.token, action: action }, data || {})),
                signal: ctrl ? ctrl.signal : undefined
            });
            let json = null;
            try { json = await res.json(); } catch (e) { json = null; }
            if (!json) throw new Error('رد غير مفهوم من برنامج الطباعة');
            if (json.status !== 'success') {
                const err = new Error(json.message || 'فشلت العملية');
                err.code = json.code || ''; throw err;
            }
            return json;
        } catch (e) {
            if (e && (e.name === 'AbortError' || e instanceof TypeError)) {
                const err = new Error('تعذر الوصول لبرنامج الطباعة على هذا الجهاز — تأكد أنه يعمل (start_print_agent.bat)، وإذا سألك المتصفح عن "الوصول للأجهزة على الشبكة المحلية" اختر سماح.');
                err.code = 'agent_offline'; throw err;
            }
            throw e;
        } finally { if (timer) clearTimeout(timer); }
    }

    // ---------------------------------------------------------------- أدوات
    function decodeEntities(str) {
        if (str === null || str === undefined) return '';
        str = String(str);
        if (str.indexOf('&') === -1) return str;
        const t = document.createElement('textarea'); t.innerHTML = str; return t.value;
    }

    function loadImage(src) {
        return new Promise(resolve => {
            if (!src) return resolve(null);
            const img = new Image();
            img.onload = () => resolve(img);
            img.onerror = () => resolve(null);
            img.src = src;
            setTimeout(() => resolve(img.complete && img.naturalWidth ? img : null), 4000);
        });
    }

    function makeQrCanvas(text, size) {
        try {
            if (typeof QRCode === 'undefined') return null;
            const holder = document.createElement('div');
            holder.style.cssText = 'position:fixed;left:-9999px;top:-9999px;';
            document.body.appendChild(holder);
            new QRCode(holder, { text: String(text), width: size, height: size, correctLevel: QRCode.CorrectLevel.M });
            const c = holder.querySelector('canvas');
            document.body.removeChild(holder);
            return c || null;
        } catch (e) { return null; }
    }

    async function ensureFonts() {
        try {
            if (document.fonts && document.fonts.load) {
                await Promise.race([
                    Promise.all([document.fonts.load("700 24px 'Tajawal'"), document.fonts.load("800 24px 'Tajawal'"), document.fonts.load("500 24px 'Tajawal'")]),
                    new Promise(r => setTimeout(r, 2500))
                ]);
            }
        } catch (e) { /* يكمل بالخط البديل */ }
    }

    function wrapText(ctx, text, maxW) {
        const out = [];
        String(text).split('\n').forEach(par => {
            const words = par.split(/\s+/).filter(Boolean);
            if (!words.length) { out.push(''); return; }
            let line = '';
            words.forEach(w => {
                const test = line ? line + ' ' + w : w;
                if (ctx.measureText(test).width <= maxW || !line) {
                    // كلمة واحدة أطول من السطر: نقصّها حرفياً
                    if (!line && ctx.measureText(test).width > maxW) {
                        let part = '';
                        for (const ch of Array.from(w)) {
                            if (ctx.measureText(part + ch).width > maxW && part) { out.push(part); part = ch; } else part += ch;
                        }
                        line = part;
                    } else line = test;
                } else { out.push(line); line = w; }
            });
            if (line) out.push(line);
        });
        return out;
    }

    // ---------------------------------------------------------------- رسم الإيصال
    /**
     * blocks: مصفوفة عناصر:
     *  {t:'text', text, size, weight, align:'center'|'right'|'left', invert, dir}
     *  {t:'kv', k, v, size, weight, money}     ← عنوان يمين وقيمة يسار (money: يُرسم رمز الريال العُماني)
     *  {t:'item', name, qty, total, sub, money} ← سطر صنف
     *  {t:'line', dashed, thick}
     *  {t:'space', h}
     *  {t:'image', img|src, w}
     *  {t:'qrs', items:[{text,label}], size}
     */
    async function renderToCanvas(blocks, widthMm) {
        await ensureFonts();
        const W = (Number(widthMm) === 58) ? 384 : 576;
        const PAD = (W === 384) ? 6 : 10;
        const inner = W - PAD * 2;
        const scale = W / 576;

        // تحميل الصور مسبقاً
        for (const b of blocks) {
            if (b.t === 'image' && !b.img && b.src) b.img = await loadImage(b.src);
        }
        const rialImg = blocks.some(b => b && b.money) ? await loadImage(RIAL_SRC) : null;

        const canvas = document.createElement('canvas');
        canvas.width = W; canvas.height = 6000;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, canvas.height);
        ctx.fillStyle = '#000'; ctx.strokeStyle = '#000';
        ctx.textBaseline = 'top';
        try { ctx.direction = 'rtl'; } catch (e) {}

        let y = 4;
        const font = (size, weight) => `${weight || 700} ${Math.round(size * scale)}px ${FONT_FAMILY}`;

        // 💰 المبالغ: الرقم ثم رمز الريال العُماني على يساره (مثل موضع العملة في النص العربي)
        const rialH = (size) => Math.round(size * scale * 0.9);
        const rialW = (size) => rialImg ? Math.round(rialH(size) * (rialImg.naturalWidth / rialImg.naturalHeight || 2)) : 0;
        const RIAL_GAP = 5;
        const moneyWidth = (txt, size) => ctx.measureText(txt).width + (rialImg ? RIAL_GAP + rialW(size) : 0);
        const drawMoney = (txt, xLeft, yTop, size) => {
            let x = xLeft;
            if (rialImg) {
                const h = rialH(size), w = rialW(size);
                ctx.drawImage(rialImg, x, Math.round(yTop + 2 + (size * scale * 1.05 - h) / 2), w, h);
                x += w + RIAL_GAP;
            }
            const prevDir = ctx.direction, prevAlign = ctx.textAlign;
            try { ctx.direction = 'ltr'; } catch (e) {}
            ctx.textAlign = 'left';
            ctx.fillText(txt, x, yTop + 2);
            try { ctx.direction = prevDir; } catch (e) {}
            ctx.textAlign = prevAlign;
        };
        const growIfNeeded = (need) => {
            if (y + need < canvas.height - 10) return;
            const old = ctx.getImageData(0, 0, W, y);
            const keep = { font: ctx.font, align: ctx.textAlign, dir: ctx.direction };
            canvas.height = canvas.height + Math.max(3000, need + 500);
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, canvas.height);
            ctx.putImageData(old, 0, 0);
            ctx.fillStyle = '#000'; ctx.textBaseline = 'top';
            ctx.font = keep.font; ctx.textAlign = keep.align;
            try { ctx.direction = keep.dir || 'rtl'; } catch (e) {}
        };

        for (const b of blocks) {
            if (!b) continue;
            if (b.t === 'space') { y += Math.round((b.h || 10) * scale); continue; }

            if (b.t === 'line') {
                growIfNeeded(20);
                const th = b.thick ? 3 : 2;
                y += 5;
                if (b.dashed) { for (let x = PAD; x < W - PAD; x += 12) ctx.fillRect(x, y, 7, th); }
                else ctx.fillRect(PAD, y, inner, th);
                y += th + 7;
                continue;
            }

            if (b.t === 'text') {
                const size = b.size || 24;
                ctx.font = font(size, b.weight);
                const lh = Math.round(size * scale * 1.35);
                const lines = wrapText(ctx, decodeEntities(b.text), inner - (b.invert ? 16 : 0));
                growIfNeeded(lines.length * lh + 20);
                try { ctx.direction = b.dir === 'ltr' ? 'ltr' : 'rtl'; } catch (e) {}
                lines.forEach(line => {
                    const align = b.align || 'right';
                    if (b.invert) {
                        const tw = Math.min(inner, ctx.measureText(line).width + 20);
                        const bx = align === 'center' ? (W - tw) / 2 : (align === 'left' ? PAD : W - PAD - tw);
                        ctx.fillRect(bx, y - 2, tw, lh + 2);
                        ctx.fillStyle = '#fff';
                        ctx.textAlign = 'center';
                        ctx.fillText(line, bx + tw / 2, y + 2);
                        ctx.fillStyle = '#000';
                    } else {
                        ctx.textAlign = align;
                        const x = align === 'center' ? W / 2 : (align === 'left' ? PAD : W - PAD);
                        ctx.fillText(line, x, y + 2);
                    }
                    y += lh;
                });
                try { ctx.direction = 'rtl'; } catch (e) {}
                y += 2;
                continue;
            }

            if (b.t === 'kv') {
                const size = b.size || 22;
                ctx.font = font(size, b.weight);
                const lh = Math.round(size * scale * 1.35);
                const v = decodeEntities(b.v);
                const vW = b.money ? moneyWidth(v, size) : ctx.measureText(v).width;
                const kLines = wrapText(ctx, decodeEntities(b.k), Math.max(80, inner - vW - 14));
                growIfNeeded(kLines.length * lh + 10);
                ctx.textAlign = 'right';
                kLines.forEach((line, i) => {
                    ctx.fillText(line, W - PAD, y + 2);
                    if (i === 0) {
                        if (b.money) drawMoney(v, PAD, y, size);
                        else { ctx.textAlign = 'left'; ctx.fillText(v, PAD, y + 2); }
                        ctx.textAlign = 'right';
                    }
                    y += lh;
                });
                continue;
            }

            if (b.t === 'item') {
                const size = b.size || 23;
                ctx.font = font(size, 800);
                const lh = Math.round(size * scale * 1.35);
                const total = decodeEntities(b.total || '');
                const tW = total ? (b.money ? moneyWidth(total, size) : ctx.measureText(total).width) : 0;
                const name = decodeEntities(b.name) + (b.qty ? `  ×${b.qty}` : '');
                const lines = wrapText(ctx, name, Math.max(100, inner - tW - 16));
                growIfNeeded(lines.length * lh + 60);
                lines.forEach((line, i) => {
                    ctx.textAlign = 'right'; ctx.fillText(line, W - PAD, y + 2);
                    if (i === 0 && total) {
                        if (b.money) drawMoney(total, PAD, y, size);
                        else { ctx.textAlign = 'left'; ctx.fillText(total, PAD, y + 2); }
                    }
                    y += lh;
                });
                if (b.en) { // الاسم بالإنجليزي تحت العربي (بون المطبخ)
                    ctx.font = font(size - 4, 700);
                    try { ctx.direction = 'ltr'; } catch (e) {}
                    wrapText(ctx, decodeEntities(b.en), inner - 10).forEach(line => { ctx.textAlign = 'right'; ctx.fillText(line, W - PAD, y + 1); y += Math.round((size - 4) * scale * 1.35); });
                    try { ctx.direction = 'rtl'; } catch (e) {}
                }
                (b.sub || []).forEach(sub => {
                    ctx.font = font(size - 5, 500);
                    const sl = wrapText(ctx, decodeEntities(sub), inner - 24);
                    sl.forEach(line => { ctx.textAlign = 'right'; ctx.fillText(line, W - PAD - 22, y + 1); y += Math.round((size - 5) * scale * 1.35); });
                });
                y += 4;
                continue;
            }

            if (b.t === 'image' && b.img) {
                const maxW = Math.round((b.w || 140) * scale);
                const ratio = b.img.naturalHeight / b.img.naturalWidth || 1;
                const w = Math.min(maxW, inner), h = Math.round(w * ratio);
                growIfNeeded(h + 10);
                const x = Math.round((W - w) / 2);
                ctx.drawImage(b.img, x, y, w, h);
                ditherRegion(ctx, x, y, w, h);
                y += h + 6;
                continue;
            }

            if (b.t === 'qrs' && b.items && b.items.length) {
                const size = Math.round((b.size || 150) * scale);
                const cells = b.items.map(it => ({ c: makeQrCanvas(it.text, size), label: it.label || '' })).filter(x => x.c);
                if (!cells.length) continue;
                ctx.font = font(18, 700);
                const labelH = Math.round(18 * scale * 1.35) * 2 + 4;
                growIfNeeded(size + labelH + 20);
                const colW = inner / cells.length;
                cells.forEach((cell, i) => {
                    // ترتيب من اليمين لليسار
                    const cx = W - PAD - colW * i - colW / 2;
                    ctx.imageSmoothingEnabled = false;
                    ctx.drawImage(cell.c, Math.round(cx - size / 2), y, size, size);
                    ctx.textAlign = 'center';
                    String(cell.label).split('\n').forEach((l, li) => ctx.fillText(l, cx, y + size + 4 + li * Math.round(18 * scale * 1.35)));
                });
                y += size + labelH + 6;
                continue;
            }
        }

        y += 6;
        const out = document.createElement('canvas');
        out.width = W; out.height = Math.max(20, y);
        const octx = out.getContext('2d');
        octx.drawImage(canvas, 0, 0);
        return out;
    }

    // تحويل منطقة صورة (الشعار) لأبيض/أسود بتدرّج نقطي حتى تظهر واضحة على الطابعة الحرارية
    function ditherRegion(ctx, x, y, w, h) {
        if (w <= 0 || h <= 0) return;
        const img = ctx.getImageData(x, y, w, h), d = img.data;
        const g = new Float32Array(w * h);
        for (let i = 0; i < w * h; i++) {
            const a = d[i * 4 + 3] / 255;
            const lum = 0.299 * d[i * 4] + 0.587 * d[i * 4 + 1] + 0.114 * d[i * 4 + 2];
            g[i] = lum * a + 255 * (1 - a);
        }
        for (let yy = 0; yy < h; yy++) for (let xx = 0; xx < w; xx++) {
            const i = yy * w + xx, old = g[i], nw = old < 128 ? 0 : 255, err = old - nw;
            g[i] = nw;
            if (xx + 1 < w) g[i + 1] += err * 7 / 16;
            if (yy + 1 < h) {
                if (xx > 0) g[i + w - 1] += err * 3 / 16;
                g[i + w] += err * 5 / 16;
                if (xx + 1 < w) g[i + w + 1] += err * 1 / 16;
            }
        }
        for (let i = 0; i < w * h; i++) { const v = g[i] < 128 ? 0 : 255; d[i * 4] = d[i * 4 + 1] = d[i * 4 + 2] = v; d[i * 4 + 3] = 255; }
        ctx.putImageData(img, x, y);
    }

    // ---------------------------------------------------------------- ESC/POS
    function canvasToEscPos(canvas) {
        const W = canvas.width, H = canvas.height;
        const bytesPerRow = Math.ceil(W / 8);
        const data = canvas.getContext('2d').getImageData(0, 0, W, H).data;
        const parts = [];
        parts.push(new Uint8Array([0x1B, 0x40]));       // ESC @ تهيئة
        parts.push(new Uint8Array([0x1B, 0x61, 0x01])); // توسيط
        const CHUNK = 128; // أجزاء صغيرة تناسب ذاكرة أغلب الطابعات
        for (let y0 = 0; y0 < H; y0 += CHUNK) {
            const h = Math.min(CHUNK, H - y0);
            const head = new Uint8Array([0x1D, 0x76, 0x30, 0x00, bytesPerRow & 0xFF, (bytesPerRow >> 8) & 0xFF, h & 0xFF, (h >> 8) & 0xFF]);
            const body = new Uint8Array(bytesPerRow * h);
            for (let y = 0; y < h; y++) {
                for (let x = 0; x < W; x++) {
                    const i = ((y0 + y) * W + x) * 4;
                    const lum = 0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2];
                    if (lum < 150) body[y * bytesPerRow + (x >> 3)] |= (0x80 >> (x & 7));
                }
            }
            parts.push(head, body);
        }
        let len = 0; parts.forEach(p => len += p.length);
        const out = new Uint8Array(len); let off = 0;
        parts.forEach(p => { out.set(p, off); off += p.length; });
        return out;
    }

    function bytesToBase64(bytes) {
        let bin = '';
        const CH = 0x8000;
        for (let i = 0; i < bytes.length; i += CH) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + CH));
        return btoa(bin);
    }

    function concatBytes(list) {
        let len = 0; list.forEach(p => len += p.length);
        const out = new Uint8Array(len); let off = 0;
        list.forEach(p => { out.set(p, off); off += p.length; });
        return out;
    }

    const FEED_CUT = new Uint8Array([0x1B, 0x64, 0x04, 0x1D, 0x56, 0x01]);
    // بونات المطبخ/النادل بدون QR: 3 سم فارغة قبل الترويسة، و4 سم بعد آخر سطر ثم القص
    // نطبع أسطراً بيضاء (صورة فارغة) بدل أمر التقديم ESC J لأن مسافته تختلف بين الطابعات، أما أسطر الصورة فدقيقة دائماً (8 نقاط = 1 مم)
    // الأسفل: 280 نقطة ≈ 35 مم + تقديم برنامج الطباعة قبل القص (4 أسطر) − المسافة بين رأس الطباعة والقاطع ≈ 4 سم
    const TICKET_HEAD_DOTS = 240; // 30 مم
    const TICKET_TAIL_DOTS = 280;
    function blankRaster(W, rows) {
        const bpr = Math.ceil(W / 8), parts = [];
        for (let left = rows; left > 0; left -= 128) {
            const h = Math.min(128, left);
            parts.push(new Uint8Array([0x1D, 0x76, 0x30, 0x00, bpr & 0xFF, (bpr >> 8) & 0xFF, h & 0xFF, (h >> 8) & 0xFF]), new Uint8Array(bpr * h));
        }
        return concatBytes(parts);
    }
    function isStationTicket(job) {
        return job.target !== 'cashier' && !(job.blocks || []).some(b => b && b.t === 'qrs');
    }
    function jobHead(job, canvas) {
        return isStationTicket(job) ? blankRaster(canvas.width, TICKET_HEAD_DOTS) : new Uint8Array(0);
    }
    function jobTail(job, canvas) {
        return isStationTicket(job) ? blankRaster(canvas.width, TICKET_TAIL_DOTS) : new Uint8Array(0);
    }

    // ---------------------------------------------------------------- واجهة الطباعة العامة
    /**
     * jobs: [{target:'cashier'|'kitchen'|'waiter', blocks:[...], openDrawer:bool}]
     * يرجع true إذا تمت الطباعة بإحدى الطرق الصامتة، و false إذا كان الجهاز على "طباعة المتصفح".
     * يرمي خطأ إذا فشلت الطريقة الصامتة.
     */
    async function printJobs(jobs) {
        const st = getSettings();
        jobs = (jobs || []).filter(j => j && j.blocks && j.blocks.length);
        if (!jobs.length) return true;

        if (st.method === 'local_bridge') {
            const errors = [], failed = [];
            let offline = false;
            for (const job of jobs) {
                if (offline) { failed.push(job.target); continue; }
                try {
                    const canvas = await renderToCanvas(job.blocks, st.widths[job.target] || 80);
                    const bytes = concatBytes([jobHead(job, canvas), canvasToEscPos(canvas), jobTail(job, canvas)]);
                    await agentCall('print', { target: job.target, data_b64: bytesToBase64(bytes), open_drawer: !!job.openDrawer });
                } catch (e) {
                    failed.push(job.target);
                    if (e.code === 'agent_offline') { offline = true; errors.push(e.message); }
                    else errors.push((job.title || job.target) + ': ' + e.message);
                }
            }
            if (errors.length) { const err = new Error(errors.join('\n')); err.failedTargets = failed; throw err; }
            return true;
        }

        if (st.method === 'rawbt') {
            const list = st.rawbt_tickets ? jobs : jobs.filter(j => j.target === 'cashier');
            const parts = [];
            if (list.some(j => j.openDrawer)) parts.push(new Uint8Array([0x1B, 0x70, 0x00, 0x19, 0xFA]));
            for (const job of list) {
                const canvas = await renderToCanvas(job.blocks, st.rawbt_width);
                parts.push(jobHead(job, canvas), canvasToEscPos(canvas), jobTail(job, canvas), FEED_CUT);
            }
            const b64 = bytesToBase64(concatBytes(parts));
            window.location.href = 'intent:base64,' + b64 + '#Intent;scheme=rawbt;package=ru.a402d.rawbtprinter;end;';
            return true;
        }

        return false; // طباعة المتصفح العادية — يتولاها الكود المستدعي
    }

    // معاينة الإيصال كصورة (لصفحة الإعدادات)
    async function previewDataUrl(blocks, widthMm) {
        const c = await renderToCanvas(blocks, widthMm);
        // نفس التحويل للأبيض والأسود الذي يصل للطابعة
        const ctx = c.getContext('2d'), img = ctx.getImageData(0, 0, c.width, c.height), d = img.data;
        for (let i = 0; i < d.length; i += 4) {
            const v = (0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2]) < 150 ? 0 : 255;
            d[i] = d[i + 1] = d[i + 2] = v; d[i + 3] = 255;
        }
        ctx.putImageData(img, 0, 0);
        return c.toDataURL('image/png');
    }

    // إيصال تجريبي
    function testBlocks(title, extra) {
        const now = new Date().toLocaleString('ar-OM', { hour12: true });
        return [
            { t: 'image', src: 'logo_cup.png', w: 120 },
            { t: 'text', text: 'شاي سيّار', size: 34, weight: 800, align: 'center' },
            { t: 'text', text: title || 'اختبار الطباعة', size: 24, align: 'center', invert: true },
            { t: 'line' },
            { t: 'kv', k: 'التاريخ', v: now },
            { t: 'kv', k: 'الطابعة', v: extra || '-' },
            { t: 'line', dashed: true },
            { t: 'item', name: 'كرك حليب', qty: 2, total: '0.400', money: true },
            { t: 'item', name: 'شاي زعفران', qty: 1, total: '0.300', money: true, sub: ['+ هيل'] },
            { t: 'kv', k: 'الإجمالي', v: '0.700', money: true, size: 26, weight: 800 },
            { t: 'line' },
            { t: 'text', text: '✅ إذا ظهر هذا النص العربي واضحاً فالطابعة جاهزة', size: 21, align: 'center' },
            { t: 'text', text: 'Sayyar Tea • 0123456789', size: 20, align: 'center', dir: 'ltr' }
        ];
    }

    global.SayyarPrint = {
        getSettings, saveSettings, agentCall, renderToCanvas, canvasToEscPos, bytesToBase64,
        printJobs, previewDataUrl, testBlocks, decodeEntities,
        DEFAULT_AGENT_URL, DEFAULT_TOKEN
    };
})(window);
