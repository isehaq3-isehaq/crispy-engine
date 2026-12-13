<?php
/**
 * يُحمَّل قبل كل صفحة في التطبيق (auto_prepend_file)
 * 1) يحدد العميل من أول جزء في الرابط: /{slug}/pos.php
 * 2) يعزل الجلسات بين العملاء
 * 3) يطبق حالة الاشتراك والباقة ونسخة المعاينة
 * 4) يجهز ثوابت قاعدة البيانات والملفات ويستبدل اسم العلامة باسم العميل
 */
if (defined('CAFE_TENANT')) return;
if (PHP_SAPI === 'cli') return;

require_once dirname(__DIR__) . '/_platform/lib.php';

function cafe_boot_page(int $code, string $title, string $body, string $btn = '', string $href = ''): void
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $b = $btn !== '' ? '<a href="' . htmlspecialchars($href) . '" style="display:inline-block;margin-top:18px;background:#B82929;color:#fff;padding:12px 22px;border-radius:10px;text-decoration:none;font-weight:700">' . htmlspecialchars($btn) . '</a>' : '';
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title></head>'
       . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#EFEBE3;font-family:Tahoma,Arial,sans-serif;padding:16px">'
       . '<div style="background:#fff;max-width:460px;width:100%;border-radius:16px;padding:28px;text-align:center;box-shadow:0 8px 30px rgba(0,0,0,.06)">'
       . '<div style="font-size:42px">☕</div><h1 style="color:#B82929;font-size:20px;margin:10px 0">' . htmlspecialchars($title) . '</h1>'
       . '<p style="color:#444;line-height:1.9;margin:0">' . $body . '</p>' . $b . '</div></body></html>';
    exit;
}

$cafe_uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$cafe_slug = strtolower(explode('/', ltrim($cafe_uri, '/'))[0] ?? '');
$cafe_page = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
$cafe_cfg  = cafe_config();

$cafe_t = cafe_tenant_load($cafe_slug);
if (!$cafe_t || !in_array($cafe_t['status'] ?? '', ['active', 'suspended'], true) || empty($cafe_t['db'])) {
    cafe_boot_page(404, 'الحساب غير موجود', 'تأكد من رابط الدخول المرسل إليك، أو تواصل مع الدعم الفني.', 'متجر أضواء كمه', $cafe_cfg['shop_url']);
}

define('CAFE_TENANT', $cafe_slug);
define('CAFE_PLAN', cafe_effective_plan($cafe_t)); // Pro أثناء التجربة المجانية
define('CAFE_TRIAL_LEFT', ($cafe_t['plan'] ?? 'basic') === 'pro' ? -1 : cafe_trial_days_left($cafe_t));
define('CAFE_DEMO', !empty($cafe_t['demo']));
define('CAFE_COMPANY', (string)($cafe_t['company'] ?? 'نظام المقاهي'));
define('CAFE_DB', $cafe_t['db']);
define('CAFE_PUBLIC_DIR', cafe_public_root() . '/' . $cafe_slug);           // ملفات عامة (صور المنتجات)
define('CAFE_PRIVATE_DIR', cafe_data_dir() . '/private/' . $cafe_slug); // ملفات خاصة (بصمات الصوت)

/** ملف هوية العميل (يرفعه المدير من «هوية النظام»): logo_cup.png أو loader.mp4 */
function cafe_brand_file(string $f): string
{
    return CAFE_PUBLIC_DIR . '/brand/' . $f;
}

/** تحويل مسار نسبي مثل uploads/products/x.jpg إلى مجلد العميل */
function cafe_path(string $rel): string
{
    return (strpos($rel, 'uploads/') === 0) ? CAFE_PUBLIC_DIR . '/' . $rel : $rel;
}

/** يتجاهل الجلسة الحالية (دون حذفها) ويبدأ جلسة فارغة جديدة */
function cafe_fresh_session(): void
{
    session_abort();
    session_id(session_create_id());
    session_start();
    $_SESSION = [];
}

