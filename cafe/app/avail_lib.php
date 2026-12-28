<?php
/**
 * الملف: avail_lib.php
 * الوظيفة: وقت توفر المنتج (مثل وجبات الفترة الصباحية).
 * يُحفظ في system_products.avail_json بصيغة {"p":[["06:00","11:30"],["16:00","20:00"]],"d":[5,6]}
 * p = فترة أو فترتان (من، إلى) ويمكن أن تعبر منتصف الليل، d = أيام الأسبوع (0 الأحد … 6 السبت، فارغ = كل الأيام).
 * فارغ أو NULL = المنتج متوفر طوال الوقت. الوقت بتوقيت النظام (مسقط) من الخادم.
 */

const AV_DAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

function av_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if ($pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'avail_schema'")->fetchColumn() === '1') return;
    } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE system_products ADD COLUMN avail_json TEXT NULL"); } catch (Throwable $e) {}
    try {
        if ($pdo->query("SHOW COLUMNS FROM system_products LIKE 'avail_json'")->rowCount() > 0) {
            $u = $pdo->prepare("UPDATE system_settings SET setting_value = '1' WHERE setting_key = 'avail_schema'"); $u->execute();
            if (!$u->rowCount()) $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('avail_schema', '1')");
        }
    } catch (Throwable $e) {}
}

/** «06:30» صالح؟ */
function av_hm(string $s): ?string
{
    return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($s)) ? trim($s) : null;
}

/** تنظيف مدخلات النموذج ← نص JSON أو NULL (مفتوح طوال الوقت) */
function av_clean_post(array $post): ?string
{
    if (($post['avail_mode'] ?? 'open') !== 'time') return null;
    $p = [];
    foreach ([1, 2] as $i) {
        $f = av_hm((string)($post["avail_from$i"] ?? '')); $t = av_hm((string)($post["avail_to$i"] ?? ''));
        if ($f !== null && $t !== null && $f !== $t) $p[] = [$f, $t];
    }
    if (!$p) return null;
    $d = array_values(array_unique(array_filter(array_map('intval', (array)($post['avail_days'] ?? [])), fn($x) => $x >= 0 && $x <= 6)));
    sort($d);
    if (count($d) === 7) $d = [];
    return json_encode(['p' => $p, 'd' => $d]);
}

function av_parse($json): ?array
{
    if (!is_string($json) || trim($json) === '') return null;
    $a = json_decode($json, true);
    return (is_array($a) && !empty($a['p']) && is_array($a['p'])) ? $a : null;
}

/** هل المنتج متوفر الآن؟ */
function av_is_open($json, ?int $ts = null): bool
{
    $a = av_parse($json);
    if (!$a) return true;
    $ts = $ts ?? time();
    $day = (int)date('w', $ts); $now = date('H:i', $ts);
    if (!empty($a['d']) && !in_array($day, array_map('intval', $a['d']), true)) return false;
    foreach ($a['p'] as $pp) {
        [$f, $t] = [(string)($pp[0] ?? ''), (string)($pp[1] ?? '')];
        if ($f === '' || $t === '') continue;
        if ($f < $t ? ($now >= $f && $now < $t) : ($now >= $f || $now < $t)) return true;
    }
    return false;
}

/** «6:00 ص» */
function av_fmt(string $hm): string
{
    [$h, $m] = array_map('intval', explode(':', $hm));
    $s = $h < 12 ? 'ص' : 'م'; $h12 = $h % 12 ?: 12;
    return $h12 . ':' . str_pad((string)$m, 2, '0', STR_PAD_LEFT) . ' ' . $s;
}

