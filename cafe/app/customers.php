<?php
// customers.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 التحقق من صلاحيات الدخول (تنفيذي أو مدير فرع)
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('customers'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات الحساسة (محافظ الزبائن)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}

// 👑 [تأمين حقن رمز الريال العُماني القياسي الموحد لشاي سيار]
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

$user_role = $_SESSION['role'] ?? 'branch_manager';
$user_name = $_SESSION['user_name'] ?? 'مستخدم شاي سيّار'; 
$branch_id = $_SESSION['branch_id'] ?? 1;
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1);
$today_date = date('Y-m-d');

// 🏗️ تأسيس وتحديث الجداول وتأمين الفئات القياسية وأعمدة السيارة لـ شاي سيار
// 🛡️ [تحسين أداء] يعمل مرة واحدة فقط لكل جلسة بدل كل تحميل صفحة
if (isset($pdo) && empty($_SESSION['customers_schema_verified'])) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_tiers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tier_name VARCHAR(50) NOT NULL,
            min_purchase DECIMAL(10,3) DEFAULT 0.000,
            max_discount_pct DECIMAL(5,2) DEFAULT 0.00
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $checkTiers = $pdo->query("SELECT COUNT(*) FROM customer_tiers")->fetchColumn();
        if ($checkTiers == 0) {
            $stmtInsertTier = $pdo->prepare("INSERT INTO customer_tiers (tier_name, min_purchase, max_discount_pct) VALUES (?, ?, ?)");
            $stmtInsertTier->execute(['عادي', 0.000, 5.00]);
            $stmtInsertTier->execute(['برونزي', 50.000, 10.00]);
            $stmtInsertTier->execute(['فضي', 100.000, 15.00]);
            $stmtInsertTier->execute(['ذهبي', 200.000, 20.00]);
            $stmtInsertTier->execute(['بلاتيني', 400.000, 25.00]);
            $stmtInsertTier->execute(['VIP', 600.000, 30.00]);
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS loyalty_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            point_value_omr DECIMAL(10,4) DEFAULT 0.0100
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $checkSettings = $pdo->query("SELECT COUNT(*) FROM loyalty_settings")->fetchColumn();
        if ($checkSettings == 0) {
            $pdo->exec("INSERT INTO loyalty_settings (point_value_omr) VALUES (0.0100)");
        }

        // 🆕 [رقم افتراضي لكل فرع] للزبون غير الدائم بدون رقم هاتف - مستقل لكل فرع على حدة
        try {
            $checkWalkinCol = $pdo->query("SHOW COLUMNS FROM branches LIKE 'default_walkin_phone'")->fetch();
            if (!$checkWalkinCol) {
                $pdo->exec("ALTER TABLE branches ADD COLUMN default_walkin_phone VARCHAR(50) NULL");
            }
        } catch (\Exception $e) {
            error_log("branches ALTER (default_walkin_phone) Error: " . $e->getMessage());
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            phone VARCHAR(50) UNIQUE NOT NULL,
            wallet_balance DECIMAL(10,3) DEFAULT 0.000,
            total_purchases DECIMAL(10,3) DEFAULT 0.000,
            tier_id INT DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        
        // 🏗️ حقن وتأمين حقول بيانات تفاصيل السيارة بتوافقية تامة مع إصدارات MySQL و MariaDB
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN car_plate VARCHAR(50) NULL;"); } catch(\Exception $e){}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN car_model VARCHAR(100) NULL;"); } catch(\Exception $e){}
        try { $pdo->exec("ALTER TABLE customers ADD COLUMN car_color VARCHAR(50) NULL;"); } catch(\Exception $e){}

        $_SESSION['customers_schema_verified'] = true;
    } catch (\Exception $e) {}
}