// ── عزل الجلسات: اسم ومسار كوكي لكل عميل، وربط الجلسة بالعميل ──
if (session_status() === PHP_SESSION_ACTIVE) {
    // حماية احتياطية إن لم يعمل auto_prepend: الجلسة بدأت قبلنا
    error_log('cafe: session started before boot for ' . $cafe_slug . ' — check auto_prepend_file');
    if (($_SESSION['_cafe_tenant'] ?? '') !== $cafe_slug) {
        cafe_fresh_session();
        $_SESSION['_cafe_tenant'] = $cafe_slug;
        if ($cafe_page !== 'login.php') { header('Location: login.php'); exit; }
    }
} else {
    ini_set('session.name', 'CAFE_' . substr(md5($cafe_slug), 0, 10));
    ini_set('session.cookie_path', '/' . $cafe_slug . '/');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', '1');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure', '1');
    session_start();
}
if (($_SESSION['_cafe_tenant'] ?? $cafe_slug) !== $cafe_slug) {
    cafe_fresh_session(); // جلسة عميل آخر: نبدأ جلسة جديدة دون المساس بالجلسة الأصلية
}
$_SESSION['_cafe_tenant'] = $cafe_slug;

// ── اللغة: ترجمة الواجهة حسب اختيار المستخدم (زر 🌐) ──
require_once dirname(__DIR__) . '/_platform/i18n.php';
kit_i18n_start();

// ── حالة الاشتراك ──
$cafe_status = cafe_status($cafe_t);
if ($cafe_status === 'suspended') {
    cafe_boot_page(403, 'الحساب موقوف مؤقتاً', 'تم إيقاف هذا الحساب. تواصل مع الدعم الفني لإعادة التفعيل.', 'تواصل عبر واتساب', 'https://wa.me/' . $cafe_cfg['support_whatsapp']);
}
if ($cafe_status === 'expired' && $cafe_page !== 'logout.php') {
    cafe_boot_page(402, 'انتهى الاشتراك', 'انتهى اشتراك «' . htmlspecialchars(CAFE_COMPANY) . '» بتاريخ ' . htmlspecialchars($cafe_t['paid_until']) . '.<br>بياناتك محفوظة بالكامل، وتعود فور التجديد.', 'جدّد الاشتراك من المتجر', $cafe_cfg['shop_url'] . '/account.php');
}

// ── نسخة المعاينة: دخول تلقائي وقراءة فقط ──
if (CAFE_DEMO) {
    if (empty($_SESSION['user_id'])) {
        $_SESSION['user_id'] = 1; $_SESSION['username'] = 'demo'; $_SESSION['user_name'] = 'زائر المعاينة';
        $_SESSION['role'] = 'executive'; $_SESSION['job_title'] = 'نسخة معاينة — للاطلاع فقط'; $_SESSION['branch_id'] = 1;
        $_SESSION['employee_location'] = ''; $_SESSION['must_change_password'] = false;
    }
    if (in_array($cafe_page, ['login.php', 'logout.php', 'change_password.php'], true)) { header('Location: pos.php'); exit; }
    $cafe_switch = (isset($_POST['switch_branch_id']) && count($_POST) <= 3) || $cafe_page === '_tutor.php'; // تبديل الفرع يغيّر الجلسة فقط، والمعلم الذكي متاح في المعاينة
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$cafe_switch) {
        $msg = 'هذه نسخة معاينة للاطلاع فقط — الحفظ والتعديل غير متاحين. اشترك من المتجر لتحصل على نسختك الكاملة.';
        $ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'json') !== false || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'json') !== false || !empty($_FILES)
            || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty'; // طلبات fetch/XHR في الخلفية: رد JSON بدل التحويل
        if ($ajax) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['status' => 'error', 'success' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE); exit; }
        $_SESSION['error_flash'] = $msg;
        header('Location: ' . $cafe_page . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '')); exit;
    }
}

