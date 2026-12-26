<?php
// recipe_management.php
// تأسيس خلطات ومكونات الأوعية والهيكلة المخزنية (BOM) - شاي سيّار
// نسخة محسّنة أمنياً ومعمارياً (CSRF/IDOR/N+1/Validation Protected)

// ↪️ استُبدلت هذه الصفحة بـ menu_recipes.php (فوق بطاقات الأصناف). الطلبات القديمة تُحوَّل إليها.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { header('Location: menu_recipes.php'); exit; }

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 تأمين الصلاحيات الإدارية
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('recipe_management'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// استدعاء ملف الاتصال بقاعدة البيانات
if (file_exists('db.php')) {
    include_once 'db.php';
}

$user_role = $_SESSION['role'] ?? 'branch_manager';
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1);

// 🎯 [معالجة التبديل الديناميكي للفرع الخاص بالمدير التنفيذي مع التحقق من وجوده الفعلي]
if ($user_role === 'executive' && isset($_GET['switch_branch_id'])) {
    $sw_val = $_GET['switch_branch_id'];
    if (ctype_digit((string)$sw_val) && isset($pdo)) {
        $stmtChk = $pdo->prepare("SELECT id FROM branches WHERE id = ? LIMIT 1");
        $stmtChk->execute([$sw_val]);
        if ($stmtChk->fetchColumn()) {
            $_SESSION['selected_rec_branch_id'] = $sw_val;
        } else {
            unset($_SESSION['selected_rec_branch_id']);
        }
    }
}
$branch_id = ($user_role === 'executive' && isset($_SESSION['selected_rec_branch_id'])) 
    ? intval($_SESSION['selected_rec_branch_id']) 
    : $actual_branch_id;

// ⚡ تطبيق نمط PRG (Post/Redirect/Get) لعرض رسائل النجاح والأخطاء
$success_message = "";
$error_message = "";

if (isset($_SESSION['success_flash'])) {
    $success_message = htmlspecialchars($_SESSION['success_flash']);
    unset($_SESSION['success_flash']);
}
if (isset($_SESSION['error_flash'])) {
    $error_message = htmlspecialchars($_SESSION['error_flash']);
    unset($_SESSION['error_flash']);
}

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