// 🛡️ معالجة شاملة ومحمية بالـ CSRF لكافة طلبات التعديل المالي (AJAX POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.']);
        exit;
    }

    // 🆕 [رقم افتراضي للزبون غير الدائم] لكل فرع على حدة - يسمح للمدير التنفيذي بتحديد أي فرع، ومدير الفرع مقيد بفرعه فقط
    if (isset($_POST['action_update_walkin_phone'])) {
        header('Content-Type: application/json; charset=utf-8');

        $target_branch_walkin = intval($_POST['walkin_branch_id'] ?? 0);
        $walkin_phone_raw     = trim($_POST['default_walkin_phone'] ?? '');
        $walkin_phone_clean   = preg_replace('/[^0-9]/', '', $walkin_phone_raw);

        // 🛡️ تقييد صلاحية الفرع لمدير الفرع أمنياً (لا يقدر يعدّل رقم فرع آخر)
        if ($user_role !== 'executive' && $target_branch_walkin !== $actual_branch_id) {
            echo json_encode(['status' => 'error', 'message' => 'غير مصرح لك بتعديل الرقم الافتراضي لفرع آخر.']);
            exit;
        }

        if (empty($walkin_phone_clean) || strlen($walkin_phone_clean) < 6) {
            echo json_encode(['status' => 'error', 'message' => 'يرجى إدخال رقم هاتف افتراضي صحيح (أرقام فقط، 6 خانات على الأقل).']);
            exit;
        }

        try {
            if (isset($pdo)) {
                // 🛡️ التحقق من وجود الفرع فعلاً قبل الحفظ
                $stmtChkBranch = $pdo->prepare("SELECT id FROM branches WHERE id = ? LIMIT 1");
                $stmtChkBranch->execute([$target_branch_walkin]);
                if (!$stmtChkBranch->fetchColumn()) {
                    echo json_encode(['status' => 'error', 'message' => 'الفرع المحدد غير موجود.']);
                    exit;
                }

                $stmt = $pdo->prepare("UPDATE branches SET default_walkin_phone = ? WHERE id = ?");
                $stmt->execute([$walkin_phone_clean, $target_branch_walkin]);
                echo json_encode(['status' => 'success', 'message' => '✅ تم حفظ الرقم الافتراضي لهذا الفرع بنجاح. سيُستخدم تلقائياً بالكاشير للزبائن غير الدائمين بدون احتساب نقاط لهذا الرقم.']);
                exit;
            }
        } catch (\Exception $e) {
            error_log("Update Walkin Phone Error: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'خطأ في النظام أثناء حفظ الرقم الافتراضي.']);
            exit;
        }
    }

    // 🛠️ المحرك الأول: معالجة تحديث سعر النقطة الواحدة مقابل الريال
    if (isset($_POST['action_update_point_rate'])) {
        header('Content-Type: application/json; charset=utf-8');
        if ($user_role !== 'executive') {
            echo json_encode(['status' => 'error', 'message' => 'عذراً، الصلاحيات التنفيذية العليا مطلوبة لتعديل سعر الصرف العام!']);
            exit;
        }

        $point_rate = floatval($_POST['point_value_omr'] ?? 0.0100);
        if ($point_rate > 0 && $point_rate <= 1) { // سقف أمان للنقاط
            try {
                if (isset($pdo)) {
                    $stmt = $pdo->prepare("UPDATE loyalty_settings SET point_value_omr = ? WHERE id = 1");
                    $stmt->execute([$point_rate]);
                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تحديث سعر صرف النقطة بنجاح، ويسري العمل بموجب التحديث الجديد للمبيعات المستقبلية دون تعديل مبالغ النقاط السابقة للزبائن المودعة بمحافظهم!']);
                    exit;
                }
            } catch (\Exception $e) {
                error_log("Update Point Rate Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'خطأ في النظام أثناء تحديث سعر الصرف.']);
                exit;
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'قيمة النقطة غير منطقية. يجب أن تكون أكبر من 0 وأقل من أو تساوي 1.']);
            exit;
        }
    }

    // 🛠️ المحرك الثاني: معالجة تحديث بيانات جدول الفئات
    if (isset($_POST['action_update_tier_config'])) {
        header('Content-Type: application/json; charset=utf-8');
        if ($user_role !== 'executive') {
            echo json_encode(['status' => 'error', 'message' => 'عذراً، الصلاحيات الإدارية التنفيذية مطلوبة لتحديث معايير الترقيات!']);
            exit;
        }

        $tier_id      = intval($_POST['tier_id'] ?? 0);
        $tier_name    = trim($_POST['tier_name'] ?? '');
        $min_purchase = floatval($_POST['min_purchase'] ?? 0);
        $max_disc_pct = floatval($_POST['max_discount_pct'] ?? 0);

        // 🛡️ سقف أمان منطقي لنسبة الخصم
        if ($max_disc_pct > 100) $max_disc_pct = 100.00;
        if ($max_disc_pct < 0) $max_disc_pct = 0.00;

        if ($tier_id > 0 && !empty($tier_name)) {
            try {
                if (isset($pdo)) {
                    $stmtUpdate = $pdo->prepare("UPDATE customer_tiers SET tier_name = ?, min_purchase = ?, max_discount_pct = ? WHERE id = ?");
                    $stmtUpdate->execute([$tier_name, $min_purchase, $max_disc_pct, $tier_id]);
                    
                    $pdo->exec("UPDATE customers c 
                                SET c.tier_id = (
                                    SELECT id FROM customer_tiers 
                                    WHERE min_purchase <= c.total_purchases 
                                    ORDER BY min_purchase DESC LIMIT 1
                                )");

                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تحديث معيار الفئة بنجاح، وإعادة جدولة مستويات جميع الزبائن تلقائياً بمطابقة نقاط البيع!']);
                    exit;
                }
            } catch (\Exception $e) {
                error_log("Update Tier Config Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء تحديث الفئة.']);
                exit;
            }
        }
        exit;
    }

    // 🛠️ المحرك الثالث: استقبال وحفظ تعديل بيانات العميل الفردي متضمناً تفاصيل مركبته
    if (isset($_POST['action_update_customer_profile'])) {
        header('Content-Type: application/json; charset=utf-8');
        
        $c_id      = intval($_POST['customer_id'] ?? 0);
        $c_name    = trim($_POST['customer_name'] ?? '');
        $c_phone   = trim($_POST['customer_phone'] ?? '');
        $c_wallet  = floatval($_POST['customer_wallet_balance'] ?? 0.000);
        $c_plate   = trim($_POST['car_plate'] ?? '');
        $c_model   = trim($_POST['car_model'] ?? '');
        $c_color   = trim($_POST['car_color'] ?? '');

        if ($c_id > 0 && !empty($c_name) && !empty($c_phone)) {
            try {
                if (isset($pdo)) {
                    if ($user_role === 'executive') {
                        $stmt = $pdo->prepare("UPDATE customers SET name = ?, phone = ?, wallet_balance = ?, car_plate = ?, car_model = ?, car_color = ? WHERE id = ?");
                        $stmt->execute([$c_name, $c_phone, $c_wallet, $c_plate, $c_model, $c_color, $c_id]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE customers SET name = ?, phone = ?, car_plate = ?, car_model = ?, car_color = ? WHERE id = ?");
                        $stmt->execute([$c_name, $c_phone, $c_plate, $c_model, $c_color, $c_id]);
                    }
                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تحديث بيانات قيد ملف الزبون وتفاصيل مركبته بنجاح وثبات سجلي تام!']);
                    exit;
                }
            } catch (\Exception $e) {
                error_log("Customer Update Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'فشل الحفظ، قد يكون رقم الهاتف مسجل لزبون آخر.']);
                exit;
            }
        }
        exit;
    }
}

// 🛠️ المحرك الرابع: جلب سجل فواتير الزبون الفورية لعرضها في المودال متضمناً تفاصيل المواد المباعة
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action_fetch_customer_invoices']) && !empty($_GET['phone'])) {
    header('Content-Type: application/json; charset=utf-8');
    $phone = trim($_GET['phone']);
    $invoices = [];
    if (isset($pdo)) {
        $stmt = $pdo->prepare("SELECT id, total_amount, payment_method, wallet_deduction, order_details, earned_points_total, created_at FROM orders_payments WHERE customer_phone = ? ORDER BY id DESC LIMIT 50");
        $stmt->execute([$phone]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($invoices);
    exit;
}

// 📊 جلب البيانات المحدثة من الداتابيز
$tiers_list = [];
$customers_list = [];
$current_point_rate = 0.0100;
$branches_walkin_list = [];

if (isset($pdo)) {
    try {
        $current_point_rate = floatval($pdo->query("SELECT point_value_omr FROM loyalty_settings WHERE id = 1")->fetchColumn() ?? 0.0100);
        $tiers_list = $pdo->query("SELECT * FROM customer_tiers ORDER BY min_purchase ASC")->fetchAll(PDO::FETCH_ASSOC);
        $customers_list = $pdo->query("SELECT c.*, t.tier_name, t.max_discount_pct 
                                       FROM customers c 
                                       LEFT JOIN customer_tiers t ON c.tier_id = t.id 
                                       ORDER BY c.total_purchases DESC, c.id DESC")->fetchAll(PDO::FETCH_ASSOC);

        // 🆕 [رقم افتراضي لكل فرع] المدير التنفيذي يرى كل الفروع، مدير الفرع يرى فرعه فقط
        if ($user_role === 'executive') {
            $branches_walkin_list = $pdo->query("SELECT id, branch_name, default_walkin_phone FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmtOwnBranch = $pdo->prepare("SELECT id, branch_name, default_walkin_phone FROM branches WHERE id = ? LIMIT 1");
            $stmtOwnBranch->execute([$actual_branch_id]);
            $ownBranchRow = $stmtOwnBranch->fetch(PDO::FETCH_ASSOC);
            if ($ownBranchRow) { $branches_walkin_list = [$ownBranchRow]; }
        }
    } catch (\Exception $e) {}
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>إدارة الزبائن والمحفظة المالية - شاي سيّار</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { 
            --pos-bg-outer: #0E121A; --pos-bg-main: #EFEBE3; --pos-bg-card: #FFFFFF; 
            --pos-red: #B82929; --pos-green: #0F754C; --pos-orange: #D97706; --pos-blue: #1D4ED8; --pos-text: #222222; --pos-border: #E2E8F0;
            --sidebar-width: 240px;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--pos-bg-outer); color: var(--pos-text); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .navbar-top { background-color: white; height: 60px; display: flex; align-items: center; padding: 0 20px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); position: fixed; top: 0; right: 0; left: 0; z-index: 100; }
        .cup-toggle-btn { background: none; border: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 12px; }
        .pos-cup-toggle-circle { width: 44px !important; height: 44px !important; display: inline-flex !important; justify-content: center !important; align-items: center !important; border-radius: 50% !important; background: rgba(184, 41, 41, 0.08) !important; border: 1px solid rgba(184, 41, 41, 0.15) !important; padding: 0 !important; }
        .pos-cup-toggle-circle img { width: 24px !important; height: 24px !important; object-fit: contain !important; }
        .brand-title-text { color: var(--pos-red); font-size: 22px; font-weight: 700; }
        
        .pos-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; margin-top: 60px; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: var(--sidebar-width); z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        .content-area { background-color: var(--pos-bg-main); flex-grow: 1; width: 100%; padding: 25px; transition: all 0.4s ease; position: relative; right: 0; text-align: right; }
        
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        @media (min-width: 992px) { body.sidebar-show .content-area { right: var(--sidebar-width); width: calc(100% - var(--sidebar-width)); } }
        
        .card { background: white; padding: 25px; border-radius: 16px; border: 1px solid var(--pos-border); box-shadow: 0 4px 15px rgba(0,0,0,0.03); margin-bottom: 25px; }
        .card h2 { display: flex; align-items: center; gap: 10px; color: var(--pos-red); font-size: 21px; font-weight: 700; margin-bottom: 5px; }
        .card p { color: #666; margin-bottom: 15px; font-size: 13px; }
        
        .search-wrapper-zone { position: relative; margin-bottom: 20px; width: 100%; max-width: 450px; }
        .search-wrapper-zone input { width: 100%; padding: 11px 40px 11px 15px; border: 2px solid var(--pos-border); border-radius: 10px; font-size: 14px; outline: none; transition: all 0.3s ease; text-align: right; }
        .search-wrapper-zone input:focus { border-color: var(--pos-red); }
        .search-wrapper-zone i { position: absolute; top: 50%; right: 15px; transform: translateY(-50%); color: #94A3B8; }
        
        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        th { background-color: #f1ece4; color: var(--pos-text); font-weight: bold; border: 1px solid var(--pos-border); }
        th, td { padding: 12px; border: 1px solid var(--pos-border); text-align: right; }
        tr:hover { background-color: #fdfcf9; }
        
        .table-input-edit { width: 100%; padding: 6px 10px; border: 1px solid var(--pos-border); border-radius: 6px; font-size: 13px; outline: none; text-align: right; }
        .table-input-edit:focus { border-color: var(--pos-green); }
        
        .btn-action { padding: 6px 14px; border-radius: 6px; border: none; cursor: pointer; color: white; font-weight: bold; font-size: 12px; display: inline-block; margin-left: 3px; }
        .badge-tier { padding: 5px 10px; border-radius: 6px; font-weight: bold; font-size: 11px; background: rgba(184, 41, 41, 0.06); color: var(--pos-red); border: 1px solid rgba(184, 41, 41, 0.12); display: inline-block; }
        .omr-official-svg-icon { height: 1.35em !important; width: auto !important; vertical-align: middle !important; margin-left: 4px !important; display: inline-block !important; background: transparent !important; border: none !important; box-shadow: none !important; padding: 0 !important; }
        
        .modal-custom-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(14, 18, 26, 0.6); z-index: 1000000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .sayyar-alert-card { width: 90%; max-width: 440px; background: #FFFFFF; border-radius: 24px; padding: 25px; text-align: right; box-shadow: 0 15px 45px rgba(0,0,0,0.2); border-top: 6px solid var(--pos-red); transition: all 0.3s ease; }
        .sayyar-alert-icon { font-size: 54px; color: var(--pos-green); margin-bottom: 15px; text-align: center; }
        .sayyar-alert-msg { font-size: 15px; font-weight: 700; color: var(--pos-text); line-height: 1.6; margin-bottom: 25px; text-align: center; }
        .btn-sayyar-alert-close { background: var(--pos-green); color: white; border: none; width: 100%; padding: 12px; border-radius: 12px; font-size: 15px; font-weight: bold; cursor: pointer; transition: opacity 0.2s; text-align: center; }
        .btn-sayyar-alert-close:hover { opacity: 0.9; }

        .sayyar-form-group { display: flex; flex-direction: column; gap: 4px; margin-bottom: 12px; }
        .sayyar-form-group label { font-size: 11px; font-weight: bold; color: #444; }
        .sayyar-form-group input { width: 100%; padding: 10px; border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; outline: none; text-align: right; }
    </style>
</head>
<body>
<script>window.OMR_SYM_HTML = <?php echo json_encode(omr_sym(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>

<!-- مخزن لتوكن الحماية للتعاملات المالية عبر الـ AJAX -->
<input type="hidden" id="globalCsrfToken" value="<?php echo htmlspecialchars($csrf_token); ?>">

<div class="navbar-top">
    <button class="cup-toggle-btn" id="posCupBtn">
        <div class="pos-cup-toggle-circle">
            <?php if (file_exists('logo_cup.png')): ?>
                <img src="logo_cup.png" alt="شعار شاي سيار">
            <?php else: ?>
                <i class="bi bi-cup-hot-fill" style="color:var(--pos-red); font-size:20px;"></i>
            <?php endif; ?>
        </div>
        <span class="brand-title-text">شاي سيّار</span>
    </button>
</div>

<div class="modal-custom-overlay" id="sayyarCustomAlertModal">
    <div class="sayyar-alert-card" id="sayyarAlertCardStructure" style="max-width: 400px; text-align: center;">
        <div class="sayyar-alert-icon" id="sayyarAlertIconZone"><i class="bi bi-check-circle-fill"></i></div>
        <div class="sayyar-alert-msg" id="sayyarAlertMessageTextZone">جاري معالجة العملية...</div>
        <button type="button" class="btn-sayyar-alert-close" id="sayyarAlertConfirmBtn" onclick="closeSayyarAlertAndReloadIfTriggered()">حسناً</button>
    </div>
</div>

<!-- 👑 مودال لتعديل بيانات ملف الزبون الفردي وتفاصيل السيارة -->
<div class="modal-custom-overlay" id="sayyarEditCustomerModal">
    <div class="sayyar-alert-card" style="border-top-color: var(--pos-green); max-width: 450px;">
        <h3 style="font-size:16px; font-weight:700; color:var(--pos-green); margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;"><i class="bi bi-pencil-square"></i> تعديل حساب الزبون وتفاصيل السيارة</h3>
        <input type="hidden" id="editModalCustomerId">
        
        <div class="sayyar-form-group">
            <label>الاسم الكريم للزبون</label>
            <input type="text" id="editModalCustomerName">
        </div>
        <div class="sayyar-form-group">
            <label>رقم الهاتف الفريد</label>
            <input type="text" id="editModalCustomerPhone">
        </div>
        <div class="sayyar-form-group">
            <label>رصيد المحفظة الحالية (<?php echo omr_sym(); ?>)</label>
            <input type="number" step="0.001" id="editModalCustomerWallet" <?php echo ($user_role !== 'executive') ? 'disabled style="background:#E2E8F0;"' : ''; ?>>
        </div>
        
        <!-- 👑 [حقن حقول تفاصيل السيارة] -->
        <div style="background:#FAF8F4; padding:10px; border-radius:10px; margin-top:10px; border:1px solid var(--pos-border);">
            <div style="font-size:12px; font-weight:bold; color:var(--pos-red); margin-bottom:8px;"><i class="bi bi-car-front-fill"></i> تفاصيل مركبة العميل المعتمدة:</div>
            <div class="sayyar-form-group">
                <label>رقم لوحة المركبة</label>
                <input type="text" id="editModalCustomerCarPlate" placeholder="مثال: 1234 أ أ">
            </div>
            <div class="sayyar-form-group">
                <label>نوع / موديل السيارة</label>
                <input type="text" id="editModalCustomerCarModel" placeholder="مثال: لاندكروزر">
            </div>
            <div class="sayyar-form-group">
                <label>لون السيارة</label>
                <input type="text" id="editModalCustomerCarColor" placeholder="مثال: أبيض">
            </div>
        </div>
        
        <div style="display:flex; gap:8px; margin-top:15px;">
            <button type="button" class="btn-sayyar-alert-close" style="background:var(--pos-green); flex:1;" onclick="submitCustomerProfileEditAjax()">حفظ التعديلات</button>
            <button type="button" class="btn-sayyar-alert-close" style="background:#666; flex:1;" onclick="closeCustomModalView('sayyarEditCustomerModal')">إلغاء</button>
        </div>
    </div>
</div>

<div class="modal-custom-overlay" id="sayyarCustomerInvoicesModal">
    <div class="sayyar-alert-card" style="border-top-color: var(--pos-blue); max-width: 650px;">
        <h3 style="font-size:16px; font-weight:700; color:var(--pos-blue); margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;"><i class="bi bi-receipt"></i> كشف فواتير المبيعات التاريخية للزبون</h3>
        
        <div style="max-height: 320px; overflow-y: auto; margin-bottom: 15px;">
            <table style="font-size: 11px;">
                <thead>
                    <tr>
                        <th>رقم الفاتورة</th>
                        <th>المبلغ الصافي</th>
                        <th>طريقة السداد</th>
                        <th>وقت الشراء</th>
                        <th style="text-align: center; width: 100px;">الإجراء</th>
                    </tr>
                </thead>
                <tbody id="customerInvoicesTableBodyContainer">
                    <!-- تشحن ديناميكياً عبر الجافا سكريبت -->
                </tbody>
            </table>
        </div>
        <button type="button" class="btn-sayyar-alert-close" style="background:#666; width:100%;" onclick="closeCustomModalView('sayyarCustomerInvoicesModal')">إغلاق النافذة</button>
    </div>
</div>

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <div style="background:#1E293B; color:#FFF; padding:12px 20px; border-radius:10px; margin-bottom:20px; font-weight:bold; font-size:14px; display:flex; justify-content:space-between; align-items:center;">
            <div><i class="bi bi-person-workspace" style="color:var(--pos-orange);"></i> الموظف المسؤول الحالي: <span style="color:var(--pos-green);"><?php echo htmlspecialchars($user_name); ?></span></div>
            <div style="font-size:11px; opacity:0.85;">صلاحيات إدارة شؤون وطلبات الزبائن لفرع رقم (#<?php echo htmlspecialchars($branch_id); ?>)</div>
        </div>

        <div class="sayyar-live-datetime-banner" style="background:#FAF8F4; border:1px solid var(--pos-border); color:var(--pos-text); padding:10px 16px; border-radius:8px; font-size:12px; font-weight:bold; display:flex; align-items:center; gap:15px; margin-bottom:20px;">
            <div><i class="bi bi-calendar3" style="color:var(--pos-red);"></i> تاريخ الوردية: <span><?php echo htmlspecialchars($today_date); ?></span></div>
            <div><i class="bi bi-clock-history" style="color:var(--pos-orange);"></i> التوقيت الحالي للفرع: <span id="sayyarLiveClock">--:--:--</span></div>
        </div>
        
        <div class="card">
            <h2><i class="bi bi-coin" style="color:var(--pos-green);"></i> تهيئة قيمة النقاط في المحفظة المالية</h2>
            <p>حدد هنا كم يعادل سعر النقطة الواحدة بالريال العُماني ليقوم النظام باحتساب وتحويل الرصيد المالي للزبون تلقائياً (مثال: 0.010 تعني أن 100 نقطة تعادل 1 ريال عُماني)</p>
            <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                <div style="display: flex; flex-direction: column; gap: 5px; min-width: 250px;">
                    <label style="font-size: 13px; font-weight: bold;">سعر النقطة الواحدة (بالريال العُماني):</label>
                    <input type="number" step="0.0001" id="inpGlobalPointRateOMR" class="table-input-edit" value="<?php echo number_format($current_point_rate, 4, '.', ''); ?>" style="font-weight: bold; font-size: 15px; color: var(--pos-green);" <?php echo ($user_role !== 'executive') ? 'disabled style="background:#E2E8F0;"' : ''; ?>>
                </div>
                <?php if ($user_role === 'executive'): ?>
                    <button type="button" class="btn-action" style="background: var(--pos-green); padding: 11px 25px; margin-top: 20px;" onclick="saveGlobalPointRateRateAjax()">
                        <i class="bi bi-check-circle-fill"></i> حفظ وتحديث سعر الصرف
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- 🆕 [رقم افتراضي للزبون غير الدائم] لكل فرع على حدة -->
        <div class="card" style="border: 2px solid var(--pos-orange); background: #FFFBF5;">
            <h2><i class="bi bi-person-dash-fill" style="color:var(--pos-orange);"></i> الرقم الافتراضي للزبون غير الدائم (بدون رقم هاتف)</h2>
            <p>عند بيع الكاشير لزبون بدون رقم هاتف خاص به، يُستخدم هذا الرقم تلقائياً كرقم افتراضي — <b>لا تُحتسب أي نقاط ولاء أو رصيد محفظة على هذا الرقم</b> (لأنه مشترك بين كل الزبائن غير الدائمين)، لكنه <b>يستفيد بشكل طبيعي من العروض والخصومات النشطة</b>.</p>
            <?php if (empty($branches_walkin_list)): ?>
                <div style="color:var(--pos-muted); font-size:12px; padding:10px;">لا توجد بيانات فرع متاحة حالياً.</div>
            <?php else: ?>
                <?php foreach ($branches_walkin_list as $bw): ?>
                    <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap; padding: 10px 0; border-top: 1px dashed var(--pos-border);">
                        <div style="min-width:150px; font-weight:bold; font-size:13px;">📍 <?php echo htmlspecialchars($bw['branch_name']); ?></div>
                        <div style="display: flex; flex-direction: column; gap: 5px; min-width: 220px;">
                            <input type="text" inputmode="numeric" id="inpWalkinPhone_<?php echo htmlspecialchars($bw['id']); ?>" class="table-input-edit" value="<?php echo htmlspecialchars($bw['default_walkin_phone'] ?? ''); ?>" placeholder="مثال: 90000000" style="font-weight: bold; font-size: 14px; color: var(--pos-orange); direction:ltr; text-align:left;">
                        </div>
                        <button type="button" class="btn-action" style="background: var(--pos-orange); padding: 10px 20px;" onclick="saveWalkinPhoneAjax(<?php echo htmlspecialchars($bw['id']); ?>)">
                            <i class="bi bi-check-circle-fill"></i> حفظ
                        </button>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        
        <div class="card">
            <h2><i class="bi bi-sliders"></i> معايير فئات الجوائز وشروط الترقية التلقائية التفاعلية</h2>
            <p>يمكن للمدير التنفيذي التعديل المباشر على الحقول أدناه لتحديث قاعدة البيانات وإعادة تقييم فئات المشتركين فورياً وتلقائياً</p>
            <table>
                <thead>
                    <tr>
                        <th>رقم القيد</th>
                        <th>اسم الفئة التراكمية</th>
                        <th>الحد الأدنى للمشتريات المؤهلة (<?php echo omr_sym(); ?>)</th>
                        <th>سقف خصم المحفظة المسموح للفاتورة (%)</th>
                        <th style="text-align: center; width: 120px;">الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tiers_list as $t): ?>
                        <tr id="tier_row_<?php echo htmlspecialchars($t['id']); ?>">
                            <td>#<?php echo htmlspecialchars($t['id']); ?></td>
                            <td><input type="text" id="tier_name_<?php echo htmlspecialchars($t['id']); ?>" class="table-input-edit" value="<?php echo htmlspecialchars($t['tier_name']); ?>" style="font-weight: bold; color: var(--pos-green);" <?php echo ($user_role !== 'executive') ? 'disabled' : ''; ?>></td>
                            <td><input type="number" step="0.001" id="min_purchase_<?php echo htmlspecialchars($t['id']); ?>" class="table-input-edit" value="<?php echo number_format($t['min_purchase'], 3, '.', ''); ?>" <?php echo ($user_role !== 'executive') ? 'disabled' : ''; ?>></td>
                            <td><input type="number" step="0.1" id="max_discount_pct_<?php echo htmlspecialchars($t['id']); ?>" class="table-input-edit" value="<?php echo number_format($t['max_discount_pct'], 1, '.', ''); ?>" style="color: var(--pos-orange); font-weight: bold;" <?php echo ($user_role !== 'executive') ? 'disabled' : ''; ?>></td>
                            <td style="text-align: center;">
                                <?php if ($user_role === 'executive'): ?>
                                    <button class="btn-action" style="background: var(--pos-green); padding: 6px 12px;" onclick="saveTierConfigurationAjax(<?php echo htmlspecialchars($t['id']); ?>)"><i class="bi bi-floppy-fill"></i> حفظ</button>
                                <?php else: ?>
                                    <span style="font-size:11px; color:#888; font-weight:bold;">عرض فقط</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card">
            <h2><i class="bi bi-people-fill"></i> لوحة إدارة حسابات الزبائن النشطة</h2>
            <p>البحث الفوري ومتابعة المشتريات التراكمية التاريخية، الترقية الذكية، وأرصدة المحافظ المالية المتاحة بالفروع</p>
            
            <div class="search-wrapper-zone">
                <i class="bi bi-search"></i>
                <input type="text" id="sayyarCustomerInpSearch" onkeyup="filterSayyarCustomersLiveTable()" placeholder="ابحث بالاسم، رقم الهاتف، الفئة، أو قيمة الرصيد...">
            </div>
            
            <div style="overflow-x: auto; width: 100%;">
                <table id="sayyarCustomersMasterTable">
                    <thead>
                        <tr>
                            <th>معرف الزبون</th>
                            <th>الاسم الكريم</th>
                            <th>رقم الهاتف المسجل</th>
                            <th>تفاصيل مركبة الزبون</th>
                            <th>رصيد المحفظة المتاح</th>
                            <th>إجمالي المشتريات التاريخية</th>
                            <th>الفئة الحالية</th>
                            <th style="text-align:center; min-width:150px;">الإجراء الإداري</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($customers_list)): ?>
                            <tr class="no-data-row"><td colspan="8" style="text-align: center; color: var(--pos-text); padding: 30px 0; font-weight: bold;">لا يوجد زبائن مسجلين حالياً. سيقوم النظام بحفظ أول رقم يتم إدخاله في الـ POS تلقائياً! ✨</td></tr>
                        <?php else: ?>
                            <?php foreach ($customers_list as $row): 
                                $car_desc = (!empty($row['car_plate']) || !empty($row['car_model'])) ? htmlspecialchars(($row['car_model'] ?? '') . " [" . ($row['car_plate'] ?? '') . "] " . ($row['car_color'] ?? '')) : "<span style='color:#aaa;'>بلا سيارة قيد</span>";
                            ?>
                                <tr class="customer-data-row">
                                    <td>#<?php echo htmlspecialchars($row['id']); ?></td>
                                    <td class="c-name-td"><strong><?php echo htmlspecialchars($row['name']); ?></strong></td>
                                    <td class="c-phone-td"><?php echo htmlspecialchars($row['phone']); ?></td>
                                    <!-- حقل استعراضي تفاعلي لتفاصيل مركبة الزبون -->
                                    <td class="c-car-td" data-plate="<?php echo htmlspecialchars($row['car_plate'] ?? ''); ?>" data-model="<?php echo htmlspecialchars($row['car_model'] ?? ''); ?>" data-color="<?php echo htmlspecialchars($row['car_color'] ?? ''); ?>" style="font-size:11px; font-weight:500; color:#475569;"><?php echo $car_desc; ?></td>
                                    <td class="c-wallet-td" data-val="<?php echo htmlspecialchars($row['wallet_balance']); ?>"><strong style="color:var(--pos-green);"><?php echo get_omr_symbol(); ?> <?php echo number_format($row['wallet_balance'], 3); ?></strong></td>
                                    <td><strong><?php echo get_omr_symbol(); ?> <?php echo number_format($row['total_purchases'], 3); ?></strong></td>
                                    <td class="c-tier-td"><span class="badge-tier"><?php echo htmlspecialchars($row['tier_name'] ?? 'عادي'); ?></span></td>
                                    <td style="text-align:center; white-space:nowrap;">
                                        <!-- 🛡️ حقن القيم بعد تعقيمها بصرامة لمنع أي هجوم XSS من خلال رقم الهاتف أو أي حقل آخر -->
                                        <button class="btn-action" style="background: var(--pos-green);" onclick="openCustomerEditModalInline(<?php echo (int)$row['id']; ?>, '<?php echo htmlspecialchars(addslashes($row['name'])); ?>', '<?php echo htmlspecialchars(addslashes($row['phone'])); ?>', <?php echo (float)$row['wallet_balance']; ?>, '<?php echo htmlspecialchars(addslashes($row['car_plate'] ?? '')); ?>', '<?php echo htmlspecialchars(addslashes($row['car_model'] ?? '')); ?>', '<?php echo htmlspecialchars(addslashes($row['car_color'] ?? '')); ?>')"><i class="bi bi-pencil-square"></i> تعديل</button>
                                        <button class="btn-action" style="background: var(--pos-blue);" onclick="openCustomerInvoicesListModalInline('<?php echo htmlspecialchars(addslashes($row['phone'])); ?>', '<?php echo htmlspecialchars(addslashes($row['name'])); ?>')"><i class="bi bi-receipt"></i> الفواتير</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    let isActionSuccessReloadTrigger = false;
    let globalActiveCustomerNameForPrint = "زائر شاي سيار";
    let globalActiveCustomerPhoneForPrint = "";

    function openCustomModalView(id) { document.getElementById(id).style.display = 'flex'; }
    function closeCustomModalView(id) { document.getElementById(id).style.display = 'none'; }

    // 🛡️ دالة مساعدة لتعقيم البيانات في الجافاسكربت لمنع هجمات XSS في نافذة الطباعة
    function escapeHtml(text) {
        if (!text) return "";
        return String(text)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    // إعداد قنوات استقبال بيانات المودال تفاعلياً متضمناً تفاصيل اللوحة والموديل واللون
    function openCustomerEditModalInline(id, name, phone, wallet, plate, model, color) {
        document.getElementById('editModalCustomerId').value = id;
        document.getElementById('editModalCustomerName').value = name;
        document.getElementById('editModalCustomerPhone').value = phone;
        document.getElementById('editModalCustomerWallet').value = parseFloat(wallet).toFixed(3);
        document.getElementById('editModalCustomerCarPlate').value = plate;
        document.getElementById('editModalCustomerCarModel').value = model;
        document.getElementById('editModalCustomerCarColor').value = color;
        openCustomModalView('sayyarEditCustomerModal');
    }

    function submitCustomerProfileEditAjax() {
        const id = document.getElementById('editModalCustomerId').value;
        const name = document.getElementById('editModalCustomerName').value.trim();
        const phone = document.getElementById('editModalCustomerPhone').value.trim();
        const wallet = document.getElementById('editModalCustomerWallet').value;
        const plate = document.getElementById('editModalCustomerCarPlate').value.trim();
        const model = document.getElementById('editModalCustomerCarModel').value.trim();
        const color = document.getElementById('editModalCustomerCarColor').value.trim();
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (name === "" || phone === "") {
            fireSayyarCustomAlert("⚠️ يرجى تعبئة الحقول الأساسية أولاً.", "error");
            return;
        }

        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_update_customer_profile', '1');
        param.append('customer_id', id);
        param.append('customer_name', name);
        param.append('customer_phone', phone);
        param.append('customer_wallet_balance', wallet);
        param.append('car_plate', plate);
        param.append('car_model', model);
        param.append('car_color', color);

        fetch('customers.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => {
            closeCustomModalView('sayyarEditCustomerModal');
            isActionSuccessReloadTrigger = (data.status === 'success');
            fireSayyarCustomAlert(data.message, data.status);
        }).catch(err => { window.location.reload(); });
    }

    function openCustomerInvoicesListModalInline(phoneNum, clientName) {
        globalActiveCustomerNameForPrint = clientName;
        globalActiveCustomerPhoneForPrint = phoneNum;
        
        const tbody = document.getElementById('customerInvoicesTableBodyContainer');
        tbody.innerHTML = '<tr><td colspan="5" style="text-align:center;">جاري جلب الفواتير الحية...</td></tr>';
        openCustomModalView('sayyarCustomerInvoicesModal');

        fetch('customers.php?action_fetch_customer_invoices=1&phone=' + encodeURIComponent(phoneNum))
        .then(res => res.json())
        .then(data => {
            if (data.length === 0) {
                tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#999;">لا توجد فواتير مسجلة لهذا الرقم حتى الآن.</td></tr>';
                return;
            }
            tbody.innerHTML = '';
            data.forEach(inv => {
                let methodLabel = inv.payment_method === 'cash' ? '💵 نقدي' : (inv.payment_method === 'visa' ? '💳 فيزا' : (inv.payment_method === 'split' ? '🔀 مقسّم' : '🏦 تحويل'));
                let rawDetails = inv.order_details || '[]';
                let walletDeduction = parseFloat(inv.wallet_deduction || 0);
                let finalPaidAmount = parseFloat(inv.total_amount);
                let originalTotalBeforeWallet = finalPaidAmount + walletDeduction;
                
                let itemsReceiptText = "";
                try {
                    let parsedCart = JSON.parse(rawDetails);
                    if(Array.isArray(parsedCart)){
                        parsedCart.forEach(ci => {
                            let vAddText = ci.vessel_inventory_id > 0 ? " [" + escapeHtml(ci.vessel_name) + "]" : "";
                            itemsReceiptText += `• ${escapeHtml(ci.product_name)}${vAddText} (${parseFloat(ci.price).toFixed(3)} × ${parseInt(ci.quantity || ci.qty || 1)})\\n`;
                        });
                    }
                } catch(e) { itemsReceiptText = "• طلب منوع من نقاط البيع\\n"; }

                tbody.innerHTML += `
                    <tr>
                        <td><strong>#${inv.id}</strong></td>
                        <td style="color:var(--pos-green); font-weight:bold;">${finalPaidAmount.toFixed(3)}${OMR_SYM_HTML}</td>
                        <td>${methodLabel}</td>
                        <td style="font-size:11px; color:#555;">${escapeHtml(inv.created_at)}</td>
                        <td style="text-align:center;">
                            <button type="button" class="btn-action" style="background:var(--pos-orange); padding:4px 8px; font-size:11px;" onclick="printFinalThermalOfficialReceipt('${inv.id}', globalActiveCustomerNameForPrint, globalActiveCustomerPhoneForPrint, '${originalTotalBeforeWallet.toFixed(3)}', '${walletDeduction.toFixed(3)}', '${finalPaidAmount.toFixed(3)}', '${escapeHtml(inv.earned_points_total || 0)}', \`${itemsReceiptText}\`, '${escapeHtml(inv.created_at)}')">
                                <i class="bi bi-printer-fill"></i> طباعة
                            </button>
                        </td>
                    </tr>
                `;
            });
        }).catch(err => {
            tbody.innerHTML = '<tr><td colspan="5" style="text-align:center; color:var(--pos-red);">خطأ أثناء جلب الفواتير.</td></tr>';
        });
    }

    function printFinalThermalOfficialReceipt(invoiceId, cName, cPhone, originalTotal, discountWallet, finalPaid, earnedPoints, itemsMarkupText, customDateStr) {
        const printWindow = window.open('', '_blank', 'width=380,height=680');
        let displayDate = customDateStr ? customDateStr : new Date().toLocaleString('ar-OM', { hour12: true });

        // 🛡️ تعقيم المتغيرات قبل الحقن
        const safeName = escapeHtml(cName);
        const safePhone = escapeHtml(cPhone);
        const safeDate = escapeHtml(displayDate);

        let htmlContent = `
            <!DOCTYPE html>
            <html lang="ar" dir="rtl">
            <head>
                <meta charset="UTF-8">
                <title>فاتورة البيع المعتمدة - شاي سيار</title>
                <style>
                    @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap');
                    @media print {
                        body, html { background-color: #FFFFFF !important; color: #000000 !important; width: 100%; margin: 0; padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                        @page { margin: 0; }
                    }
                    body { font-family: 'Tajawal', sans-serif; background-color: #FFFFFF; color: #000000; direction: rtl; text-align: center; padding: 10px; margin: 0; font-size: 12px; }
                    .brand-title { font-size: 20px; font-weight: bold; margin-bottom: 2px; text-transform: uppercase; }
                    .receipt-header-row { display: flex; justify-content: center; align-items: center; gap: 8px; margin-bottom: 4px; }
                    .receipt-corner-logo { width: 42px; height: 42px; object-fit: cover; border-radius: 8px; border: 1px solid #000; }
                    .meta-separator { font-size: 11px; line-height: 1.4; margin-bottom: 10px; border-bottom: 1px solid #000000; padding-bottom: 6px; }
                    .info-row { display: flex; justify-content: space-between; margin-bottom: 4px; font-size: 11px; }
                    .invoice-border-title { text-align: right; font-weight: bold; margin-top: 12px; font-size: 11px; border-bottom: 1px dashed #000000; padding-bottom: 2px; }
                    .items-content-area { text-align: right; line-height: 1.5; font-size: 11px; white-space: pre-wrap; margin-bottom: 10px; padding: 4px 0; }
                    .financial-box { border: 1px solid #000000; padding: 6px; margin-top: 8px; font-size: 11px; background: #FFFFFF; }
                    .financial-line { display: flex; justify-content: space-between; margin-bottom: 3px; }
                    .final-payable-highlight { font-size: 14px; font-weight: bold; border-top: 1px solid #000000; padding-top: 4px; margin-top: 4px; }
                    .loyalty-receipt-footer-box { margin-top: 10px; background: #FFFFFF; padding: 6px; border: 1px dashed #000000; border-radius: 4px; font-size: 11px; }
                </style>
            </head>
            <body>
                <div class="receipt-header-row">
                    <img src="logo_cup.png" class="receipt-corner-logo" alt="كوب سيّار" onerror="this.style.display='none'">
                    <div class="brand-title">شاي سيّار</div>
                </div>
                <div style="font-size:10px; font-weight:bold; margin-bottom:6px;">مذكرة تحصيل مالي (نسخة معاد طباعتها)</div>
                <div class="meta-separator">
                    رقم السجل التجاري: CR-1498522<br> الرقم الضريبي (VAT): OM102938475<br> رقم الهاتف الفروع: +968 96690333<br> تاريخ وطباعة القيد: ${safeDate}
                </div>
                <div class="info-row"><span>رقم الفاتورة:</span> <span>${invoiceId}</span></div>
                <div class="info-row"><span>اسم الزبون:</span> <span>${safeName}</span></div>
                <div class="info-row"><span>رقم الهاتف:</span> <span>${safePhone || '---'}</span></div>
                <div class="invoice-border-title">تفاصيل المواد المباعة:</div>
                <!-- المتغير أدناه معقم مسبقاً في الدالة المُرسلة -->
                <div class="items-content-area">${itemsMarkupText}</div>
                <div class="financial-box">
                    <div class="financial-line"><span>المبلغ الأصلي قبل الخصم:</span> <span>${originalTotal}${OMR_SYM_HTML}</span></div>
                    <div class="financial-line"><span>مبلغ الخصم / المحفظة:</span> <span><bdi dir="ltr">-${discountWallet}</bdi>${OMR_SYM_HTML}</span></div>
                    <div class="financial-line final-payable-highlight"><span>الصافي النهائي المدفوع:</span> <span>${finalPaid}${OMR_SYM_HTML}</span></div>
                </div>
                <div class="loyalty-receipt-footer-box">🥇 النقاط المرتبطة بالفاتورة: <strong>+${earnedPoints} ن</strong></div>
                <div style="margin-top:15px; font-size:10px; font-weight:bold;">شكراً لزيارتكم شاي سيار الفخم الأصيل ☕</div>
                <script>
                    window.onload = function() { setTimeout(function(){ window.print(); setTimeout(function(){ window.close(); }, 300); }, 300); }
                <\/script>
            </body>
            </html>
        `;
        printWindow.document.write(htmlContent);
        printWindow.document.close();
    }

    function fireSayyarCustomAlert(message, statusType = "success") {
        const alertModal = document.getElementById('sayyarCustomAlertModal');
        const msgZone = document.getElementById('sayyarAlertMessageTextZone');
        const cardElement = document.getElementById('sayyarAlertCardStructure');
        msgZone.innerText = message;
        if (statusType === "success") {
            cardElement.style.borderTopColor = "var(--pos-green)";
            document.getElementById('sayyarAlertIconZone').innerHTML = '<i class="bi bi-check-circle-fill" style="color: var(--pos-green);"></i>';
            document.getElementById('sayyarAlertConfirmBtn').style.backgroundColor = "var(--pos-green)";
        } else {
            cardElement.style.borderTopColor = "var(--pos-red)";
            document.getElementById('sayyarAlertIconZone').innerHTML = '<i class="bi bi-exclamation-octagon-fill" style="color: var(--pos-red);"></i>';
            document.getElementById('sayyarAlertConfirmBtn').style.backgroundColor = "var(--pos-red)";
        }
        alertModal.style.display = 'flex';
    }

    function closeSayyarAlertAndReloadIfTriggered() {
        document.getElementById('sayyarCustomAlertModal').style.display = 'none';
        if (isActionSuccessReloadTrigger) { window.location.reload(); }
    }

    function saveGlobalPointRateRateAjax() {
        const rateVal = document.getElementById('inpGlobalPointRateOMR').value;
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (parseFloat(rateVal) <= 0 || parseFloat(rateVal) > 1) { 
            fireSayyarCustomAlert("⚠️ يرجى إدخال قيمة صحيحة ومنطقية لسعر النقطة (بين 0 و 1).", "error"); 
            return; 
        }
        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_update_point_rate', '1');
        param.append('point_value_omr', rateVal);
        
        fetch('customers.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => { isActionSuccessReloadTrigger = (data.status === 'success'); fireSayyarCustomAlert(data.message, data.status); })
        .catch(err => { window.location.reload(); });
    }

    // 🆕 [رقم افتراضي للزبون غير الدائم] حفظ الرقم الافتراضي لفرع محدد
    function saveWalkinPhoneAjax(branchId) {
        const phoneVal = document.getElementById('inpWalkinPhone_' + branchId).value.trim();
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (!/^[0-9]{6,}$/.test(phoneVal.replace(/[^0-9]/g, ''))) {
            fireSayyarCustomAlert("⚠️ يرجى إدخال رقم هاتف افتراضي صحيح (أرقام فقط، 6 خانات على الأقل).", "error");
            return;
        }

        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_update_walkin_phone', '1');
        param.append('walkin_branch_id', branchId);
        param.append('default_walkin_phone', phoneVal);

        fetch('customers.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => { isActionSuccessReloadTrigger = (data.status === 'success'); fireSayyarCustomAlert(data.message, data.status); })
        .catch(err => { window.location.reload(); });
    }

    function saveTierConfigurationAjax(tierId) {
        const tierName = document.getElementById('tier_name_' + tierId).value.trim();
        const minPurchase = document.getElementById('min_purchase_' + tierId).value;
        const maxDiscount = document.getElementById('max_discount_pct_' + tierId).value;
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (tierName === "") { fireSayyarCustomAlert("⚠️ لا يمكن إبقاء اسم الفئة فارغاً.", "error"); return; }
        
        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_update_tier_config', '1');
        param.append('tier_id', tierId);
        param.append('tier_name', tierName);
        param.append('min_purchase', minPurchase);
        param.append('max_discount_pct', maxDiscount);
        
        fetch('customers.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => { isActionSuccessReloadTrigger = (data.status === 'success'); fireSayyarCustomAlert(data.message, data.status); })
        .catch(err => { window.location.reload(); });
    }

    function filterCustomersLiveTable() {
        const input = document.getElementById('sayyarCustomerInpSearch');
        const filter = input.value.toLowerCase().trim();
        const table = document.getElementById('sayyarCustomersMasterTable');
        const rows = table.getElementsByClassName('customer-data-row');

        for (let i = 0; i < rows.length; i++) {
            const nameText = rows[i].getElementsByClassName('c-name-td')[0]?.innerText.toLowerCase() || '';
            const phoneText = rows[i].getElementsByClassName('c-phone-td')[0]?.innerText.toLowerCase() || '';
            const carText = rows[i].getElementsByClassName('c-car-td')[0]?.innerText.toLowerCase() || '';
            const walletText = rows[i].getElementsByClassName('c-wallet-td')[0]?.innerText.toLowerCase() || '';
            const tierText = rows[i].getElementsByClassName('c-tier-td')[0]?.innerText.toLowerCase() || '';

            if (nameText.includes(filter) || phoneText.includes(filter) || carText.includes(filter) || walletText.includes(filter) || tierText.includes(filter)) {
                rows[i].style.display = "";
            } else {
                rows[i].style.display = "none";
            }
        }
    }

    function filterSayyarCustomersLiveTable() { filterCustomersLiveTable(); }

    document.addEventListener("DOMContentLoaded", function() {
        document.body.classList.remove("sidebar-show");
        const cupBtn = document.getElementById("posCupBtn");
        if (cupBtn) { cupBtn.addEventListener("click", function(e) { e.stopPropagation(); document.body.classList.toggle("sidebar-show"); }); }
        setInterval(function() {
            const now = new Date(); const clockEl = document.getElementById('sayyarLiveClock');
            if(clockEl) clockEl.innerText = now.toLocaleTimeString('ar-OM', { hour12: false });
        }, 1000);
    });
</script>
</body>
</html>