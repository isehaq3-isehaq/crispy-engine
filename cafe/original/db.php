<?php
// db.php
// ملف الاتصال بقاعدة البيانات — نسخة المنصة السحابية متعددة العملاء

// بيانات قاعدة بيانات العميل الحالي تأتي من _cafe_boot.php (لكل عميل قاعدة مستقلة)
if (!defined('CAFE_DB')) {
    require_once __DIR__ . '/_cafe_boot.php';
}
if (!defined('CAFE_DB')) { http_response_code(404); exit('Not found'); }
$host    = CAFE_DB['host'] ?? '127.0.0.1';
$db      = CAFE_DB['name'];
$user    = CAFE_DB['user'];
$pass    = CAFE_DB['pass'];
$charset = 'utf8mb4';
$dsn = "mysql:host=$host;dbname=$db;charset=$charset;port=3306";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
    // محاولة احتياطية بعنوان السيرفر الآخر إذا لزم الأمر
    try {
        $pdo = new PDO("mysql:host=127.0.0.1;dbname=$db;charset=$charset", $user, $pass, $options);
    } catch (\PDOException $ex) {
        error_log('Sayyar DB connection failed: ' . $e->getMessage());
        http_response_code(503);
        die("🛑 تعذر الاتصال بقاعدة البيانات حالياً. حاول مرة أخرى بعد قليل.");
    }
}

// 💰 رمز الريال العُماني الرسمي (يأخذ لون النص المحيط تلقائياً) — يُستخدم بدل "ر.ع" في كل الشاشات
if (!function_exists('omr_sym')) {
    function omr_sym(): string {
        $src = 'Ro/RO.svg';
        return '<span class="omr-sym" role="img" aria-label="ريال عُماني" style="display:inline-block; width:1.3em; height:0.65em; margin:0 3px; vertical-align:-0.02em; background-color:currentColor; -webkit-mask:url(' . $src . ') center / contain no-repeat; mask:url(' . $src . ') center / contain no-repeat;"></span>';
    }
}

// 🔐 إجبار تغيير كلمة المرور المؤقتة/الضعيفة قبل استخدام أي صفحة في النظام
if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id']) && !empty($_SESSION['must_change_password'])) {
    $sayyar_current_page = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!in_array($sayyar_current_page, ['change_password.php', 'logout.php', 'login.php'], true)) {
        $sayyar_is_ajax = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
        if ($sayyar_is_ajax) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'يجب تغيير كلمة المرور أولاً.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!headers_sent()) { header('Location: change_password.php'); }
        else { echo '<script>location.replace("change_password.php");</script>'; }
        exit;
    }
}
?>