// ── الباقة: صفحات Pro ──
$cafe_pro = cafe_pro_pages();
if (isset($cafe_pro[$cafe_page]) && !cafe_feature_on($cafe_t, $cafe_pro[$cafe_page])) {
    cafe_boot_page(403, $cafe_pro[$cafe_page] . ' — ميزة Pro', 'هذه الميزة ضمن باقة <b>Pro</b>. يمكنك الترقية من المتجر وسيُحتسب فرق السعر فقط.', 'الترقية إلى Pro', $cafe_cfg['shop_url'] . '/account.php');
}
// حد الفروع حسب الباقة (من حقول منتج المتجر)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $cafe_page === 'executive_dashboard.php'
    && isset($_POST['add_branch']) && intval($_POST['branch_id_edit'] ?? 0) === 0 && ($cafe_max = cafe_limit($cafe_t, 'branches')) !== null) {
    try { $cafe_n = (int)cafe_pdo($cafe_t['db'])->query('SELECT COUNT(*) FROM branches')->fetchColumn(); } catch (Throwable $e) { $cafe_n = 0; }
    if ($cafe_n >= $cafe_max) { $_SESSION['error_flash'] = cafe_limit_msg('branches', $cafe_max); header('Location: executive_dashboard.php'); exit; }
}

// ── مفتاح الذكاء الاصطناعي لعملاء Pro ──
if (in_array('الطلب الصوتي بالذكاء الاصطناعي', cafe_rules($cafe_t)['features'], true) && cafe_gemini_key() !== '') putenv('GEMINI_API_KEY=' . cafe_gemini_key());
else putenv('GEMINI_API_KEY=');

