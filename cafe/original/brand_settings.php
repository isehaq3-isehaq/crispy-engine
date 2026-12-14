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
                    // إعادة رسم الصورة (تنظيفها من أي محتوى مخفي) بحجم مناسب مع الحفاظ على الشفافية
                    $w = imagesx($im); $hh = imagesy($im); $k = min(1, 512 / max($w, $hh));
                    $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($hh * $k));
                    $out = imagecreatetruecolor($nw, $nh);
                    imagealphablending($out, false); imagesavealpha($out, true);
                    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
                    imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $hh);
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
lp_head('هوية النظام', '<style>.pv{background:#0E121A;border-radius:14px;display:flex;align-items:center;justify-content:center;padding:16px;min-height:200px;margin-bottom:12px}.pv img{max-width:140px;max-height:140px;object-fit:contain}.pv video{max-width:100%;max-height:260px;border-radius:10px}.acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.acts input[type=file]{flex:1;min-width:200px;padding:9px;border:1px dashed #CBD5E0;border-radius:8px;background:#fff}</style>');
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
      <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
      <button class="btn green"><i class="bi bi-upload"></i> رفع الصورة</button>
    </form>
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