/** «متوفر من 6:00 ص إلى 11:30 ص · الجمعة، السبت» */
function av_label($json): string
{
    $a = av_parse($json);
    if (!$a) return '';
    $parts = array_map(fn($pp) => 'من ' . av_fmt((string)$pp[0]) . ' إلى ' . av_fmt((string)$pp[1]), $a['p']);
    $days = !empty($a['d']) ? ' · ' . implode('، ', array_map(fn($d) => AV_DAYS[(int)$d] ?? '', $a['d'])) : '';
    return 'متوفر ' . implode(' و', $parts) . $days;
}

/** سكربت الواجهة: يبهت المنتج خارج وقته ويمنع إضافته (الوقت من ساعة الخادم وتوقيته) */
function av_js(): string
{
    $srv = json_encode(['ms' => (int)round(microtime(true) * 1000), 'off' => (int)date('Z')]);
    $days = json_encode(AV_DAYS, JSON_UNESCAPED_UNICODE);
    return <<<JS
<style>
.av-off { opacity: .45 !important; filter: grayscale(.8); }
.av-off .btn-add-prod { pointer-events: none; }
.av-badge { display: block; margin-top: 4px; font-size: 10.5px; line-height: 1.4; font-weight: bold; color: #92400E; background: #FEF3C7; border: 1px solid #FCD34D; border-radius: 6px; padding: 2px 5px; white-space: normal; }
</style>
<script>
(function () {
    const SRV = {$srv}, D = {$days}, base = Date.now();
    function nowLocal() { return new Date(SRV.ms + (Date.now() - base) + SRV.off * 1000); }
    function parse(j) { try { const a = typeof j === 'string' ? JSON.parse(j) : j; return (a && Array.isArray(a.p) && a.p.length) ? a : null; } catch (e) { return null; } }
    function fmt(hm) { const [h, m] = hm.split(':').map(Number); return ((h % 12) || 12) + ':' + String(m).padStart(2, '0') + ' ' + (h < 12 ? 'ص' : 'م'); }
    window.sayyarAvOpen = function (j) {
        const a = parse(j); if (!a) return true;
        const n = nowLocal(), day = n.getUTCDay(), now = String(n.getUTCHours()).padStart(2, '0') + ':' + String(n.getUTCMinutes()).padStart(2, '0');
        if (Array.isArray(a.d) && a.d.length && a.d.map(Number).indexOf(day) === -1) return false;
        return a.p.some(p => { const f = p[0], t = p[1]; return f < t ? (now >= f && now < t) : (now >= f || now < t); });
    };
    window.sayyarAvLabel = function (j) {
        const a = parse(j); if (!a) return '';
        return 'متوفر ' + a.p.map(p => 'من ' + fmt(p[0]) + ' إلى ' + fmt(p[1])).join(' و') + ((Array.isArray(a.d) && a.d.length) ? ' · ' + a.d.map(d => D[d]).join('، ') : '');
    };
    window.sayyarAvBlocked = function (prod) {
        if (!prod || sayyarAvOpen(prod.avail_json)) return false;
        const msg = '🕒 «' + (prod.name_ar || '') + '» غير متوفر الآن. ' + sayyarAvLabel(prod.avail_json) + '.';
        if (typeof fireSayyarCustomAlert === 'function') fireSayyarCustomAlert(msg, 'error'); else alert(msg);
        return true;
    };
    function apply() {
        document.querySelectorAll('[data-prod]').forEach(el => {
            let p; try { p = JSON.parse(el.getAttribute('data-prod')); } catch (e) { return; }
            if (!p || !parse(p.avail_json)) return;
            const off = !sayyarAvOpen(p.avail_json);
            el.classList.toggle('av-off', off);
            let b = el.querySelector('.av-badge');
            if (off && !b) { b = document.createElement('span'); b.className = 'av-badge'; b.textContent = '🕒 ' + sayyarAvLabel(p.avail_json); const h = el.querySelector('h4, span'); (h ? h.parentNode : el).insertBefore(b, h ? h.nextSibling : null); }
            if (!off && b) b.remove();
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', apply); else apply();
    setInterval(apply, 30000);
})();
</script>
JS;
}
