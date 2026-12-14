<?php
// هوية النظام: المدير يرفع صورة القائمة الجانبية (الشعار) وفيديو شاشة التحميل الخاصة بمنشأته
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'executive') { header('Location: login.php'); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$hasTenant = function_exists('cafe_brand_file');
$dir = $hasTenant ? dirname(cafe_brand_file('x')) : __DIR__ . '/brand_local';
$logo = $dir . '/logo_cup.png';
$video = $dir . '/loader.mp4';
const BRAND_IMG_MAX = 3 * 1024 * 1024;
const BRAND_VID_MAX = 15 * 1024 * 1024;
$flash = $_SESSION['brand_flash'] ?? null; unset($_SESSION['brand_flash']);
$demo = defined('CAFE_DEMO') && CAFE_DEMO;

function brand_upload_err(array $f, int $max): ?string
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return 'اختر ملفاً أولاً.';
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($f['size'] ?? 0) > $max) return 'حجم الملف أكبر من المسموح (' . round($max / 1048576) . ' ميجابايت).';
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) return 'تعذّر رفع الملف، حاول مرة أخرى.';
    return null;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string)($_POST['act'] ?? '');
    $msg = null;
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) $msg = ['err', 'انتهت الجلسة، حدّث الصفحة.'];
    elseif ($demo) $msg = ['err', 'نسخة المعاينة للاطلاع فقط — لا يمكن تغيير الهوية.'];
    else {
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if ($act === 'logo') {
            $f = $_FILES['logo'] ?? [];
            $msg = ($e = brand_upload_err($f, BRAND_IMG_MAX)) ? ['err', $e] : null;
            if (!$msg) {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                $im = in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) ? @imagecreatefromstring((string)file_get_contents($f['tmp_name'])) : false;
                if (!$im) $msg = ['err', 'الصورة يجب أن تكون PNG أو JPG أو WEBP.'];
                else {
                    // 📱 صور الجوال: تصحيح الاتجاه حسب EXIF حتى يطابق ما رآه المدير في محرر القص
                    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                        $ex = @exif_read_data($f['tmp_name']); $ori = (int)($ex['Orientation'] ?? 1);
                        $rot = [3 => 180, 6 => -90, 8 => 90][$ori] ?? 0;
                        if ($rot) { $r = imagerotate($im, $rot, 0); if ($r) { imagedestroy($im); $im = $r; } }
                    }
                    // ✂️ القص حسب الإطار الذي سحبه المدير (نِسَب من 0 إلى 1)
                    $sx = 0; $sy = 0; $w = imagesx($im); $hh = imagesy($im);
                    $cx = (float)($_POST['crop_x'] ?? 0); $cy = (float)($_POST['crop_y'] ?? 0);
                    $cw = (float)($_POST['crop_w'] ?? 1); $ch = (float)($_POST['crop_h'] ?? 1);
                    if ($cw > 0 && $ch > 0 && $cw <= 1 && $ch <= 1 && $cx >= 0 && $cy >= 0 && $cx + $cw <= 1.0001 && $cy + $ch <= 1.0001 && ($cw < 0.999 || $ch < 0.999)) {
                        $sx = (int)round($cx * $w); $sy = (int)round($cy * $hh);
                        $w = max(1, min($w - $sx, (int)round($cw * $w))); $hh = max(1, min($hh - $sy, (int)round($ch * $hh)));
                    }
                    // إعادة رسم الصورة (تنظيفها من أي محتوى مخفي) بحجم مناسب مع الحفاظ على الشفافية
                    $k = min(1, 512 / max($w, $hh));
                    $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($hh * $k));
                    $out = imagecreatetruecolor($nw, $nh);
                    imagealphablending($out, false); imagesavealpha($out, true);
                    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
                    imagecopyresampled($out, $im, 0, 0, $sx, $sy, $nw, $nh, $w, $hh);
                    $tmp = $logo . '.tmp';
                    $ok = imagepng($out, $tmp, 7) && rename($tmp, $logo);
                    imagedestroy($im); imagedestroy($out);
                    $msg = $ok ? ['ok', '✅ تم تغيير صورة القائمة الجانبية. تظهر في كل صفحات النظام وصفحة الطلب والمنيو.'] : ['err', 'تعذّر حفظ الصورة.'];
                }
            }
        } elseif ($act === 'video') {
            $f = $_FILES['video'] ?? [];
            $msg = ($e = brand_upload_err($f, BRAND_VID_MAX)) ? ['err', $e] : null;
            if (!$msg) {
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 12);
                if (!in_array($mime, ['video/mp4', 'video/quicktime', 'application/octet-stream'], true) || substr($head, 4, 4) !== 'ftyp') $msg = ['err', 'الفيديو يجب أن يكون بصيغة MP4.'];
                else {
                    $tmp = $video . '.tmp';
                    $ok = move_uploaded_file($f['tmp_name'], $tmp) && rename($tmp, $video);
                    if ($ok) @chmod($video, 0644);
                    $msg = $ok ? ['ok', '✅ تم رفع فيديو شاشة التحميل.'] : ['err', 'تعذّر حفظ الفيديو.'];
                }
            }
        } elseif ($act === 'reset_logo') {
            @unlink($logo); $msg = ['ok', 'تمت إعادة صورة القائمة الافتراضية.'];
        } elseif ($act === 'reset_video') {
            @unlink($video); $msg = ['ok', 'تمت إعادة فيديو التحميل الافتراضي.'];
        }
    }
    $_SESSION['brand_flash'] = $msg ?? ['err', 'طلب غير معروف.'];
    header('Location: brand_settings.php'); exit;
}