// ── العلامة التجارية: اسم العميل بدل الاسم الافتراضي + شريط التنبيهات ──
ob_start(function (string $html) use ($cafe_t, $cafe_status, $cafe_pro) {
    if (stripos($html, '<html') === false) return $html; // JSON / ملفات
    $name = CAFE_COMPANY;
    $html = str_replace(['شاي سيّار', 'شاي سيار', 'Sayyar Tea'], [$name, $name, $name], $html);
    // هوية العميل: فيديو التحميل وصورة القائمة المرفوعة من الإعدادات، وإلا الافتراضي المحايد
    $cafe_v = cafe_brand_file('loader.mp4');
    $html = preg_replace('~tea_loading\.mp4(\?v=[0-9]+)?~', is_file($cafe_v) ? 'loader.mp4?v=' . filemtime($cafe_v) : 'loading_default.mp4?v=1', $html);
    // الشعار الافتراضي (ثلاثة خطوط) للقائمة فقط: لا يُطبع على الفواتير والتقارير حتى يرفع المدير شعاره
    $cafe_own = is_file($cafe_l = cafe_brand_file('logo_cup.png'));
    if ($cafe_own) $html = preg_replace('~logo_cup\.png(?![?\w])~', 'logo_cup.png?v=' . filemtime($cafe_l), $html);
    else $html = str_replace('class="receipt-corner-logo"', 'class="receipt-corner-logo" style="display:none"', $html);
    $html = preg_replace('~<head([^>]*)>~i', '<head$1><script>window.CAFE_OWN_LOGO=' . ($cafe_own ? 'true' : 'false') . ';</script>', $html, 1);
    $bar = '';
    if (CAFE_DEMO) {
        $bar = '👀 نسخة معاينة ببيانات تجريبية — للاطلاع فقط. <a href="' . htmlspecialchars(cafe_config()['shop_url']) . '" style="color:#fff;text-decoration:underline">اشترك الآن</a>';
    } elseif ($cafe_status === 'grace') {
        $bar = '⚠️ انتهى الاشتراك — النظام يعمل لفترة سماح قصيرة. <a href="' . htmlspecialchars(cafe_config()['shop_url']) . '/account.php" style="color:#fff;text-decoration:underline">جدّد الآن</a>';
    } elseif (CAFE_TRIAL_LEFT >= 0) {
        $bar = '🎁 تجربة Pro المجانية — ' . (CAFE_TRIAL_LEFT === 0 ? 'تنتهي اليوم' : 'باقي ' . (CAFE_TRIAL_LEFT + 1) . ' يوم') . '. بعدها تعود لباقتك الأساسية وتبقى بياناتك كاملة. <a href="' . htmlspecialchars(cafe_config()['shop_url']) . '/account.php" style="color:#fff;text-decoration:underline">رقِّ الآن بفرق السعر فقط</a>';
    } elseif (($cafe_t['plan'] ?? 'basic') !== 'pro' && !empty($cafe_t['trial_until']) && strtotime($cafe_t['trial_until'] . ' +7 days') >= time()) {
        $bar = 'انتهت تجربة Pro — عدت لباقتك الأساسية وبياناتك كلها محفوظة. <a href="' . htmlspecialchars(cafe_config()['shop_url']) . '/account.php" style="color:#fff;text-decoration:underline">رقِّ إلى Pro بفرق السعر فقط</a>';
    } elseif (($d = cafe_days_left($cafe_t)) <= 7) {
        $bar = '⏳ ينتهي الاشتراك خلال ' . max(0, $d) . ' يوم (' . htmlspecialchars($cafe_t['paid_until']) . '). <a href="' . htmlspecialchars(cafe_config()['shop_url']) . '/account.php" style="color:#fff;text-decoration:underline">جدّد الآن</a>';
    }
    $css = '';
    $locked = array_keys(array_filter($cafe_pro, fn($lbl) => !cafe_feature_on($cafe_t, $lbl)));
    if ($locked) {
        $sel = [];
        foreach ($locked as $p) $sel[] = '.sys-sidebar a[href^="' . $p . '"]';
        $css = '<style>' . implode(',', $sel) . '{opacity:.55}' . implode(',', array_map(fn($s) => $s . '::after', $sel)) . '{content:"PRO";font-size:9px;font-weight:700;background:#D97706;color:#fff;border-radius:4px;padding:1px 5px;margin-inline-start:auto}</style>';
    }
    if ($bar !== '') $css .= '<div style="position:sticky;top:0;z-index:999999;background:#B82929;color:#fff;text-align:center;font:600 13px Tahoma,Arial;padding:8px 12px">' . $bar . '</div>';
    // المعلم الذكي: بطاقة التفعيل في صفحة الإعدادات (للمدير) + الزر العائم في كل الصفحات بعد التفعيل
    $cafe_u = (function_exists('app_tutor_user') && cafe_tutor_allowed($cafe_t)) ? app_tutor_user() : null;
    if ($cafe_u) {
        $ep = '/' . CAFE_TENANT . '/_tutor.php';
        if (!CAFE_DEMO && $cafe_u['admin'] && function_exists('app_settings_page') && basename($_SERVER['SCRIPT_NAME'] ?? '') === app_settings_page()) $css .= tutor_settings_card($ep, !empty($cafe_t['tutor']));
        // آخر </body> فقط: بعض الصفحات فيها </body> داخل قوالب طباعة في JavaScript
        if (cafe_tutor_on($cafe_t) && ($cafe_pos = strripos($html, '</body>')) !== false) $html = substr_replace($html, tutor_script_tag('/' . CAFE_TENANT . '/_tutor.js?v=3', $ep, CAFE_TENANT, defined('APP_TITLE') ? APP_TITLE : 'نظام المقاهي', $cafe_u['admin'], '/' . CAFE_TENANT . '/'), $cafe_pos, 0);
    }
    if ($css !== '') $html = preg_replace('~<body([^>]*)>~i', '<body$1>' . $css, $html, 1);
    return kit_inject_switcher($html);
});
