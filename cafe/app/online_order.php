<?php
require_once __DIR__ . '/variant_mix_lib.php';
if (!function_exists('addons_total_limit_for')) {
    // 🔢 الحد الأقصى لمجموع الإضافات للوحدة الواحدة: حد الوعاء المختار إن وُجد، وإلا حد المنتج (0 = بلا حد)
    function addons_total_limit_for($prod, $vId) {
        $lim = max(0, intval($prod['addons_total_max'] ?? 0));
        foreach ((array)json_decode((string)($prod['vessels_json'] ?? ''), true) as $v) {
            if (is_array($v) && intval($v['inventory_id'] ?? 0) === intval($vId) && intval($v['addons_max'] ?? 0) > 0) { $lim = intval($v['addons_max']); break; }
        }
        return $lim;
    }
}
// online_order.php
// بوابة طلبات الزبائن والطلب السريع ونافذة الأوعية والإضافات والولاء المباشر - شاي سيّار
// نسخة محصنة أمنياً (CSRF/IDOR) ومزودة بنظام خصم النقاط الذكي وتسجيل الخروج

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}

// 🍽️ المنيو والطلب من الطاولة بـ QR (Pro): الرابط ?table=رمز يثبّت رقم الطاولة في جلسة الزبون
$tq_on = false;
if (isset($pdo) && is_file(__DIR__ . '/table_qr_lib.php')) {
    require_once __DIR__ . '/table_qr_lib.php';
    $tq_on = tq_allowed();
    if ($tq_on && isset($_GET['table'])) {
        if (!tq_enter($pdo, (string)$_GET['table'])) $_SESSION['error_flash'] = 'رمز الطاولة غير صالح أو تم تغييره. اطلب من الموظف الرمز الجديد.';
        header('Location: online_order.php');
        exit;
    }
    if ($tq_on && isset($_GET['leave_table'])) { unset($_SESSION['tq_table'], $_SESSION['tq_last']); header('Location: online_order.php'); exit; }
}
$tq_cur = ($tq_on && tq_mode($pdo) === 'order') ? tq_session() : null;
// 🍽️ جلسة الطاولة تتجدد مع كل نشاط، ولا تتحول الصفحة إلى طلب أونلاين بصمت إذا انتهت
$tq_expired = null;
if ($tq_cur) {
    $_SESSION['tq_table']['at'] = time();
    $_SESSION['tq_last'] = ['tenant' => CAFE_TENANT, 'no' => (int)$tq_cur['no'], 'at' => time()];
} elseif ($tq_on && tq_mode($pdo) === 'order') {
    $tl = $_SESSION['tq_last'] ?? null;
    if (is_array($tl) && ($tl['tenant'] ?? '') === CAFE_TENANT && time() - (int)($tl['at'] ?? 0) < 12 * 3600) $tq_expired = $tl;
    elseif ($tl) unset($_SESSION['tq_last']);
}
$tq_is_get_page = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !preg_grep('/^action_/', array_keys($_GET)) && empty($_GET['ajax']);
if ($tq_expired && (isset($_POST['action_submit_online_order']) || $tq_is_get_page)) {
    if (isset($_POST['action_submit_online_order'])) { header('Location: online_order.php'); exit; } // يُعرض له «امسح رمز الطاولة» ولا يُرسل كأونلاين
    $tqn = (int)$tq_expired['no'];
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>امسح رمز الطاولة</title>'
        . '<style>body{margin:0;font-family:Tahoma,Arial,sans-serif;background:#EFE3CC;color:#1F2559;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:18px;box-sizing:border-box}'
        . '.c{background:#fff;border-radius:20px;max-width:420px;width:100%;padding:28px 22px;text-align:center;box-shadow:0 10px 30px rgba(31,37,89,.18);border-top:8px solid #C8202A}'
        . '.i{font-size:64px;line-height:1}h1{font-size:21px;margin:14px 0 8px}p{color:#475569;line-height:1.8;font-size:15px;margin:0 0 14px}'
        . '.s{background:#FEF3C7;border-radius:12px;padding:12px;font-weight:bold;color:#7A5638;margin-bottom:18px}.o{color:#64748B;font-size:13px}.o a{color:#1D4ED8}</style></head><body><div class="c">'
        . '<div class="i">📷🍽️</div><h1>امسح رمز الطاولة مرة أخرى</h1>'
        . '<p>انتهت جلسة الطاولة' . ($tqn ? ' رقم <b>' . $tqn . '</b>' : '') . ' على جوالك. حتى يصل طلبك إلى طاولتك ويُحضَّر للجلوس داخل المقهى، امسح رمز QR الموجود على الطاولة بكاميرا الجوال.</p>'
        . '<div class="s">📌 الرمز ملصق على طاولتك</div>'
        . '<div class="o">لست في المقهى الآن؟ <a href="online_order.php?leave_table=1">اطلب أونلاين للاستلام</a></div>'
        . '</div></body></html>';
    exit;
}
// ⭐ إخفاء «كسب نقاط الولاء» في منيو الطاولة حسب إعداد صفحة الطاولات
$tq_hide_loyalty = ($tq_cur && function_exists('tq_loyalty_visible') && !tq_loyalty_visible($pdo));

// 👑 [دالة حقن رمز الريال العُماني القياسي الموحد لشاي سيار]
if (!function_exists('get_omr_symbol')) {
    function get_omr_symbol() {
        $base_path = 'Ro/RO.svg';
        if (file_exists($base_path)) {
            $version = filemtime($base_path);
            return '<img src="' . $base_path . '?v=' . $version . '" class="omr-official-svg-icon" alt="﷼" style="height: 1.35em; width: auto; vertical-align: middle; margin-left: 4px; display: inline-block; background: transparent !important; background-color: transparent !important; border: none !important; border-radius: 0 !important; padding: 0 !important; box-shadow: none !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;">';
        } else {
            return '<span style="font-weight:bold; font-size:12px; margin-left:3px; color:#B82929; background: transparent !important; border: none !important;">ريال</span>';
        }
    }
}

// 📞 دالة تطبيع وتنظيف رقم الهاتف العُماني القياسي
function normalize_omani_phone($rawPhone) {
    $clean = preg_replace('/[^0-9]/', '', (string)$rawPhone);
    if (substr($clean, 0, 3) === '968' && strlen($clean) === 11) {
        $clean = substr($clean, 3);
    }
    return $clean;
}

// 🏗️ تأمين الجداول المطلوبة وحقن الأعمدة تلقائياً
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tier_id INT DEFAULT 1,
            phone VARCHAR(50) UNIQUE NOT NULL,
            name VARCHAR(150) NOT NULL,
            wallet_balance DECIMAL(10,3) NOT NULL DEFAULT 0.000,
            total_purchases DECIMAL(10,3) NOT NULL DEFAULT 0.000,
            car_plate VARCHAR(50) NULL,
            car_model VARCHAR(100) NULL,
            car_color VARCHAR(50) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_tiers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tier_name VARCHAR(100) NOT NULL,
            min_purchase DECIMAL(10,3) NOT NULL DEFAULT 0.000,
            max_discount_pct DECIMAL(5,2) NOT NULL DEFAULT 5.00
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS online_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(50) NOT NULL,
            car_plate VARCHAR(50) NULL,
            car_model VARCHAR(100) NULL,
            car_color VARCHAR(50) NULL,
            pickup_time VARCHAR(50) NOT NULL DEFAULT 'فوري',
            total_amount DECIMAL(10,3) NOT NULL,
            wallet_deduction DECIMAL(10,3) DEFAULT 0.000,
            cart_details TEXT NOT NULL,
            status ENUM('grace_period', 'pending', 'in_prep', 'ready', 'outside', 'completed', 'cancelled') NOT NULL DEFAULT 'grace_period',
            grace_expires_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    } catch (\Exception $e) {}
}

// 💵 جلب قيمة النقطة الشرائية لتسعيرها للمستخدم
$point_value_omr = 0.010;
$is_online_orders_enabled = true;
if (isset($pdo)) {
    try {
        $chkVal = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'online_orders_active'")->fetchColumn();
        if ($chkVal === '0') { $is_online_orders_enabled = false; }
        
        $ptVal = $pdo->query("SELECT point_value_omr FROM loyalty_settings WHERE id = 1")->fetchColumn();
        if ($ptVal) { $point_value_omr = floatval($ptVal); }
    } catch (\Exception $e) {}
}

// 🆕 [تفعيل فعلي] التحقق مما إذا كان فرع مُحدَّد مفتوحاً فعلياً لاستقبال طلبات الأونلاين الآن
// يتحقق من: (1) الحالة اليدوية للفرع، (2) إن كانت الجدولة التلقائية مفعّلة، هل الوقت الحالي يقع ضمن إحدى النوافذ الزمنية المُعرَّفة؟
if (!function_exists('is_branch_online_ordering_open')) {
    function is_branch_online_ordering_open($pdo, $branch_id) {
        if (!$pdo) { return ['open' => true, 'reason' => '']; } // 🛡️ فشل الاتصال: لا نمنع الطلبات بسبب خطأ تقني غير متعلق بالفرع نفسه

        try {
            $stmtStatus = $pdo->prepare("SELECT is_active, auto_schedule FROM branch_online_statuses WHERE branch_id = ? LIMIT 1");
            $stmtStatus->execute([$branch_id]);
            $statusRow = $stmtStatus->fetch(PDO::FETCH_ASSOC);

            // لا يوجد إعداد مُسجَّل لهذا الفرع بعد - نعتبره مفتوحاً افتراضياً (سلوك آمن، متوافق مع الحالة قبل وجود هذه الميزة)
            if (!$statusRow) { return ['open' => true, 'reason' => '']; }

            if (intval($statusRow['is_active']) === 0) {
                return ['open' => false, 'reason' => 'نعتذر، هذا الفرع متوقف حالياً عن استقبال الطلبات الأونلاين مؤقتاً.'];
            }

            if (intval($statusRow['auto_schedule']) === 0) {
                return ['open' => true, 'reason' => '']; // يدوي فقط، ومفعّل حالياً = مفتوح بلا قيود وقت
            }

            // 🕐 الجدولة التلقائية مفعّلة: التحقق أن الوقت الحالي يقع ضمن إحدى النوافذ الزمنية المُعرَّفة لهذا الفرع
            $stmtWindows = $pdo->prepare("SELECT window_start, window_end FROM branch_online_schedule_windows WHERE branch_id = ? ORDER BY sort_order ASC");
            $stmtWindows->execute([$branch_id]);
            $windows = $stmtWindows->fetchAll(PDO::FETCH_ASSOC);

            if (empty($windows)) { return ['open' => true, 'reason' => '']; } // جدولة مفعّلة لكن بلا نوافذ مُعرَّفة بعد - لا نمنع الطلبات احتياطاً

            $nowTime = date('H:i:s');
            foreach ($windows as $w) {
                if ($nowTime >= $w['window_start'] && $nowTime <= $w['window_end']) {
                    return ['open' => true, 'reason' => ''];
                }
            }

            // خارج كل النوافذ المُعرَّفة - نبني رسالة توضح أقرب أوقات العمل للزبون
            $windowStrs = array_map(function($w) {
                return date('h:i A', strtotime($w['window_start'])) . ' - ' . date('h:i A', strtotime($w['window_end']));
            }, $windows);
            return ['open' => false, 'reason' => 'نعتذر، هذا الفرع مغلق حالياً عن استقبال الطلبات الأونلاين. أوقات العمل: ' . implode(' | ', $windowStrs)];

        } catch (\Exception $e) {
            error_log("is_branch_online_ordering_open Error: " . $e->getMessage());
            return ['open' => true, 'reason' => '']; // 🛡️ أي خطأ تقني غير متوقع لا يجب أن يمنع الزبائن من الطلب
        }
    }
}

// 🔄 تحديث بيانات الزبون وجلب الخصم المسموح حياً من الداتابيز لتجنب التلاعب
$customer_points_omr_value = 0.000;
$customer_max_discount_pct = 5.00;

