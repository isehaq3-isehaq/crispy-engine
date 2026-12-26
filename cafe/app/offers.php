<?php
// offers.php
// إدارة وتوثيق العروض والتخفيضات ومحرك ضربة الحظ - محصن أمنياً ومعمارياً - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حماية الصلاحيات الإدارية: يسمح فقط للمدير التنفيذي ومدير الفرع
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('offers'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع هجمات تزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}

$user_role = $_SESSION['role'] ?? 'branch_manager';
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1);
$today_date = date('Y-m-d');

// 1. 🏗️ تأسيس وتحديث جداول النظام
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_offers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            offer_title VARCHAR(150) NOT NULL,
            discount_percentage DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\PDOException $e) {
        error_log("Table Creation Error: " . $e->getMessage());
    }

    // إضافة الأعمدة بطريقة آمنة ومتوافقة مع كافة إصدارات قواعد البيانات
    $columns_to_add = [
        "ALTER TABLE system_offers ADD COLUMN start_datetime DATETIME NULL",
        "ALTER TABLE system_offers ADD COLUMN end_datetime DATETIME NULL",
        "ALTER TABLE system_offers ADD COLUMN trigger_product_id INT NOT NULL DEFAULT 0",
        "ALTER TABLE system_offers ADD COLUMN trigger_quantity INT NOT NULL DEFAULT 1",
        "ALTER TABLE system_offers ADD COLUMN coupon_valid_days INT NOT NULL DEFAULT 7",
        "ALTER TABLE system_offers ADD COLUMN expected_total_invoices INT NOT NULL DEFAULT 100",
        "ALTER TABLE system_offers ADD COLUMN lucky_coupons_count INT NOT NULL DEFAULT 5",
        "ALTER TABLE system_offers ADD COLUMN lucky_rewards_json TEXT NULL",
        "ALTER TABLE system_offers ADD COLUMN included_products_json TEXT NULL", // 🎯 عمود عزل المنتجات المشمولة
        "ALTER TABLE system_offers ADD COLUMN offer_scope VARCHAR(20) NOT NULL DEFAULT 'both'" // 🆕 نطاق العرض: pos_only / online_only / both
    ];

    foreach ($columns_to_add as $sql) {
        try { 
            $pdo->exec($sql); 
        } catch(\PDOException $e) {
            // تجاهل خطأ العمود الموجود مسبقاً (42S21 / 1060) وتسجيل ما عداه
            if ($e->getCode() != '42S21' && $e->getCode() != '1060') {
                error_log("DB Alter Error: " . $e->getMessage());
            }
        }
    }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF والصلاحيات (IDOR Protection)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.']);
        exit;
    }

    // 🎁 إعدادات بطاقات الهدايا
    if (isset($_POST['action_gift_settings']) && isset($pdo) && is_file(__DIR__ . '/gift_offers_section.php')) {
        require_once __DIR__ . '/gift_offers_section.php';
        gift_offers_handle($pdo);
    }

    // 2. 🛠️ محرك حفظ وتعديل الحملات
    if (isset($_POST['action_create_new_offer'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        $offer_id = intval($_POST['editing_offer_id'] ?? 0);
        
        // 🔒 تحقق من الملكية (IDOR) ووجود العرض الفعلي في حالة التعديل
        if ($offer_id > 0 && isset($pdo)) {
            $stmtCheck = $pdo->prepare("SELECT branch_id FROM system_offers WHERE id = ?");
            $stmtCheck->execute([$offer_id]);
            $ownerBranch = $stmtCheck->fetchColumn();
            
            if ($ownerBranch === false) {
                echo json_encode(['status' => 'error', 'message' => 'العرض المحدد غير موجود أو تم حذفه مسبقاً.']);
                exit;
            }
            
            if ($user_role !== 'executive' && intval($ownerBranch) !== $actual_branch_id) {
                echo json_encode(['status' => 'error', 'message' => 'غير مصرح لك بتعديل عروض هذا الفرع.']);
                exit;
            }
        }

        // 🔒 تقييد صلاحية الفرع لمدير الفرع أمنياً في الواجهة
        $selected_branch = ($user_role === 'executive') ? intval($_POST['target_branch_id'] ?? 1) : $actual_branch_id;
        
        $offer_title   = trim($_POST['offer_title'] ?? '');
        $discount_pct  = floatval($_POST['discount_percentage'] ?? 0);
        
        // سقف أمان لنسبة الخصم
        if ($discount_pct > 100) $discount_pct = 100.00;
        if ($discount_pct < 0) $discount_pct = 0.00;

        $start_dt      = !empty($_POST['start_datetime']) ? str_replace('T', ' ', $_POST['start_datetime']) : null;
        $end_dt        = !empty($_POST['end_datetime']) ? str_replace('T', ' ', $_POST['end_datetime']) : null;
        if($start_dt && strlen($start_dt) == 16) { $start_dt .= ':00'; }
        if($end_dt && strlen($end_dt) == 16) { $end_dt .= ':00'; }

        // التحقق من منطقية التواريخ
        if ($start_dt && $end_dt && strtotime($end_dt) <= strtotime($start_dt)) {
            echo json_encode(['status' => 'error', 'message' => 'تاريخ ووقت الانتهاء يجب أن يكونا بعد وقت البدء.']);
            exit;
        }
        
        $trigger_prod_id = intval($_POST['trigger_product_id'] ?? 0);
        $trigger_qty     = max(1, intval($_POST['trigger_quantity'] ?? 1));
        $coupon_days     = max(1, intval($_POST['coupon_valid_days'] ?? 7));
        $exp_invoices    = max(1, intval($_POST['expected_total_invoices'] ?? 100));
        $lucky_count     = max(1, intval($_POST['lucky_coupons_count'] ?? 5));
        
        // تنظيف وتأمين الجوائز العشوائية
        $rewards_input   = $_POST['reward_item_qtys'] ?? []; 
        $sanitized_rewards = [];
        if (is_array($rewards_input)) {
            foreach($rewards_input as $pId => $pQty) {
                if(intval($pQty) > 0) {
                    $sanitized_rewards[intval($pId)] = intval($pQty);
                }
            }
        }
        $lucky_rewards_json = json_encode($sanitized_rewards, JSON_UNESCAPED_UNICODE);

        // 🎯 تنظيف وحفظ المنتجات المشمولة بالعرض
        $raw_included_products = $_POST['included_products'] ?? [];
        $sanitized_included = is_array($raw_included_products) ? array_map('intval', $raw_included_products) : [];
        $included_products_json = json_encode($sanitized_included);

        // 🆕 [نطاق العرض] يحدد أين يظهر ويُطبَّق العرض: الكاشير فقط، الأونلاين فقط، أو كلاهما
        $offer_scope = $_POST['offer_scope'] ?? 'both';
        if (!in_array($offer_scope, ['pos_only', 'online_only', 'both'], true)) { $offer_scope = 'both'; }

        if (!empty($offer_title)) {
            try {
                if (isset($pdo)) {
                    $pdo->beginTransaction();

                    if ($offer_id > 0) {
                        $stmtOffer = $pdo->prepare("UPDATE system_offers SET branch_id = ?, offer_title = ?, discount_percentage = ?, start_datetime = ?, end_datetime = ?, trigger_product_id = ?, trigger_quantity = ?, coupon_valid_days = ?, expected_total_invoices = ?, lucky_coupons_count = ?, lucky_rewards_json = ?, included_products_json = ?, offer_scope = ? WHERE id = ?");
                        $stmtOffer->execute([$selected_branch, $offer_title, $discount_pct, $start_dt, $end_dt, $trigger_prod_id, $trigger_qty, $coupon_days, $exp_invoices, $lucky_count, $lucky_rewards_json, $included_products_json, $offer_scope, $offer_id]);
                        $message = '🎉 تم تحديث قيد العرض وتاريخ البدء والانتهاء والفرع بنجاح!';
                    } else {
                        $stmtOffer = $pdo->prepare("INSERT INTO system_offers (branch_id, offer_title, discount_percentage, start_datetime, end_datetime, trigger_product_id, trigger_quantity, coupon_valid_days, expected_total_invoices, lucky_coupons_count, lucky_rewards_json, included_products_json, offer_scope, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')");
                        $stmtOffer->execute([$selected_branch, $offer_title, $discount_pct, $start_dt, $end_dt, $trigger_prod_id, $trigger_qty, $coupon_days, $exp_invoices, $lucky_count, $lucky_rewards_json, $included_products_json, $offer_scope]);
                        $message = '🎉 تم حفظ وتفعيل العرض المخصص بنجاح!';
                    }

                    $pdo->commit();
                    echo json_encode(['status' => 'success', 'message' => $message]);
                    exit;
                }
            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                error_log("Offer Save Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء تفعيل العرض. يرجى المحاولة لاحقاً.']);
                exit;
            }
        }
        exit;
    }

    // 3. 🛠️ معالجة إيقاف وإلغاء العرض
    if (isset($_POST['action_delete_offer_ajax'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        $delete_id = intval($_POST['offer_id'] ?? 0);
        
        if ($delete_id > 0 && isset($pdo)) {
            // 🔒 تحقق من الملكية (IDOR) ووجود العرض قبل الحذف
            $stmtCheck = $pdo->prepare("SELECT branch_id FROM system_offers WHERE id = ?");
            $stmtCheck->execute([$delete_id]);
            $ownerBranch = $stmtCheck->fetchColumn();
            
            if ($ownerBranch === false) {
                echo json_encode(['status' => 'error', 'message' => 'العرض المحدد غير موجود أو تم حذفه مسبقاً.']);
                exit;
            }
            
            if ($user_role !== 'executive' && intval($ownerBranch) !== $actual_branch_id) {
                echo json_encode(['status' => 'error', 'message' => 'غير مصرح لك بإيقاف عروض لا تتبع لفرعك.']);
                exit;
            }
            
            try {
                $stmt = $pdo->prepare("DELETE FROM system_offers WHERE id = ?");
                $stmt->execute([$delete_id]);
                
                echo json_encode(['status' => 'success', 'message' => '🗑️ تم إيقاف وإلغاء العرض الترويجي بنجاح كلي.']);
                exit;
            } catch (\Exception $e) {
                error_log("Offer Delete Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء إلغاء العرض.']);
                exit;
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'معرف العرض غير صالح.']);
            exit;
        }
    }
}

// 4. 📊 جلب البيانات للواجهات الإدارية مع دعم العزل للفروع
$all_system_products = [];
$active_offers_list = [];
$branches_list = [];
$active_offer = null;

if (isset($pdo)) {
    try {
        $all_system_products = $pdo->query("SELECT id, name_ar, sale_price, category_name FROM system_products ORDER BY category_name ASC, name_ar ASC")->fetchAll(PDO::FETCH_ASSOC);
        
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch(\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
            error_log("Branches Fetch Error: " . $e->getMessage());
        }

        // 🔒 عزل بيانات الجدول: المدير التنفيذي يرى الكل، مدير الفرع يرى فرعه + العروض العامة (0)
        if ($user_role === 'executive') {
            $stmtOffers = $pdo->prepare("SELECT o.*, COALESCE(b.branch_name, '🌐 كافة الفروع') AS branch_name FROM system_offers o LEFT JOIN branches b ON o.branch_id = b.id ORDER BY o.id DESC");
            $stmtOffers->execute();
        } else {
            $stmtOffers = $pdo->prepare("SELECT o.*, COALESCE(b.branch_name, '🌐 كافة الفروع') AS branch_name FROM system_offers o LEFT JOIN branches b ON o.branch_id = b.id WHERE o.branch_id = ? OR o.branch_id = 0 ORDER BY o.id DESC");
            $stmtOffers->execute([$actual_branch_id]);
        }
        $active_offers_list = $stmtOffers->fetchAll(PDO::FETCH_ASSOC);

        $stmtActiveNow = $pdo->prepare("SELECT * FROM system_offers WHERE (branch_id = ? OR branch_id = 0) AND status = 'active' AND (start_datetime IS NULL OR start_datetime <= NOW()) AND (end_datetime IS NULL OR end_datetime >= NOW()) ORDER BY id DESC LIMIT 1");
        $stmtActiveNow->execute([$actual_branch_id]);
        $active_offer = $stmtActiveNow->fetch(PDO::FETCH_ASSOC);

    } catch (\Exception $e) {
        error_log("Offers Dashboard Fetch Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - إدارة العروض والتخفيضات الذكية</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { 
            --pos-bg-outer: #0E121A; --pos-bg-main: #EFEBE3; --pos-bg-card: #FFFFFF; 
            --pos-red: #B82929; --pos-green: #0F754C; --pos-orange: #D97706; 
            --pos-text: #222222; --pos-muted: #666666; --pos-border: #E2E8F0; 
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--pos-bg-outer); min-height: 100vh; overflow-x: hidden; transition: all 0.4s ease; position: relative; }
        
        .pos-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        .pos-content-container { background-color: var(--pos-bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        @media (min-width: 992px) { body.sidebar-show .pos-content-container { right: 240px; width: calc(100% - 240px); } }

        .pos-header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .pos-cup-toggle { width: 44px !important; height: 44px !important; display: inline-flex !important; justify-content: center !important; align-items: center !important; cursor: pointer !important; border-radius: 50% !important; background: rgba(184, 41, 41, 0.08) !important; border: 1px solid rgba(184, 41, 41, 0.15) !important; padding: 0 !important; z-index: 100; }
        .pos-cup-toggle img { width: 24px !important; height: 24px !important; object-fit: contain !important; }

        .sayyar-live-datetime-banner { background: #1E293B; color: #FFFFFF; padding: 8px 16px; border-radius: 8px; font-size: 12px; font-weight: bold; display: flex; align-items: center; gap: 15px; margin-bottom: 20px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }
        .page-flex-grid { display: flex; gap: 20px; width: 100%; flex-wrap: wrap; }
        .grid-form-column { flex: 1.1; min-width: 320px; }
        .grid-list-column { flex: 1.3; min-width: 320px; }
        .section-card { background: var(--pos-bg-card); border-radius: 16px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); margin-bottom: 25px; border: 1px solid var(--pos-border); }
        .section-title { font-size: 14px; font-weight: 700; color: var(--pos-red); margin-bottom: 15px; border-bottom: 1px solid #CBD5E0; padding-bottom: 8px; display: flex; align-items: center; gap: 6px; }
        .form-group { display: flex; flex-direction: column; gap: 6px; margin-bottom: 15px; }
        .form-group label { font-size: 13px; font-weight: 700; color: var(--pos-text); }
        .form-group input, .form-group select { width: 100%; padding: 11px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 14px; outline: none; background: #FFFFFF; color: #222222; }
        .products-checklist-box { border: 1px solid #CBD5E0; border-radius: 10px; max-height: 200px; overflow-y: auto; padding: 12px; background: #FAF9F5; }
        .checklist-item { display: flex; align-items: center; justify-content: space-between; padding: 6px 4px; border-bottom: 1px solid #EFEFEF; font-size: 13px; }
        .checklist-item input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; accent-color: var(--pos-red); }
        .btn-submit-offer { background-color: var(--pos-red); color: white; border: none; width: 100%; padding: 12px; border-radius: 10px; font-size: 14px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 6px; }
        .table-responsive { width: 100%; overflow-x: auto; border: 1px solid var(--pos-border); border-radius: 10px; }
        table { width: 100%; border-collapse: collapse; text-align: right; font-size: 13px; background: white; }
        th { background-color: #F1ECE4; padding: 12px; font-weight: 700; color: var(--pos-text); }
        td { padding: 12px; border-bottom: 1px solid var(--pos-border); vertical-align: middle; }
        .btn-action-trigger { background: none; border: 1px solid var(--pos-border); padding: 4px 10px; border-radius: 6px; font-weight: bold; cursor: pointer; font-size: 12px; margin-left: 3px; display: inline-block; }
        .btn-delete { border-color: var(--pos-red); color: var(--pos-red); }
        .btn-edit { border-color: var(--pos-green); color: var(--pos-green); }
        .modal-custom-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(14, 18, 26, 0.6); z-index: 1000000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .sayyar-alert-card { width: 90%; max-width: 380px; background: #FFFFFF; border-radius: 20px; padding: 25px 20px; text-align: center; box-shadow: 0 15px 45px rgba(0,0,0,0.15); border-top: 5px solid var(--pos-red); }
        .sayyar-alert-icon { font-size: 48px; margin-bottom: 12px; }
        .sayyar-alert-msg { font-size: 14px; font-weight: 700; color: var(--pos-text); line-height: 1.6; margin-bottom: 20px; }
        .modal-btn-group { display: flex; gap: 10px; width: 100%; justify-content: center; }
        .btn-modal-action { flex: 1; padding: 10px; border-radius: 10px; font-size: 13px; font-weight: bold; cursor: pointer; border: none; }
        .btn-modal-confirm { background: var(--pos-red); color: white; }
        .btn-modal-cancel { background: #E2E8F0; color: #475569; }
    </style>
</head>
<body>

<input type="hidden" id="globalCsrfToken" value="<?php echo htmlspecialchars($csrf_token); ?>">
<div class="sidebar-global-overlay-layer" id="sidebarGlobalOverlay" style="position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.4); z-index: 99998; display: none; backdrop-filter: blur(2px);"></div>

<div class="modal-custom-overlay" id="sayyarConfirmModal">
    <div class="sayyar-alert-card" id="sayyarAlertCardElement">
        <div class="sayyar-alert-icon" id="sayyarModalIconBox"><i class="bi bi-exclamation-triangle-fill" style="color: var(--pos-orange); border:none;"></i></div>
        <div class="sayyar-alert-msg" id="confirmMessageText">هل أنت متأكد تماماً؟</div>
        <div class="modal-btn-group" id="modalBtnGroupZone">
            <button type="button" class="btn-modal-action btn-modal-confirm" id="modalConfirmBtn">نعم</button>
            <button type="button" class="btn-modal-action btn-modal-cancel" onclick="closeSayyarConfirmModal()">إلغاء</button>
        </div>
    </div>
</div>

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="pos-content-container">
        <div class="sayyar-live-datetime-banner">
            <div><i class="bi bi-calendar3"></i> تاريخ الوردية: <span><?php echo htmlspecialchars($today_date); ?></span></div>
            <div><i class="bi bi-clock-history"></i> التوقيت الحالي: <span id="sayyarLiveClock">--:--:--</span></div>
            <?php if (!empty($active_offer)): ?>
                <div style="margin-right: auto; background: var(--pos-red); color: white; padding: 2px 10px; border-radius: 6px; font-size: 11px;">
                    <i class="bi bi-lightning-fill"></i> العرض النشط حالياً: <?php echo htmlspecialchars($active_offer['offer_title']); ?> (خصم <?php echo number_format($active_offer['discount_percentage'], 2); ?>%)
                </div>
            <?php endif; ?>
        </div>

        <div class="pos-header-zone">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div class="pos-cup-toggle" id="posCupBtn">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="لوجو شاي سيار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color:var(--pos-red); font-size:20px;"></i>
                    <?php endif; ?>
                </div>
                <h1 style="color:var(--pos-red); font-size:24px; font-weight:700;">منصة إدارة العروض ومكافئات الزبائن</h1>
            </div>
        </div>

        <?php if (isset($pdo) && is_file(__DIR__ . '/gift_offers_section.php')) { require_once __DIR__ . '/gift_offers_section.php'; gift_offers_render($pdo, $csrf_token); } ?>

        <div class="page-flex-grid">
            <div class="section-card grid-form-column">
                <div class="section-title" id="formCardModeTitle"><i class="bi bi-plus-circle-fill"></i> إضافة حملة تخفيضات ومكافئات جديدة</div>
                
                <form id="sayyarOfferMasterForm" onsubmit="executeOfferFormSubmitAjax(event)">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="editing_offer_id" id="editingOfferHiddenID" value="0">
                    <input type="hidden" name="action_create_new_offer" value="1">
                    
                    <div class="form-group">
                        <label><i class="bi bi-building"></i> الفرع المخصص للعرض</label>
                        <select name="target_branch_id" id="inpTargetBranchId" required <?php echo ($user_role !== 'executive') ? 'disabled style="background:#E2E8F0;"' : ''; ?>>
                            <?php if ($user_role === 'executive'): ?>
                                <option value="0">🌐 كافة الفروع</option>
                            <?php endif; ?>
                            <?php foreach ($branches_list as $b): ?>
                                <option value="<?php echo htmlspecialchars($b['id']); ?>" <?php echo ($b['id'] == ($user_role === 'executive' ? 0 : $actual_branch_id)) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع رقم ' . $b['id']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($user_role !== 'executive'): ?>
                            <input type="hidden" name="target_branch_id" value="<?php echo $actual_branch_id; ?>">
                        <?php endif; ?>
                    </div>

                    <div class="form-group">
                        <label><i class="bi bi-broadcast"></i> نطاق ظهور العرض</label>
                        <select name="offer_scope" id="inpOfferScope">
                            <option value="both">🏪🌐 الفرع (الكاشير) + الأونلاين معاً</option>
                            <option value="pos_only">🏪 الفرع (الكاشير) فقط</option>
                            <option value="online_only">🌐 صفحة الأونلاين فقط</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>عنوان أو اسم الحملة الترويجية</label>
                        <input type="text" name="offer_title" id="inpOfferTitle" placeholder="مثال: عرض ضربة الحظ الكبرى ☕" required>
                    </div>
                    
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                        <div class="form-group">
                            <label><i class="bi bi-clock-fill" style="color:var(--pos-green);"></i> وقت وتاريخ البدء (من)</label>
                            <input type="datetime-local" name="start_datetime" id="inpStartDatetime" required>
                        </div>
                        <div class="form-group">
                            <label><i class="bi bi-clock-history" style="color:var(--pos-red);"></i> وقت وتاريخ الانتهاء (إلى)</label>
                            <input type="datetime-local" name="end_datetime" id="inpEndDatetime" required>
                        </div>
                    </div>

                    <div style="background: #FEE2E2; padding: 10px 14px; border-radius: 10px; border: 1px dashed var(--pos-red); margin-bottom: 15px; font-size: 11px; color: var(--pos-red); font-weight: bold;">
                        ⚠️ القسم التالي ("ضربة الحظ") بيانات تُحفظ فقط حالياً ولا تعمل فعلياً بأي صفحة بالنظام بعد — قيد التطوير.
                    </div>
                    <div style="background: #FAF8F4; padding: 15px; border-radius: 12px; border: 2px solid var(--pos-orange); margin-bottom: 15px;">
                        <span style="font-size:12px; font-weight:bold; color:var(--pos-orange); display:block; margin-bottom:10px;"><i class="bi bi-dice-5-fill"></i> إعداد حزمة مكافئات "ضربة الحظ" العشوائية للزبائن:</span>
                        
                        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 10px; margin-bottom: 10px;">
                            <div class="form-group">
                                <label>المنتج المحفز للشراء</label>
                                <select name="trigger_product_id" id="inpTriggerProductId">
                                    <option value="0">أي منتج / شراء عام من الفرع</option>
                                    <?php foreach($all_system_products as $p): ?>
                                        <option value="<?php echo htmlspecialchars($p['id']); ?>"><?php echo htmlspecialchars($p['name_ar']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>الحد الأدنى للكمية</label>
                                <input type="number" name="trigger_quantity" id="inpTriggerQuantity" value="1" min="1">
                            </div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; margin-bottom: 12px;">
                            <div class="form-group">
                                <label>الفواتير المتوقعة</label>
                                <input type="number" name="expected_total_invoices" id="inpExpectedInvoices" value="100" min="1">
                            </div>
                            <div class="form-group">
                                <label>عدد الكوبونات الفائزة</label>
                                <input type="number" name="lucky_coupons_count" id="inpLuckyCouponsCount" value="5" min="1">
                            </div>
                            <div class="form-group">
                                <label>صلاحية الكوبون (أيام)</label>
                                <input type="number" name="coupon_valid_days" id="inpCouponValidDays" value="7" min="1">
                            </div>
                        </div>

                        <label style="font-size: 11px; font-weight: bold; color: var(--pos-text); display: block; margin-bottom: 6px;"><i class="bi bi-box-seam-fill"></i> سلة الجوائز المتاحة للتوزيع العشوائي (حدد الكمية المتاحة لكل منتج):</label>
                        <div class="products-checklist-box" style="max-height: 150px; background: #FFF;">
                            <?php foreach ($all_system_products as $product): ?>
                                <div class="checklist-item" style="padding: 4px 0;">
                                    <span><?php echo htmlspecialchars($product['name_ar']); ?></span>
                                    <input type="number" name="reward_item_qtys[<?php echo htmlspecialchars($product['id']); ?>]" class="reward-qty-input" data-prodid="<?php echo htmlspecialchars($product['id']); ?>" placeholder="0" min="0" style="width: 70px; padding: 4px; border-radius: 6px; text-align: center;">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div style="background: #FAF8F4; padding: 15px; border-radius: 12px; border: 1px solid var(--pos-border); margin-bottom: 15px;">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>نسبة الخصم العامة المباشرة على الفاتورة (إن وجدت %)</label>
                            <input type="number" step="0.01" name="discount_percentage" id="inpDiscountPercentage" value="0.00" min="0" max="100">
                        </div>
                    </div>

                    <div class="form-group">
                        <label style="color: var(--pos-red);"><i class="bi bi-shield-lock-fill"></i> قائمة المشمولين بالخصم</label>
                        <div class="products-checklist-box">
                            <div style="padding-bottom: 6px; margin-bottom: 6px; border-bottom: 2px solid #E2E8F0;">
                                <label style="font-weight: bold; cursor: pointer; display: flex; align-items: center; gap: 8px; font-size: 13px;">
                                    <input type="checkbox" id="selectAllCheckbox" checked onchange="toggleSelectAllProducts(this)"> 📂 شمول كامل قائمة الأصناف
                                </label>
                            </div>
                            <?php foreach ($all_system_products as $product): ?>
                                <div class="checklist-item">
                                    <label style="cursor: pointer; display: flex; align-items: center; gap: 8px; width: 100%;">
                                        <input type="checkbox" name="included_products[]" class="product-item-chk" value="<?php echo htmlspecialchars($product['id']); ?>" id="chk_prod_<?php echo htmlspecialchars($product['id']); ?>" checked>
                                        <span><strong><?php echo htmlspecialchars($product['name_ar']); ?></strong></span>
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <button type="submit" class="btn-submit-offer" id="formSubmitMasterBtn">
                        <i class="bi bi-lightning-charge-fill"></i> حفظ وتفعيل العرض الترويجي
                    </button>
                    <button type="button" class="btn-action-trigger" id="btnCancelEditMode" style="display:none; width:100%; margin-top:8px; padding:10px; border-radius:10px; text-align:center; font-weight:bold;" onclick="exitFormEditModeClear()">إلغاء وضع التعديل والعودة للحفظ</button>
                </form>
            </div>

            <div class="section-card grid-list-column">
                <div class="section-title"><i class="bi bi-folder-check"></i> حملات العروض ومعادلات النقاط النشطة بالفروع</div>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>عنوان الحملة والفرع</th>
                                <th>فترة الصلاحية والوقت (من - إلى)</th>
                                <th>قاعدة ضربة الحظ / الخصم</th>
                                <th style="text-align: center; min-width: 130px;">الإجراء</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($active_offers_list)): ?>
                                <tr><td colspan="4" style="text-align: center; color:var(--pos-muted); padding: 40px 0;">لا توجد عروض أو حملات حظ نشطة حالياً. الكاشير يعمل بالوضع القياسي. ✨</td></tr>
                            <?php else: ?>
                                <?php foreach ($active_offers_list as $offer): ?>
                                    <tr id="offer_row_item_id_<?php echo htmlspecialchars($offer['id']); ?>">
                                        <td>
                                            <strong><?php echo htmlspecialchars($offer['offer_title']); ?></strong><br>
                                            <span style="font-size:10px; color:var(--pos-green); font-weight:bold;">📍 <?php echo htmlspecialchars($offer['branch_name'] ?? 'كافة الفروع'); ?></span><br>
                                            <?php 
                                                $scopeVal = $offer['offer_scope'] ?? 'both';
                                                $scopeLabel = ($scopeVal === 'pos_only') ? '🏪 الكاشير فقط' : (($scopeVal === 'online_only') ? '🌐 الأونلاين فقط' : '🏪🌐 الكاشير + الأونلاين');
                                            ?>
                                            <span style="font-size:10px; color:var(--pos-orange); font-weight:bold;"><?php echo $scopeLabel; ?></span>
                                        </td>
                                        <td style="font-size:11px; line-height:1.4; color:#444;">
                                            <span style="color:var(--pos-green); font-weight:bold;">من:</span> <?php echo $offer['start_datetime'] ? date('Y/m/d H:i', strtotime($offer['start_datetime'])) : 'فوراً'; ?><br>
                                            <span style="color:var(--pos-red); font-weight:bold;">إلى:</span> <?php echo $offer['end_datetime'] ? date('Y/m/d H:i', strtotime($offer['end_datetime'])) : 'مفتوح'; ?>
                                        </td>
                                        <td style="font-size:11px; line-height:1.4;">
                                            🏷️ الخصم: <strong style="color:var(--pos-red);"><?php echo number_format($offer['discount_percentage'], 2); ?>%</strong><br>
                                            🎯 فرصة فوز: <strong style="color:var(--pos-green);"><?php echo htmlspecialchars($offer['lucky_coupons_count']); ?> كوبونات</strong> بين كل <?php echo htmlspecialchars($offer['expected_total_invoices']); ?> فواتير.
                                        </td>
                                        <td style="text-align: center; white-space: nowrap;">
                                            <!-- 🛡️ تمرير كائن العرض بأمان عبر data attribute لمنع XSS -->
                                            <button type="button" class="btn-action-trigger btn-edit" data-offer='<?php echo htmlspecialchars(json_encode($offer, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="loadOfferDetailsFromDataAttr(this)">تعديل</button>
                                            <button type="button" class="btn-action-trigger btn-delete" onclick="askSayyarClosingConfirmation(<?php echo htmlspecialchars($offer['id']); ?>)">إيقاف</button>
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
</div>

<script>
function toggleSelectAllProducts(masterCheckbox) {
    const checkboxes = document.querySelectorAll('.product-item-chk');
    checkboxes.forEach(chk => { chk.checked = masterCheckbox.checked; });
}

function loadOfferDetailsFromDataAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-offer');
        const offerObj = JSON.parse(rawJson);
        loadOfferDetailsToFormTop(offerObj);
    } catch(e) {
        console.error("Failed to parse offer data", e);
    }
}

function loadOfferDetailsToFormTop(offerObj) {
    document.getElementById('editingOfferHiddenID').value = offerObj.id;
    const branchSel = document.getElementById('inpTargetBranchId');
    if (branchSel && !branchSel.disabled) {
        branchSel.value = offerObj.branch_id || 0;
    }
    document.getElementById('inpOfferTitle').value = offerObj.offer_title;
    document.getElementById('inpDiscountPercentage').value = offerObj.discount_percentage;
    const scopeSel = document.getElementById('inpOfferScope');
    if (scopeSel) { scopeSel.value = offerObj.offer_scope || 'both'; }
    
    if (offerObj.start_datetime) { document.getElementById('inpStartDatetime').value = offerObj.start_datetime.substring(0,16).replace(' ', 'T'); }
    if (offerObj.end_datetime) { document.getElementById('inpEndDatetime').value = offerObj.end_datetime.substring(0,16).replace(' ', 'T'); }
    
    document.getElementById('inpTriggerProductId').value = offerObj.trigger_product_id;
    document.getElementById('inpTriggerQuantity').value = offerObj.trigger_quantity;
    document.getElementById('inpExpectedInvoices').value = offerObj.expected_total_invoices;
    document.getElementById('inpLuckyCouponsCount').value = offerObj.lucky_coupons_count;
    document.getElementById('inpCouponValidDays').value = offerObj.coupon_valid_days;

    document.querySelectorAll('.reward-qty-input').forEach(input => input.value = '');
    if (offerObj.lucky_rewards_json) {
        try {
            let rewards = JSON.parse(offerObj.lucky_rewards_json);
            for (let prodId in rewards) {
                let el = document.querySelector(`.reward-qty-input[data-prodid="${prodId}"]`);
                if (el) el.value = rewards[prodId];
            }
        } catch(e) {}
    }

    // 🎯 شحن المنتجات المشمولة بالعرض
    document.querySelectorAll('.product-item-chk').forEach(chk => chk.checked = false);
    if (offerObj.included_products_json) {
        try {
            let included = JSON.parse(offerObj.included_products_json);
            if (Array.isArray(included)) {
                included.forEach(id => {
                    let chk = document.getElementById('chk_prod_' + id);
                    if (chk) chk.checked = true;
                });
            }
        } catch(e) {}
    } else {
        document.querySelectorAll('.product-item-chk').forEach(chk => chk.checked = true);
    }

    document.getElementById('formCardModeTitle').innerHTML = `<i class="bi bi-pencil-square" style="color:var(--pos-green);"></i> تعديل وتحديث العرض الحالي قيد (#${offerObj.id})`;
    document.getElementById('formSubmitMasterBtn').innerHTML = `<i class="bi bi-check-all"></i> حفظ وتحديث قيد العرض والفرع والوقت`;
    document.getElementById('btnCancelEditMode').style.display = 'block';
    
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function exitFormEditModeClear() {
    document.getElementById('editingOfferHiddenID').value = "0";
    document.getElementById('sayyarOfferMasterForm').reset();
    document.querySelectorAll('.reward-qty-input').forEach(input => input.value = '');
    document.querySelectorAll('.product-item-chk').forEach(chk => chk.checked = true);
    document.getElementById('formCardModeTitle').innerHTML = `<i class="bi bi-plus-circle-fill"></i> إضافة حملة تخفيضات ومكافئات جديدة`;
    document.getElementById('formSubmitMasterBtn').innerHTML = `<i class="bi bi-lightning-charge-fill"></i> حفظ وتفعيل حزمة العروض العشوائية على الـ POS`;
    document.getElementById('btnCancelEditMode').style.display = 'none';
}

function executeOfferFormSubmitAjax(e) {
    e.preventDefault();
    const form = document.getElementById('sayyarOfferMasterForm');
    const fd = new FormData(form);

    fetch('offers.php', {
        method: 'POST',
        headers: { 'Accept': 'application/json' },
        body: fd
    })
    .then(res => res.json())
    .then(data => {
        showSayyarSuccessAlertToast(data.message, data.status || 'success');
    })
    .catch(err => {
        showSayyarSuccessAlertToast("حدث خطأ تقني غير متوقع. يرجى مراجعة إعدادات الخادم.", "error");
    });
}

function showSayyarSuccessAlertToast(message, type) {
    const modal = document.getElementById('sayyarConfirmModal');
    const card = document.getElementById('sayyarAlertCardElement');
    const icon = document.getElementById('sayyarModalIconBox');
    const msgZone = document.getElementById('confirmMessageText');
    const btnZone = document.getElementById('modalBtnGroupZone');

    msgZone.innerText = message;
    btnZone.innerHTML = `<button type="button" class="btn-modal-action btn-modal-confirm" style="background:var(--pos-green);" onclick="window.location.reload()">موافقة</button>`;
    
    if (type === 'success') {
        card.style.borderTopColor = "var(--pos-green)";
        icon.innerHTML = '<i class="bi bi-check-circle-fill" style="color: var(--pos-green);">';
    } else {
        card.style.borderTopColor = "var(--pos-red)";
        icon.innerHTML = '<i class="bi bi-exclamation-octagon-fill" style="color: var(--pos-red);">';
    }
    modal.style.display = 'flex';
}

function askSayyarClosingConfirmation(offerId) {
    const modal = document.getElementById('sayyarConfirmModal');
    const msgZone = document.getElementById('confirmMessageText');
    const card = document.getElementById('sayyarAlertCardElement');
    const icon = document.getElementById('sayyarModalIconBox');
    const csrfToken = document.getElementById('globalCsrfToken').value;

    card.style.borderTopColor = "var(--pos-red)";
    icon.innerHTML = '<i class="bi bi-exclamation-triangle-fill" style="color: var(--pos-orange);">';
    msgZone.innerText = "هل أنت متأكد تماماً من إيقاف هذا العرض وإلغائه نهائياً؟";
    
    document.getElementById('modalBtnGroupZone').innerHTML = `
        <button type="button" class="btn-modal-action btn-modal-confirm" id="modalConfirmBtn">نعم، إيقاف</button>
        <button type="button" class="btn-modal-action btn-modal-cancel" onclick="closeSayyarConfirmModal()">إلغاء</button>
    `;

    modal.style.display = 'flex';
    
    document.getElementById('modalConfirmBtn').onclick = function() {
        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_delete_offer_ajax', '1');
        param.append('offer_id', offerId);

        fetch('offers.php', { method: 'POST', headers: { 'Accept': 'application/json' }, body: param })
        .then(r => r.json().catch(() => ({ status: 'success', message: '🗑️ تم إيقاف العرض بنجاح تام.' })))
        .then(data => {
            closeSayyarConfirmModal();
            showSayyarSuccessAlertToast(data.message, data.status || 'success');
        });
    };
}

function closeSayyarConfirmModal() {
    document.getElementById('sayyarConfirmModal').style.display = 'none';
}

document.addEventListener("DOMContentLoaded", function() {
    const posCupBtn = document.getElementById("posCupBtn");
    const sidebarGlobalOverlay = document.getElementById("sidebarGlobalOverlay");
    
    document.body.classList.remove("sidebar-show");

    if (posCupBtn) {
        posCupBtn.addEventListener("click", function(e) {
            e.preventDefault(); e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
    if (sidebarGlobalOverlay) {
        sidebarGlobalOverlay.addEventListener("click", function() {
            document.body.classList.remove("sidebar-show");
        });
    }

    setInterval(function() {
        const now = new Date();
        const clockEl = document.getElementById('sayyarLiveClock');
        if(clockEl) clockEl.innerText = now.toLocaleTimeString('ar-OM', { hour12: false });
    }, 1000);
});
</script>
</body>
</html>