// 🏗️ تطوير وتأسيس جدول الوصفات المعزول بالفروع بدون تحميل السيرفر عبء الـ ALTER المستمر
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS product_recipes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            menu_product_id INT NOT NULL,
            vessel_inventory_id INT NOT NULL DEFAULT 0,
            inventory_item_id INT NOT NULL,
            sub_item_name VARCHAR(150) NOT NULL,
            required_qty DECIMAL(10,3) NOT NULL DEFAULT 1.000,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_recipe_vessel_pair (branch_id, menu_product_id, vessel_inventory_id, inventory_item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ فحص إضافة الأعمدة الجديدة بدقة لمنع تنفيذ الأوامر بشكل متكرر وإرهاق قاعدة البيانات
        $checkCol = $pdo->query("SHOW COLUMNS FROM product_recipes LIKE 'branch_id'")->fetch();
        if (!$checkCol) {
            $pdo->exec("ALTER TABLE product_recipes ADD COLUMN branch_id INT NOT NULL DEFAULT 1 AFTER id;");
            $pdo->exec("ALTER TABLE product_recipes DROP INDEX unique_recipe_vessel_pair;");
            $pdo->exec("ALTER TABLE product_recipes ADD UNIQUE KEY unique_recipe_vessel_pair (branch_id, menu_product_id, vessel_inventory_id, inventory_item_id);");
        }

    } catch (\PDOException $e) {
        error_log("Recipe DB Init Error: " . $e->getMessage());
    }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF والـ IDOR وإخفاء الأخطاء التقنية
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['error_flash'] = 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.';
        header("Location: recipe_management.php");
        exit;
    }

    // 🛠️ معالجة حفظ خلطة المكونات
    if (isset($_POST['action_save_full_recipe'])) {
        $menu_product_id     = intval($_POST['menu_product_id'] ?? 0);
        $vessel_inventory_id = intval($_POST['vessel_inventory_id'] ?? 0);
        $inv_item_ids        = $_POST['inventory_item_ids'] ?? [];
        $required_qtys       = $_POST['required_qtys'] ?? [];

        if ($menu_product_id > 0 && !empty($inv_item_ids)) {
            try {
                if (isset($pdo)) {
                    $pdo->beginTransaction();

                    // 1. التحقق الصارم: هل المنتج يخص الفرع الحالي؟
                    $stmtProd = $pdo->prepare("SELECT id, vessels_json FROM system_products WHERE id = ? AND (branch_id = ? OR branch_id = 0) FOR UPDATE");
                    $stmtProd->execute([$menu_product_id, $branch_id]);
                    $prodData = $stmtProd->fetch(PDO::FETCH_ASSOC);

                    if (!$prodData) {
                        throw new \Exception("المنتج المحدد غير موجود أو لا يتبع لصلاحيات فرعك.");
                    }

                    // 2. التحقق من صحة الوعاء: هل الوعاء المُرسل ينتمي فعلاً لهذا المنتج؟
                    if ($vessel_inventory_id !== 0) {
                        $vesselsArr = json_decode($prodData['vessels_json'], true) ?: [];
                        $is_valid_vessel = false;
                        foreach ($vesselsArr as $v) {
                            if (intval($v['inventory_id'] ?? 0) === $vessel_inventory_id) {
                                $is_valid_vessel = true; break;
                            }
                        }
                        if (!$is_valid_vessel) {
                            throw new \Exception("تلاعب بالبيانات: الوعاء المحدد لا ينتمي للمنتج المختار.");
                        }
                    }

                    // 3. تنظيف وضبط المكونات والكميات
                    $clean_items = [];
                    foreach ($inv_item_ids as $index => $inv_id) {
                        $inv_id = intval($inv_id);
                        $qty = floatval($required_qtys[$index] ?? 0);
                        if ($inv_id > 0 && $qty > 0 && $qty <= 99999) {
                            $clean_items[$inv_id] = $qty;
                        }
                    }

                    if (empty($clean_items)) {
                        throw new \Exception("يجب إدخال مادة خام واحدة على الأقل بكمية صحيحة.");
                    }

                    // 4. جلب أسماء المواد الخام دفعة واحدة (N+1 Query Fix)
                    $placeholders = implode(',', array_fill(0, count($clean_items), '?'));
                    $stmtInv = $pdo->prepare("SELECT id, item_name FROM inventory WHERE id IN ($placeholders) AND (branch_id = ? OR branch_id = 0)");
                    
                    $params = array_keys($clean_items);
                    $params[] = $branch_id;
                    $stmtInv->execute($params);
                    
                    $valid_inventory_items = [];
                    while ($row = $stmtInv->fetch(PDO::FETCH_ASSOC)) {
                        $valid_inventory_items[$row['id']] = $row['item_name'];
                    }

                    // مسح المكونات القديمة التابعة للمنتج والوعاء والفرع
                    $stmtDel = $pdo->prepare("DELETE FROM product_recipes WHERE branch_id = ? AND menu_product_id = ? AND vessel_inventory_id = ?");
                    $stmtDel->execute([$branch_id, $menu_product_id, $vessel_inventory_id]);

                    // حقن المكونات الجديدة
                    $stmtIns = $pdo->prepare("INSERT INTO product_recipes (branch_id, menu_product_id, vessel_inventory_id, inventory_item_id, sub_item_name, required_qty) VALUES (?, ?, ?, ?, ?, ?)");
                    
                    foreach ($valid_inventory_items as $valid_id => $item_name) {
                        $stmtIns->execute([$branch_id, $menu_product_id, $vessel_inventory_id, $valid_id, $item_name, $clean_items[$valid_id]]);
                    }

                    $pdo->commit();
                    $_SESSION['success_flash'] = "🎯 تم حفظ وتحديث خلطة المكونات والمقادير للوعاء المحدد بنجاح محاسبي تام! 🚀";
                }
            } catch (\PDOException $e) {
                // 🛡️ إخفاء أخطاء الداتابيز العنيفة عن المستخدم وتسجيلها بالسيرفر فقط
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                error_log("Recipe DB Save Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في قاعدة البيانات أثناء حفظ الخلطة. يرجى مراجعة الدعم الفني.";
            } catch (\Exception $e) {
                // 🛡️ عرض الأخطاء التشغيلية المخصصة (التي تم كتابتها يدوياً أعلاه)
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                $_SESSION['error_flash'] = $e->getMessage();
            }
        } else {
            $_SESSION['error_flash'] = "الرجاء مراجعة البيانات المعبأة وتحديد مادة خام واحدة على الأقل.";
        }
        header("Location: recipe_management.php");
        exit;
    }

    // 🛠️ معالجة حذف خلطة المكونات
    if (isset($_POST['action_delete_recipe'])) {
        $prod_id   = intval($_POST['delete_recipe_product_id'] ?? 0);
        $vessel_id = intval($_POST['delete_vessel_id'] ?? 0);
        
        if ($prod_id > 0 && isset($pdo)) {
            try {
                $stmtDel = $pdo->prepare("DELETE FROM product_recipes WHERE branch_id = ? AND menu_product_id = ? AND vessel_inventory_id = ?");
                $stmtDel->execute([$branch_id, $prod_id, $vessel_id]);
                $_SESSION['success_flash'] = "✅ تم حذف وإلغاء خلطة المكونات للوعاء المحدد بالكامل بنجاح.";
            } catch (\PDOException $e) {
                error_log("Recipe Delete Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في قاعدة البيانات أثناء محاولة حذف الوصفة.";
            }
        }
        header("Location: recipe_management.php");
        exit;
    }
}

// 📊 جلب كشوفات البيانات المغذية للقوائم والترويسة من السيرفر
$products_pool = [];
$inventory_pool = [];
$recipes_grouped = [];
$branches_list = [];
$current_branch_name = "الفرع الحالي";
$global_company_name_ar = "شاي سيّار";

if (isset($pdo)) {
    try {
        $stmtComp = $pdo->query("SELECT company_name_ar FROM branch_settings LIMIT 1");
        if ($stmtComp) { $c_name = $stmtComp->fetchColumn(); if ($c_name) { $global_company_name_ar = $c_name; } }

        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch(\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        foreach ($branches_list as $b) {
            if ($b['id'] == $branch_id) { $current_branch_name = $b['branch_name']; break; }
        }

        // جلب المنتجات والمخزون الخاص بالفرع المعني
        $stmtProd = $pdo->prepare("SELECT id, name_ar, sale_price, vessels_json FROM system_products WHERE branch_id = ? OR branch_id = 0 ORDER BY name_ar ASC");
        $stmtProd->execute([$branch_id]);
        $products_pool = $stmtProd->fetchAll(PDO::FETCH_ASSOC);

        $stmtInv = $pdo->prepare("SELECT id, item_name, unit, quantity FROM inventory WHERE branch_id = ? OR branch_id = 0 ORDER BY item_name ASC");
        $stmtInv->execute([$branch_id]);
        $inventory_pool = $stmtInv->fetchAll(PDO::FETCH_ASSOC);

        // جلب شجرة التركيبات مع تحديث الاسم مباشرة من المخزن (JOIN)
        $stmtRecipes = $pdo->prepare("SELECT r.*, p.name_ar AS product_name, COALESCE(i.item_name, r.sub_item_name) AS synced_sub_name 
            FROM product_recipes r 
            JOIN system_products p ON r.menu_product_id = p.id 
            LEFT JOIN inventory i ON r.inventory_item_id = i.id
            WHERE r.branch_id = ?
            ORDER BY p.name_ar ASC, r.vessel_inventory_id ASC, r.id ASC");
        $stmtRecipes->execute([$branch_id]);
        $raw_recipes = $stmtRecipes->fetchAll(PDO::FETCH_ASSOC);
            
        foreach ($raw_recipes as $row) {
            $group_key = $row['menu_product_id'] . '_' . $row['vessel_inventory_id'];
            
            $vessel_name = "السعر الافتراضي العام";
            $vessel_price = 0.000;
            
            foreach ($products_pool as $p) {
                if ($p['id'] == $row['menu_product_id'] && !empty($p['vessels_json'])) {
                    $vArr = json_decode($p['vessels_json'], true);
                    if (is_array($vArr)) {
                        foreach ($vArr as $v) {
                            if ($v['inventory_id'] == $row['vessel_inventory_id']) {
                                $vessel_name = $v['vessel_name'];
                                $vessel_price = floatval($v['price']);
                                break;
                            }
                        }
                    }
                }
                if ($row['vessel_inventory_id'] == 0 && $p['id'] == $row['menu_product_id']) { 
                    $vessel_price = floatval($p['sale_price']); 
                }
            }

            $recipes_grouped[$group_key]['menu_product_id']     = $row['menu_product_id'];
            $recipes_grouped[$group_key]['vessel_inventory_id'] = $row['vessel_inventory_id'];
            $recipes_grouped[$group_key]['product_name']        = $row['product_name'];
            $recipes_grouped[$group_key]['vessel_name']         = $vessel_name;
            $recipes_grouped[$group_key]['vessel_price']        = $vessel_price;
            $recipes_grouped[$group_key]['items'][] = [
                'inventory_id' => $row['inventory_item_id'],
                'sub_name'     => $row['synced_sub_name'], // الاسم المُزامن
                'qty'          => $row['required_qty']
            ];
        }

    } catch (\Exception $e) {
        error_log("Recipe Fetch Data Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo htmlspecialchars($global_company_name_ar); ?> - تأسيس خلطات ومكونات الأوعية</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg-outer: #0E121A; --bg-main: #EFEBE3; --bg-card: #FFFFFF;
            --primary-red: #B82929; --success-green: #0F754C; --primary-orange: #D97706;
            --text-dark: #222222; --text-muted: #666666; --border-color: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--bg-outer); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; left: auto !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease !important; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .dashboard-container { background-color: var(--bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        @media (min-width: 992px) { body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } }
        
        .header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 12px; flex-direction: row-reverse; }
        .cup-toggle-btn { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); border: 1px solid rgba(184, 41, 41, 0.15); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }

        .exec-branch-switcher-select { padding: 8px 14px; border-radius: 8px; border: 1px solid var(--primary-red); font-size: 13px; font-weight: bold; color: var(--primary-red); background: #FFF; outline: none; cursor: pointer; }

        .section-card { background-color: var(--bg-card); border-radius: 16px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); margin-bottom: 25px; border: 1px solid var(--border-color); }
        .section-title { font-size: 14px; font-weight: 700; color: var(--primary-red); margin-bottom: 18px; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed #E2E8F0; padding-bottom: 8px; }

        .alert-box { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-size: 13px; font-weight: bold; text-align: center; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .alert-success { background-color: #D1FAE5; color: var(--success-green); border: 1px solid #A7F3D0; }
        .alert-error { background-color: #FEE2E2; color: var(--primary-red); border: 1px solid #FCA5A5; }

        .recipe-selection-flex-row { display: flex; gap: 15px; flex-wrap: wrap; margin-bottom: 20px; }
        .form-group-master { display: flex; flex-direction: column; gap: 6px; flex: 1; min-width: 280px; }
        .form-group-master label { font-size: 13px; font-weight: 700; color: var(--text-dark); }
        .form-group-master select { padding: 11px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; outline: none; background: white; cursor: pointer; }

        .addon-row-item { display: flex; gap: 12px; align-items: center; margin-bottom: 10px; background: #FAF8F4; padding: 10px; border-radius: 8px; border: 1px solid var(--border-color); flex-wrap: wrap; }
        .addon-row-item select, .addon-row-item input { padding: 10px; border: 1px solid #CBD5E0; border-radius: 6px; font-size: 13px; background: white; outline: none; }
        
        .btn-add-row { background-color: var(--text-dark); color: white; border: none; padding: 8px 16px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; margin-top: 5px; transition: background 0.2s; }
        .btn-add-row:hover { background-color: #333; }
        .btn-submit { background-color: var(--primary-red); color: white; border: none; padding: 11px 25px; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; margin-top: 15px; transition: background 0.2s; }
        .btn-submit:hover { background-color: #961F1F; }
        
        .recipe-standalone-group { background: white; border-radius: 12px; border: 1px solid var(--border-color); padding: 18px; margin-bottom: 15px; box-shadow: 0 2px 8px rgba(0,0,0,0.01); }
        .recipe-group-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #F1ECE4; padding-bottom: 10px; margin-bottom: 12px; flex-wrap: wrap; gap: 10px; }
        .recipe-group-title { font-size: 15px; font-weight: 700; color: var(--text-dark); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        
        .btn-inline-ctrl { border: none; padding: 6px 14px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; text-decoration: none; }
        .btn-inline-edit { background: var(--primary-orange); color: white; }
        .btn-inline-delete { background: rgba(184, 41, 41, 0.08); color: var(--primary-red); border: 1px solid rgba(184, 41, 41, 0.15); transition: background 0.2s; }
        .btn-inline-delete:hover { background: rgba(184, 41, 41, 0.15); }

        .recipe-items-bullet-list { list-style: none; display: flex; flex-direction: column; gap: 6px; padding-right: 10px; }
        .recipe-items-bullet-list li { font-size: 13px; color: var(--text-dark); display: flex; align-items: center; gap: 8px; }
        .recipe-items-bullet-list li i { color: var(--success-green); font-size: 14px; }
        
        .qty-highlight-label { color: var(--primary-orange); font-weight: 700; background: #FFF7ED; padding: 2px 6px; border-radius: 4px; border: 1px solid #FFEDD5; }
        .vessel-badge { background: #EEF2FF; color: #4338CA; font-size: 11px; padding: 3px 8px; border-radius: 12px; font-weight: bold; border: 1px solid #E0E7FF; }
        .price-badge { background: #E0F2FE; color: #0369A1; font-size: 11px; padding: 3px 8px; border-radius: 12px; font-weight: bold; border: 1px solid #BAE6FD; display: inline-flex; align-items: center; }

        .omr-official-svg-icon {
            height: 1.25em !important; width: auto !important; vertical-align: middle !important; margin-left: 3px !important; display: inline-block !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }
    </style>
</head>
<body>

<div class="main-wrapper" id="appWrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="dashboard-container">
        <div class="header-zone">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="cupToggle">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color: var(--primary-red); font-size:20px;"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 class="logo-text" style="color:var(--primary-red); font-size:24px; font-weight:700;"><?php echo htmlspecialchars($global_company_name_ar); ?></h1>
                    <span style="font-size:12px; font-weight:bold; color:var(--text-muted);">📍 <?php echo htmlspecialchars($current_branch_name); ?></span>
                </div>
            </div>
            
            <div style="display:flex; align-items:center; gap:10px;">
                <span style="font-size:12px; background:#E5E1D8; padding:6px 12px; border-radius:20px; font-weight:bold; color:var(--text-dark);">تركيب خلطات وهيكلة الأوعية (BOM) 🔮</span>
                
                <?php if ($user_role === 'executive'): ?>
                    <select class="exec-branch-switcher-select" onchange="window.location.href='recipe_management.php?switch_branch_id=' + this.value">
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo htmlspecialchars($b['id']); ?>" <?php echo ($b['id'] == $branch_id) ? 'selected' : ''; ?>>
                                📍 <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع #' . $b['id']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo $success_message; ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-octagon-fill"></i> <?php echo $error_message; ?></div>
        <?php endif; ?>

        <div class="section-card" id="recipeFormSection">
            <h2 class="section-title"><i class="bi bi-journal-plus"></i> إدارة وتشييد خلطة المكونات للمنتج وحجم الوعاء</h2>
            
            <form method="POST" action="recipe_management.php" id="masterFullRecipeForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                
                <div class="recipe-selection-flex-row">
                    <div class="form-group-master">
                        <label>اختر المنتج المستهدف</label>
                        <select name="menu_product_id" id="menu_product_id" onchange="loadProductVesselsDynamically(this.value)" required>
                            <option value="">-- اضغط لاختيار المنتج الجاهز للبيع --</option>
                            <?php foreach ($products_pool as $prod): ?>
                                <option value="<?php echo htmlspecialchars($prod['id']); ?>" data-vessels='<?php echo htmlspecialchars($prod['vessels_json'] ?? '[]', ENT_QUOTES, 'UTF-8'); ?>' data-price="<?php echo htmlspecialchars((string)$prod['sale_price']); ?>">
                                    <?php echo htmlspecialchars($prod['name_ar']); ?> (الأساسي: <?php echo number_format($prod['sale_price'], 3); ?> ريال)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group-master">
                        <label>حدد حجم / نوع الوعاء المستهلك وسعره</label>
                        <select name="vessel_inventory_id" id="vessel_inventory_id" required>
                            <option value="">-- يرجى اختيار المنتج أولاً لتفكيك أوعيته --</option>
                        </select>
                    </div>
                </div>

                <label style="font-size: 13px; font-weight: 700; color: var(--text-dark); display:block; margin-bottom:8px;">المكونات المخصصة المستهلكة من المخزن عند بيع هذا الحجم:</label>
                <div id="dynamicRecipeRowsPoolContainer"></div>
                
                <button type="button" class="btn-add-row" onclick="addNewAddonIngredientRowToForm()">
                    <i class="bi bi-plus-circle-fill"></i> إضافة بند مادة خام أخرى للوصفة ( + )
                </button>

                <div style="text-align: left; border-top:1px dashed #E2E8F0; margin-top:20px; padding-top:15px;">
                    <button type="submit" name="action_save_full_recipe" class="btn-submit">
                        <span id="saveBtnMainTextLabel">حفظ واعتماد خلطة المكونات للوعاء</span>
                        <i class="bi bi-shield-lock-fill"></i>
                    </button>
                </div>
            </form>
        </div>

        <div class="section-card">
            <div class="section-title"><span><i class="bi bi-diagram-3"></i> سجل خلطات وتركيبات أوعية المنتجات لـ (<?php echo htmlspecialchars($current_branch_name); ?>)</span></div>
            
            <?php if (empty($recipes_grouped)): ?>
                <div style="text-align:center; color:var(--text-muted); padding:30px;">لا توجد وصفات أو تركيبات أوعية منشأة حالياً في هذا الفرع.</div>
            <?php else: ?>
                <?php foreach ($recipes_grouped as $gKey => $group): ?>
                    <div class="recipe-standalone-group">
                        <div class="recipe-group-header">
                            <div class="recipe-group-title">
                                <i class="bi bi-bag-check-fill" style="color:var(--primary-red);"></i> 
                                <strong><?php echo htmlspecialchars($group['product_name']); ?></strong> 
                                <span class="vessel-badge">🥤 الوعاء: <?php echo htmlspecialchars($group['vessel_name']); ?></span>
                                <span class="price-badge">
                                    💰 السعر المحدد: <?php echo get_omr_symbol(); ?><?php echo number_format($group['vessel_price'], 3); ?>
                                </span>
                            </div>
                            
                            <div style="display:flex; gap:8px;">
                                <!-- 🛡️ تمرير الكائن كخاصية Data لتلافي XSS بدلاً من تمرير باراميترات متعددة -->
                                <button type="button" class="btn-inline-ctrl btn-inline-edit" data-recipe='<?php echo htmlspecialchars(json_encode($group, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="loadFullRecipeToFormMasterFromAttr(this)">
                                    <i class="bi bi-pencil-square"></i> تعديل الخلطة
                                </button>
                                
                                <!-- 🛡️ تحويل الحذف من رابط مكشوف لنموذج POST محمي بالـ CSRF -->
                                <form action="recipe_management.php" method="POST" style="display:inline;" onsubmit="return confirm('هل أنت متأكد تماماً من إقصاء خلطة هذا الوعاء بالكامل؟');">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="action_delete_recipe" value="1">
                                    <input type="hidden" name="delete_recipe_product_id" value="<?php echo htmlspecialchars($group['menu_product_id']); ?>">
                                    <input type="hidden" name="delete_vessel_id" value="<?php echo htmlspecialchars($group['vessel_inventory_id']); ?>">
                                    <button type="submit" class="btn-inline-ctrl btn-inline-delete">
                                        <i class="bi bi-trash3-fill"></i> حذف
                                    </button>
                                </form>
                            </div>
                        </div>
                        
                        <ul class="recipe-items-bullet-list">
                            <?php foreach ($group['items'] as $item): ?>
                                <li>
                                    <i class="bi bi-arrow-left-short"></i> 
                                    يستهلك من المخزن: <strong><?php echo htmlspecialchars($item['sub_name']); ?></strong> 
                                    بمقدار استهلاكي محدد: <span class="qty-highlight-label"><?php echo number_format($item['qty'], 3); ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

    </div>
</div>

<!-- 📦 مخزن البيانات للـ JavaScript -->
<div id="hiddenInventoryItemsSelectOptionsTemplate" style="display: none;">
    <select class="inv-picker-select-cls" name="inventory_item_ids[]" style="width: 280px;" required>
        <option value="">-- اختر مادة المخزن الخام --</option>
        <?php foreach ($inventory_pool as $invItem): ?>
            <option value="<?php echo htmlspecialchars($invItem['id']); ?>">📦 <?php echo htmlspecialchars($invItem['item_name']); ?> (<?php echo htmlspecialchars($invItem['unit']); ?>)</option>
        <?php endforeach; ?>
    </select>
</div>

<script>
// 🔄 تفكيك وضخ الأوعية الخاصة بالمنتج المختار ديناميكياً مع أسعارها المحددة
function loadProductVesselsDynamically(productId, selectedVesselId = null) {
    const productSelect = document.getElementById('menu_product_id');
    const vesselSelect  = document.getElementById('vessel_inventory_id');
    vesselSelect.innerHTML = '';

    if (!productId) {
        vesselSelect.innerHTML = '<option value="">-- يرجى اختيار المنتج أولاً لتفكيك أوعيته --</option>';
        return;
    }

    const selectedOption = productSelect.options[productSelect.selectedIndex];
    const defaultPrice   = parseFloat(selectedOption.getAttribute('data-price')).toFixed(3);
    let vesselsData    = [];
    
    try { vesselsData = JSON.parse(selectedOption.getAttribute('data-vessels') || '[]'); } catch(e) {}

    // خيار 1: السعر الأساسي الافتراضي بدون وعاء فرعي
    let defSelected = (selectedVesselId == 0 || selectedVesselId === '0') ? 'selected' : '';
    vesselSelect.innerHTML += `<option value="0" ${defSelected}>📦 الحجم الافتراضي العام الحالي (${defaultPrice} ريال)</option>`;

    // خيار 2: ضخ بقية الأوعية والأحجام المسجلة بالمنتج
    if (Array.isArray(vesselsData) && vesselsData.length > 0) {
        vesselsData.forEach(v => {
            let isSel = (selectedVesselId != null && v.inventory_id == selectedVesselId) ? 'selected' : '';
            let vPrice = parseFloat(v.price).toFixed(3);
            let safeName = String(v.vessel_name).replace(/</g, "&lt;").replace(/>/g, "&gt;");
            vesselSelect.innerHTML += `<option value="${v.inventory_id}" ${isSel}>🥤 ${safeName} (${vPrice} ريال)</option>`;
        });
    }
}

// ➕ دالة ضخ وبناء سطر مكون جديد تلقائياً
function addNewAddonIngredientRowToForm(preselectedId = "", preselectedQty = "") {
    const container = document.getElementById('dynamicRecipeRowsPoolContainer');
    const optionsTemplateHtml = document.getElementById('hiddenInventoryItemsSelectOptionsTemplate').innerHTML;
    
    const rowId = Date.now() + Math.random();
    const safeQty = preselectedQty !== "" ? parseFloat(preselectedQty).toFixed(3) : "";
    
    const rowHtml = `
        <div class="addon-row-item" id="recipe_row_${rowId}">
            ${optionsTemplateHtml}
            <input type="number" step="0.001" min="0.001" name="required_qtys[]" value="${safeQty}" placeholder="المقدار المستهلك" style="width: 180px;" required>
            <button type="button" style="background:none; border:none; color:var(--primary-red); font-size:20px; cursor:pointer;" onclick="this.parentElement.remove()">&times;</button>
        </div>
    `;
    container.insertAdjacentHTML('beforeend', rowHtml);
    
    const lastInsertedRow = container.lastElementChild;
    const selectElem = lastInsertedRow.querySelector('select');
    
    if (preselectedId !== "") {
        selectElem.value = preselectedId;
    }
}

// 🛡️ التعديل الآمن عبر تمرير البيانات ككائن JSON (يمنع XSS)
function loadFullRecipeToFormMasterFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-recipe');
        const group = JSON.parse(rawJson);
        
        document.getElementById('menu_product_id').value = group.menu_product_id;
        loadProductVesselsDynamically(group.menu_product_id, group.vessel_inventory_id);
        
        document.getElementById('dynamicRecipeRowsPoolContainer').innerHTML = '';
        
        if (Array.isArray(group.items)) {
            group.items.forEach(item => {
                addNewAddonIngredientRowToForm(item.inventory_id, item.qty);
            });
        }
        
        document.getElementById('saveBtnMainTextLabel').textContent = "تحديث خلطة المكونات الحالية للوعاء";
        document.getElementById('recipeFormSection').scrollIntoView({ behavior: 'smooth' });
    } catch(e) {
        console.error("Failed to parse recipe data", e);
    }
}

// التشييد الأولي عند فتح الصفحة
document.addEventListener("DOMContentLoaded", function() {
    if (document.getElementById('dynamicRecipeRowsPoolContainer').children.length === 0) {
        addNewAddonIngredientRowToForm();
    }
    
    const cupToggle = document.getElementById("cupToggle");
    if (cupToggle) {
        cupToggle.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
});
</script>
</body>
</html>