$hasLogo = is_file($logo); $hasVideo = is_file($video);
$logoSrc = 'logo_cup.png' . ($hasLogo ? '?v=' . filemtime($logo) : '');
$vidSrc = $hasVideo ? 'loader.mp4?v=' . filemtime($video) : 'loading_default.mp4?v=1';
lp_head('هوية النظام', '<style>.pv{background:#0E121A;border-radius:14px;display:flex;align-items:center;justify-content:center;padding:16px;min-height:200px;margin-bottom:12px}.pv img{max-width:140px;max-height:140px;object-fit:contain}.pv video{max-width:100%;max-height:260px;border-radius:10px}.acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.acts input[type=file]{flex:1;min-width:200px;padding:9px;border:1px dashed #CBD5E0;border-radius:8px;background:#fff}
#lgEd{display:none;margin:4px 0 12px}#lgEd .muted{margin-bottom:8px}
#lgWrap{background:#0E121A;border-radius:14px;padding:18px;text-align:center;overflow:hidden}
#lgStage{position:relative;display:inline-block;touch-action:none;user-select:none;-webkit-user-select:none;line-height:0;max-width:100%}
#lgStage img{display:block;max-width:100%;max-height:300px;pointer-events:none;background:repeating-conic-gradient(#2a2f3a 0 25%,#1c212b 0 50%) 0 0/16px 16px}
#lgShade{position:absolute;inset:0;pointer-events:none}
#lgBox{position:absolute;border:2px solid #fff;box-shadow:0 0 0 9999px rgba(0,0,0,.55);cursor:move;touch-action:none}

#lgBox .hd{position:absolute;width:22px;height:22px;background:#0F754C;border:2px solid #fff;border-radius:50%;touch-action:none}
#lgBox .nw{top:-11px;left:-11px;cursor:nwse-resize}#lgBox .ne{top:-11px;right:-11px;cursor:nesw-resize}
#lgBox .sw{bottom:-11px;left:-11px;cursor:nesw-resize}#lgBox .se{bottom:-11px;right:-11px;cursor:nwse-resize}
#lgBox .n,#lgBox .s{left:50%;margin-left:-11px;cursor:ns-resize}#lgBox .n{top:-11px}#lgBox .s{bottom:-11px}
#lgBox .w,#lgBox .e{top:50%;margin-top:-11px;cursor:ew-resize}#lgBox .w{left:-11px}#lgBox .e{right:-11px}
#lgPrev{display:flex;gap:18px;align-items:center;justify-content:center;flex-wrap:wrap;margin-top:12px;font-size:12px;color:#475569}
#lgPrev .sb{width:38px;height:38px;border-radius:50%;background:rgba(184,41,41,.12);border:1px solid rgba(184,41,41,.25);display:inline-flex;align-items:center;justify-content:center}
#lgPrev .bg{width:140px;height:140px;background:#0E121A;border-radius:12px;display:inline-flex;align-items:center;justify-content:center}
#lgPrev canvas{display:block}
</style>');
lp_head_end();
if ($flash) echo '<div class="alert ' . ($flash[0] === 'ok' ? 'ok' : 'err') . '">' . $h($flash[1]) . '</div>';
?>
<div class="card">
  <h2><i class="bi bi-palette"></i> هوية النظام</h2>
  <p class="muted">ضع شعار منشأتك وفيديو شاشة التحميل الخاص بك ليظهر لموظفيك وزبائنك. بدون رفع تظهر <b>ثلاثة خطوط</b> مكان الشعار و<b>ساعة رملية</b> في شاشة التحميل، ولا يُطبع شعار على الفواتير والتقارير. اسم المنشأة يظهر تلقائياً في القائمة وصفحة الطلب.</p>
</div>
<div class="grid">
  <div class="card">
    <h2><i class="bi bi-image"></i> صورة القائمة الجانبية (الشعار)</h2>
    <div class="pv"><img src="<?= $h($logoSrc) ?>" alt="الشعار"></div>
    <p class="muted">تظهر أعلى القائمة الجانبية وفي رأس الصفحات وصفحة الطلب والمنيو وعلى الفواتير والتقارير المطبوعة. الأفضل صورة مربعة بخلفية شفافة (PNG)، حتى 3 ميجابايت.</p>
    <form method="post" enctype="multipart/form-data" class="acts">
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="logo">
      <input type="hidden" name="crop_x" id="cropX" value="0"><input type="hidden" name="crop_y" id="cropY" value="0"><input type="hidden" name="crop_w" id="cropW" value="1"><input type="hidden" name="crop_h" id="cropH" value="1">
      <div id="lgEd" style="flex-basis:100%">
        <div class="muted">✂️ <b>اسحب الدوائر الخضراء</b> لتكبير أو تصغير الإطار، و<b>اسحب داخل الإطار</b> لتحريكه. يُحفظ فقط ما بداخل الإطار — كلما صغّرت الفراغ حول الشعار ظهر أكبر.</div>
        <div id="lgWrap"><div id="lgStage"><img id="lgImg" alt=""><div id="lgBox"><span class="hd nw" data-h="nw"></span><span class="hd ne" data-h="ne"></span><span class="hd sw" data-h="sw"></span><span class="hd se" data-h="se"></span><span class="hd n" data-h="n"></span><span class="hd s" data-h="s"></span><span class="hd w" data-h="w"></span><span class="hd e" data-h="e"></span></div></div></div>
        <div id="lgPrev"><span>المعاينة:</span><span class="sb"><canvas id="lgPv1" width="40" height="40" style="width:20px;height:20px"></canvas></span><span>القائمة الجانبية</span><span class="bg"><canvas id="lgPv2" width="280" height="280" style="width:140px;height:140px"></canvas></span><span>الصفحات</span></div>
        <div style="text-align:center;margin-top:8px"><button type="button" class="btn ghost sm" id="lgFull"><i class="bi bi-arrows-fullscreen"></i> الصورة كاملة</button></div>
      </div>
      <input type="file" name="logo" id="lgFile" accept="image/png,image/jpeg,image/webp" required>
      <button class="btn green"><i class="bi bi-upload"></i> رفع الصورة</button>
    </form>
    <script>
    (function () {
      const file = document.getElementById('lgFile'), ed = document.getElementById('lgEd'), img = document.getElementById('lgImg'),
            stage = document.getElementById('lgStage'), box = document.getElementById('lgBox');
      let c = { x: 0, y: 0, w: 1, h: 1 }; // الإطار كنِسَب من الصورة
      const MIN = 24; // أصغر حجم للإطار بالبكسل على الشاشة
      function W() { return img.clientWidth || 1; } function H() { return img.clientHeight || 1; }
      function draw() {
        box.style.left = (c.x * W()) + 'px'; box.style.top = (c.y * H()) + 'px';
        box.style.width = (c.w * W()) + 'px'; box.style.height = (c.h * H()) + 'px';
        ['X', 'Y', 'W', 'H'].forEach(k => document.getElementById('crop' + k).value = c[k.toLowerCase()].toFixed(5));
        [['lgPv1', 40], ['lgPv2', 280]].forEach(([id, n]) => {
          const cv = document.getElementById(id), g = cv.getContext('2d'); g.clearRect(0, 0, n, n);
          if (!img.naturalWidth) return;
          const sw = c.w * img.naturalWidth, sh = c.h * img.naturalHeight, k = n / Math.max(sw, sh), dw = sw * k, dh = sh * k;
          g.drawImage(img, c.x * img.naturalWidth, c.y * img.naturalHeight, sw, sh, (n - dw) / 2, (n - dh) / 2, dw, dh);
        });
      }
      file.addEventListener('change', () => {
        const f = file.files && file.files[0];
        if (!f) { ed.style.display = 'none'; return; }
        img.onload = () => { c = { x: 0, y: 0, w: 1, h: 1 }; ed.style.display = 'block'; requestAnimationFrame(draw); };
        img.src = URL.createObjectURL(f);
      });
      document.getElementById('lgFull').addEventListener('click', () => { c = { x: 0, y: 0, w: 1, h: 1 }; draw(); });
      window.addEventListener('resize', draw);
      let drag = null;
      box.addEventListener('pointerdown', e => {
        e.preventDefault(); box.setPointerCapture(e.pointerId);
        drag = { h: e.target.dataset.h || 'move', sx: e.clientX, sy: e.clientY, c0: Object.assign({}, c) };
      });
      box.addEventListener('pointermove', e => {
        if (!drag) return;
        const dx = (e.clientX - drag.sx) / W(), dy = (e.clientY - drag.sy) / H(), o = drag.c0, mw = MIN / W(), mh = MIN / H();
        let x1 = o.x, y1 = o.y, x2 = o.x + o.w, y2 = o.y + o.h;
        if (drag.h === 'move') {
          const nx = Math.min(Math.max(0, o.x + dx), 1 - o.w), ny = Math.min(Math.max(0, o.y + dy), 1 - o.h);
          c = { x: nx, y: ny, w: o.w, h: o.h }; draw(); return;
        }
        if (drag.h.includes('w')) x1 = Math.min(Math.max(0, o.x + dx), x2 - mw);
        if (drag.h.includes('e')) x2 = Math.max(Math.min(1, x2 + dx), x1 + mw);
        if (drag.h.includes('n')) y1 = Math.min(Math.max(0, o.y + dy), y2 - mh);
        if (drag.h.includes('s')) y2 = Math.max(Math.min(1, y2 + dy), y1 + mh);
        c = { x: x1, y: y1, w: x2 - x1, h: y2 - y1 }; draw();
      });
      ['pointerup', 'pointercancel'].forEach(t => box.addEventListener(t, () => { drag = null; }));
    })();
    </script>
    <?php if ($hasLogo): ?>
    <form method="post" style="margin-top:10px" onsubmit="return confirm('إعادة الصورة الافتراضية؟')"><input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="reset_logo"><button class="btn ghost sm"><i class="bi bi-arrow-counterclockwise"></i> الصورة الافتراضية</button></form>
    <?php endif; ?>
  </div>
  <div class="card">
    <h2><i class="bi bi-film"></i> فيديو شاشة التحميل</h2>
    <div class="pv"><video src="<?= $h($vidSrc) ?>" autoplay muted loop playsinline></video></div>
    <p class="muted">يظهر لحظات أثناء فتح صفحات النظام وصفحة طلب الزبائن. MP4 قصير (3–10 ثوانٍ)، بدون صوت، حتى 15 ميجابايت.</p>
    <form method="post" enctype="multipart/form-data" class="acts">
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="video">
      <input type="file" name="video" accept="video/mp4" required>
      <button class="btn green"><i class="bi bi-upload"></i> رفع الفيديو</button>
    </form>
    <?php if ($hasVideo): ?>
    <form method="post" style="margin-top:10px" onsubmit="return confirm('إعادة الفيديو الافتراضي؟')"><input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="reset_video"><button class="btn ghost sm"><i class="bi bi-arrow-counterclockwise"></i> الفيديو الافتراضي</button></form>
    <?php endif; ?>
  </div>
</div>
<?php lp_foot();