if (isset($_SESSION['customer_id']) && isset($pdo)) {
    try {
        $stmtSync = $pdo->prepare("SELECT c.wallet_balance, COALESCE(t.max_discount_pct, 5.00) AS max_discount_pct 
                                   FROM customers c LEFT JOIN customer_tiers t ON c.tier_id = t.id 
                                   WHERE c.id = ?");
        $stmtSync->execute([$_SESSION['customer_id']]);
        $syncData = $stmtSync->fetch(PDO::FETCH_ASSOC);
        
        if ($syncData) {
            $customer_max_discount_pct = floatval($syncData['max_discount_pct']);
            $customer_points_omr_value = floatval($syncData['wallet_balance']);
        }
    } catch (\Exception $e) {}
}

// 🔁 [استرجاع الطلب غير المكتمل] إذا عاد الزبون (دخول جديد، أو مسح باركود نفس الطاولة أو غيرها) وله طلب لم يكتمل،
// يُعاد لطلبه السابق مباشرة بدل البدء بطلب جديد، مع إمكانية إلغائه ما دام لم يدخل التحضير.
function oo_cookie_key(): string {
    $k = function_exists('cafe_secret') ? (string)cafe_secret('online_order_cookie_key') : '';
    if ($k === '' && function_exists('cafe_save_secret')) {
        $k = bin2hex(random_bytes(32));
        cafe_save_secret('online_order_cookie_key', $k);
        $k = (string)(cafe_secret('online_order_cookie_key') ?: $k);
    }
    return $k !== '' ? $k : hash('sha256', __FILE__ . (defined('CAFE_DB') ? json_encode(CAFE_DB) : ''));
}
function oo_cookie_sig(int $id): string {
    return substr(hash_hmac('sha256', (defined('CAFE_TENANT') ? CAFE_TENANT : '') . '|oo|' . $id, oo_cookie_key()), 0, 24);
}
function oo_cookie_set(int $id): void {
    $path = defined('CAFE_TENANT') ? '/' . CAFE_TENANT . '/' : '/';
    setcookie('sayyar_oo', $id > 0 ? $id . '.' . oo_cookie_sig($id) : '', ['expires' => $id > 0 ? time() + 86400 : time() - 3600, 'path' => $path, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
}
function oo_restore_open_order(PDO $pdo): bool {
    if (!empty($_SESSION['active_online_order'])) return false;
    $row = null;
    $open = "status NOT IN ('completed','cancelled') AND created_at >= (NOW() - INTERVAL 24 HOUR)";
    // 1) من الكوكي الموقّع على نفس الجهاز (يعمل حتى بدون تسجيل دخول)
    $ck = (string)($_COOKIE['sayyar_oo'] ?? '');
    if (preg_match('/^(\d+)\.([a-f0-9]{24})$/', $ck, $m) && hash_equals(oo_cookie_sig((int)$m[1]), $m[2])) {
        $st = $pdo->prepare("SELECT * FROM online_orders WHERE id = ? AND $open LIMIT 1");
        $st->execute([(int)$m[1]]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) oo_cookie_set(0);
    }
    // 2) من رقم الزبون المسجّل دخوله
    $known_phone = (string)($_SESSION['customer_phone'] ?? ($_SESSION['guest_phone'] ?? ''));
    if (!$row && $known_phone !== '') {
        $st = $pdo->prepare("SELECT * FROM online_orders WHERE customer_phone = ? AND $open ORDER BY id DESC LIMIT 1");
        $st->execute([$known_phone]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$row) return false;
    $oid = (int)$row['id'];
    $res_id = 0;
    try {
        $sr = $pdo->prepare("SELECT id FROM reservations WHERE notes LIKE ? OR notes LIKE ? ORDER BY id DESC LIMIT 1");
        $sr->execute(['%"online_order_id":"' . $oid . '"%', '%"online_order_id":' . $oid . '}%']);
        $res_id = (int)$sr->fetchColumn();
    } catch (\Throwable $e) {}
    $_SESSION['active_online_order'] = [
        'order_id' => $oid,
        'res_id' => $res_id,
        'branch_id' => (int)$row['branch_id'],
        'grace_expires_timestamp' => !empty($row['grace_expires_at']) ? (int)strtotime($row['grace_expires_at']) : 0,
        'cust_name' => $row['customer_name'],
        'cust_phone' => $row['customer_phone'],
        'car_plate' => $row['car_plate'] ?? null,
        'table_number' => $row['table_number'] ?? null,
        'total_amount' => (float)$row['total_amount'],
        'wallet_deduction' => (float)$row['wallet_deduction'],
        'cart_items' => json_decode((string)$row['cart_details'], true) ?: [],
        'status' => $row['status'],
        'restored' => true,
    ];
    oo_cookie_set($oid);
    return true;
}


// 👤 [بيانات زبون الطاولة على الجهاز] الاسم والرقم يُحفظان في كوكي موقّع على نفس الجهاز، ويُعرضان مباشرة عند فتح المنيو مرة أخرى
function oo_guest_sig(string $payload): string {
    return substr(hash_hmac('sha256', (defined('CAFE_TENANT') ? CAFE_TENANT : '') . '|guest|' . $payload, oo_cookie_key()), 0, 24);
}
function oo_guest_cookie_set(?string $name, ?string $phone): void {
    $path = defined('CAFE_TENANT') ? '/' . CAFE_TENANT . '/' : '/';
    $opts = ['path' => $path, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax'];
    if ($phone === null) { setcookie('sayyar_guest', '', ['expires' => time() - 3600] + $opts); return; }
    $payload = rtrim(strtr(base64_encode(json_encode(['n' => $name, 'p' => $phone], JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    setcookie('sayyar_guest', $payload . '.' . oo_guest_sig($payload), ['expires' => time() + 86400 * 365] + $opts);
}
if (empty($_SESSION['guest_phone']) && !empty($_COOKIE['sayyar_guest']) && preg_match('/^([A-Za-z0-9_-]+)\.([a-f0-9]{24})$/', (string)$_COOKIE['sayyar_guest'], $gm) && hash_equals(oo_guest_sig($gm[1]), $gm[2])) {
    $gd = json_decode((string)base64_decode(strtr($gm[1], '-_', '+/')), true);
    if (is_array($gd) && preg_match('/^[0-9]{8}$/', (string)($gd['p'] ?? ''))) {
        $_SESSION['guest_phone'] = (string)$gd['p'];
        $_SESSION['guest_name'] = mb_substr((string)($gd['n'] ?? ''), 0, 60);
    }
}

$oo_restored_notice = false;
if (isset($pdo) && $_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['action_check_live_order_status'])) {
    try { $oo_restored_notice = oo_restore_open_order($pdo); } catch (\Throwable $e) { error_log('OO restore: ' . $e->getMessage()); }
}

// 🛡️ معالجة جميع الـ POST محمية بـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF).']);
        exit;
    }

    // 🚪 تسجيل الخروج
    if (isset($_POST['action_logout_customer'])) {
        unset($_SESSION['customer_id'], $_SESSION['customer_name'], $_SESSION['customer_phone'], $_SESSION['customer_wallet']);
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => true]);
        exit;
    }

    // 👤 حفظ/مسح بيانات زبون الطاولة على هذا الجهاز
    if (isset($_POST['action_clear_guest_details'])) {
        unset($_SESSION['guest_name'], $_SESSION['guest_phone']);
        oo_guest_cookie_set(null, null);
        header('Location: online_order.php'); exit;
    }

    if (isset($_POST['action_save_guest_details']) || isset($_POST['guest_phone'])) {
        $gn = mb_substr(trim((string)($_POST['guest_name'] ?? '')), 0, 60);
        $gp = normalize_omani_phone($_POST['guest_phone'] ?? '');
        if (!preg_match('/^[0-9]{8}$/', $gp)) {
            $_SESSION['error_flash'] = 'رقم الهاتف غير صحيح، اكتب 8 أرقام.';
        } else {
            $_SESSION['guest_name'] = $gn; $_SESSION['guest_phone'] = $gp;
            oo_guest_cookie_set($gn, $gp);
        }
        header('Location: online_order.php'); exit;
    }
    // 🛜 الإشعار بالوصول للخارج (محمي بـ IDOR)
    if (isset($_POST['action_notify_arrived_outside'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (isset($_SESSION['active_online_order']) && isset($pdo)) {
            $order_id = intval($_SESSION['active_online_order']['order_id']); 
            if (!empty($_SESSION['active_online_order']['table_number'])) { echo json_encode(['success' => false, 'message' => 'طلبك على الطاولة وسيصلك إليها 🍽️']); exit; }
            try {
                $stmt = $pdo->prepare("UPDATE online_orders SET status = 'outside' WHERE id = ? AND (table_number IS NULL OR table_number = 0)");
                $stmt->execute([$order_id]);
                $_SESSION['active_online_order']['status'] = 'outside';
                echo json_encode(['success' => true, 'message' => 'تم إشعار الكاشير وطاقم المقهى بوجودك في الخارج بنجاح! 🚗☕']);
            } catch (\Exception $e) {
                echo json_encode(['success' => false, 'message' => 'خطأ أثناء التحديث.']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'لا يوجد طلب نشط صالح.']);
        }
        exit;
    }

    // 🛜 طلب الـ OTP
    if (isset($_POST['action_request_whatsapp_otp'])) {
        header('Content-Type: application/json; charset=utf-8');
        $phone = normalize_omani_phone($_POST['phone'] ?? '');

        if (strlen($phone) !== 8) {
            echo json_encode(['success' => false, 'message' => 'يرجى إدخال رقم هاتف عُماني صحيح مكون من 8 أرقام.']);
            exit;
        }

        $otp = rand(1000, 9999);
        $_SESSION['pending_otp'] = $otp;
        $_SESSION['pending_phone'] = $phone;
        $_SESSION['otp_expire_time'] = time() + 300;

        echo json_encode(['success' => true, 'message' => 'تم إنشاء رمز التحقق. (رمز التجربة المباشر: ' . $otp . ')']);
        exit;
    }

    // 🛜 التحقق من الـ OTP وتسجيل الدخول
    if (isset($_POST['action_verify_otp'])) {
        header('Content-Type: application/json; charset=utf-8');
        $user_otp = trim($_POST['otp'] ?? '');
        $cust_name = trim($_POST['customer_name'] ?? 'عميل شاي سيار');

        if (isset($_SESSION['otp_expire_time']) && time() > $_SESSION['otp_expire_time']) {
            unset($_SESSION['pending_otp'], $_SESSION['otp_expire_time']);
            echo json_encode(['success' => false, 'message' => 'انتهت صلاحية رمز التحقق. يرجى طلب رمز جديد.']);
            exit;
        }

        if (isset($_SESSION['pending_otp']) && hash_equals((string)$_SESSION['pending_otp'], $user_otp)) {
            $phone = $_SESSION['pending_phone'];

            if (isset($pdo)) {
                try {
                    $stmtCheck = $pdo->prepare("SELECT c.id, c.name, c.phone FROM customers c WHERE c.phone = ?");
                    $stmtCheck->execute([$phone]);
                    $customer = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                    if (!$customer) {
                        $stmtIns = $pdo->prepare("INSERT INTO customers (phone, name) VALUES (?, ?)");
                        $stmtIns->execute([$phone, $cust_name]);
                        $c_id = $pdo->lastInsertId();
                        $customer = ['id' => $c_id, 'phone' => $phone, 'name' => $cust_name];
                    }

                    $_SESSION['customer_id'] = $customer['id'];
                    $_SESSION['customer_name'] = $customer['name'];
                    $_SESSION['customer_phone'] = $customer['phone'];

                    unset($_SESSION['pending_otp'], $_SESSION['pending_phone'], $_SESSION['otp_expire_time']);
                    echo json_encode(['success' => true, 'message' => 'مرحباً بك! تم تسجيل دخولك بنجاح.']);
                    exit;

                } catch (\Exception $e) {
                    error_log("Online Order Customer Registration Error: " . $e->getMessage());
                    echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء إنشاء أو تسجيل حسابك، يرجى المحاولة مجدداً.']);
                    exit;
                }
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'رمز التحقق غير صحيح! حاول مجدداً.']);
            exit;
        }
    }

    // 🛠️ معالجة إلغاء الطلب
    if (isset($_POST['action_cancel_active_online_order'])) {
        if (isset($_SESSION['active_online_order'])) {
            $activeOrder = $_SESSION['active_online_order'];
            $cancel_ok = false;
            if (isset($pdo)) {
                try {
                    // يُسمح بالإلغاء في مهلة التعديل، أو ما دام الطلب لم يدخل التحضير ولم يُدفع إلكترونياً
                    $stC = $pdo->prepare("SELECT * FROM online_orders WHERE id = ? LIMIT 1");
                    $stC->execute([(int)$activeOrder['order_id']]);
                    $oRow = $stC->fetch(PDO::FETCH_ASSOC);
                    if ($oRow && in_array($oRow['status'], ['grace_period', 'pending', 'awaiting_customer_approval'], true) && ($oRow['payment_status'] ?? '') !== 'paid') {
                        $pdo->beginTransaction();
                        $upd = $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ? AND status IN ('grace_period','pending','awaiting_customer_approval')");
                        $upd->execute([(int)$oRow['id']]);
                        if ($upd->rowCount() > 0) {
                            if (!empty($activeOrder['res_id'])) $pdo->prepare("DELETE FROM reservations WHERE id = ?")->execute([(int)$activeOrder['res_id']]);
                            $wd = (float)$oRow['wallet_deduction'];
                            if ($wd > 0) $pdo->prepare("UPDATE customers SET wallet_balance = wallet_balance + ? WHERE phone = ? LIMIT 1")->execute([$wd, $oRow['customer_phone']]);
                            $cancel_ok = true;
                        }
                        $pdo->commit();
                    }
                } catch (\Exception $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('OO cancel: ' . $e->getMessage()); }
            }
            if (!$cancel_ok) {
                $_SESSION['error_flash'] = 'لا يمكن إلغاء الطلب الآن لأنه دخل مرحلة التحضير أو تم دفعه. تواصل مع الكاشير.';
                header("Location: online_order.php");
                exit;
            }
            unset($_SESSION['active_online_order']);
            oo_cookie_set(0);
        }
        header("Location: online_order.php?order_cancelled=1");
        exit;
    }

    // 🛠️ [إيقاف الطلب للتعديل] يُستدعى عند ضغط الزبون على "التعديل" قبل انتهاء فترة السماح
    // 🛡️ نفس منطق الإلغاء بالضبط، لكن يُرجع JSON بدل التوجيه، ويُستخدم لإيقاف الطلب فوراً قبل السماح بالتعديل عليه
    if (isset($_POST['action_cancel_for_edit'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (isset($_SESSION['active_online_order'])) {
            $activeOrder = $_SESSION['active_online_order'];
            if (time() > $activeOrder['grace_expires_timestamp']) {
                // انتهت فترة السماح فعلاً؛ الطلب قد يكون بدأ التجهيز بالفعل، لا يمكن إيقافه للتعديل
                echo json_encode(['status' => 'error', 'message' => 'انتهت مهلة التعديل على هذا الطلب، لم يعد بالإمكان إيقافه.']);
                exit;
            }
            if (isset($pdo)) {
                try {
                    $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ?")->execute([$activeOrder['order_id']]);
                    $pdo->prepare("DELETE FROM reservations WHERE id = ?")->execute([$activeOrder['res_id']]);
                } catch (\Exception $e) {
                    error_log("Online Order Cancel-For-Edit Error: " . $e->getMessage());
                }
            }
            $cartItemsForEdit = $activeOrder['cart_items'] ?? [];
            unset($_SESSION['active_online_order']);
            echo json_encode(['status' => 'success', 'cart_items' => $cartItemsForEdit]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'لا يوجد طلب نشط قابل للتعديل.']);
        }
        exit;
    }

    // ✅ [موافقة الزبون على المتابعة بالأصناف المتوفرة فقط] بعد إبلاغ الكاشير بنقص بعض الأصناف
    if (isset($_POST['action_approve_partial_order'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (!isset($_SESSION['active_online_order']) || !isset($pdo)) {
            echo json_encode(['status' => 'error', 'message' => 'لا يوجد طلب نشط.']);
            exit;
        }
        $order_id = intval($_SESSION['active_online_order']['order_id']);
        try {
            $stmt = $pdo->prepare("SELECT cart_details, unavailable_items_json, wallet_deduction FROM online_orders WHERE id = ? LIMIT 1");
            $stmt->execute([$order_id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                echo json_encode(['status' => 'error', 'message' => 'الطلب غير موجود.']);
                exit;
            }

            $originalWalletDed = floatval($row['wallet_deduction'] ?? 0);
            $cartItems = json_decode($row['cart_details'], true) ?? [];
            $unavailableNames = json_decode($row['unavailable_items_json'] ?? '[]', true) ?? [];

            $filteredCart = array_values(array_filter($cartItems, function($ci) use ($unavailableNames) {
                return !in_array(strval($ci['product_name'] ?? ''), $unavailableNames, true);
            }));

            if (empty($filteredCart)) {
                // 🛡️ كل الأصناف غير متوفرة: يُعامل تلقائياً كإلغاء كامل للطلب، مع إرجاع كامل مبلغ المحفظة المخصوم
                $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ?")->execute([$order_id]);
                if ($originalWalletDed > 0 && isset($_SESSION['customer_id'])) {
                    $pdo->prepare("UPDATE customers SET wallet_balance = wallet_balance + ? WHERE id = ?")->execute([$originalWalletDed, $_SESSION['customer_id']]);
                }
                if (!empty($_SESSION['active_online_order']['res_id'])) {
                    $pdo->prepare("DELETE FROM reservations WHERE id = ?")->execute([$_SESSION['active_online_order']['res_id']]);
                }
                unset($_SESSION['active_online_order']);
                echo json_encode(['status' => 'cancelled', 'message' => 'للأسف كل أصناف طلبك غير متوفرة حالياً، تم إلغاء الطلب بالكامل وإرجاع أي مبلغ مخصوم من محفظتك.']);
                exit;
            }

            $newTotal = 0.000;
            foreach ($filteredCart as $ci) {
                $newTotal += floatval($ci['price'] ?? 0) * intval($ci['quantity'] ?? $ci['qty'] ?? 1);
            }
            $walletDed = $originalWalletDed;
            if ($walletDed > $newTotal) { $walletDed = $newTotal; }
            $finalTotal = $newTotal - $walletDed;

            // 🛡️ إرجاع الفرق لمحفظة الزبون إن كان الخصم الجديد أقل من المخصوم أصلاً (بسبب استبعاد أصناف غير متوفرة)
            $refundToWallet = $originalWalletDed - $walletDed;
            if ($refundToWallet > 0 && isset($_SESSION['customer_id'])) {
                $pdo->prepare("UPDATE customers SET wallet_balance = wallet_balance + ? WHERE id = ?")->execute([$refundToWallet, $_SESSION['customer_id']]);
            }

            $newCartJson = json_encode($filteredCart, JSON_UNESCAPED_UNICODE);
            $stmtUpd = $pdo->prepare("UPDATE online_orders SET cart_details = ?, total_amount = ?, wallet_deduction = ?, status = 'pending', unavailable_items_json = NULL WHERE id = ?");
            $stmtUpd->execute([$newCartJson, $finalTotal, $walletDed, $order_id]);

            $_SESSION['active_online_order']['status'] = 'pending';
            $_SESSION['active_online_order']['cart_items'] = $filteredCart;
            $_SESSION['active_online_order']['total_amount'] = $finalTotal;

            echo json_encode(['status' => 'success', 'message' => 'تم تأكيد طلبك بالأصناف المتوفرة، جاري إعداده الآن! ☕']);
        } catch (\Exception $e) {
            error_log("Online Order Approve-Partial Error: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء تأكيد الطلب.']);
        }
        exit;
    }

    // ✏️ [إعادة إرسال طلب مُعدَّل بسبب نقص الأصناف] يحدّث نفس صف الطلب الأصلي (نفس رقم الطلب) بالسلة المعدَّلة ويرسله مباشرة للكاشير دون انتظار
    if (isset($_POST['action_resubmit_edited_order'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (!isset($_SESSION['active_online_order']) || !isset($pdo)) {
            echo json_encode(['status' => 'error', 'message' => 'لا يوجد طلب نشط.']);
            exit;
        }

        $order_id = intval($_SESSION['active_online_order']['order_id']);
        $cart_json_raw = $_POST['cart_items_json'] ?? '[]';
        $raw_cart_items = json_decode($cart_json_raw, true) ?? [];

        if (empty($raw_cart_items)) {
            echo json_encode(['status' => 'error', 'message' => 'السلة فارغة، أضف صنفاً واحداً على الأقل.']);
            exit;
        }

        // 🛡️ إعادة التحقق الصارم من الأصناف والأسعار من قاعدة البيانات (بدون أي ثقة بأسعار العميل)
        $verified_cart_items = [];
        $server_calculated_total = 0.000;
        try {
            $stmtAllProducts = $pdo->query("SELECT * FROM system_products");
            $dbProducts = $stmtAllProducts->fetchAll(PDO::FETCH_ASSOC);
            $productsMap = [];
            foreach ($dbProducts as $dp) { $productsMap[$dp['name_ar']] = $dp; }

            // 🆕 [عروض الأونلاين] نفس منطق تطبيق العرض النشط، لضمان عدم فقدان الخصم عند تعديل الطلب
            $edit_branch_id = intval($_SESSION['active_online_order']['branch_id'] ?? 1);
            $active_online_offer = null;
            $active_online_offer_included_ids = [];
            try {
                $now_dt_offer = date('Y-m-d H:i:s');
                $stmtOff = $pdo->prepare("SELECT * FROM system_offers 
                                          WHERE (branch_id = ? OR branch_id = 0) 
                                            AND status = 'active' 
                                            AND offer_scope IN ('online_only','both')
                                            AND (start_datetime IS NULL OR start_datetime <= ?) 
                                            AND (end_datetime IS NULL OR end_datetime >= ?) 
                                          ORDER BY (branch_id != 0) DESC, id DESC LIMIT 1");
                $stmtOff->execute([$edit_branch_id, $now_dt_offer, $now_dt_offer]);
                $active_online_offer = $stmtOff->fetch(PDO::FETCH_ASSOC);
                if ($active_online_offer && !empty($active_online_offer['included_products_json'])) {
                    $decOff = json_decode($active_online_offer['included_products_json'], true);
                    if (is_array($decOff)) { $active_online_offer_included_ids = array_map('intval', $decOff); }
                }
            } catch (\Exception $e) {}

            foreach ($raw_cart_items as $ci) {
                $pName = trim($ci['product_name'] ?? '');
                $reqVar = trim((string)($ci['variant_name'] ?? '')); // 🧩 الصنف المختار (جبن/لحم...)
                if ($reqVar !== '' && !isset($productsMap[$pName]) && ($vmCut = mb_strrpos($pName, ' — ' . $reqVar)) !== false) $pName = mb_substr($pName, 0, $vmCut); // يشمل «— مشكّلة (جبن×2…)»
                $qty   = max(1, intval($ci['quantity'] ?? $ci['qty'] ?? 1));

                if (isset($productsMap[$pName])) {
                    $dbProd = $productsMap[$pName];
                    $unitPrice = floatval($dbProd['sale_price'] ?? $dbProd['base_price'] ?? $ci['price'] ?? 0);
                    $vId = intval($ci['vessel_inventory_id'] ?? 0);
                    $vName = trim($ci['vessel_name'] ?? 'بدون وعاء');

                    if ($vId > 0 && !empty($dbProd['vessels_json'])) {
                        $vesselsArr = json_decode($dbProd['vessels_json'], true) ?? [];
                        foreach ($vesselsArr as $v) {
                            if (intval($v['inventory_id'] ?? 0) === $vId) {
                                $unitPrice = floatval($v['price'] ?? $unitPrice);
                                $vName = $v['vessel_name'] ?? $vName;
                                break;
                            }
                        }
                    }

                    $varName = ''; $varPrice = 0.000;

                    if ($reqVar !== '' && !empty($dbProd['variants_json'])) {

                        foreach ((array)json_decode($dbProd['variants_json'], true) as $dv) {

                            if (is_array($dv) && ($dv['variant_name'] ?? '') === $reqVar) { $varName = $reqVar; $varPrice = max(0, floatval($dv['price'] ?? 0)); break; }

                        }

                    }
                    $vmRes = ($varName !== '') ? vmix_clean(json_decode((string)($dbProd['variants_json'] ?? ''), true), $varName, $vId, $ci['variant_mix'] ?? null) : []; // 🧩 تشكيلة يختارها الزبون

                    $unitPrice += $varPrice;


                    $cleanAddons = [];
                    $addonsTotalCost = 0.000;
                    if (!empty($ci['selected_addons_with_qty']) && !empty($dbProd['addons_json'])) {
                        $dbAddonsArr = json_decode($dbProd['addons_json'], true) ?? [];
                        $dbAddonsMap = []; $dbAddonsMax = [];
                        foreach ($dbAddonsArr as $da) {
                            if(isset($da['addon_name'])) { $dbAddonsMap[$da['addon_name']] = floatval($da['price'] ?? 0); $dbAddonsMax[$da['addon_name']] = max(0, intval($da['max_qty'] ?? 0)); }
                        }
                        $addonsTotalLimit = addons_total_limit_for($dbProd, $vId); $addonsTotalCount = 0;
                            foreach ($ci['selected_addons_with_qty'] as $addName => $addQty) {
                            $addQty = intval($addQty);
                                if (!empty($dbAddonsMax[$addName]) && $addQty > $dbAddonsMax[$addName]) $addQty = $dbAddonsMax[$addName]; // الحد الأقصى للإضافة
                                if ($addonsTotalLimit > 0) $addQty = min($addQty, max(0, $addonsTotalLimit - $addonsTotalCount)); // الحد الأقصى لمجموع الإضافات
                            if ($addQty > 0 && isset($dbAddonsMap[$addName])) {
                                $cleanAddons[$addName] = $addQty; $addonsTotalCount += $addQty;
                                $addonsTotalCost += ($dbAddonsMap[$addName] * $addQty);
                            }
                        }
                    }

                    $finalItemPrice = $unitPrice + $addonsTotalCost;

                    // 🆕 [عروض الأونلاين] تطبيق نفس خصم العرض النشط هنا أيضاً
                    if ($active_online_offer) {
                        $prod_included_in_offer = empty($active_online_offer_included_ids) || in_array(intval($dbProd['id']), $active_online_offer_included_ids, true);
                        if ($prod_included_in_offer) {
                            $offer_pct = floatval($active_online_offer['discount_percentage']);
                            $finalItemPrice = $finalItemPrice - ($finalItemPrice * ($offer_pct / 100));
                        }
                    }

                    $server_calculated_total += ($finalItemPrice * $qty);

                    $verified_cart_items[] = [
                        'product_name' => $pName . ($varName !== '' ? ' — ' . $varName . ($vmRes['label'] ?? '') : ''),
                        'variant_mix' => $vmRes['mix'] ?? null,
                        'variant_name' => $varName,
                        'price' => $finalItemPrice,
                        'quantity' => $qty,
                        'vessel_inventory_id' => $vId,
                        'vessel_name' => $vName,
                        'selected_addons_with_qty' => $cleanAddons,
                        'product_id' => (int)($dbProd['id'] ?? 0),
                        'prep_station' => (($dbProd['prep_station'] ?? 'kitchen') === 'waiter' ? 'waiter' : 'kitchen') // 🎯 توجيه البون (مطبخ/نادل)
                    ];
                }
            }
        } catch (\Exception $e) {}

        if (empty($verified_cart_items) || $server_calculated_total <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'الأصناف المرسلة غير صالحة أو غير متوفرة بالقائمة.']);
            exit;
        }

        try {
            $stmtWallet = $pdo->prepare("SELECT wallet_deduction FROM online_orders WHERE id = ?");
            $stmtWallet->execute([$order_id]);
            $walletRow = $stmtWallet->fetch(PDO::FETCH_ASSOC);
            $originalWalletDed = floatval($walletRow['wallet_deduction'] ?? 0);

            $walletDed = $originalWalletDed;
            if ($walletDed > $server_calculated_total) { $walletDed = $server_calculated_total; }

            // 🛡️ إرجاع الفرق لمحفظة الزبون إن قلّ الخصم المسموح بعد التعديل (حذف أصناف خفّض الإجمالي)
            $refundToWallet = $originalWalletDed - $walletDed;
            if ($refundToWallet > 0 && isset($_SESSION['customer_id'])) {
                $pdo->prepare("UPDATE customers SET wallet_balance = wallet_balance + ? WHERE id = ?")->execute([$refundToWallet, $_SESSION['customer_id']]);
            }

            $newCartJson = json_encode($verified_cart_items, JSON_UNESCAPED_UNICODE);
            $stmtUpd = $pdo->prepare("UPDATE online_orders SET cart_details = ?, total_amount = ?, wallet_deduction = ?, status = 'pending', unavailable_items_json = NULL WHERE id = ?");
            $stmtUpd->execute([$newCartJson, $server_calculated_total, $walletDed, $order_id]);

            $_SESSION['active_online_order']['status'] = 'pending';
            $_SESSION['active_online_order']['cart_items'] = $verified_cart_items;
            $_SESSION['active_online_order']['total_amount'] = $server_calculated_total;
            $_SESSION['active_online_order']['wallet_deduction'] = $walletDed;

            echo json_encode(['status' => 'success', 'message' => 'تم إرسال طلبك المعدَّل بنفس رقم الطلب (#' . $order_id . ') مباشرة للكاشير!']);
        } catch (\Exception $e) {
            error_log("Online Order Resubmit-Edited Error: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء إرسال التعديل.']);
        }
        exit;
    }


    // 🛠️ إرسال الطلب واعتماد خصم النقاط بأمان سيرفري صارم
    if (isset($_POST['action_submit_online_order'])) {
        $tq_order = (($_POST['order_type'] ?? '') === 'table') ? $tq_cur : null;
        if (($_POST['order_type'] ?? '') === 'table' && !$tq_order) {
            $_SESSION['error_flash'] = 'انتهت جلسة الطاولة. امسح رمز QR على طاولتك مرة أخرى.';
            header("Location: online_order.php");
            exit;
        }
        if ($tq_order) tq_db($pdo);
        if (!$is_online_orders_enabled && !$tq_order) {
            $_SESSION['error_flash'] = "نعتذر منك، استقبال الطلبات الأونلاين متوقف حالياً.";
            header("Location: online_order.php");
            exit;
        }

        $branch_id     = $tq_order ? (int)$tq_order['branch'] : intval($_POST['branch_id'] ?? 1);

        // 🆕 [تفعيل فعلي] رفض الطلب لو كان الفرع المُستهدف مغلقاً حالياً (يدوياً أو حسب الجدولة الزمنية)
        // طلب الطاولة من داخل المقهى لا يتأثر بإيقاف/جدولة الطلب أونلاين
        $branchOpenCheck = $tq_order ? ['open' => true] : is_branch_online_ordering_open($pdo, $branch_id);
        if (!$branchOpenCheck['open']) {
            $_SESSION['error_flash'] = $branchOpenCheck['reason'];
            header("Location: online_order.php");
            exit;
        }

        // 🆕 [عروض الأونلاين] جلب العرض النشط لهذا الفرع تحديداً (بنطاق يشمل الأونلاين)، مع أولوية لعرض خاص بالفرع على عرض عام لكل الفروع
        $active_online_offer = null;
        $active_online_offer_included_ids = [];
        if (isset($pdo)) {
            try {
                $now_dt_offer = date('Y-m-d H:i:s');
                $stmtOff = $pdo->prepare("SELECT * FROM system_offers 
                                          WHERE (branch_id = ? OR branch_id = 0) 
                                            AND status = 'active' 
                                            AND offer_scope IN ('online_only','both')
                                            AND (start_datetime IS NULL OR start_datetime <= ?) 
                                            AND (end_datetime IS NULL OR end_datetime >= ?) 
                                          ORDER BY (branch_id != 0) DESC, id DESC LIMIT 1");
                $stmtOff->execute([$branch_id, $now_dt_offer, $now_dt_offer]);
                $active_online_offer = $stmtOff->fetch(PDO::FETCH_ASSOC);
                if ($active_online_offer && !empty($active_online_offer['included_products_json'])) {
                    $decOff = json_decode($active_online_offer['included_products_json'], true);
                    if (is_array($decOff)) { $active_online_offer_included_ids = array_map('intval', $decOff); }
                }
            } catch (\Exception $e) {}
        }

        $cust_name     = trim($_POST['customer_name'] ?? 'زائر أونلاين');
        $cust_phone    = normalize_omani_phone($_POST['customer_phone'] ?? '');
        $order_type    = trim($_POST['order_type'] ?? 'takeaway');
        $car_plate     = trim($_POST['car_plate'] ?? '');
        $table_no      = null;
        if ($tq_order) {
            $order_type = 'table'; $car_plate = ''; $table_no = (int)$tq_order['no'];
            if ($cust_name === '' || $cust_name === 'زائر أونلاين') $cust_name = 'طاولة ' . $table_no;
        } elseif (!in_array($order_type, ['car', 'takeaway'], true)) {
            $order_type = 'takeaway';
        }
        $cart_json_raw = $_POST['cart_items_json'] ?? '[]';
        $raw_cart_items= json_decode($cart_json_raw, true) ?? [];
        
        $requested_point_deduction_omr = floatval($_POST['points_deduction_omr'] ?? 0);

        $verified_cart_items = [];
        $server_calculated_total = 0.000;

        if (!empty($raw_cart_items) && isset($pdo)) {
            try {
                $stmtAllProducts = $pdo->query("SELECT * FROM system_products");
                $dbProducts = $stmtAllProducts->fetchAll(PDO::FETCH_ASSOC);
                $productsMap = [];
                foreach ($dbProducts as $dp) {
                    $productsMap[$dp['name_ar']] = $dp;
                }

                foreach ($raw_cart_items as $ci) {
                    $pName = trim($ci['product_name'] ?? '');
                    $reqVar = trim((string)($ci['variant_name'] ?? '')); // 🧩 الصنف المختار (جبن/لحم...)
                    if ($reqVar !== '' && !isset($productsMap[$pName]) && ($vmCut = mb_strrpos($pName, ' — ' . $reqVar)) !== false) $pName = mb_substr($pName, 0, $vmCut); // يشمل «— مشكّلة (جبن×2…)»
                    $qty   = max(1, intval($ci['quantity'] ?? $ci['qty'] ?? 1));
                    
                    if (isset($productsMap[$pName])) {
                        $dbProd = $productsMap[$pName];
                        if (!empty($dbProd['avail_json'])) { // 🕒 منتج خارج وقت توفره
                            require_once __DIR__ . '/avail_lib.php';
                            if (!av_is_open($dbProd['avail_json'])) { if (ob_get_length()) ob_clean(); echo json_encode(['status' => 'error', 'message' => '🕒 «' . $dbProd['name_ar'] . '» غير متوفر الآن (' . av_label($dbProd['avail_json']) . '). احذفه من السلة وأعد الإرسال.'], JSON_UNESCAPED_UNICODE); exit; }
                        }
                        $unitPrice = floatval($dbProd['sale_price'] ?? $dbProd['base_price'] ?? $ci['price'] ?? 0);
                        $vId = intval($ci['vessel_inventory_id'] ?? 0);
                        $vName = trim($ci['vessel_name'] ?? 'بدون وعاء');

                        if ($vId > 0 && !empty($dbProd['vessels_json'])) {
                            $vesselsArr = json_decode($dbProd['vessels_json'], true) ?? [];
                            foreach ($vesselsArr as $v) {
                                if (intval($v['inventory_id'] ?? 0) === $vId) {
                                    $unitPrice = floatval($v['price'] ?? $unitPrice);
                                    $vName = $v['vessel_name'] ?? $vName;
                                    break;
                                }
                            }
                        }

                        $varName = ''; $varPrice = 0.000;

                        if ($reqVar !== '' && !empty($dbProd['variants_json'])) {

                            foreach ((array)json_decode($dbProd['variants_json'], true) as $dv) {

                                if (is_array($dv) && ($dv['variant_name'] ?? '') === $reqVar) { $varName = $reqVar; $varPrice = max(0, floatval($dv['price'] ?? 0)); break; }

                            }

                        }
                    $vmRes = ($varName !== '') ? vmix_clean(json_decode((string)($dbProd['variants_json'] ?? ''), true), $varName, $vId, $ci['variant_mix'] ?? null) : []; // 🧩 تشكيلة يختارها الزبون

                        $unitPrice += $varPrice;


                        $cleanAddons = [];
                        $addonsTotalCost = 0.000;
                        if (!empty($ci['selected_addons_with_qty']) && !empty($dbProd['addons_json'])) {
                            $dbAddonsArr = json_decode($dbProd['addons_json'], true) ?? [];
                            $dbAddonsMap = []; $dbAddonsMax = [];
                            foreach ($dbAddonsArr as $da) { 
                                if(isset($da['addon_name'])) {
                                    $dbAddonsMap[$da['addon_name']] = floatval($da['price'] ?? 0); $dbAddonsMax[$da['addon_name']] = max(0, intval($da['max_qty'] ?? 0)); 
                                }
                            }

                            $addonsTotalLimit = addons_total_limit_for($dbProd, $vId); $addonsTotalCount = 0;
                            foreach ($ci['selected_addons_with_qty'] as $addName => $addQty) {
                                $addQty = intval($addQty);
                                if (!empty($dbAddonsMax[$addName]) && $addQty > $dbAddonsMax[$addName]) $addQty = $dbAddonsMax[$addName]; // الحد الأقصى للإضافة
                                if ($addonsTotalLimit > 0) $addQty = min($addQty, max(0, $addonsTotalLimit - $addonsTotalCount)); // الحد الأقصى لمجموع الإضافات
                                if ($addQty > 0 && isset($dbAddonsMap[$addName])) {
                                    $cleanAddons[$addName] = $addQty; $addonsTotalCount += $addQty;
                                    $addonsTotalCost += ($dbAddonsMap[$addName] * $addQty);
                                }
                            }
                        }

                        $finalItemPrice = $unitPrice + $addonsTotalCost;

                        // 🆕 [عروض الأونلاين] تطبيق خصم العرض النشط إن كان هذا المنتج مشمولاً به (قائمة فارغة = يشمل كل المنتجات)
                        $offer_discount_applied_pct = 0.00;
                        if ($active_online_offer) {
                            $prod_included_in_offer = empty($active_online_offer_included_ids) || in_array(intval($dbProd['id']), $active_online_offer_included_ids, true);
                            if ($prod_included_in_offer) {
                                $offer_discount_applied_pct = floatval($active_online_offer['discount_percentage']);
                                $finalItemPrice = $finalItemPrice - ($finalItemPrice * ($offer_discount_applied_pct / 100));
                            }
                        }

                        $server_calculated_total += ($finalItemPrice * $qty);

                        $verified_cart_items[] = [
                            'product_name' => $pName . ($varName !== '' ? ' — ' . $varName . ($vmRes['label'] ?? '') : ''),
                        'variant_mix' => $vmRes['mix'] ?? null,
                        'variant_name' => $varName,
                            'price' => $finalItemPrice,
                            'quantity' => $qty,
                            'vessel_inventory_id' => $vId,
                            'vessel_name' => $vName,
                            'selected_addons_with_qty' => $cleanAddons,
                            'product_id' => (int)($dbProd['id'] ?? 0),
                            'prep_station' => (($dbProd['prep_station'] ?? 'kitchen') === 'waiter' ? 'waiter' : 'kitchen') // 🎯 توجيه البون (مطبخ/نادل)
                        ];
                    }
                }
            } catch (\Exception $e) {}
        }

        if (!empty($verified_cart_items) && $server_calculated_total > 0 && isset($pdo)) {
            try {
                // 🔔 تجهيز عمود موظف الطاولة قبل فتح المعاملة (تعديل الجدول داخلها ينهيها ويُظهر خطأ للزبون)
                if (!empty($_SESSION['user_id']) && is_file(__DIR__ . '/staff_table_orders_lib.php')) { require_once __DIR__ . '/staff_table_orders_lib.php'; sto_ensure($pdo); }
                $pdo->beginTransaction();

                // 🛡️ التحقق الصارم من صحة خصم المحفظة
                $final_deduction_omr = 0.000;
                if ($requested_point_deduction_omr > 0 && isset($_SESSION['customer_id'])) {
                    $stmtLock = $pdo->prepare("SELECT wallet_balance, COALESCE(t.max_discount_pct, 5.00) AS max_discount_pct FROM customers c LEFT JOIN customer_tiers t ON c.tier_id = t.id WHERE c.id = ? FOR UPDATE");
                    $stmtLock->execute([$_SESSION['customer_id']]);
                    $cData = $stmtLock->fetch(PDO::FETCH_ASSOC);

                    if ($cData) {
                        $actual_value_omr = floatval($cData['wallet_balance']);
                        $max_pct = floatval($cData['max_discount_pct']);

                        $allowedMaxByTier = $server_calculated_total * ($max_pct / 100);
                        $absoluteLimit = min($actual_value_omr, $allowedMaxByTier);

                        $final_deduction_omr = min($requested_point_deduction_omr, $absoluteLimit);

                        if ($final_deduction_omr > 0) {
                            $stmtDed = $pdo->prepare("UPDATE customers SET wallet_balance = wallet_balance - ? WHERE id = ?");
                            $stmtDed->execute([$final_deduction_omr, $_SESSION['customer_id']]);
                        }
                    }
                }

                $grace_expires = date('Y-m-d H:i:s', strtotime('+30 seconds'));
                $grace_expires_ts = time() + 30;
                $initial_order_status = 'grace_period';
                // 🪑 طلب الطاولة يصل للكاشير فوراً بدون مهلة الـ30 ثانية (يبقى إلغاؤه متاحاً ما دام لم يُقبل)
                if (!empty($table_no)) {
                    $grace_expires = date('Y-m-d H:i:s');
                    $grace_expires_ts = time();
                    $initial_order_status = 'pending';
                }

                $verified_json_payload = json_encode($verified_cart_items, JSON_UNESCAPED_UNICODE);

                // 🛑 منع تكرار الطلب بنفس الضغطة (ضغط مزدوج أو إعادة إرسال النموذج): رمز لكل سلة + نفس المحتوى خلال 90 ثانية
                $sub_nonce = preg_replace('/[^a-z0-9]/i', '', (string)($_POST['order_nonce'] ?? ''));
                $dupId = ($sub_nonce !== '' && isset($_SESSION['used_order_nonces'][$sub_nonce])) ? (int)$_SESSION['used_order_nonces'][$sub_nonce] : 0;
                if (!$dupId && ($table_no || $cust_phone !== '')) {
                    $dq = $pdo->prepare("SELECT id FROM online_orders WHERE branch_id = ? AND cart_details = ? AND status <> 'cancelled' AND created_at >= NOW() - INTERVAL 90 SECOND AND " . ($table_no ? 'table_number = ?' : 'customer_phone = ?') . " ORDER BY id DESC LIMIT 1");
                    $dq->execute([$branch_id, $verified_json_payload, $table_no ? $table_no : $cust_phone]);
                    $dupId = (int)$dq->fetchColumn();
                }
                if ($dupId) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    header("Location: online_order.php?order_success=1");
                    exit;
                }

                if ($table_no) {
                    $stmtOnline = $pdo->prepare("INSERT INTO online_orders (branch_id, customer_name, customer_phone, car_plate, table_number, pickup_time, total_amount, wallet_deduction, cart_details, status, grace_expires_at) VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtOnline->execute([$branch_id, $cust_name, $cust_phone, $table_no, 'طاولة ' . $table_no, $server_calculated_total, $final_deduction_omr, $verified_json_payload, $initial_order_status, $grace_expires]);
                } else {
                    $stmtOnline = $pdo->prepare("INSERT INTO online_orders (branch_id, customer_name, customer_phone, car_plate, pickup_time, total_amount, wallet_deduction, cart_details, status, grace_expires_at) VALUES (?, ?, ?, ?, 'فوري', ?, ?, ?, ?, ?)");
                    $stmtOnline->execute([$branch_id, $cust_name, $cust_phone, $car_plate, $server_calculated_total, $final_deduction_omr, $verified_json_payload, $initial_order_status, $grace_expires]);
                }
                $online_id = $pdo->lastInsertId();
                if ($sub_nonce !== '') { $_SESSION['used_order_nonces'][$sub_nonce] = (int)$online_id; $_SESSION['used_order_nonces'] = array_slice($_SESSION['used_order_nonces'], -20, null, true); }

                // ⭐ ربط الطلب بحساب الزبون برقمه حتى يكسب نقاط الولاء عند إتمام الدفع في الكاشير
                $meta_cust_id = 0;
                if (preg_match('/^[0-9]{8}$/', (string)$cust_phone)) {
                    if (!empty($_SESSION['customer_id']) && (string)($_SESSION['customer_phone'] ?? '') === (string)$cust_phone) {
                        $meta_cust_id = (int)$_SESSION['customer_id'];
                    } else {
                        $stFc = $pdo->prepare("SELECT id FROM customers WHERE phone = ? LIMIT 1");
                        $stFc->execute([$cust_phone]);
                        $meta_cust_id = (int)$stFc->fetchColumn();
                        if (!$meta_cust_id) {
                            $pdo->prepare("INSERT INTO customers (phone, name) VALUES (?, ?)")->execute([$cust_phone, mb_substr($cust_name, 0, 100)]);
                            $meta_cust_id = (int)$pdo->lastInsertId();
                        }
                    }
                }
                // 🔔 طلب أنشأه موظف مسجّل دخوله من نفس الجهاز: يُربط به لتنبيهه إن لم يكتمل
                if (!empty($_SESSION['user_id']) && is_file(__DIR__ . '/staff_table_orders_lib.php')) {
                    require_once __DIR__ . '/staff_table_orders_lib.php';
                    try { $pdo->prepare("UPDATE online_orders SET staff_user_id = ? WHERE id = ?")->execute([(int)$_SESSION['user_id'], (int)$online_id]); } catch (\Throwable $e) {}
                }

                $metaData = [
                    'customer_id' => $meta_cust_id,
                    'order_type' => $order_type,
                    'car_plate'  => $car_plate,
                    'table_number' => $table_no,
                    'cart_items' => $verified_cart_items,
                    'online_order_id' => $online_id
                ];
                $formatted_notes = "طلب أونلاين | META_DATA:" . json_encode($metaData, JSON_UNESCAPED_UNICODE) . " | END";

                $stmtRes = $pdo->prepare("INSERT INTO reservations (branch_id, customer_name, customer_phone, reservation_date, reservation_time, notes, status) VALUES (?, ?, ?, CURDATE(), DATE_FORMAT(NOW(), '%H:%i'), ?, 'pending')");
                $stmtRes->execute([$branch_id, $cust_name, $cust_phone, $formatted_notes]);
                $res_id = $pdo->lastInsertId();

                if ($pdo->inTransaction()) $pdo->commit();

                $_SESSION['active_online_order'] = [
                    'order_id' => $online_id,
                    'res_id' => $res_id,
                    'branch_id' => $branch_id,
                    'grace_expires_timestamp' => $grace_expires_ts,
                    'cust_name' => $cust_name,
                    'cust_phone' => $cust_phone,
                    'car_plate' => $car_plate,
                    'table_number' => $table_no,
                    'total_amount' => $server_calculated_total,
                    'wallet_deduction' => $final_deduction_omr,
                    'cart_items' => $verified_cart_items,
                    'status' => $initial_order_status
                ];
                oo_cookie_set((int)$online_id);

                // 🔔 إشعار جوال للموظفين المداومين الآن حسب جدول الدوام المعتمد (حتى لو النظام مغلق عندهم)
                if (is_file(__DIR__ . '/staff_schedule_lib.php')) {
                    try {
                        require_once __DIR__ . '/staff_schedule_lib.php';
                        if ($table_no) {
                            // 🍽️ طلب الطاولة: إشعار لمداومي الفرع مع زر «✋ قبول» (ويُعاد بعد دقيقة إن لم يقبله أحد)
                            require_once __DIR__ . '/table_order_lib.php';
                            to_ensure($pdo);
                            to_push_later($pdo, (int)$branch_id, to_order_payload((int)$online_id, (string)$cust_name, (float)$server_calculated_total, (string)$table_no));
                        } else {
                            ss_order_push_later($pdo, (int)$branch_id, (int)$online_id, (string)$cust_name, (float)$server_calculated_total, '', (string)($car_plate ?? ''));
                        }
                    } catch (\Throwable $e) { error_log('order push: ' . $e->getMessage()); }
                }

                header("Location: online_order.php?order_success=1");
                exit;

            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                $_SESSION['error_flash'] = "خطأ أثناء قيد الطلب: " . $e->getMessage();
                header("Location: online_order.php");
                exit;
            }
        } else {
            $_SESSION['error_flash'] = "السلة فارغة أو الأصناف غير صالحة.";
            header("Location: online_order.php");
            exit;
        }
    }
}

// 🛜 التحقق المباشر من الحالة
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action_check_live_order_status'])) {
    header('Content-Type: application/json; charset=utf-8');
    
    if (isset($_SESSION['active_online_order']) && isset($pdo)) {
        $order_id = intval($_SESSION['active_online_order']['order_id']);
        $stmt = $pdo->prepare("SELECT * FROM online_orders WHERE id = ? LIMIT 1");
        $stmt->execute([$order_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $_SESSION['active_online_order']['status'] = $row['status'];
            // 🛡️ [تنظيف تلقائي] عند اكتمال الطلب أو إلغائه، نظّف الجلسة فوراً حتى يبدأ الطلب التالي برقم جديد ونظيف تماماً
            $isTerminalStatus = in_array($row['status'], ['completed', 'cancelled'], true);

            $responsePayload = ['success' => true, 'status' => $row['status'], 'terminal' => $isTerminalStatus, 'table' => intval($row['table_number'] ?? 0)];

            // ⚠️ عند وجود أصناف غير متوفرة يبعثها الكاشير، نرفق تفاصيلها للزبون ليختار
            if ($row['status'] === 'awaiting_customer_approval') {
                $cartItemsForApproval = json_decode($row['cart_details'], true) ?? [];
                $unavailableNamesForApproval = json_decode($row['unavailable_items_json'] ?? '[]', true) ?? [];
                $responsePayload['cart_items'] = $cartItemsForApproval;
                $responsePayload['unavailable_items'] = $unavailableNamesForApproval;
            }

            if ($isTerminalStatus) {
                unset($_SESSION['active_online_order']);
                oo_cookie_set(0);
            }
            echo json_encode($responsePayload);
            exit;
        }
    }
    echo json_encode(['success' => false]);
    exit;
}

// 📊 جلب بيانات الفروع والفئات والمنتجات للواجهة
$branches_list = [];
$categories_list = [];
$products_list = [];
$google_maps_location_url = "";

if (isset($pdo)) {
    try {
        $stmtBr = $pdo->query("SELECT id, branch_name, COALESCE(google_map_url, '') AS google_map_url FROM branches ORDER BY id ASC");
        if ($stmtBr) { $branches_list = $stmtBr->fetchAll(PDO::FETCH_ASSOC); }

        $stmtCat = $pdo->query("SELECT * FROM product_categories ORDER BY id ASC");
        if ($stmtCat) { $categories_list = $stmtCat->fetchAll(PDO::FETCH_ASSOC); }

        // 🛡️ [احتياط حرج] لو عمود show_online غير موجود بعد (لم تُفتح product_management.php بعد لإنشائه)، نرجع للاستعلام العادي بدل تعطيل الصفحة بالكامل للزبائن
        try {
            require_once __DIR__ . '/avail_lib.php'; av_ensure($pdo); // 🕒 وقت توفر المنتج
            $stmtProd = $pdo->query("SELECT * FROM system_products WHERE show_online = 1 OR show_online IS NULL ORDER BY name_ar ASC");
            if ($stmtProd) { $products_list = $stmtProd->fetchAll(PDO::FETCH_ASSOC); }
        } catch (\Exception $e) {
            $stmtProdFallback = $pdo->query("SELECT * FROM system_products ORDER BY name_ar ASC");
            if ($stmtProdFallback) { $products_list = $stmtProdFallback->fetchAll(PDO::FETCH_ASSOC); }
        }
    } catch (\Exception $e) {}

    if (empty($branches_list)) {
        $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي', 'google_map_url' => 'https://maps.google.com']];
    }
    foreach ($branches_list as $b) {
        if (!empty($b['google_map_url'])) { $google_maps_location_url = $b['google_map_url']; break; }
    }
}

// 🆕 [عروض الأونلاين] جلب كل العروض النشطة حالياً (بنطاق يشمل الأونلاين) مجمَّعة حسب الفرع، لعرضها للزبون قبل الطلب
$active_offers_by_branch = [];
if (isset($pdo)) {
    try {
        $now_dt_offer_disp = date('Y-m-d H:i:s');
        $stmtOffersDisp = $pdo->prepare("SELECT * FROM system_offers 
                                         WHERE status = 'active' 
                                           AND offer_scope IN ('online_only','both')
                                           AND (start_datetime IS NULL OR start_datetime <= ?) 
                                           AND (end_datetime IS NULL OR end_datetime >= ?) 
                                         ORDER BY id ASC");
        $stmtOffersDisp->execute([$now_dt_offer_disp, $now_dt_offer_disp]);
        $allActiveOffersDisp = $stmtOffersDisp->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allActiveOffersDisp as $offD) {
            $offBranchId = intval($offD['branch_id']);
            $includedIds = [];
            if (!empty($offD['included_products_json'])) {
                $decD = json_decode($offD['included_products_json'], true);
                if (is_array($decD)) { $includedIds = array_map('intval', $decD); }
            }
            $offerPayload = [
                'title' => $offD['offer_title'],
                'discount_pct' => floatval($offD['discount_percentage']),
                'included_ids' => $includedIds
            ];

            if ($offBranchId === 0) {
                // عرض عام لكل الفروع - يُطبَّق فقط على الفروع التي لا تملك عرضاً خاصاً بها مسبقاً
                foreach ($branches_list as $bb) {
                    if (!isset($active_offers_by_branch[$bb['id']])) { $active_offers_by_branch[$bb['id']] = $offerPayload; }
                }
            } else {
                $active_offers_by_branch[$offBranchId] = $offerPayload; // عرض خاص بفرع مُحدَّد له الأولوية دائماً
            }
        }
    } catch (\Exception $e) {}
}

$success_message = '';
$error_message = '';
if (isset($_GET['order_success'])) {
    $success_message = "🎉 تم تأكيد وإرسال طلبك بنجاح! جاري متابعة حالته لحظياً مع الكاشير والمطبخ.";
}
if (isset($_GET['order_cancelled'])) {
    $error_message = "🚫 تم إلغاء طلبك بنجاح.";
}
if (isset($_SESSION['error_flash'])) {
    $error_message = $_SESSION['error_flash'];
    unset($_SESSION['error_flash']);
}
$pay_ok_msg = '';
if (isset($_SESSION['success_flash'])) { $pay_ok_msg = (string)$_SESSION['success_flash']; unset($_SESSION['success_flash']); }
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - الطلب المباشر أونلاين ☕</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg-dark: #0E121A; --bg-main: #EFEBE3; --bg-card: #FFFFFF;
            --primary-red: #B82929; --success-green: #0F754C; --warning-orange: #D97706; --primary-blue: #1D4ED8;
            --text-dark: #222222; --border-color: #CBD5E1;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--bg-main); min-height: 100vh; color: var(--text-dark); padding-bottom: 80px; }

        #teaLoadingOverlay {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: #0E121A; z-index: 999999; display: flex; flex-direction: column;
            justify-content: center; align-items: center; transition: opacity 0.5s ease;
        }
        .loading-video-box {
            width: 130px; height: 140px; border-radius: 50%; overflow: hidden;
            border: 3px solid var(--primary-red); box-shadow: 0 0 25px rgba(184, 41, 41, 0.5);
            margin-bottom: 15px; background: #000;
        }
        .loading-video-box video { width: 100%; height: 100%; object-fit: cover; }

        .app-header { background: var(--bg-dark); color: white; padding: 12px 20px; border-bottom: 3px solid var(--primary-red); position: sticky; top: 0; z-index: 100; display: flex; justify-content: space-between; align-items: center; }
        .app-header-brand { display: flex; align-items: center; gap: 8px; }
        .app-header img { width: 36px; height: 40px; object-fit: contain; }

        .btn-location-map { background: #1E293B; color: #38BDF8; border: 1px solid #0284C7; padding: 7px 12px; border-radius: 8px; font-size: 12px; font-weight: bold; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }

        .container { max-width: 600px; margin: 0 auto; padding: 15px; }

        .categories-tabs-container { display: flex; gap: 8px; margin-bottom: 15px; overflow-x: auto; padding-bottom: 6px; width: 100%; scrollbar-width: none; }
        .categories-tabs-container::-webkit-scrollbar { display: none; }
        .category-tab-btn { background: white; border: 1px solid var(--border-color); padding: 8px 16px; border-radius: 20px; font-weight: bold; cursor: pointer; font-size: 12px; white-space: nowrap; color: var(--text-dark); transition: all 0.2s; }
        .category-tab-btn.active { background-color: var(--primary-red); color: white; border-color: var(--primary-red); }

        .grace-period-banner { background: #FEF2F2; border: 2px solid var(--primary-red); border-radius: 14px; padding: 15px; margin-bottom: 20px; text-align: center; box-shadow: 0 4px 15px rgba(184, 41, 41, 0.1); }
        .grace-timer-counter { font-size: 26px; font-weight: 800; color: var(--primary-red); margin: 6px 0; }
        .grace-actions-grid { display: flex; gap: 10px; margin-top: 10px; }
        .btn-grace-cancel { background: var(--primary-red); color: white; border: none; padding: 10px; border-radius: 8px; font-weight: bold; flex: 1; cursor: pointer; font-size: 12px; }
        .btn-grace-edit { background: var(--warning-orange); color: white; border: none; padding: 10px; border-radius: 8px; font-weight: bold; flex: 1; cursor: pointer; font-size: 12px; }

        .order-live-status-card { background: white; border-radius: 16px; padding: 18px; border: 2px solid var(--primary-blue); margin-bottom: 20px; text-align: center; box-shadow: 0 4px 18px rgba(0,0,0,0.06); }
        .status-pill-badge { display: inline-block; padding: 6px 16px; border-radius: 20px; font-weight: bold; font-size: 13px; margin-top: 6px; }
        .pill-pending { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
        .pill-in_prep { background: #E0E7FF; color: #3730A3; border: 1px solid #A5B4FC; }
        .pill-ready { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
        .pill-outside { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }

        .btn-arrived-outside-action { background: var(--success-green); color: white; border: none; padding: 14px; border-radius: 10px; font-weight: 800; font-size: 15px; width: 100%; cursor: pointer; display: flex; justify-content: center; align-items: center; gap: 8px; box-shadow: 0 0 15px rgba(15, 117, 76, 0.4); animation: pulseGreenBtn 1.2s infinite alternate; margin-top: 10px; }

        @keyframes pulseGreenBtn { 0% { transform: scale(1); } 100% { transform: scale(1.03); } }

        .branch-selector-card { background: white; border-radius: 12px; padding: 14px; border: 2px solid var(--primary-red); margin-bottom: 15px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
        .branch-selector-card label { font-size: 12px; font-weight: bold; color: var(--primary-red); display: block; margin-bottom: 6px; }
        .branch-selector-card select { width: 100%; padding: 10px; border-radius: 8px; border: 1px solid #CBD5E1; font-size: 13px; font-weight: bold; outline: none; background: #FAF9F6; }

        .quick-order-bar { background: #FEF3C7; border: 1px solid #FDE68A; border-radius: 12px; padding: 12px; margin-bottom: 15px; display: flex; justify-content: space-between; align-items: center; }
        .btn-quick-order { background: var(--warning-orange); color: white; border: none; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; display: flex; align-items: center; gap: 4px; }

        /* 🎁 شريط الولاء والنقاط */
        .user-loyalty-banner { background: linear-gradient(135deg, #1E293B, #0F172A); color: white; border-radius: 14px; padding: 15px; margin-bottom: 20px; display: flex; flex-direction:column; gap:10px; border: 1px solid var(--primary-red); box-shadow: 0 4px 15px rgba(0,0,0,0.1); }
        .loyalty-top-row { display: flex; justify-content: space-between; align-items: center; width: 100%; }
        .btn-login-trigger { background: var(--primary-red); color: white; border: none; padding: 8px 14px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 12px; }
        .btn-logout { background: transparent; border: 1px solid #CBD5E1; color: #CBD5E1; padding: 6px 12px; border-radius: 6px; font-size: 11px; cursor: pointer; display: flex; align-items: center; gap: 5px; }
        .loyalty-points-box { display: flex; align-items: center; gap: 10px; background: rgba(255,255,255,0.1); padding: 10px; border-radius: 10px; width: 100%; }
        .points-circle { background: var(--warning-orange); color: white; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: 800; font-size: 15px; }

        .prod-card-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .prod-card { background: white; border-radius: 12px; border: 1px solid #E2E8F0; padding: 12px; text-align: center; box-shadow: 0 2px 8px rgba(0,0,0,0.04); display: flex; flex-direction: column; justify-content: space-between; cursor: pointer; transition: transform 0.2s; }
        .prod-card:hover { transform: translateY(-2px); border-color: var(--primary-red); }
        .prod-card img { width: 100%; height: 80px; object-fit: cover; border-radius: 8px; margin-bottom: 8px; }
        .prod-card h4 { font-size: 13px; margin-bottom: 6px; }
        .prod-card .price { color: var(--primary-red); font-weight: bold; font-size: 13px; margin-bottom: 8px; }
        .btn-add-prod { background: var(--primary-red); color: white; border: none; padding: 8px; border-radius: 6px; font-weight: bold; cursor: pointer; font-size: 11px; width: 100%; }

        .cart-bar { position: fixed; bottom: 0; left: 0; right: 0; background: white; border-top: 2px solid var(--primary-red); padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 -4px 15px rgba(0,0,0,0.1); z-index: 99; }
        .btn-checkout { background: var(--success-green); color: white; border: none; padding: 10px 20px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 13px; }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 10000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .modal-card { background: white; width: 100%; max-width: 460px; border-radius: 16px; padding: 20px; text-align: right; max-height: 90vh; overflow-y: auto; }

        .unified-modal-card { width: 95%; max-width: 440px; background: #FAF9F5; border-radius: 20px; position: relative; padding: 22px 18px; border: 2px solid var(--primary-red); }
        /* 📱 نافذة اختيار المنتج: لا تتجاوز طول الشاشة وتتحرك لأعلى وأسفل، وزر «إضافة للسلة» ظاهر دائماً أسفلها */
        .unified-modal-card { max-height: calc(100vh - 24px); max-height: calc(100dvh - 24px); overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain; }
        #unifiedProductModal { padding: 12px; }
        #unifiedProductModal .btn-add-order { position: sticky; bottom: 0; z-index: 3; box-shadow: 0 -10px 18px #FAF9F5; }
        .unified-modal-close { position: absolute; top: 12px; left: 16px; background: none; border: none; font-size: 26px; cursor: pointer; color: #666; font-weight: bold; }
        .unified-modal-title { font-size: 18px; font-weight: 800; text-align: center; margin-bottom: 18px; color: var(--primary-red); }
        
        .section-label { font-size: 13px; font-weight: 700; color: #444; margin-bottom: 10px; text-align: right; }
        .options-grid { display: grid; gap: 8px; margin-bottom: 18px; }
        .options-grid.vessels { grid-template-columns: repeat(auto-fit, minmax(95px, 1fr)); }
        .options-grid.addons { grid-template-columns: 1fr; }
        
        .opt-btn { background: white; border: 1px solid var(--border-color); border-radius: 10px; padding: 10px 5px; text-align: center; cursor: pointer; display: flex; flex-direction: column; align-items: center; justify-content: center; transition: all 0.2s ease; }
        .opt-btn.selected { background: var(--primary-red); color: white; border-color: var(--primary-red); }
        .opt-btn .opt-name { font-size: 13px; font-weight: bold; }
        .opt-btn .opt-price { font-size: 11px; margin-top: 2px; }

        .addon-row-item { display: flex; justify-content: space-between; align-items: center; background: white; border: 1px solid var(--border-color); border-radius: 10px; padding: 8px 12px; }
        .addon-row-item.selected { border-color: var(--success-green); background: #F0FDF4; }
        .addon-qty-controls { display: flex; align-items: center; gap: 10px; background: #EFEBE3; border-radius: 15px; padding: 2px 10px; }

        .qty-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding: 0 5px; }
        .qty-controls-large { display: flex; align-items: center; gap: 15px; background: white; border-radius: 20px; padding: 4px 15px; border: 1px solid var(--border-color); }
        .qty-btn-large { background: none; border: none; font-size: 20px; cursor: pointer; color: var(--text-dark); font-weight: bold; }

        .btn-add-order { background: var(--primary-red); color: white; width: 100%; border: none; padding: 14px; border-radius: 12px; font-size: 15px; font-weight: bold; cursor: pointer; display: flex; justify-content: space-between; align-items: center; }

        .cart-table-preview { width: 100%; border-collapse: collapse; margin-bottom: 12px; font-size: 12px; }
        .cart-table-preview th { background: #FAF8F4; padding: 8px; text-align: right; border-bottom: 1px solid #CBD5E1; }
        .cart-table-preview td { padding: 8px; border-bottom: 1px solid #E2E8F0; }

        .points-deduction-input { width:100%; padding:10px; border:2px solid var(--success-green); border-radius:8px; font-weight:bold; color:var(--success-green); background:#F0FDF4; outline:none; text-align:center; }
        .omr-white-icon { filter: brightness(0) invert(1) !important; }
    </style>
</head>
<body>

<!-- توكن الحماية للـ JS -->
<input type="hidden" id="globalCsrfToken" value="<?php echo htmlspecialchars($csrf_token); ?>">

<!-- 🍵 شاشة التحميل بالفيديو -->
<div id="teaLoadingOverlay">
    <div class="loading-video-box">
        <video autoplay loop muted playsinline id="teaLoadingVideo">
            <source src="tea_loading.mp4?v=202608" type="video/mp4">
        </video>
    </div>
    <div style="color:white; font-size:14px; font-weight:bold;">شاي سيّار ☕</div>
</div>

<div class="app-header">
    <div class="app-header-brand">
        <?php if (file_exists('logo_cup.png')): ?>
            <img src="logo_cup.png" alt="شاي سيار">
        <?php endif; ?>
        <h2 style="font-size:18px; color:var(--primary-red); margin:0;">شاي سيّار</h2>
    </div>

    <!-- 📍 موقع المقهى على الخريطة -->
    <a href="<?php echo !empty($google_maps_location_url) ? htmlspecialchars($google_maps_location_url) : 'https://maps.google.com'; ?>" id="headerMapLinkBtn" target="_blank" class="btn-location-map">
        <i class="bi bi-geo-alt-fill"></i> موقع الفرع 🗺️
    </a>
</div>

<div class="container">

    <?php if ($tq_cur): ?>
        <div style="display:flex; align-items:center; gap:12px; background:#0F754C; color:#fff; border-radius:14px; padding:14px 16px; margin-bottom:16px;">
            <span style="font-size:30px;">🍽️</span>
            <span style="flex:1;"><b style="font-size:16px;">أنت على طاولة <?php echo (int)$tq_cur['no']; ?></b><br><small style="opacity:.9;">اختر طلبك وأرسله — يصل للكاشير باسم طاولتك بدون ما تنادي أحد</small></span>
        </div>
        <?php if (empty($_SESSION['customer_id']) && empty($tq_hide_loyalty)): ?>
        <div style="background:#fff; border:1px solid #E2E8F0; border-radius:14px; padding:12px 14px; margin-bottom:16px;">
            <?php if (!empty($_SESSION['guest_phone'])): ?>
                <div style="display:flex; align-items:center; gap:10px;">
                    <span style="font-size:24px;">👤</span>
                    <span style="flex:1; font-size:13px;"><b><?php echo htmlspecialchars($_SESSION['guest_name'] ?: 'عميلنا العزيز'); ?></b> — <span dir="ltr"><?php echo htmlspecialchars($_SESSION['guest_phone']); ?></span><br><small style="color:#0F754C; font-weight:bold;">⭐ نقاط الولاء لطلبك تُضاف لرقمك تلقائياً</small></span>
                    <button type="button" onclick="document.getElementById('ooGuestForm').style.display='block'; this.parentNode.style.display='none';" style="border:1px solid #E2E8F0; background:#F8FAFC; border-radius:8px; padding:6px 10px; font-size:12px; cursor:pointer; font-family:inherit;">✏️ تعديل</button>
                </div>
            <?php else: ?>
                <div style="font-size:13px; font-weight:bold; margin-bottom:4px;">⭐ أضف بياناتك واكسب نقاط الولاء</div>
                <div style="font-size:11px; color:#666; margin-bottom:8px;">تُحفظ على جهازك وتظهر مباشرة في المرة القادمة.</div>
            <?php endif; ?>
            <form method="POST" id="ooGuestForm" style="<?php echo !empty($_SESSION['guest_phone']) ? 'display:none; margin-top:8px;' : ''; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <input type="text" name="guest_name" maxlength="60" placeholder="الاسم" value="<?php echo htmlspecialchars($_SESSION['guest_name'] ?? ''); ?>" style="flex:1; min-width:120px; padding:9px; border:1px solid #E2E8F0; border-radius:8px; font-family:inherit;">
                    <input type="tel" name="guest_phone" inputmode="numeric" maxlength="12" placeholder="رقم الهاتف (8 أرقام)" required value="<?php echo htmlspecialchars($_SESSION['guest_phone'] ?? ''); ?>" style="flex:1; min-width:120px; padding:9px; border:1px solid #E2E8F0; border-radius:8px; font-family:inherit;" dir="ltr">
                </div>
                <div style="display:flex; gap:8px; margin-top:8px;">
                    <button type="submit" name="action_save_guest_details" value="1" style="flex:1; background:#0F754C; color:#fff; border:0; border-radius:8px; padding:9px; font-weight:bold; cursor:pointer; font-family:inherit;">حفظ بياناتي</button>
                    <?php if (!empty($_SESSION['guest_phone'])): ?>
                        <button type="submit" name="action_clear_guest_details" value="1" formnovalidate style="background:#fff; color:#9B1C1C; border:1px solid #E5B4B4; border-radius:8px; padding:9px 12px; cursor:pointer; font-family:inherit;">مسح من الجهاز</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (is_file(__DIR__ . '/gift_lib.php') && isset($pdo)) { require_once __DIR__ . '/gift_lib.php'; $oo_gift = gift_settings($pdo); } ?>
    <?php if (!empty($oo_gift['enabled']) && !empty($oo_gift['online_enabled'])): ?>
        <a href="gift.php" style="display:flex; align-items:center; gap:12px; background:linear-gradient(135deg, <?php echo htmlspecialchars($oo_gift['card_color']); ?>, #1b1b1b); color:#fff; border-radius:14px; padding:14px 16px; margin-bottom:16px; text-decoration:none;">
            <span style="font-size:30px;">🎁</span>
            <span style="flex:1;"><b style="font-size:15px;">أهدِ من تحب بطاقة هدية</b><br><small style="opacity:.85;">تصله على جواله أو بريده ويستخدمها حتى ينتهي رصيدها</small></span>
            <i class="bi bi-chevron-left"></i>
        </a>
    <?php endif; ?>

    <?php if (!$is_online_orders_enabled && !$tq_cur): ?>
        <div style="background:#FEE2E2; border:2px solid var(--primary-red); border-radius:14px; padding:20px; text-align:center; margin-bottom:20px;">
            <i class="bi bi-pause-circle-fill" style="font-size:36px; color:var(--primary-red);"></i>
            <h3 style="font-size:16px; color:var(--primary-red); margin-top:8px;">استقبال الطلبات الأونلاين متوقف مؤقتاً</h3>
            <p style="font-size:12px; color:#555; margin-top:4px;">نعتذر منك، تم إيقاف استقبال الطلبات عبر الموقع حالياً لتخفيف الضغط على الفروع. تسعدنا خدمتكم مباشرة بالكاونتر! ☕</p>
        </div>
    <?php endif; ?>

    <!-- ⏱️ & 🚗 شريط العداد التنازلي للتعديل/الإلغاء -->
    <?php if (isset($_SESSION['active_online_order'])): 
        $activeOrder = $_SESSION['active_online_order'];
        $remainingSeconds = $activeOrder['grace_expires_timestamp'] - time();
    ?>
        <?php if ($remainingSeconds > 0): ?>
            <div class="grace-period-banner" id="gracePeriodBannerZone">
                <div style="font-size:12px; font-weight:bold; color:#444;">⏱️ تم استلام طلبك برقم (<strong>#<?php echo htmlspecialchars($activeOrder['order_id']); ?></strong>)</div>
                <div class="grace-timer-counter" id="graceTimerDisplay"><?php echo $remainingSeconds; ?> ثانية</div>
                <div style="font-size:10px; color:#666;">يمكنك تعديل أو إلغاء الطلب قبل إقراره النهائي بالمطبخ</div>
                
                <div class="grace-actions-grid">
                    <form method="POST" action="online_order.php" style="flex:1;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                        <input type="hidden" name="action_cancel_active_online_order" value="1">
                        <button type="submit" class="btn-grace-cancel"><i class="bi bi-x-circle-fill"></i> إلغاء الطلب ❌</button>
                    </form>

                    <button type="button" class="btn-grace-edit" onclick="editActiveOrderItems()"><i class="bi bi-pencil-square"></i> التعديل على الطلب ✏️</button>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($oo_restored_notice)): ?>
            <div style="background:#EFF6FF; border:1px solid #93C5FD; color:#1E3A8A; border-radius:12px; padding:12px; margin-bottom:12px; font-size:13px; font-weight:bold; text-align:center;">
                🔁 لديك طلب سابق لم يكتمل (#<?php echo (int)$activeOrder['order_id']; ?>)<?php echo !empty($activeOrder['table_number']) ? ' — طاولة ' . (int)$activeOrder['table_number'] : ''; ?>. تمت إعادتك إليه، ويمكنك متابعته أو إلغاؤه.
            </div>
        <?php endif; ?>
        <div class="order-live-status-card" id="orderLiveStatusCardZone">
            <h4 style="font-size:13px; color:#334155;">متابعة حالة طلبك الحالي (#<?php echo htmlspecialchars($activeOrder['order_id']); ?>)</h4>
            
            <div id="liveStatusBadgeContainer">
                <span class="status-pill-badge pill-pending">⏳ قيد الاعتماد والموافقة</span>
            </div>

            <p style="font-size:11px; color:#666; margin-top:8px;" id="liveStatusDescriptionText">🎉 تم تأكيد وإرسال طلبك بنجاح! جاري متابعة حالته لحظياً مع الكاشير والمطبخ.</p>

            <?php // 💳 الدفع الإلكتروني عبر بوابة الفرع (Pro)
            $po = null; $pg = null;
            if (is_file(__DIR__ . '/pay_lib.php') && isset($pdo)) { require_once __DIR__ . '/pay_lib.php'; try { $po = pay_order($pdo, (int)$activeOrder['order_id']); $pg = $po ? pay_ready($pdo, (int)$po['branch_id']) : null; } catch (\Throwable $e) { $po = null; } }
            if ($pay_ok_msg !== ''): ?><div style="background:#DCFCE7; color:var(--success-green); padding:10px; border-radius:10px; margin-top:10px; font-weight:bold; font-size:13px;"><?php echo htmlspecialchars($pay_ok_msg); ?></div><?php endif;
            if ($po && ($po['payment_status'] ?? '') === 'paid'): ?>
                <div style="background:#DCFCE7; color:var(--success-green); padding:12px; border-radius:12px; margin-top:10px; font-weight:800;">✅ مدفوع إلكترونياً <?php echo number_format((float)$po['pay_amount'], 3); ?> ر.ع</div>
            <?php elseif ($po && $pg && !in_array($po['status'], ['cancelled', 'completed'], true)): ?>
                <form method="POST" action="pay.php" style="margin-top:10px;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="order_id" value="<?php echo (int)$po['id']; ?>">
                    <button type="submit" <?php echo $remainingSeconds > 0 ? 'disabled' : ''; ?> style="width:100%; background:#0F754C; color:#fff; border:0; border-radius:12px; padding:13px; font-weight:800; font-size:15px; cursor:pointer; <?php echo $remainingSeconds > 0 ? 'opacity:.5;' : ''; ?>">💳 ادفع الآن <?php echo number_format(pay_due($po), 3); ?> ر.ع</button>
                    <div style="font-size:11px; color:#666; margin-top:6px;"><?php echo $remainingSeconds > 0 ? 'يتاح الدفع بعد انتهاء مهلة التعديل.' : (($po['payment_status'] ?? '') === 'awaiting' ? 'إذا أكملت الدفع للتو سيظهر الطلب مدفوعاً خلال لحظات — أو اضغط للمتابعة.' : 'دفع آمن عبر بوابة المقهى، أو ادفع عند الكاشير.'); ?></div>
                </form>
            <?php endif; ?>

            <?php if ($remainingSeconds <= 0 && in_array($activeOrder['status'] ?? '', ['grace_period', 'pending', 'awaiting_customer_approval'], true)): ?>
                <form method="POST" action="online_order.php" id="ooCancelOpenOrderForm" style="margin-top:10px;" onsubmit="return confirm('هل تريد إلغاء هذا الطلب؟');">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="action_cancel_active_online_order" value="1">
                    <button type="submit" class="btn-grace-cancel" style="width:100%;"><i class="bi bi-x-circle-fill"></i> إلغاء الطلب ❌</button>
                    <div style="font-size:10px; color:#666; margin-top:4px;">متاح ما دام الطلب لم يدخل التحضير.</div>
                </form>
            <?php endif; ?>

            <div id="arrivedOutsideTriggerZone" style="display: none;">
                <button type="button" class="btn-arrived-outside-action" onclick="notifyArrivedOutside()">
                    <i class="bi bi-car-front-fill"></i> أنا في الخارج الآن 🚗 (إشعار الكاشير)
                </button>
            </div>
        </div>

        <!-- ⚠️ [بانر الموافقة على نقص الأصناف] يظهر ديناميكياً عند إبلاغ الكاشير بنقص بعض الأصناف -->
        <div id="unavailableItemsApprovalBanner" style="display:none; background:#FFF7ED; border:2px solid #FDBA74; border-radius:16px; padding:18px; margin-bottom:20px; text-align:center; box-shadow:0 4px 18px rgba(0,0,0,0.06);">
            <div style="font-size:28px; margin-bottom:6px;">😔</div>
            <p style="font-size:13px; font-weight:800; color:#9A3412; margin-bottom:10px;">نعتذر لكم لعدم توفر المنتجات الحالية في هذا الوقت</p>
            <div id="unavailableItemsListZone" style="text-align:right; font-size:12px; line-height:1.9; background:#FFFFFF; border-radius:10px; padding:12px; margin-bottom:14px;"></div>
            <div style="display:flex; gap:8px;">
                <button type="button" onclick="editOrderDueToShortage()" style="flex:1; background:var(--warning-orange); color:white; border:none; padding:11px; border-radius:10px; font-weight:bold; cursor:pointer; font-size:12px;">✏️ التعديل</button>
                <button type="button" onclick="approvePartialOrder()" style="flex:1; background:var(--success-green); color:white; border:none; padding:11px; border-radius:10px; font-weight:bold; cursor:pointer; font-size:12px;">➡️ مواصلة</button>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($success_message) && !isset($_SESSION['active_online_order'])): ?>
        <div style="background:#DCFCE7; color:var(--success-green); padding:12px; border-radius:8px; margin-bottom:15px; font-weight:bold; text-align:center; border:1px solid #86EFAC;"><?php echo $success_message; ?></div>
    <?php endif; ?>
    <?php if (!empty($error_message)): ?>
        <div style="background:#FEE2E2; color:var(--primary-red); padding:12px; border-radius:8px; margin-bottom:15px; font-weight:bold; text-align:center; border:1px solid #FCA5A5;"><?php echo $error_message; ?></div>
    <?php endif; ?>

    <!-- 📍 1. اختيار الفرع الأقرب -->
    <div class="branch-selector-card"<?php echo $tq_cur ? ' style="display:none"' : ''; ?>>
        <label><i class="bi bi-geo-alt-fill"></i> اختر الفرع الأقرب لإستلام طلبك (إلزامي) <span style="color:var(--primary-red);">*</span></label>
        <select id="mainBranchSelect" onchange="syncBranchSelection(this.value)">
            <?php foreach ($branches_list as $b): 
                if ($tq_cur && (int)$b['id'] !== (int)$tq_cur['branch']) continue; // طلب الطاولة: فرع الطاولة فقط (لأسعار وعروض الفرع الصحيحة)
                $bOpenCheck = is_branch_online_ordering_open($pdo, $b['id']);
            ?>
                <option value="<?php echo htmlspecialchars($b['id']); ?>" data-map="<?php echo htmlspecialchars($b['google_map_url']); ?>">
                    <?php echo $bOpenCheck['open'] ? '🟢' : '🔴'; ?> <?php echo htmlspecialchars($b['branch_name']); ?><?php echo $bOpenCheck['open'] ? '' : ' (مغلق حالياً)'; ?>
                </option>
            <?php endforeach; ?>
        </select>
        <!-- 🆕 [عروض الأونلاين] شارة العرض النشط للفرع المختار حالياً -->
        <div id="activeOfferBannerZone" style="display:none; background:var(--primary-red); color:white; padding:8px 12px; border-radius:8px; font-size:12px; font-weight:bold; margin-top:10px; text-align:center;"></div>
    </div>

    <!-- ⚡ خيار الطلب السريع -->
    <div class="quick-order-bar"<?php echo $tq_cur ? ' style="display:none"' : ''; ?>>
        <div>
            <strong style="font-size:13px; color:#92400E;"><i class="bi bi-lightning-charge-fill"></i> خيار الطلب السريع ⚡</strong>
            <small style="display:block; font-size:10px; color:#B45309;" id="quickOrderDescText">إدراج رقمك وسياراتك المحفوظة تلقائياً واختيار المشروبات.</small>
        </div>
        <button type="button" class="btn-quick-order"<?php echo $tq_cur ? ' hidden' : ''; ?> onclick="triggerQuickOrderProcess()" <?php echo !($is_online_orders_enabled || $tq_cur) ? 'disabled style="opacity:0.5;"' : ''; ?>>
            <i class="bi bi-rocket-takeoff-fill"></i> طلب سريع ⚡
        </button>
    </div>

    <!-- 🎁 شريط الولاء والنقاط (محدث مع الخصم) -->
    <div class="user-loyalty-banner"<?php echo !empty($tq_hide_loyalty) ? ' style="display:none"' : ''; ?>>
        <?php if (isset($_SESSION['customer_id'])): ?>
            <div class="loyalty-top-row">
                <div>
                    <h4 style="font-size:14px; color:#F8FAFC; margin-bottom:4px;">مرحباً 👋 <?php echo htmlspecialchars($_SESSION['customer_name']); ?></h4>
                    <span style="background:#DCFCE7; color:#166534; padding:3px 8px; border-radius:6px; font-size:10px; font-weight:bold;">مفعل ✅</span>
                </div>
                <button type="button" class="btn-logout" onclick="executeCustomerLogout()"><i class="bi bi-box-arrow-right"></i> خروج</button>
            </div>
            <div class="loyalty-points-box">
                <div class="points-circle"><i class="bi bi-star-fill"></i></div>
                <div>
                    <div style="font-size:12px; color:#94A3B8;">رصيد نقاطك والمحفظة</div>
                    <div style="font-size:15px; font-weight:bold; color:#FDE047;">
                        <?php echo number_format($customer_points); ?> نقطة 
                        <span style="font-size:11px; opacity:0.8;">(≈ <?php echo number_format($customer_points_omr_value, 3) . omr_sym(); ?>)</span>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="loyalty-top-row">
                <div>
                    <h4 style="font-size:13px;">🎁 كسب واستبدال نقاط الولاء!</h4>
                    <small style="color:#94A3B8; font-size:11px;">سجل دخولك برقم الواتساب للحصول على هدايا ومكافئات.</small>
                </div>
                <button type="button" class="btn-login-trigger" onclick="openLoginModal()">تسجيل الدخول 📲</button>
            </div>
        <?php endif; ?>
    </div>

    <!-- 📂 تبويبات الفئات -->
    <div class="categories-tabs-container">
        <button type="button" class="category-tab-btn active" onclick="filterProductsByCat('all', this)">⭐ الكل</button>
        <?php foreach ($categories_list as $cat): ?>
            <button type="button" class="category-tab-btn" onclick="filterProductsByCat('<?php echo htmlspecialchars(addslashes($cat['category_name'])); ?>', this)">
                📂 <?php echo htmlspecialchars($cat['category_name']); ?>
            </button>
        <?php endforeach; ?>
    </div>

    <!-- ☕ قائمة الأصناف -->
    <div class="prod-card-grid" id="productsGridZone">
        <?php foreach ($products_list as $p): 
            $price_val = floatval($p['sale_price'] ?? $p['base_price'] ?? 0);
            $img_src = !empty($p['product_image']) ? htmlspecialchars($p['product_image']) : 'product_placeholder.png';
            $cat_name = htmlspecialchars($p['category_name'] ?? 'tea');
            
            $prod_payload = array_merge($p, ["computed_final_price" => $price_val]);
        ?>
            <!-- 🛡️ تعديل هنا: استخدام data attribute بدلاً من التمرير المباشر في onclick -->
            <div class="prod-card product-item-card" data-category="<?php echo $cat_name; ?>" data-prod='<?php echo htmlspecialchars(json_encode($prod_payload, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick='handleProductClickSelectionFromAttr(this)'>
                <img src="<?php echo $img_src; ?>" onerror="this.src='product_placeholder.png'" alt="منتج">
                <h4>☕ <?php echo htmlspecialchars($p['name_ar']); ?></h4>
                <div class="price"><?php echo get_omr_symbol() . ' ' . number_format($price_val, 3); ?></div>
                <button type="button" class="btn-add-prod" <?php echo !($is_online_orders_enabled || $tq_cur) ? 'disabled style="opacity:0.5;"' : ''; ?>>➕ إضافة للطلب</button>
            </div>
        <?php endforeach; ?>
    </div>

</div>

<!-- 🛒 شريط السلة السفلي -->
<div class="cart-bar">
    <div>
        <small style="color:#666; font-size:11px; display:block;">إجمالي الأصناف المضافة:</small>
        <strong style="font-size:16px; color:var(--primary-red);" id="cartTotalDisplay"><?php echo get_omr_symbol(); ?> 0.000</strong>
    </div>
    <button type="button" class="btn-checkout" onclick="openCheckoutModal()" <?php echo !($is_online_orders_enabled || $tq_cur) ? 'disabled style="opacity:0.5; background:#666;"' : ''; ?>>معاينة السلة وتأكيد الطلب 🛒</button>
</div>

<!-- ☕ [مودال اختيار الوعاء والنوع والإضافات الموحد] -->
<div class="modal-overlay" id="unifiedProductModal">
    <div class="unified-modal-card">
        <button class="unified-modal-close" onclick="closeModalView('unifiedProductModal')">&times;</button>
        <h3 class="unified-modal-title" id="uniModalTitle">اسم المنتج</h3>

        <div id="uniModalVariantsSection" style="display:none;">

            <div class="section-label">اختر الصنف</div>

            <div class="options-grid vessels" id="uniModalVariantsGrid"></div>
            <div id="uniMixPanel" style="display:none;margin-top:10px;padding:10px;border-radius:12px;background:#FAF5FF;border:1px dashed #C4B5FD"></div>

        </div>


        <div id="uniModalVesselsSection" style="display:none;">
            <div class="section-label">اختر الوعاء / الحجم المطلوب:</div>
            <div class="options-grid vessels" id="uniModalVesselsGrid"></div>
        </div>

        <div id="uniModalAddonsSection" style="display:none;">
            <div class="section-label">الإضافات المتاحة الممكنة:</div>
            <div class="options-grid addons" id="uniModalAddonsGrid"></div>
        </div>

        <div class="qty-row">
            <div class="section-label" style="margin:0;">الكمية:</div>
            <div class="qty-controls-large">
                <button class="qty-btn-large" onclick="updateUniModalQty(1)">&plus;</button>
                <span style="font-size:18px; font-weight:bold; min-width:20px; text-align:center;" id="uniModalQtyValue">1</span>
                <button class="qty-btn-large" onclick="updateUniModalQty(-1)">&minus;</button>
            </div>
        </div>

        <button class="btn-add-order" id="uniModalSubmitBtn" onclick="submitUnifiedModal()">
            <span>إضافة للسلة 🛒</span>
            <span id="uniModalTotalPrice" style="display:flex; align-items:center; gap:4px;">0.000</span>
        </button>
        <button type="button" style="width:100%; background:none; border:none; color:#888; font-size:12px; margin-top:10px; cursor:pointer;" onclick="closeModalView('unifiedProductModal')">إلغاء</button>
    </div>
</div>

<!-- ⚡ [مودال إعداد بيانات الطلب السريع] -->
<div class="modal-overlay" id="quickSetupModal">
    <div class="modal-card">
        <h3 style="font-size:15px; color:var(--warning-orange); margin-bottom:12px;"><i class="bi bi-lightning-charge-fill"></i> بيانات الطلب السريع</h3>
        <p style="font-size:11px; color:#666; margin-bottom:15px;">الرجاء التأكد من رقم هاتفك وسيارتك ليتم حفظها وتسهيل طلباتك تلقائياً:</p>

        <div style="margin-bottom:10px;">
            <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">اسمك الكريم <span style="color:var(--primary-red);">*</span></label>
            <input type="text" id="qsName" placeholder="أدخل اسمك" style="width:100%; padding:9px; border:1px solid var(--border-color); border-radius:8px;">
        </div>

        <div style="margin-bottom:10px;">
            <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">رقم الهاتف <span style="color:var(--primary-red);">*</span></label>
            <input type="tel" id="qsPhone" placeholder="مثال: 91234567" style="width:100%; padding:9px; border:1px solid var(--border-color); border-radius:8px;">
        </div>

        <div style="margin-bottom:15px;">
            <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">تفاصيل ولون ولوحة السيارة <span style="color:var(--primary-red);">*</span></label>
            <input type="text" id="qsCarPlate" placeholder="مثال: 90812 أ ب (كامري بيضاء)" style="width:100%; padding:9px; border:1px solid var(--border-color); border-radius:8px;">
        </div>

        <button type="button" class="btn-checkout" style="width:100%; background:var(--warning-orange);" onclick="saveQuickSetupAndContinue()">اعتماد البيانات والتنقل للمشتروات ⚡</button>
        <button type="button" style="width:100%; background:none; border:none; color:#888; font-size:12px; margin-top:8px; cursor:pointer;" onclick="closeModalView('quickSetupModal')">إلغاء</button>
    </div>
</div>

<!-- 📱 [مودال تسجيل الدخول عبر الواتساب OTP] -->
<div class="modal-overlay" id="loginModal">
    <div class="modal-card">
        <h3 style="font-size:15px; color:var(--primary-red); margin-bottom:15px;"><i class="bi bi-whatsapp"></i> تسجيل الدخول عبر الواتساب</h3>
        
        <div id="otpStep1">
            <div style="margin-bottom:12px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">اسمك الكريم:</label>
                <input type="text" id="loginName" placeholder="أدخل اسمك" style="width:100%; padding:10px; border:1px solid var(--border-color); border-radius:8px;">
            </div>
            <div style="margin-bottom:15px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">رقم الهاتف (واتساب):</label>
                <input type="tel" id="loginPhone" placeholder="مثال: 91234567" style="width:100%; padding:10px; border:1px solid var(--border-color); border-radius:8px;">
            </div>
            <button type="button" class="btn-add-prod" style="width:100%; padding:10px; font-size:13px;" onclick="requestWhatsappOTP()">إرسال رمز التحقق عبر الواتساب 📲</button>
        </div>

        <div id="otpStep2" style="display:none;">
            <p style="font-size:12px; color:#555; margin-bottom:10px;">تم إرسال رمز مكون من 4 أرقام إلى واتسابك. أدخله أدناه:</p>
            <input type="number" id="inputOtpCode" placeholder="0000" style="width:100%; padding:12px; border:2px solid var(--primary-red); border-radius:8px; font-size:18px; text-align:center; font-weight:bold; margin-bottom:15px;">
            <button type="button" class="btn-add-prod" style="width:100%; padding:10px; font-size:13px; background:var(--success-green);" onclick="verifyWhatsappOTP()">تأكيد ودخول 🚀</button>
        </div>

        <button type="button" style="width:100%; background:none; border:none; color:#888; font-size:12px; margin-top:12px; cursor:pointer;" onclick="closeLoginModal()">إلغاء</button>
    </div>
</div>

<!-- 🔔 [مودال التنبيه الموحّد بنمط سيّار] يحل محل نافذة alert() الافتراضية بالمتصفح -->
<div class="modal-overlay" id="sayyarAlertModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(14,18,26,0.6); z-index:1000000; justify-content:center; align-items:center; padding:15px; backdrop-filter:blur(4px);">
    <div style="background:#FFFFFF; width:100%; max-width:380px; border-radius:20px; padding:28px 22px; text-align:center; box-shadow:0 15px 45px rgba(0,0,0,0.25); border-top:6px solid var(--primary-red);">
        <div style="font-size:46px; margin-bottom:12px;">☕</div>
        <div id="sayyarAlertMessageText" style="font-size:14px; font-weight:700; color:#222; line-height:1.7; margin-bottom:22px; white-space:pre-line;"></div>
        <button type="button" onclick="closeSayyarAlertModal()" style="width:100%; background:var(--primary-red); color:white; border:none; padding:12px; border-radius:12px; font-size:14px; font-weight:bold; cursor:pointer;">حسناً</button>
    </div>
</div>

<!-- 🛒 [مودال معاينة السلة وتأكيد الطلب مع الخصم الذكي] -->
<div class="modal-overlay" id="checkoutModal">
    <div class="modal-card">
        <h3 style="font-size:15px; color:var(--primary-red); margin-bottom:12px; border-bottom:1px dashed #DDD; padding-bottom:6px;">
            <i class="bi bi-cart-check-fill"></i> معاينة وتأكيد محتويات السلة
        </h3>

        <table class="cart-table-preview">
            <thead>
                <tr>
                    <th>الصنف والنوع</th>
                    <th style="text-align:center;">الكمية</th>
                    <th>الإجمالي</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="modalCartTableBody">
                <!-- شحن السلة بالدوم حياً -->
            </tbody>
        </table>

        <!-- 🎁 حقل خصم النقاط الذكي -->
        <?php if (isset($_SESSION['customer_id']) && $customer_points_omr_value > 0): ?>
            <div style="background:#F0FDF4; border:1px solid #86EFAC; padding:12px; border-radius:8px; margin-bottom:12px;">
                <label style="font-size:11px; font-weight:bold; color:var(--success-green); display:block; margin-bottom:6px;">
                    <i class="bi bi-gift-fill"></i> خصم من نقاط الولاء المتاحة (الحد الأقصى للمحفظة: <?php echo number_format($customer_points_omr_value, 3); ?><?php echo omr_sym(); ?>)
                </label>
                <input type="number" step="0.001" min="0" form="mainOrderForm" name="points_deduction_omr" id="inpDeductionPoints" placeholder="المبلغ المُراد خصمه..." oninput="calculateRealtimeCheckoutTotal()" onblur="calculateRealtimeCheckoutTotal()" class="points-deduction-input">
                <small style="display:block; color:var(--primary-red); font-size:10px; margin-top:4px;">* لا يمكن أن يتجاوز الخصم <?php echo $customer_max_discount_pct; ?>% من قيمة الفاتورة حسب فئتك.</small>
            </div>
        <?php endif; ?>

        <div style="background:#FAF8F4; padding:10px; border-radius:8px; border:1px solid #CBD5E1; margin-bottom:15px; display:flex; justify-content:space-between; align-items:center;">
            <strong style="font-size:12px;">صافي المبلغ المطلوب للدفع:</strong>
            <strong style="font-size:16px; color:var(--primary-red);" id="modalCartTotalDisplay"><?php echo get_omr_symbol(); ?> 0.000</strong>
        </div>

        <form id="mainOrderForm" method="POST" action="online_order.php" onsubmit="return submitOnlineOrderForm()">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="action_submit_online_order" value="1">
            <input type="hidden" name="order_nonce" id="orderNonceInput" value="<?php echo bin2hex(random_bytes(12)); ?>">
            <input type="hidden" name="cart_items_json" id="checkoutCartJson">

            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">الفرع المستهدف للإستلام <span style="color:var(--primary-red);">*</span></label>
                <select name="branch_id" id="modalBranchSelect" style="width:100%; padding:9px; border:2px solid var(--primary-red); border-radius:8px; font-weight:bold;" required>
                    <?php foreach ($branches_list as $b): if ($tq_cur && (int)$b['id'] !== (int)$tq_cur['branch']) continue; ?>
                        <option value="<?php echo htmlspecialchars($b['id']); ?>">📍 <?php echo htmlspecialchars($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">الاسم للطلب:</label>
                <input type="text" name="customer_name" id="formCustomerName" value="<?php echo htmlspecialchars($_SESSION['customer_name'] ?? (!empty($_SESSION['guest_name']) ? $_SESSION['guest_name'] : 'زائر أونلاين')); ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:6px;" required>
            </div>

            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">رقم الهاتف للتواصل:</label>
                <input type="tel" name="customer_phone" id="formCustomerPhone" value="<?php echo htmlspecialchars($_SESSION['customer_phone'] ?? ($_SESSION['guest_phone'] ?? '')); ?>" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:6px;" required>
            </div>

            <div style="margin-bottom:10px;">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">نوع الاستلام:</label>
                <select name="order_type" id="onlineOrderType" onchange="toggleOnlineCarPlate()" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:6px;">
                    <?php if ($tq_cur): ?>
                    <option value="table" selected>🍽️ على طاولتي رقم <?php echo (int)$tq_cur['no']; ?></option>
                    <?php else: ?>
                    <option value="car">🚗 خدمة السيارات (التوصيل للسيارة)</option>
                    <option value="takeaway">🛍️ سفري (استلام من الكاونتر)</option>
                    <?php endif; ?>
                </select>
            </div>

            <div style="margin-bottom:15px;" id="onlineCarPlateZone">
                <label style="font-size:11px; font-weight:bold; display:block; margin-bottom:4px;">رقم ولون لوحة السيارة:</label>
                <input type="text" name="car_plate" id="formCarPlate" placeholder="مثال: 9810 أ ب (كامري بيضاء)" style="width:100%; padding:8px; border:1px solid var(--border-color); border-radius:6px;">
            </div>

            <button type="submit" class="btn-checkout" style="width:100%; margin-top:5px;"><i class="bi bi-send-fill"></i> تأكيد وإرسال الطلب للمطبخ ☕</button>
            <button type="button" style="width:100%; background:none; border:none; color:#888; font-size:12px; margin-top:8px; cursor:pointer;" onclick="closeCheckoutModal()">إلغاء</button>
        </form>
    </div>
</div>

<script>
let cart = [];
let currentActiveOrderId = null;
let editingExistingOrderId = null;
let lastKnownCartItemsForApproval = [];
let lastKnownUnavailableForApproval = [];
const globalCsrfToken = "<?php echo htmlspecialchars($csrf_token); ?>";

// 🔔 [نافذة التنبيه الموحّدة بنمط سيّار] تحل محل alert() الافتراضية بالمتصفح
function sayyarAlert(message) {
    const modal = document.getElementById('sayyarAlertModal');
    const msgEl = document.getElementById('sayyarAlertMessageText');
    if (!modal || !msgEl) { alert(message); return; }
    msgEl.innerText = message;
    modal.style.display = 'flex';
}
function closeSayyarAlertModal() {
    const modal = document.getElementById('sayyarAlertModal');
    if (modal) modal.style.display = 'none';
}

const omrSymbolStr = '<?php echo get_omr_symbol(); ?>';

// 🆕 [عروض الأونلاين] بيانات العروض النشطة حالياً مجمَّعة حسب الفرع
const activeOffersByBranch = <?php echo json_encode($active_offers_by_branch, JSON_UNESCAPED_UNICODE); ?>;

// 🆕 يحسب السعر بعد خصم العرض النشط (إن وُجد وينطبق على هذا المنتج) للفرع المختار حالياً
function getOfferAdjustedPrice(productId, rawPrice) {
    const branchId = document.getElementById('mainBranchSelect') ? document.getElementById('mainBranchSelect').value : null;
    if (!branchId || !activeOffersByBranch[branchId]) return rawPrice;

    const offer = activeOffersByBranch[branchId];
    const included = offer.included_ids || [];
    const isIncluded = included.length === 0 || included.includes(parseInt(productId));
    if (!isIncluded) return rawPrice;

    return rawPrice - (rawPrice * (offer.discount_pct / 100));
}

// 🆕 يعرض شارة العرض النشط للفرع المختار حالياً (إن وُجد)
function renderActiveOfferBanner() {
    const branchId = document.getElementById('mainBranchSelect') ? document.getElementById('mainBranchSelect').value : null;
    const bannerEl = document.getElementById('activeOfferBannerZone');
    if (!bannerEl) return;

    if (branchId && activeOffersByBranch[branchId]) {
        const offer = activeOffersByBranch[branchId];
        bannerEl.innerHTML = '🎉 عرض نشط الآن: <strong>' + escapeHtml(offer.title) + '</strong> - خصم ' + offer.discount_pct.toFixed(0) + '%';
        bannerEl.style.display = 'block';
    } else {
        bannerEl.style.display = 'none';
    }
}
const omrSymbolWhiteStr = '<img src="Ro/RO.svg" class="omr-official-svg-icon omr-white-icon" alt="﷼" style="height: 1.35em; width: auto; vertical-align: middle; margin-left: 4px; display: inline-block;">';

// 💵 متغيرات الولاء للمحاسبة الأمامية الحية
const customerMaxDiscountPct = <?php echo $customer_max_discount_pct; ?>;
const customerAvailablePointsOmr = <?php echo $customer_points_omr_value; ?>;
let currentCartGrossTotal = 0.000;

let uniActiveProduct = null;
let uniActiveVesselId = null;
let uniActiveVesselName = "";
let uniActiveVesselPrice = 0;
// 🪑🌐 توفر الوعاء (من «إدارة المنتجات»): طلب الطاولة يعرض المتاح داخل المقهى، والطلب الأونلاين يعرض المتاح أونلاين (وليس «داخل المقهى فقط»)
const SAYYAR_VESSEL_CTX = <?php echo json_encode(!empty($tq_cur) ? 'dine_in' : 'online'); ?>;
function sayyarVesselAvailable(v) {
    const a = v && v.availability; if (!a || typeof a !== 'object') return true;
    if (SAYYAR_VESSEL_CTX === 'dine_in') return !!a.dine_in;
    return !!a.online && !a.dine_in_only;
}
let uniActiveVariants = []; let uniActiveVariantName = ""; let uniActiveVariantPrice = 0; // 🧩 الصنف المختار
// 🧩 «تشكيلة يختارها الزبون» (مثل سمبوسة مشكّلة): تحديد القطع من أصناف المنتج الأخرى — اختياري، وبدونه تبقى مشكّلة عادية
let uniMixVar = null; let uniMix = {};
function uniMixComps() { return (uniActiveVariants || []).filter(v => v && v.variant_name && !v.mix); }
function uniMixN() {
    if (!uniMixVar) return 0;
    const q = uniMixVar.qty || {}; const k = String(parseInt(uniActiveVesselId || 0, 10) || 0);
    const raw = (q[k] !== undefined && q[k] !== '') ? q[k] : (q['0'] || 0);
    return Math.round(parseFloat(raw) || 0);
}
function uniMixSum() { let s = 0; for (const k in uniMix) s += uniMix[k] || 0; return s; }
function uniMixRender() {
    const el = document.getElementById('uniMixPanel'); if (!el) return;
    const n = uniMixN(), comps = uniMixComps();
    if (!uniMixVar || n <= 0 || !comps.length) { el.style.display = 'none'; el.innerHTML = ''; return; }
    if (uniMixSum() > n) uniMix = {};
    const s = uniMixSum();
    el.style.display = 'block';
    el.innerHTML = '<div style="font-weight:800;font-size:13px;margin-bottom:6px;color:#6D28D9">🧩 اختيار الزبون — حدّد ' + n + ' قطع <span style="font-weight:600;color:#777;font-size:11.5px">(اختياري: بدون تحديد = ' + escapeHtml(uniMixVar.variant_name) + ' عادية)</span></div>'
        + comps.map((c, i) => '<div style="display:flex;align-items:center;justify-content:space-between;padding:6px 8px;border:1px solid #E9D5FF;border-radius:8px;margin-bottom:5px;background:#fff">'
            + '<span style="font-weight:700;font-size:13px">' + escapeHtml(c.variant_name) + '</span>'
            + '<span style="display:flex;align-items:center;gap:10px"><button type="button" onclick="uniMixStep(' + i + ',-1)" style="width:30px;height:30px;border-radius:8px;border:1px solid #DDD;background:#fff;font-size:18px;font-weight:800;cursor:pointer;color:#B82929">&minus;</button>'
            + '<b style="min-width:18px;text-align:center;font-size:15px">' + (uniMix[c.variant_name] || 0) + '</b>'
            + '<button type="button" onclick="uniMixStep(' + i + ',1)" style="width:30px;height:30px;border-radius:8px;border:1px solid #DDD;background:#fff;font-size:18px;font-weight:800;cursor:pointer;color:#0F754C">&plus;</button></span></div>').join('')
        + '<div id="uniMixSumLine" style="font-size:12.5px;font-weight:800;margin-top:4px;color:' + (s === 0 ? '#777' : (s === n ? '#0F754C' : '#B45309')) + '">المختار: ' + s + ' / ' + n + (s > 0 && s < n ? ' — أكمل ' + (n - s) : (s === n ? ' ✓' : '')) + '</div>';
}
function uniMixStep(i, d) {
    const c = uniMixComps()[i]; if (!c) return;
    const n = uniMixN(), cur = uniMix[c.variant_name] || 0;
    if (d < 0 && cur <= 0) return;
    if (d > 0 && uniMixSum() >= n) { const l = document.getElementById('uniMixSumLine'); if (l) { l.style.color = '#DC2626'; } return; }
    uniMix[c.variant_name] = cur + d; if (uniMix[c.variant_name] <= 0) delete uniMix[c.variant_name];
    uniMixRender();
}
/** null = بدون تشكيلة، false = تشكيلة ناقصة، أو {mix, label} */
function uniMixState() {
    if (!uniMixVar) return null;
    const n = uniMixN(), s = uniMixSum();
    if (n <= 0 || s === 0) return null;
    if (s !== n) return false;
    const mix = {}, parts = [];
    uniMixComps().forEach(c => { const k = c.variant_name; if (uniMix[k] > 0) { mix[k] = uniMix[k]; parts.push(k + '×' + uniMix[k]); } });
    return { mix: mix, label: ' (' + parts.join('، ') + ')' };
}

let uniSelectedAddonsWithQty = {};
let uniCurrentQty = 1;

function escapeHtml(text) {
    if (!text) return "";
    return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

function openModalView(id) { document.getElementById(id).style.display = 'flex'; }
function closeModalView(id) { document.getElementById(id).style.display = 'none'; }

// 🛡️ استخدام data-attribute لفك التشفير بدلاً من التمرير المباشر
function handleProductClickSelectionFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-prod');
        const prodObj = JSON.parse(rawJson);
        if (window.sayyarAvBlocked && sayyarAvBlocked(prodObj)) return; // 🕒 خارج وقت التوفر
        uniActiveProduct = prodObj; 
        uniSelectedAddonsWithQty = {}; 
        uniCurrentQty = 1;

        document.getElementById('uniModalQtyValue').innerText = uniCurrentQty;

        let vessels = []; let addons = [];
        try { if (prodObj.vessels_json) vessels = JSON.parse(prodObj.vessels_json); } catch(e){}
        if (Array.isArray(vessels)) { const vf = vessels.filter(sayyarVesselAvailable); if (vf.length) vessels = vf; } // 🪑🥡🌐 توفر الوعاء حسب إعداد المدير
        try { if (prodObj.addons_json) addons = JSON.parse(prodObj.addons_json); } catch(e){}
        let variants = []; try { if (prodObj.variants_json) variants = JSON.parse(prodObj.variants_json); } catch(e){}
        if (!Array.isArray(variants)) variants = [];
        let hasVariants = variants.length > 0;
        uniActiveVariants = variants; uniActiveVariantName = ""; uniActiveVariantPrice = 0; uniMixVar = null; uniMix = {}; uniMixRender();

        let hasVessels = Array.isArray(vessels) && vessels.length > 0;
        let hasAddons = Array.isArray(addons) && addons.length > 0;
        let activeBasePrice = parseFloat(prodObj.computed_final_price || prodObj.sale_price || prodObj.base_price || 0);

        if (!hasVessels && !hasAddons && !hasVariants) {
            finalizePushToCart(0, "بدون وعاء", activeBasePrice, {}, 1);
            return;
        }

        document.getElementById('uniModalTitle').innerText = prodObj.name_ar;
        const vrSection = document.getElementById('uniModalVariantsSection');
        const vrGrid = document.getElementById('uniModalVariantsGrid');
        vrGrid.innerHTML = '';
        if (hasVariants) {
            vrSection.style.display = 'block';
            variants.forEach((vr, i) => {
                const vp = parseFloat(vr.price || 0);
                vrGrid.innerHTML += `<div class="opt-btn" id="variant_btn_${i}" onclick="selectUniVariant(${i})"><div class="opt-name">${escapeHtml(vr.variant_name || '')}</div><div class="opt-price" dir="ltr">${vp > 0 ? '+' + vp.toFixed(3) : '&nbsp;'}</div></div>`;
            });
        } else { vrSection.style.display = 'none'; }
        const vSection = document.getElementById('uniModalVesselsSection');
        const vGrid = document.getElementById('uniModalVesselsGrid');
        vGrid.innerHTML = ''; 
        uniActiveVesselId = null; uniActiveVesselPrice = 0; uniActiveVesselName = "";

        if (hasVessels) {
            vSection.style.display = 'block';
            vessels.forEach((v, index) => {
                let vesselOriginalPrice = parseFloat(v.price || 0);
                if (index === 0) { uniActiveVesselId = v.inventory_id; uniActiveVesselPrice = vesselOriginalPrice; uniActiveVesselName = v.vessel_name; }
                let isSelected = (index === 0) ? 'selected' : '';
                let vPriceStr = vesselOriginalPrice > 0 ? '+' + vesselOriginalPrice.toFixed(3) : 'مجاني';
                vGrid.innerHTML += `<div class="opt-btn ${isSelected}" id="vessel_btn_${v.inventory_id}" onclick="selectUniVessel('${v.inventory_id}', '${escapeHtml(v.vessel_name)}', ${vesselOriginalPrice})"><div class="opt-name">${escapeHtml(v.vessel_name)}</div><div class="opt-price">${vPriceStr}</div></div>`;
            });
        } else { vSection.style.display = 'none'; uniActiveVesselPrice = activeBasePrice; }

        const aSection = document.getElementById('uniModalAddonsSection');
        const aGrid = document.getElementById('uniModalAddonsGrid');
        aGrid.innerHTML = '';

        if (hasAddons) {
            aSection.style.display = 'block';
            addons.forEach(add => {
                let aPriceStr = parseFloat(add.price) > 0 ? '+' + parseFloat(add.price).toFixed(3) : 'مجاني';
                let aMaxN = parseInt(add.max_qty||0,10)||0; if (aMaxN > 0) aPriceStr += ' · الحد الأقصى ' + aMaxN;
                aGrid.innerHTML += `<div class="addon-row-item" id="addon_row_${add.inventory_id}" data-max="${parseInt(add.max_qty||0,10)||0}"><div><div class="opt-name">${escapeHtml(add.addon_name)}</div><div class="opt-price">${aPriceStr}</div></div><div class="addon-qty-controls"><button type="button" style="background:none; border:none; font-weight:bold; font-size:16px; cursor:pointer; color:var(--primary-red);" onclick="updateAddonQtyInline('${add.inventory_id}', '${escapeHtml(add.addon_name)}', ${add.price}, -1)">&minus;</button><span style="font-weight:bold; font-size:14px; min-width:15px; text-align:center;" id="addon_qty_val_${add.inventory_id}">0</span><button type="button" style="background:none; border:none; font-weight:bold; font-size:16px; cursor:pointer; color:var(--success-green);" onclick="updateAddonQtyInline('${add.inventory_id}', '${escapeHtml(add.addon_name)}', ${add.price}, 1)">&plus;</button></div></div>`;
            });
        } else { aSection.style.display = 'none'; }

        updateUniModalTotal();
        openModalView('unifiedProductModal');
    } catch(e) {}
}

function selectUniVariant(i) {
    const vr = uniActiveVariants[i]; if (!vr) return;
    uniActiveVariantName = vr.variant_name || ''; uniActiveVariantPrice = parseFloat(vr.price || 0);
    uniMixVar = vr.mix ? vr : null; uniMix = {}; uniMixRender();
    document.querySelectorAll('#uniModalVariantsGrid .opt-btn').forEach(el => el.classList.remove('selected'));
    document.getElementById('variant_btn_' + i).classList.add('selected');
    document.getElementById('uniModalVariantsSection').style.outline = '';
    updateUniModalTotal();
}

// 🔢 الحد الأقصى لمجموع الإضافات: حد الوعاء المختار إن وُجد، وإلا حد المنتج (0 = بلا حد)
function uniAddonsTotalLimit() {
    const p = uniActiveProduct || {}; let lim = parseInt(p.addons_total_max || 0, 10) || 0;
    try { const vs = JSON.parse(p.vessels_json || '[]'); const v = (Array.isArray(vs) ? vs : []).find(x => String(x.inventory_id) === String(uniActiveVesselId)); if (v && parseInt(v.addons_max || 0, 10) > 0) lim = parseInt(v.addons_max, 10); } catch (e) {}
    return lim;
}
function uniAddonsTotalCount() { let n = 0; for (let k in uniSelectedAddonsWithQty) n += Math.max(0, parseInt(uniSelectedAddonsWithQty[k].qty || 0, 10)); return n; }
function uniRefreshAddonsLimitHint() {
    const sec = document.getElementById('uniModalAddonsSection'); if (!sec) return;
    let h = document.getElementById('uniAddonsLimitHint');
    if (!h) { h = document.createElement('div'); h.id = 'uniAddonsLimitHint'; h.style.cssText = 'font-size:12px; font-weight:bold; margin:2px 0 8px;'; const lbl = sec.querySelector('.section-label'); if (lbl) lbl.insertAdjacentElement('afterend', h); else sec.prepend(h); }
    const lim = uniAddonsTotalLimit(), n = uniAddonsTotalCount();
    h.style.display = lim > 0 ? 'block' : 'none';
    h.style.color = n > lim ? '#DC2626' : (n === lim ? '#0F754C' : '#B45309');
    h.textContent = lim > 0 ? ('الحد الأقصى لمجموع الإضافات: ' + lim + ' — المختار: ' + n + (n > lim ? ' (أنقص ' + (n - lim) + ')' : '')) : '';
}
function uniFlashAddonsLimit(rowEl) {
    const h = document.getElementById('uniAddonsLimitHint');
    [rowEl, h].forEach(el => { if (el) { el.style.outline = '2px solid #DC2626'; el.style.borderRadius = '8px'; setTimeout(() => el.style.outline = '', 700); } });
}

function selectUniVessel(id, name, price) {
    uniActiveVesselId = id; uniActiveVesselName = name; uniActiveVesselPrice = parseFloat(price); uniMixRender();
    document.querySelectorAll('#uniModalVesselsGrid .opt-btn').forEach(el => el.classList.remove('selected'));
    document.getElementById('vessel_btn_' + id).classList.add('selected'); 
    updateUniModalTotal();
}

function updateAddonQtyInline(id, name, price, delta) {
    id = String(id).trim();
    if (!uniSelectedAddonsWithQty[id]) { uniSelectedAddonsWithQty[id] = { qty: 0, name: name, price: parseFloat(price) }; }
    uniSelectedAddonsWithQty[id].qty += delta;
    { const r = document.getElementById('addon_row_' + id), mx = r ? parseInt(r.dataset.max || '0', 10) : 0;
      if (mx > 0 && uniSelectedAddonsWithQty[id].qty > mx) { uniSelectedAddonsWithQty[id].qty = mx; if (r) { r.style.outline = '2px solid #DC2626'; setTimeout(() => r.style.outline = '', 600); } } }
    { const lim = uniAddonsTotalLimit(); if (delta > 0 && lim > 0 && uniAddonsTotalCount() > lim) { uniSelectedAddonsWithQty[id].qty -= delta; uniFlashAddonsLimit(document.getElementById('addon_row_' + id)); } }
    if (uniSelectedAddonsWithQty[id].qty <= 0) { 
        uniSelectedAddonsWithQty[id].qty = 0; 
        document.getElementById('addon_row_' + id).classList.remove('selected'); 
    } else { document.getElementById('addon_row_' + id).classList.add('selected'); }
    document.getElementById('addon_qty_val_' + id).innerText = uniSelectedAddonsWithQty[id].qty; 
    updateUniModalTotal();
}

function updateUniModalQty(delta) { 
    uniCurrentQty += delta; if (uniCurrentQty < 1) uniCurrentQty = 1; 
    document.getElementById('uniModalQtyValue').innerText = uniCurrentQty; 
    updateUniModalTotal(); 
}

function updateUniModalTotal() {
    try { uniRefreshAddonsLimitHint(); } catch (e) {}
    let totalAddonsPrice = 0;
    for (let key in uniSelectedAddonsWithQty) { totalAddonsPrice += uniSelectedAddonsWithQty[key].price * uniSelectedAddonsWithQty[key].qty; }
    let grandTotal = (uniActiveVesselPrice + uniActiveVariantPrice + totalAddonsPrice) * uniCurrentQty;
    document.getElementById('uniModalTotalPrice').innerHTML = grandTotal.toFixed(3) + ' ' + omrSymbolWhiteStr;
}

function submitUnifiedModal() {
    { const lim = uniAddonsTotalLimit(); if (lim > 0 && uniAddonsTotalCount() > lim) { uniRefreshAddonsLimitHint(); uniFlashAddonsLimit(null); const h = document.getElementById('uniAddonsLimitHint'); if (h) h.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; } }
    if (uniActiveVariants.length > 0 && !uniActiveVariantName) {
        const sec = document.getElementById('uniModalVariantsSection');
        sec.style.outline = '2px solid #DC2626'; sec.style.borderRadius = '10px'; sec.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
    }
    if (uniMixState() === false) { const mp = document.getElementById('uniMixPanel'); if (mp) { mp.style.borderColor = '#DC2626'; mp.scrollIntoView({ behavior: 'smooth', block: 'center' }); } const l = document.getElementById('uniMixSumLine'); if (l) l.style.color = '#DC2626'; return; }
    let cleanAddonsObj = {}; let addonSum = 0;
    for (let key in uniSelectedAddonsWithQty) {
        if (uniSelectedAddonsWithQty[key].qty > 0) { 
            cleanAddonsObj[uniSelectedAddonsWithQty[key].name] = uniSelectedAddonsWithQty[key].qty; 
            addonSum += uniSelectedAddonsWithQty[key].price * uniSelectedAddonsWithQty[key].qty; 
        }
    }
    finalizePushToCart(uniActiveVesselId || 0, uniActiveVesselName || "بدون وعاء", (uniActiveVesselPrice + uniActiveVariantPrice + addonSum), cleanAddonsObj, uniCurrentQty);
    closeModalView('unifiedProductModal');
}

function finalizePushToCart(vId, vName, finalPrice, addonsWithQtyObj, qty) {
    // 🆕 [عروض الأونلاين] تطبيق خصم العرض النشط (إن وُجد) على السعر النهائي قبل إضافته للسلة
    const discountedFinalPrice = getOfferAdjustedPrice(uniActiveProduct.id, finalPrice);
    const varName = uniActiveVariantName || '';
    const mixSt = uniMixState() || null; uniMixVar = null; uniMix = {};
    const lineName = uniActiveProduct.name_ar + (varName ? ' — ' + varName + (mixSt ? mixSt.label : '') : '');
    const existingItem = cart.find(item => item.product_name === lineName && item.vessel_inventory_id == vId && JSON.stringify(item.selected_addons_with_qty) === JSON.stringify(addonsWithQtyObj));
    if (existingItem) { existingItem.quantity += qty; } 
    else { cart.push({ product_name: lineName, variant_name: varName, variant_mix: mixSt ? mixSt.mix : null, price: discountedFinalPrice, quantity: qty, vessel_inventory_id: vId, vessel_name: vName, selected_addons_with_qty: addonsWithQtyObj }); }
    updateCartUI();
}

function filterProductsByCat(catName, btnElement) {
    document.querySelectorAll('.category-tab-btn').forEach(btn => btn.classList.remove('active'));
    btnElement.classList.add('active');
    document.querySelectorAll('.product-item-card').forEach(card => {
        const cardCat = card.getAttribute('data-category');
        card.style.display = (catName === 'all' || cardCat === catName) ? 'flex' : 'none';
    });
}

function syncBranchSelection(val) {
    const modalSel = document.getElementById('modalBranchSelect');
    if (modalSel) modalSel.value = val;
    const mainSel = document.getElementById('mainBranchSelect');
    if (mainSel && mainSel.value !== val) mainSel.value = val;

    const selOpt = document.querySelector('#mainBranchSelect option[value="' + val + '"]');
    if (selOpt) {
        const mapUrl = selOpt.getAttribute('data-map');
        const mapBtn = document.getElementById('headerMapLinkBtn');
        if (mapBtn && mapUrl) { mapBtn.href = mapUrl; }
    }

    // 🆕 [عروض الأونلاين] تحديث شارة العرض النشط عند تبديل الفرع
    renderActiveOfferBanner();
}

function getSavedQuickOrderInfo() {
    const raw = localStorage.getItem('sayyar_quick_order_info');
    if (raw) { try { return JSON.parse(raw); } catch(e) {} }
    return null;
}

function triggerQuickOrderProcess() {
    const savedInfo = getSavedQuickOrderInfo();
    if (savedInfo) {
        document.getElementById('qsName').value = savedInfo.name || '';
        document.getElementById('qsPhone').value = savedInfo.phone || '';
        document.getElementById('qsCarPlate').value = savedInfo.car_plate || '';
    }
    document.getElementById('quickSetupModal').style.display = 'flex';
}

function saveQuickSetupAndContinue() {
    const name = document.getElementById('qsName').value.trim();
    const phone = document.getElementById('qsPhone').value.trim();
    const carPlate = document.getElementById('qsCarPlate').value.trim();

    if (!name || phone.length < 8 || !carPlate) {
        sayyarAlert('الرجاء إدخال اسمك ورقم هاتفك وتفاصيل سيارتك لتسجيل البيانات.');
        return;
    }

    const info = { name: name, phone: phone, car_plate: carPlate };
    localStorage.setItem('sayyar_quick_order_info', JSON.stringify(info));

    document.getElementById('formCustomerName').value = name;
    document.getElementById('formCustomerPhone').value = phone;
    document.getElementById('formCarPlate').value = carPlate;
    document.getElementById('onlineOrderType').value = 'car';
    toggleOnlineCarPlate();

    document.getElementById('quickSetupModal').style.display = 'none';
    sayyarAlert('⚡ تم حفظ بياناتك بنجاح! تفضل باختيار مشروبك المفضل للسلة.');
}

function updateQtyInModal(index, delta) {
    cart[index].quantity += delta;
    if (cart[index].quantity <= 0) { cart.splice(index, 1); }
    updateCartUI(); renderModalCartTable();
}

function removeCartItemInModal(index) {
    cart.splice(index, 1);
    updateCartUI(); renderModalCartTable();
}

function updateCartUI() {
    currentCartGrossTotal = 0;
    cart.forEach(i => currentCartGrossTotal += (i.quantity * i.price));
    document.getElementById('cartTotalDisplay').innerHTML = omrSymbolStr + ' ' + currentCartGrossTotal.toFixed(3);
    calculateRealtimeCheckoutTotal(); 
}

// 💵 دالة المحاسبة الحية لتطبيق الخصم وحساب الصافي
function calculateRealtimeCheckoutTotal() {
    let finalNetTotal = currentCartGrossTotal;
    const inpDed = document.getElementById('inpDeductionPoints');
    
    if (inpDed && currentCartGrossTotal > 0) {
        let requestedDed = parseFloat(inpDed.value);
        if (isNaN(requestedDed) || requestedDed < 0) { requestedDed = 0; }
        
        let maxAllowedByTier = currentCartGrossTotal * (customerMaxDiscountPct / 100);
        let absoluteLimit = Math.min(customerAvailablePointsOmr, maxAllowedByTier);
        
        if (requestedDed > absoluteLimit) {
            requestedDed = absoluteLimit;
            inpDed.value = requestedDed.toFixed(3);
        }
        
        finalNetTotal = currentCartGrossTotal - requestedDed;
    }
    
    const displayEl = document.getElementById('modalCartTotalDisplay');
    if (displayEl) {
        displayEl.innerHTML = omrSymbolStr + ' ' + finalNetTotal.toFixed(3);
    }
}

function renderModalCartTable() {
    const tbody = document.getElementById('modalCartTableBody');
    tbody.innerHTML = '';
    
    if (cart.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:#888; padding:15px;">السلة فارغة حالياً.</td></tr>';
        calculateRealtimeCheckoutTotal();
        return;
    }

    cart.forEach((item, idx) => {
        let itemTotal = item.quantity * item.price;
        let vHint = item.vessel_name && item.vessel_name !== "بدون وعاء" ? `<br><small style="color:var(--warning-orange);">[🥤 ${escapeHtml(item.vessel_name)}]</small>` : '';
        let addHint = "";
        if (item.selected_addons_with_qty && Object.keys(item.selected_addons_with_qty).length > 0) {
            let addArr = [];
            for (let aName in item.selected_addons_with_qty) { addArr.push(escapeHtml(aName) + " (" + item.selected_addons_with_qty[aName] + "x)"); }
            addHint = '<br><small style="color:var(--success-green);">+ إضافات: ' + addArr.join(', ') + '</small>';
        }

        tbody.innerHTML += `
            <tr>
                <td><strong>${escapeHtml(item.product_name)}</strong>${vHint}${addHint}</td>
                <td style="text-align:center;">
                    <button type="button" style="width:22px; height:22px; border:none; background:#CBD5E1; border-radius:4px; font-weight:bold; cursor:pointer;" onclick="updateQtyInModal(${idx}, -1)">-</button>
                    <span style="margin:0 4px; font-weight:bold;">${item.quantity}</span>
                    <button type="button" style="width:22px; height:22px; border:none; background:#CBD5E1; border-radius:4px; font-weight:bold; cursor:pointer;" onclick="updateQtyInModal(${idx}, 1)">+</button>
                </td>
                <td style="font-weight:bold; color:var(--primary-red);">${itemTotal.toFixed(3)}</td>
                <td><button type="button" style="background:none; border:none; color:var(--primary-red); font-size:16px; cursor:pointer;" onclick="removeCartItemInModal(${idx})">&times;</button></td>
            </tr>
        `;
    });

    calculateRealtimeCheckoutTotal();
}

function openCheckoutModal() {
    if (cart.length === 0) { sayyarAlert('يرجى اختيار صنف واحد على الأقل قبل المتابعة.'); return; }

    const savedInfo = getSavedQuickOrderInfo();
    if (savedInfo) {
        if (!document.getElementById('formCustomerName').value || document.getElementById('formCustomerName').value === 'زائر أونلاين') {
            document.getElementById('formCustomerName').value = savedInfo.name || '';
        }
        if (!document.getElementById('formCustomerPhone').value) {
            document.getElementById('formCustomerPhone').value = savedInfo.phone || '';
        }
        if (!document.getElementById('formCarPlate').value) {
            document.getElementById('formCarPlate').value = savedInfo.car_plate || '';
        }
    }

    const mainSel = document.getElementById('mainBranchSelect');
    // طلب الطاولة: الفرع ثابت (فرع الطاولة) ولا يُنسخ من اختيار الصفحة
    if (mainSel && document.querySelector('#modalBranchSelect option[value="' + mainSel.value + '"]')) { document.getElementById('modalBranchSelect').value = mainSel.value; }

    renderModalCartTable();
    document.getElementById('checkoutModal').style.display = 'flex';
}

function closeCheckoutModal() { document.getElementById('checkoutModal').style.display = 'none'; }
function openLoginModal() { document.getElementById('loginModal').style.display = 'flex'; }
function closeLoginModal() { document.getElementById('loginModal').style.display = 'none'; }

function toggleOnlineCarPlate() {
    const val = document.getElementById('onlineOrderType').value;
    document.getElementById('onlineCarPlateZone').style.display = (val === 'car') ? 'block' : 'none';
    // 🍽️ طلب الطاولة: الهاتف اختياري
    const ph = document.getElementById('formCustomerPhone');
    if (ph) { if (val === 'table') { ph.removeAttribute('required'); ph.placeholder = 'اختياري'; } else { ph.setAttribute('required', 'required'); } }
    const nm = document.getElementById('formCustomerName');
    if (nm) { if (val === 'table') { nm.removeAttribute('required'); nm.placeholder = 'اختياري'; if (nm.value === 'زائر أونلاين') nm.value = ''; } else { nm.setAttribute('required', 'required'); } }
}
document.addEventListener('DOMContentLoaded', function () { if (document.getElementById('onlineOrderType')) toggleOnlineCarPlate(); });

window.addEventListener('pageshow', e => { if (e.persisted) { window.__orderSubmitting = false; const sb = document.querySelector('#mainOrderForm button[type="submit"]'); if (sb) { sb.disabled = false; sb.style.opacity = ''; sb.innerHTML = '<i class="bi bi-send-fill"></i> تأكيد وإرسال الطلب للمطبخ ☕'; } } });
function submitOnlineOrderForm() {
    if (cart.length === 0) { sayyarAlert('السلة فارغة!'); return false; }

    // ✏️ [مسار إعادة إرسال طلب مُعدَّل] بنفس رقم الطلب الأصلي بدل إنشاء طلب جديد
    if (editingExistingOrderId) {
        const fd = new FormData();
        fd.append('csrf_token', globalCsrfToken);
        fd.append('action_resubmit_edited_order', '1');
        fd.append('cart_items_json', JSON.stringify(cart));

        fetch('online_order.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            sayyarAlert(data.message);
            if (data.status === 'success') {
                editingExistingOrderId = null;
                window.location.reload();
            }
        })
        .catch(() => sayyarAlert('خطأ في الاتصال، حاول مجدداً.'));
        return false;
    }

    // 🛑 ضغطة واحدة = طلب واحد: نمنع الإرسال الثاني ونعطّل الزر حتى يصل الرد
    if (window.__orderSubmitting) return false;
    document.getElementById('checkoutCartJson').value = JSON.stringify(cart);
    
    const name = document.getElementById('formCustomerName').value;
    const phone = document.getElementById('formCustomerPhone').value;
    const carPlate = document.getElementById('formCarPlate').value;

    if (phone && carPlate) {
        const info = { name: name, phone: phone, car_plate: carPlate };
        localStorage.setItem('sayyar_quick_order_info', JSON.stringify(info));
    }
    window.__orderSubmitting = true;
    const sb = document.querySelector('#mainOrderForm button[type="submit"]');
    if (sb) { sb.disabled = true; sb.style.opacity = '0.6'; sb.innerHTML = '⏳ جاري إرسال الطلب...'; }
    return true;
}

function editActiveOrderItems() {
    const editBtn = document.querySelector('.btn-grace-edit');
    if (editBtn) { editBtn.disabled = true; editBtn.innerText = 'جاري الإيقاف...'; }

    const formData = new FormData();
    formData.append('csrf_token', globalCsrfToken);
    formData.append('action_cancel_for_edit', '1');

    fetch('online_order.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            // 🛡️ الطلب الأصلي أُوقف فعلياً بالسيرفر ولن يُرسل للمطبخ/الكاشير - الآن نحمّل أصنافه للتعديل عليها
            const activeCart = data.cart_items || [];
            if (activeCart.length > 0) { cart = activeCart; updateCartUI(); }
            const banner = document.getElementById('gracePeriodBannerZone');
            if (banner) banner.style.display = 'none';
            const statusCard = document.getElementById('orderLiveStatusCardZone');
            if (statusCard) statusCard.style.display = 'none';
            sayyarAlert('تم إيقاف طلبك الأصلي بنجاح، وتم استرجاع أصنافه للسلة. عدّل ما تريد ثم اضغط "إرسال الطلب" لإرساله من جديد.');
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
            sayyarAlert(data.message || 'تعذر إيقاف الطلب للتعديل.');
        }
        if (editBtn) { editBtn.disabled = false; editBtn.innerText = 'التعديل على الطلب ✏️'; }
    })
    .catch(() => {
        sayyarAlert('خطأ في الاتصال أثناء محاولة إيقاف الطلب للتعديل.');
        if (editBtn) { editBtn.disabled = false; editBtn.innerText = 'التعديل على الطلب ✏️'; }
    });
}

function notifyArrivedOutside() {
    const formData = new FormData();
    formData.append('csrf_token', globalCsrfToken);
    formData.append('action_notify_arrived_outside', '1');

    fetch('online_order.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        sayyarAlert(data.message);
        if (data.success) {
            const container = document.getElementById('liveStatusBadgeContainer');
            const descTxt = document.getElementById('liveStatusDescriptionText');
            if(container) container.innerHTML = '<span class="status-pill-badge pill-outside">🚗 تم إخطار الكاشير بوصولك بالخارج!</span>';
            if(descTxt) descTxt.innerText = "جاري خروج موظف الخدمة لتسليم الطلب إلى سيارتك مباشرة.";
            document.getElementById('arrivedOutsideTriggerZone').style.display = 'none';
        }
    });
}

function requestWhatsappOTP() {
    const phone = document.getElementById('loginPhone').value;
    if (phone.length < 8) { sayyarAlert('أدخل رقم هاتف صحيح مكون من 8 أرقام.'); return; }

    const formData = new FormData();
    formData.append('csrf_token', globalCsrfToken);
    formData.append('action_request_whatsapp_otp', '1');
    formData.append('phone', phone);

    fetch('online_order.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        sayyarAlert(data.message);
        if (data.success) {
            document.getElementById('otpStep1').style.display = 'none';
            document.getElementById('otpStep2').style.display = 'block';
        }
    });
}

function verifyWhatsappOTP() {
    const otp = document.getElementById('inputOtpCode').value;
    const name = document.getElementById('loginName').value || 'عميل شاي سيار';

    const formData = new FormData();
    formData.append('csrf_token', globalCsrfToken);
    formData.append('action_verify_otp', '1');
    formData.append('otp', otp);
    formData.append('customer_name', name);

    fetch('online_order.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        sayyarAlert(data.message);
        if (data.success) location.reload();
    });
}

function executeCustomerLogout() {
    const formData = new FormData();
    formData.append('csrf_token', globalCsrfToken);
    formData.append('action_logout_customer', '1');
    
    fetch('online_order.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.success) location.reload();
    });
}

window.addEventListener("load", function() {
    const loader = document.getElementById("teaLoadingOverlay");
    if (loader) {
        setTimeout(() => {
            loader.style.opacity = "0";
            setTimeout(() => { loader.style.display = "none"; }, 500);
        }, 800);
    }
});

document.addEventListener("DOMContentLoaded", function() {
    const qInfo = getSavedQuickOrderInfo();
    if (qInfo && qInfo.phone) {
        const descTxt = document.getElementById('quickOrderDescText');
        if(descTxt) descTxt.textContent = 'مرحباً ' + escapeHtml(qInfo.name || '') + '! انقر لتفقد وإعادة بياناتك المحفوظة تلقائياً.';
    }

    const mainSel = document.getElementById('mainBranchSelect');
    if (mainSel && mainSel.value) syncBranchSelection(mainSel.value);

    <?php if (isset($_SESSION['active_online_order'])): 
        $activeOrder = $_SESSION['active_online_order'];
        $expireTs = $activeOrder['grace_expires_timestamp'];
    ?>
        let expireTime = <?php echo $expireTs; ?>;
        currentActiveOrderId = <?php echo intval($activeOrder['order_id']); ?>;
        let activeTableNo = <?php echo intval($activeOrder['table_number'] ?? 0); ?>; // 🍽️ طلب طاولة: لا يوجد خيار «أنا في الخارج»
        
        const timerDisplay = document.getElementById('graceTimerDisplay');
        const timerBanner = document.getElementById('gracePeriodBannerZone');
        const triggerZone = document.getElementById('arrivedOutsideTriggerZone');
        const badgeContainer = document.getElementById('liveStatusBadgeContainer');
        const descTxt = document.getElementById('liveStatusDescriptionText');

        if (timerDisplay) {
            const interval = setInterval(function() {
                let nowTs = Math.floor(Date.now() / 1000);
                let remSec = expireTime - nowTs;
                if (remSec > 0) { timerDisplay.textContent = remSec + ' ثانية'; } 
                else { clearInterval(interval); if (timerBanner) timerBanner.style.display = 'none'; }
            }, 1000);
        }

        const statusPollInterval = setInterval(function() {
            fetch('online_order.php?action_check_live_order_status=1')
            .then(r => r.json())
            .then(data => {
                if (data.success && badgeContainer) {
                    let st = data.status;
                    if (parseInt(data.table || 0) > 0) activeTableNo = parseInt(data.table);
                    { const cf = document.getElementById('ooCancelOpenOrderForm'); if (cf && !['grace_period','pending','awaiting_customer_approval'].includes(st)) cf.style.display = 'none'; }
                    if (st === 'in_prep') {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-in_prep">🔥 قيد التجهيز بالمطبخ</span>';
                        if (descTxt)  descTxt.innerText = "يقوم فريق المطبخ بتحضير وإعداد طلبك الآن.";
                        if (triggerZone) triggerZone.style.display = 'none';
                    } else if (activeTableNo > 0 && (st === 'ready' || st === 'completed' || st === 'outside')) {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-ready">✅ تم قبول طلبك</span>';
                        if (descTxt) descTxt.innerText = 'جاري تحضير طلبك وسيصلك إلى طاولتك رقم ' + activeTableNo + ' 🍽️';
                        if (triggerZone) triggerZone.style.display = 'none';
                    } else if (st === 'ready') {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-ready">☕ جاهز للتسليم في الفرع!</span>';
                        if (descTxt) descTxt.innerText = "طلبك جاهز تماماً بالفرع! عند وصولك لموقف المقهى انقر الزر أدناه:";
                        if (triggerZone) triggerZone.style.display = 'block';
                    } else if (st === 'outside') {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-outside">🚗 تم إخطار الكاشير بوصولك بالخارج!</span>';
                        if (descTxt) descTxt.innerText = "جاري خروج الموظف إليك لتسليم طلبك إلى سيارتك.";
                        if (triggerZone) triggerZone.style.display = 'none';
                    } else if (st === 'completed') {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-ready">✅ تم التسليم بنجاح</span>';
                        if (descTxt) descTxt.innerText = "نتمنى لك استمتاعاً طيباً بشاي سيار الأصيل ☕✨";
                        if (triggerZone) triggerZone.style.display = 'none';
                    } else if (st === 'awaiting_customer_approval') {
                        badgeContainer.innerHTML = '<span class="status-pill-badge pill-outside">⚠️ بانتظار موافقتك</span>';
                        if (descTxt) descTxt.innerText = "يرجى مراجعة رسالة الاعتذار أدناه واختيار كيفية المتابعة.";
                        if (triggerZone) triggerZone.style.display = 'none';
                        showUnavailableItemsApprovalBanner(data.cart_items || [], data.unavailable_items || []);
                    }
                    // 🛡️ [تنظيف تلقائي] عند وصول حالة نهائية، أوقف المتابعة الدورية حتى تصير الصفحة جاهزة لطلب جديد نظيف تماماً
                    if (data.terminal) {
                        clearInterval(statusPollInterval);
                        if (st === 'completed' && activeTableNo > 0) {
                            // 🍽️ طلب الطاولة: تبقى رسالة «سيصلك إلى طاولتك» ظاهرة
                        } else if (st === 'completed') {
                            setTimeout(function() {
                                const statusCard = document.getElementById('orderLiveStatusCardZone');
                                if (statusCard) statusCard.style.display = 'none';
                            }, 6000);
                        } else {
                            const statusCard = document.getElementById('orderLiveStatusCardZone');
                            if (statusCard) statusCard.style.display = 'none';
                        }
                    }
                }
            });
        }, 3000);
    <?php endif; ?>
});

// ⚠️ [بناء وعرض بانر الأصناف المتوفرة/غير المتوفرة] يُستدعى عند اكتشاف حالة "بانتظار موافقة الزبون"
function showUnavailableItemsApprovalBanner(cartItems, unavailableNames) {
    const banner = document.getElementById('unavailableItemsApprovalBanner');
    const listZone = document.getElementById('unavailableItemsListZone');
    if (!banner || !listZone) return;

    const isFirstShow = banner.style.display !== 'block';

    // 🧠 حفظ آخر بيانات معروفة لاستخدامها لاحقاً بزر "التعديل" دون الحاجة لطلب إضافي من السيرفر
    lastKnownCartItemsForApproval = cartItems || [];
    lastKnownUnavailableForApproval = unavailableNames || [];

    let html = '';
    (cartItems || []).forEach(ci => {
        const name = ci.product_name || '';
        const qty = parseInt(ci.quantity || ci.qty || 1);
        const isUnavailable = unavailableNames.includes(name);
        if (isUnavailable) {
            html += '<div style="color:#B91C1C; font-weight:bold; margin-bottom:4px;">❌ ' + escapeHtml(name) + ' (' + qty + 'x) — غير متوفر حالياً</div>';
        } else {
            html += '<div style="color:#166534; font-weight:bold; margin-bottom:4px;">✅ ' + escapeHtml(name) + ' (' + qty + 'x) — متوفر</div>';
        }
    });
    listZone.innerHTML = html;
    banner.style.display = 'block';
    banner.scrollIntoView({ behavior: 'smooth', block: 'center' });

    // 🔔 [تنبيه منبثق] يظهر مرة واحدة فقط عند أول اكتشاف لهذه الحالة، لجذب انتباه الزبون فوراً
    if (isFirstShow) {
        playShortageAlertChime();
        sayyarAlert('⚠️ نعتذر لكم لعدم توفر بعض المنتجات في طلبكم الحالي.\nيرجى مراجعة تفاصيل طلبك أدناه واختيار كيفية المتابعة.');
    }
}

// 🔔 نغمة تنبيه بسيطة تُشغَّل عبر Web Audio API عند وصول إشعار نقص الأصناف
function playShortageAlertChime() {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(440, ctx.currentTime);
        osc.frequency.exponentialRampToValueAtTime(660, ctx.currentTime + 0.2);
        gain.gain.setValueAtTime(0.18, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.5);
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.5);
    } catch(e) {}
}

// ➡️ [مواصلة] يرسل نفس رقم الطلب للكاشير بعد استبعاد الأصناف المرفوضة تلقائياً
function approvePartialOrder() {
    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_approve_partial_order', '1');

    fetch('online_order.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
        sayyarAlert(data.message);
        const banner = document.getElementById('unavailableItemsApprovalBanner');
        if (banner) banner.style.display = 'none';
        if (data.status === 'cancelled') {
            const statusCard = document.getElementById('orderLiveStatusCardZone');
            if (statusCard) statusCard.style.display = 'none';
        } else {
            window.location.reload();
        }
    })
    .catch(() => sayyarAlert('خطأ في الاتصال، حاول مجدداً.'));
}

// ✏️ [التعديل] يحمّل الأصناف المتوفرة فقط (استبعاد المرفوض) للسلة، بنفس رقم الطلب، دون إلغاء أي شيء بعد
function editOrderDueToShortage() {
    const availableOnly = lastKnownCartItemsForApproval.filter(ci => !lastKnownUnavailableForApproval.includes(ci.product_name || ''));

    cart = availableOnly;
    editingExistingOrderId = currentActiveOrderId;

    const banner = document.getElementById('unavailableItemsApprovalBanner');
    if (banner) banner.style.display = 'none';
    const statusCard = document.getElementById('orderLiveStatusCardZone');
    if (statusCard) statusCard.style.display = 'none';

    // 🛒 [إصلاح] عرض السلة فعلياً بمنتجاتها المتوفرة بدل مجرد تحديث الإجمالي بصمت
    updateCartUI();
    renderModalCartTable();
    document.getElementById('checkoutModal').style.display = 'flex';

    sayyarAlert('تم نقل الأصناف المتوفرة من طلبك (رقم #' + currentActiveOrderId + ') مباشرة لسلتك، مع استبعاد الصنف/الأصناف غير المتوفرة تلقائياً.\nيمكنك الآن إضافة أصناف جديدة أو حذف ما تريد، ثم اضغط زر "تأكيد وإرسال الطلب" لإرسال نفس رقم طلبك مباشرة للكاشير.');
}
</script>
<?php if (function_exists('av_js')) echo av_js(); ?>
</body>
</html>