<?php
require_once __DIR__ . '/variant_mix_lib.php';
require_once __DIR__ . '/page_perm_lib.php'; // صلاحيات خاصة (مثل إعادة طباعة الفاتورة)
// pos.php
// شاشة نقاط البيع الذكية (POS) - محصن أمنياً ومعمارياً (CSRF/XSS/BOLA/Race Condition Protected)

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 التحقق من صلاحية الدخول لشاشة الكاشير
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'cashier', 'branch_manager'])) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}

if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");
    } catch (\Exception $e) {}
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

// 🏗️ [محرك المخزون الفوري] يخصم أو يرجع كمية من مكونات المخزون حسب وصفة منتج/وعاء معيّن
// $qty_delta: موجب = خصم (إضافة للسلة/بيع)، سالب = إرجاع (حذف من السلة/إلغاء حجز)
if (!function_exists('apply_inventory_delta_for_product')) {
    function apply_inventory_delta_for_product($pdo, $branch_id, $product_id, $vessel_id, $qty_delta) {
        $result = ['success' => true, 'warning' => false];
        if (!$pdo || $product_id <= 0 || $qty_delta == 0) { return $result; }

        try {
            $pdo->beginTransaction();
            $stmtRecipe = $pdo->prepare("SELECT inventory_item_id, required_qty FROM product_recipes WHERE menu_product_id = ? AND vessel_inventory_id = ?");
            $stmtRecipe->execute([$product_id, intval($vessel_id)]);
            $recipes = $stmtRecipe->fetchAll(PDO::FETCH_ASSOC);

            foreach ($recipes as $rec) {
                $inv_id = intval($rec['inventory_item_id']);
                $amount = floatval($rec['required_qty']) * $qty_delta; // موجب = خصم من الرصيد، سالب = إضافة له

                // 🛡️ قفل صف المخزون بـ FOR UPDATE لمنع تضارب التعديلات المتزامنة
                $stmtLock = $pdo->prepare("SELECT quantity FROM inventory WHERE id = ? AND branch_id = ? FOR UPDATE");
                $stmtLock->execute([$inv_id, $branch_id]);
                $row = $stmtLock->fetch(PDO::FETCH_ASSOC);

                if ($row) {
                    if ($amount > 0 && floatval($row['quantity']) < $amount) {
                        // نقص بالمخزون: لا نمنع العملية (يبقى الكاشير قادراً على العمل) لكن نُعلم الواجهة بتحذير
                        $result['warning'] = true;
                    }
                    $stmtUpd = $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id = ? AND branch_id = ?");
                    $stmtUpd->execute([$amount, $inv_id, $branch_id]);
                }
            }
            $pdo->commit();
        } catch (\Exception $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log("Inventory Delta Adjustment Error (product_id={$product_id}, delta={$qty_delta}): " . $e->getMessage());
            $result['success'] = false;
        }
        return $result;
    }
}

// 📦 [خصم المخزون عند البيع] يُخصم مكوّن كل صنف مباع حسب وصفته (المنتج + الوعاء) عند تحصيل الفاتورة فقط.
// المخزون غير مرتبط بالبيع: يُسمح بأن يصبح الرصيد سالباً، ويسوّيه المدير لاحقاً بالمشتريات أو الصرف أو الجرد.
// المنتج بدون وصفة/مكونات يُباع عادياً بدون أي خصم. أي خطأ هنا لا يوقف البيع أبداً.
if (!function_exists('pos_deduct_sale_stock')) {
    function pos_deduct_sale_stock($pdo, $branch_id, array $items, $invoice_id, $user_id) {
        try {
            $need = []; $addCache = []; $varCache = []; $varRaw = []; $stA = null;
            $stR = $pdo->prepare("SELECT inventory_item_id, required_qty FROM product_recipes WHERE menu_product_id = ? AND vessel_inventory_id = ?");
            foreach ($items as $it) {
                // 🍳 وصفة المنتج الجديدة (بطاقة الصنف + المخزن) إن وُجدت لهذا الوعاء، وإلا الوصفة القديمة
                $newNeed = function_exists('invp_sale_need') ? invp_sale_need($pdo, intval($branch_id), intval($it['product_id'] ?? 0), intval($it['vessel_inventory_id'] ?? 0)) : null;
                if ($newNeed !== null) {
                    foreach ($newNeed as $iid => $per) $need[$iid] = ($need[$iid] ?? 0) + $per * intval($it['quantity'] ?? 1);
                } else {
                    $stR->execute([intval($it['product_id'] ?? 0), intval($it['vessel_inventory_id'] ?? 0)]);
                    foreach ($stR->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $iid = intval($r['inventory_item_id']);
                        $need[$iid] = ($need[$iid] ?? 0) + floatval($r['required_qty']) * intval($it['quantity'] ?? 1);
                    }
                }
                // ➕ الإضافات المرتبطة بصنف مخزون ولها «خصم المخزون»: تُخصم الكمية × عدد الإضافة × كمية الصنف
                // 🧩 والصنف المختار (جبن/لحم...): يُخصم عدده في الوعاء المختار × كمية الصنف
                $selAdd = $it['selected_addons_with_qty'] ?? [];
                $selVar = trim((string)($it['variant_name'] ?? ''));
                if (($selAdd && is_array($selAdd)) || $selVar !== '') {
                    $pid = intval($it['product_id'] ?? 0);
                    if (!isset($addCache[$pid])) {
                        $stA = $stA ?? $pdo->prepare("SELECT addons_json, variants_json FROM system_products WHERE id = ?");
                        $stA->execute([$pid]);
                        $prow = $stA->fetch(PDO::FETCH_ASSOC) ?: [];
                        $addCache[$pid] = []; $varCache[$pid] = [];
                        foreach ((array)json_decode((string)($prow['addons_json'] ?? ''), true) as $da) {
                            if (is_array($da) && !empty($da['addon_name']) && intval($da['inventory_id'] ?? 0) > 0 && floatval($da['stock_qty'] ?? 0) > 0)
                                $addCache[$pid][$da['addon_name']] = [intval($da['inventory_id']), floatval($da['stock_qty'])];
                        }
                        $varRaw[$pid] = json_decode((string)($prow['variants_json'] ?? ''), true);
                        foreach ((array)json_decode((string)($prow['variants_json'] ?? ''), true) as $dv) {
                            if (is_array($dv) && !empty($dv['variant_name']) && intval($dv['inventory_id'] ?? 0) > 0)
                                $varCache[$pid][$dv['variant_name']] = [intval($dv['inventory_id']), (array)($dv['qty'] ?? [])];
                        }
                    }
                    foreach ((array)$selAdd as $an => $aq) {
                        if (!isset($addCache[$pid][$an])) continue;
                        [$iid, $per] = $addCache[$pid][$an];
                        $need[$iid] = ($need[$iid] ?? 0) + $per * max(0, intval($aq)) * intval($it['quantity'] ?? 1);
                    }
                    $vmMix = ($selVar !== '' && !empty($it['variant_mix']) && is_array($it['variant_mix'])) ? vmix_clean($varRaw[$pid] ?? [], $selVar, intval($it['vessel_inventory_id'] ?? 0), $it['variant_mix']) : [];
                    if ($vmMix) {
                        // 🧩 تشكيلة يختارها الزبون: تُخصم القطع من مخزون كل صنف (جبن/بيض...) بدل مخزون المشكّلة
                        foreach (vmix_need($varRaw[$pid] ?? [], $selVar, intval($it['vessel_inventory_id'] ?? 0), $vmMix['mix']) as $iid => $per)
                            $need[$iid] = ($need[$iid] ?? 0) + $per * intval($it['quantity'] ?? 1);
                    } elseif ($selVar !== '' && isset($varCache[$pid][$selVar])) {
                        [$iid, $qmap] = $varCache[$pid][$selVar];
                        $vk = (string)intval($it['vessel_inventory_id'] ?? 0);
                        $per = floatval($qmap[$vk] ?? ($qmap['0'] ?? 0));
                        if ($per > 0) $need[$iid] = ($need[$iid] ?? 0) + $per * intval($it['quantity'] ?? 1);
                    }
                }
            }
            if (!$need) return;
            $voucher = 'SL-' . date('ymd') . '-' . intval($invoice_id);
            $stL = $pdo->prepare("SELECT id, item_name, inventory_type, unit, quantity, avg_unit_cost FROM inventory WHERE id = ? AND branch_id = ? FOR UPDATE");
            $stU = $pdo->prepare("UPDATE inventory SET quantity = quantity - ? WHERE id = ? AND branch_id = ?");
            foreach ($need as $iid => $q) {
                if ($q <= 0) continue;
                $stL->execute([$iid, $branch_id]);
                $row = $stL->fetch(PDO::FETCH_ASSOC);
                if (!$row && function_exists('invm_redirect')) { // صنف دُمج في بطاقة موحّدة
                    [$nid, $nf] = invm_redirect($pdo, (int)$iid);
                    if ($nid !== (int)$iid) { $iid = $nid; $q *= $nf; $stL->execute([$iid, $branch_id]); $row = $stL->fetch(PDO::FETCH_ASSOC); }
                }
                if (!$row) continue;
                $stU->execute([$q, $iid, $branch_id]);
                if (function_exists('inv_consume_batches')) inv_consume_batches($pdo, (int)$iid, (float)$q); // دفعات الشاي/التحضير: الأقدم أولاً
                if (function_exists('inv_log_movement')) {
                    inv_log_movement($pdo, [
                        'branch_id' => $branch_id, 'voucher_no' => $voucher, 'movement_type' => 'sale',
                        'item_id' => $iid, 'item_name' => $row['item_name'], 'from_store' => $row['inventory_type'], 'to_store' => null,
                        'qty' => -$q, 'unit' => $row['unit'], 'unit_cost' => floatval($row['avg_unit_cost'] ?? 0),
                        'balance_after' => floatval($row['quantity']) - $q, 'reason' => 'sale',
                        'note' => 'فاتورة مبيعات #' . intval($invoice_id), 'created_by' => intval($user_id),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            error_log('POS sale stock deduction (invoice ' . intval($invoice_id) . '): ' . $e->getMessage());
        }
    }
}

$user_role = $_SESSION['role'] ?? 'cashier';
$user_name = $_SESSION['user_name'] ?? 'مستخدم شاي سيّار'; 
$hold_ticket_mode = 'separate';
if (isset($pdo)) { try { $hm = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'hold_ticket_mode'")->fetchColumn(); if ($hm === 'merged') $hold_ticket_mode = 'merged'; } catch (\Throwable $e) {} }

// 🎯 [معالجة التبديل الديناميكي للفرع الخاص بالمدير التنفيذي]
// 🛡️ تحقق فعلي من وجود الفرع بقاعدة البيانات قبل اعتماد التبديل (منع قيم وهمية/عشوائية)
if ($user_role === 'executive' && isset($_GET['switch_branch_id'])) {
    $requested_branch_id = intval($_GET['switch_branch_id']);
    if ($requested_branch_id > 0 && isset($pdo)) {
        try {
            $stmtCheckBranch = $pdo->prepare("SELECT id FROM branches WHERE id = ? LIMIT 1");
            $stmtCheckBranch->execute([$requested_branch_id]);
            if ($stmtCheckBranch->fetchColumn()) {
                $_SESSION['selected_pos_branch_id'] = $requested_branch_id;
            }
        } catch (\Exception $e) {
            error_log("POS switch_branch_id validation error: " . $e->getMessage());
        }
    }
}

$branch_id = ($user_role === 'executive' && isset($_SESSION['selected_pos_branch_id'])) 
    ? $_SESSION['selected_pos_branch_id'] 
    : ($_SESSION['branch_id'] ?? 1);

$today_date = date('Y-m-d');
$now_datetime = date('Y-m-d H:i:s');

// 🛡️ [إصلاح حرج] نفس الفحص الاحتياطي لعمود الرقم الافتراضي لكل فرع - لا يعتمد على فتح customers.php أولاً
if (isset($pdo)) {
    try {
        $checkWalkinCol = $pdo->query("SHOW COLUMNS FROM branches LIKE 'default_walkin_phone'")->fetch();
        if (!$checkWalkinCol) {
            $pdo->exec("ALTER TABLE branches ADD COLUMN default_walkin_phone VARCHAR(50) NULL");
        }
    } catch (\Exception $e) {}
}

// 🏗️ جلب رقم الهاتف الافتراضي (الزائر السريع) - مستقل لكل فرع على حدة
$cashier_general_phone = "90000000"; 
if (isset($pdo)) {
    try {
        $stmtSet = $pdo->prepare("SELECT default_walkin_phone FROM branches WHERE id = ? LIMIT 1");
        $stmtSet->execute([$branch_id]);
        $db_gen_phone = $stmtSet->fetchColumn();
        if (!empty($db_gen_phone)) { $cashier_general_phone = trim($db_gen_phone); }
    } catch (\Exception $e) {
        // 🛡️ [احتياط] لو العمود غير موجود بعد (لم تُفتح customers.php من قبل لإضافته)، نستمر بالرقم الافتراضي الثابت بأمان
    }
}

// 🏗️ فحص وحقن الأعمدة والجداول
// 🛡️ [تحسين أداء] تعمل مرة واحدة فقط لكل جلسة بدل كل طلب (حتى طلبات الـ AJAX المتكررة كل 4 ثوانٍ)
if (isset($pdo) && empty($_SESSION['pos_schema_verified'])) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS orders_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            customer_id INT NULL,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(50) NULL,
            total_amount DECIMAL(10,3) NOT NULL,
            payment_method VARCHAR(50) NOT NULL,
            earned_points_total INT NOT NULL DEFAULT 0,
            wallet_deduction DECIMAL(10,3) DEFAULT 0.000,
            order_details TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🖨️ طابور الطباعة: الأجهزة التي لا تطبع (الجوال) ترسل بونات الطلب المعلّق ليطبعها كمبيوتر الكاشير المتصل ببرنامج الطباعة
        $pdo->exec("CREATE TABLE IF NOT EXISTS print_queue (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            payload MEDIUMTEXT NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            tries INT NOT NULL DEFAULT 0,
            claim_token VARCHAR(40) NULL,
            claimed_at DATETIME NULL,
            created_by INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            printed_at DATETIME NULL,
            KEY idx_pq (branch_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS online_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(50) NOT NULL,
            car_plate VARCHAR(50) NULL,
            car_model VARCHAR(100) NULL,
            car_color VARCHAR(50) NULL,
            pickup_time VARCHAR(50) NOT NULL,
            total_amount DECIMAL(10,3) NOT NULL,
            wallet_deduction DECIMAL(10,3) DEFAULT 0.000,
            cart_details TEXT NOT NULL,
            status ENUM('grace_period', 'pending', 'in_prep', 'ready', 'outside', 'completed', 'cancelled') NOT NULL DEFAULT 'grace_period',
            grace_expires_at TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            expense_category VARCHAR(50) NOT NULL,
            title VARCHAR(255) NOT NULL,
            amount DECIMAL(10,3) NOT NULL,
            payment_source VARCHAR(50) NOT NULL DEFAULT 'cash_drawer',
            expense_date DATE NOT NULL,
            receipt_ref VARCHAR(100) NULL,
            notes TEXT NULL,
            created_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ معمارية أفضل: فصل الـ JSON عن الملاحظات النصية في الحجوزات
        $pdo->exec("CREATE TABLE IF NOT EXISTS reservations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(50) NULL,
            reservation_date DATE NOT NULL,
            reservation_time VARCHAR(10) NOT NULL,
            party_size INT DEFAULT 1,
            notes TEXT NULL,
            cart_meta_data TEXT NULL,
            status VARCHAR(50) NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        try { $pdo->exec("ALTER TABLE online_orders ADD COLUMN IF NOT EXISTS wallet_deduction DECIMAL(10,3) DEFAULT 0.000;"); } catch (\Exception $e) {}
        try { $pdo->exec("ALTER TABLE online_orders ADD COLUMN IF NOT EXISTS unavailable_items_json TEXT NULL;"); } catch (\Exception $e) {}
        try { $pdo->exec("ALTER TABLE online_orders MODIFY COLUMN status ENUM('grace_period', 'pending', 'in_prep', 'ready', 'outside', 'completed', 'cancelled', 'awaiting_customer_approval') NOT NULL DEFAULT 'grace_period';"); } catch (\Exception $e) {}
        try { $pdo->exec("ALTER TABLE reservations ADD COLUMN IF NOT EXISTS cart_meta_data TEXT NULL;"); } catch (\Exception $e) {}
        $_SESSION['pos_schema_verified'] = true;
    } catch (\Exception $e) {}
}

// 👤 [توثيق الموظف] من سجّل الطلب المعلّق، ومن أضاف كل صنف، ومن حصّل الفاتورة — للمراجعة الداخلية من المدير
if (isset($pdo) && empty($_SESSION['pos_staff_cols_v1'])) {
    foreach ([
        "ALTER TABLE reservations ADD COLUMN created_by_id INT NULL",
        "ALTER TABLE reservations ADD COLUMN created_by_name VARCHAR(150) NULL",
        "ALTER TABLE reservations ADD COLUMN updated_by_name VARCHAR(150) NULL",
        "ALTER TABLE orders_payments ADD COLUMN cashier_user_id INT NULL",
        "ALTER TABLE orders_payments ADD COLUMN cashier_name VARCHAR(150) NULL",
        "ALTER TABLE orders_payments ADD COLUMN order_staff VARCHAR(255) NULL",
    ] as $sq) { try { $pdo->exec($sq); } catch (\Throwable $e) {} }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS order_staff_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            ref_type VARCHAR(20) NOT NULL,
            ref_id INT NOT NULL,
            user_id INT NOT NULL DEFAULT 0,
            user_name VARCHAR(150) NOT NULL DEFAULT '',
            action VARCHAR(40) NOT NULL,
            details VARCHAR(1000) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_ref (ref_type, ref_id),
            KEY idx_branch_date (branch_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        $_SESSION['pos_staff_cols_v1'] = true;
    } catch (\Throwable $e) {}
}
$pos_staff_id = (int)($_SESSION['user_id'] ?? 0);
$pos_staff_name = mb_substr(trim((string)($_SESSION['user_name'] ?? ($_SESSION['username'] ?? ''))), 0, 150);
// 📊 متابعة الإغلاق المالي: أعمدة توقيت الطلبات (قبول/تجهيز/تحصيل) — قبل أي معاملة
if (isset($pdo) && is_file(__DIR__ . '/financial_closing_lib.php')) { require_once __DIR__ . '/financial_closing_lib.php'; fc_ensure($pdo); }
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
if (!function_exists('pos_clean_staff')) {
    function pos_clean_staff($v) { return mb_substr(trim(strip_tags((string)$v)), 0, 150); }
}
if (!function_exists('pos_tag_items_staff')) {
    // يثبّت اسم الموظف على كل صنف جديد في السلة (الأصناف التي عليها اسم سابق تحتفظ به)
    function pos_tag_items_staff($items, $name, $id) {
        if (!is_array($items)) return [];
        foreach ($items as &$it) {
            if (!is_array($it)) continue;
            $by = pos_clean_staff($it['by'] ?? '');
            if ($by === '') { $it['by'] = $name; $it['by_id'] = (int)$id; }
            else { $it['by'] = $by; $it['by_id'] = (int)($it['by_id'] ?? 0); }
        }
        unset($it);
        return $items;
    }
}
if (!function_exists('pos_staff_log')) {
    function pos_staff_log($pdo, $branch_id, $ref_type, $ref_id, $uid, $uname, $action, $details = '') {
        try {
            $pdo->prepare("INSERT INTO order_staff_log (branch_id, ref_type, ref_id, user_id, user_name, action, details) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([(int)$branch_id, $ref_type, (int)$ref_id, (int)$uid, (string)$uname, $action, mb_substr((string)$details, 0, 1000)]);
        } catch (\Throwable $e) { error_log('order_staff_log: ' . $e->getMessage()); }
    }
}

// 🛡️ [إصلاح حرج] فحص مستقل غير مرتبط بجلسة المستخدم (يعمل بكل تحميل صفحة، بتكلفة زهيدة) لعمود system_offers.offer_scope
// كان استعلام العروض بالأسفل يفشل بصمت لو لم تُفتح offers.php من قبل لإضافة هذا العمود، ما يُسقط معه استعلامات الحجوزات والمنتجات بنفس كتلة try الواحدة
if (isset($pdo)) {
    try {
        $checkOfferScopeCol = $pdo->query("SHOW COLUMNS FROM system_offers LIKE 'offer_scope'")->fetch();
        if (!$checkOfferScopeCol) {
            $pdo->exec("ALTER TABLE system_offers ADD COLUMN offer_scope VARCHAR(20) NOT NULL DEFAULT 'both'");
        }
        $checkIncludedCol = $pdo->query("SHOW COLUMNS FROM system_offers LIKE 'included_products_json'")->fetch();
        if (!$checkIncludedCol) {
            $pdo->exec("ALTER TABLE system_offers ADD COLUMN included_products_json TEXT NULL");
        }
    } catch (\Exception $e) {
        // 🛡️ لو جدول system_offers نفسه غير موجود بعد (لم تُفتح offers.php إطلاقاً)، لا مشكلة - استعلام العروض بالأسفل محاط بنفس الحماية العامة أصلاً
    }
}

// 🛡️ حماية الـ CSRF الشاملة لجميع عمليات الـ POST
require_once __DIR__ . '/category_perm_lib.php';
$can_hide_cats = isset($pdo) && cafe_can_hide_cats($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.']);
        exit;
    }

    // 🛠️ [المحرك 0]: قيد مصروف سريع من درج الكاشير
    // 🛡️ [تعديل أمني] مقيّد الآن على المدير التنفيذي/مدير الفرع فقط
    if (isset($_POST['action_quick_drawer_expense'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        if (!in_array($user_role, ['executive', 'branch_manager'])) {
            echo json_encode(['status' => 'error', 'message' => 'عذراً! تسجيل مصروف من الدرج يتطلب صلاحية مدير الفرع أو المدير التنفيذي فقط.']);
            exit;
        }

        $title  = trim($_POST['quick_expense_title'] ?? '');
        $amount = floatval($_POST['quick_expense_amount'] ?? 0);
        $MAX_SINGLE_EXPENSE_AMOUNT = 500.000;

        if (!empty($title) && $amount > 0 && $amount <= $MAX_SINGLE_EXPENSE_AMOUNT && isset($pdo)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO branch_expenses (branch_id, expense_category, title, amount, payment_source, expense_date, created_by) VALUES (?, 'other', ?, ?, 'cash_drawer', CURRENT_DATE(), ?)");
                $stmt->execute([$branch_id, "مصروف كاشير طارئ: " . $title, $amount, $_SESSION['user_id']]);
                echo json_encode(['status' => 'success', 'open_drawer' => true, 'message' => 'تم خصم المصروف النثري بـ ' . number_format($amount, 3) . ' ريال عُماني من الدرج بنجاح!']);
            } catch (\Exception $e) {
                echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء قيد المصروف.']);
            }
        } elseif ($amount > $MAX_SINGLE_EXPENSE_AMOUNT) {
            echo json_encode(['status' => 'error', 'message' => 'المبلغ يتجاوز السقف المسموح به (' . number_format($MAX_SINGLE_EXPENSE_AMOUNT, 3) . ' ريال عُماني) لمصروف الدرج السريع.']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'يرجى كتابة بيان المصروف وتحديد المبلغ بصورة صحيحة.']);
        }
        exit;
    }

    // 🛠️ المحرك الأول المحصن أمنياً ومالياً: إغلاق وسداد الفاتورة (Race Condition & BOLA Protected)
    if (isset($_POST['action_pay_check'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        $st = '';
        if (is_file(__DIR__ . '/pay_lib.php') && isset($pdo)) {
            require_once __DIR__ . '/pay_lib.php';
            $po = pay_order($pdo, intval($_POST['order_id'] ?? 0));
            if ($po && (int)$po['branch_id'] === (int)$branch_id) $st = pay_refresh($pdo, $po);
        }
        echo json_encode(['status' => 'success', 'payment_status' => $st, 'message' => $st === 'paid' ? '💳 تم التأكد: الطلب مدفوع إلكترونياً.' : 'لم يكتمل الدفع بعد لدى البوابة.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (isset($_POST['action_close_and_pay_order'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        $c_id             = intval($_POST['customer_id'] ?? 0);
        $c_name           = trim($_POST['customer_name'] ?? 'زائر شاي سيّار');
        $c_phone          = trim($_POST['customer_phone'] ?? '');
        $pay_method       = trim($_POST['payment_method'] ?? 'cash');
        if (!in_array($pay_method, ['cash', 'visa', 'bank', 'split'], true)) { $pay_method = 'cash'; }
        // 🔀 دفع مقسّم: الكاشير يُدخل جزء الفيزا والتحويل، والباقي من الصافي (يحسبه الخادم) نقداً
        $split_visa_in = round(max(0, floatval($_POST['split_visa'] ?? 0)), 3);
        $split_bank_in = round(max(0, floatval($_POST['split_bank'] ?? 0)), 3);
        $split_parts = null;
        $client_wallet_req= floatval($_POST['wallet_deduction_amount'] ?? 0.000); 
        $cart_details_raw = trim($_POST['cart_details'] ?? '[]');
        $raw_cart_items   = json_decode($cart_details_raw, true) ?? [];
        $recall_id        = intval($_POST['recalled_reservation_id'] ?? 0);
        $online_order_id  = intval($_POST['online_order_id'] ?? 0);
        // 👤 من أخذ الطلب: الموظف الحالي، أو موظف طلب الطاولة (QR) إن سجّله موظف، أو «الزبون (أونلاين)»
        $default_taker_name = $pos_staff_name; $default_taker_id = $pos_staff_id;
        if ($online_order_id > 0 && isset($pdo)) {
            try {
                $sto = $pdo->prepare("SELECT o.staff_user_id, u.full_name, u.username FROM online_orders o LEFT JOIN users u ON u.id = o.staff_user_id WHERE o.id = ? AND o.branch_id = ?");
                $sto->execute([$online_order_id, $branch_id]);
                if ($sr = $sto->fetch(PDO::FETCH_ASSOC)) {
                    if (!empty($sr['staff_user_id'])) { $default_taker_id = (int)$sr['staff_user_id']; $default_taker_name = pos_clean_staff($sr['full_name'] ?: $sr['username']); }
                    else { $default_taker_id = 0; $default_taker_name = 'الزبون (أونلاين)'; }
                }
            } catch (\Throwable $e) {}
        }
        if ($online_order_id > 0 && isset($pdo)) {
            // 💳 طلب مدفوع إلكترونياً عبر بوابة الفرع ← يُسجَّل كدفع بالبطاقة دائماً
            try { $pst = $pdo->prepare("SELECT payment_status FROM online_orders WHERE id = ? AND branch_id = ?"); $pst->execute([$online_order_id, $branch_id]); if ($pst->fetchColumn() === 'paid') $pay_method = 'visa'; } catch (\Throwable $e) {}
        }

        $car_plate_in = trim($_POST['car_plate'] ?? '');
        $car_model_in = trim($_POST['car_model'] ?? '');
        $car_color_in = trim($_POST['car_color'] ?? '');

        $car_plate_param = ($car_plate_in !== '') ? $car_plate_in : null;
        $car_model_param = ($car_model_in !== '') ? $car_model_in : null;
        $car_color_param = ($car_color_in !== '') ? $car_color_in : null;

        if ($c_phone === $cashier_general_phone || empty($c_phone)) {
            $c_id = 0;
        }

        if (!empty($raw_cart_items) && isset($pdo)) {
            // 🎁 تجهيز جداول بطاقات الهدايا قبل فتح المعاملة (أوامر الجداول تُنهي المعاملات ضمنياً)
            $gift_code_in = strtoupper(trim((string)($_POST['gift_code'] ?? '')));
            $gift_enabled_now = false;
            if ($gift_code_in !== '' && is_file(__DIR__ . '/gift_lib.php')) {
                require_once __DIR__ . '/gift_lib.php';
                try { $gift_enabled_now = !empty(gift_settings($pdo)['enabled']); } catch (\Throwable $e) { $gift_enabled_now = false; }
                if (!$gift_enabled_now) { echo json_encode(['status' => 'error', 'message' => 'بطاقات الهدايا موقوفة.']); exit; }
            }
            // 📦 تجهيز سجل حركات المخزون قبل فتح المعاملة (لتوثيق خصم المبيعات)
            if (is_file(__DIR__ . '/inventory_lib.php')) {
                require_once __DIR__ . '/inventory_lib.php';
                try { inv_ensure_movements_table($pdo); } catch (\Throwable $e) {}
            }
            // 🍳 وصفات المنتجات الجديدة ودفعات الشاي: تجهيز الجداول واستبعاد الدفعات المنتهية قبل فتح المعاملة
            if (is_file(__DIR__ . '/inv_production_lib.php')) {
                try { require_once __DIR__ . '/inv_production_lib.php'; invp_ensure($pdo); invp_expire($pdo, intval($branch_id)); } catch (\Throwable $e) { error_log('POS invp: ' . $e->getMessage()); }
            }
            // 🏷️ خصم الموظف: تجهيز الأعمدة قبل فتح المعاملة
            $staff_disc_req = (($_POST['staff_discount'] ?? '0') === '1');
            if (is_file(__DIR__ . '/staff_discount_lib.php')) { require_once __DIR__ . '/staff_discount_lib.php'; sd_ensure($pdo); }
            elseif ($staff_disc_req) { echo json_encode(['status' => 'error', 'message' => 'خصم الموظف غير متاح حالياً.']); exit; }
            // 🧾 الفوترة الإلكترونية (فوترة): تجهيز الأعمدة قبل فتح المعاملة
            if (is_file(__DIR__ . '/einvoice_lib.php')) { require_once __DIR__ . '/einvoice_lib.php'; einv_ensure($pdo); }
            $einv = null;
            try {
                $pdo->beginTransaction();

                // 1. إعادة حساب الأسعار الفعلية (مع فلترة منتجات الفرع الحالي فقط لمنع تداخل Multi-Tenant)
                $verified_cart_items = [];
                $server_calculated_total = 0.000;
                $server_calculated_points = 0;

                $stmtAllProducts = $pdo->prepare("SELECT * FROM system_products WHERE branch_id = ? OR branch_id = 0");
                $stmtAllProducts->execute([$branch_id]);
                $dbProducts = $stmtAllProducts->fetchAll(PDO::FETCH_ASSOC);
                
                $productsMapById = [];
                $productsMapByName = [];
                foreach ($dbProducts as $dp) {
                    $productsMapById[$dp['id']] = $dp;
                    $productsMapByName[$dp['name_ar']] = $dp;
                }

                foreach ($raw_cart_items as $ci) {
                    $pId   = intval($ci['product_id'] ?? 0);
                    $pName = trim($ci['product_name'] ?? '');
                    $qty   = max(1, intval($ci['quantity'] ?? $ci['qty'] ?? 1));
                    
                    $dbProd = null;
                    $reqVarN = trim((string)($ci['variant_name'] ?? ''));
                    if ($reqVarN !== '' && !isset($productsMapByName[$pName]) && ($vmCut = mb_strrpos($pName, ' — ' . $reqVarN)) !== false) $pName = mb_substr($pName, 0, $vmCut);
                    if ($pId > 0 && isset($productsMapById[$pId])) {
                        $dbProd = $productsMapById[$pId];
                    } elseif (isset($productsMapByName[$pName])) {
                        $dbProd = $productsMapByName[$pName];
                    }

                    // 🕒 منتج خارج وقت توفره (الطلبات المعلّقة وطلبات الطاولة المستدعاة طُلبت في وقتها فلا تُمنع)
                    if ($dbProd && $recall_id <= 0 && $online_order_id <= 0 && !empty($dbProd['avail_json'])) {
                        require_once __DIR__ . '/avail_lib.php';
                        if (!av_is_open($dbProd['avail_json'])) throw new Exception('🕒 «' . $dbProd['name_ar'] . '» غير متوفر الآن (' . av_label($dbProd['avail_json']) . '). احذفه من السلة.');
                    }
                    if ($dbProd) {
                        $unitPrice = floatval($dbProd['sale_price'] ?? $dbProd['base_price'] ?? 0);
                        $vId = intval($ci['vessel_inventory_id'] ?? 0);
                        $vName = trim($ci['vessel_name'] ?? 'بدون وعاء');
                        $pointsPerUnit = intval($dbProd['reward_points_earned'] ?? 0);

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

                        // 🧩 الصنف المختار (جبن/لحم...): يُعتمد فقط إن كان من أصناف المنتج، وسعره الإضافي من قاعدة البيانات
                        $varName = ''; $varPrice = 0.000;
                        $reqVar = trim((string)($ci['variant_name'] ?? ''));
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
                        $server_calculated_total += ($finalItemPrice * $qty);
                        $server_calculated_points += ($pointsPerUnit * $qty);

                        $verified_cart_items[] = [
                            'product_id' => $dbProd['id'],
                            'product_name' => $dbProd['name_ar'] . ($varName !== '' ? ' — ' . $varName . ($vmRes['label'] ?? '') : ''),
                            'variant_name' => $varName,
                            'variant_mix' => $vmRes['mix'] ?? null,
                            'price' => $finalItemPrice,
                            'quantity' => $qty,
                            'vessel_inventory_id' => $vId,
                            'vessel_name' => $vName,
                            'selected_addons_with_qty' => $cleanAddons,
                            'reward_points_per_unit' => $pointsPerUnit,
                            'notes' => mb_substr(trim(strip_tags((string)($ci['notes'] ?? ''))), 0, 120),
                            'by' => (pos_clean_staff($ci['by'] ?? '') !== '' ? pos_clean_staff($ci['by']) : $default_taker_name),
                            'by_id' => (pos_clean_staff($ci['by'] ?? '') !== '' ? (int)($ci['by_id'] ?? 0) : $default_taker_id)
                        ];
                    }
                }

                if ($server_calculated_total <= 0) {
                    throw new \Exception("السلة فارغة أو الأصناف غير مطابقة لقاعدة بيانات الفرع.");
                }

                // 🏷️ خصم الموظف: يُحسب على السيرفر من صلاحية الموظف (قفل سجل الموظف لمنع تجاوز العدد)
                $final_staff_disc = 0.000; $staff_disc_pct_used = 0.0;
                if ($staff_disc_req) {
                    $sdA = sd_allowance($pdo, (int)$pos_staff_id, true);
                    if ($sdA['pct'] <= 0 || $sdA['count'] <= 0) throw new \Exception('لا تملك صلاحية خصم الموظف. يحددها المدير من صفحة الموظفين.');
                    if ($sdA['remaining'] <= 0) throw new \Exception('انتهى عدد خصومات الموظف المسموحة ' . ($sdA['period'] === 'month' ? 'لهذا الشهر' : 'لهذا اليوم') . ' (' . $sdA['count'] . ').');
                    // النسبة التي أدخلها الموظف (حتى الحد الأقصى الذي حدده المدير)
                    $sd_req_pct = isset($_POST['staff_discount_pct']) ? round((float)$_POST['staff_discount_pct'], 2) : (float)$sdA['pct'];
                    if ($sd_req_pct <= 0) throw new \Exception('أدخل نسبة خصم الموظف.');
                    if ($sd_req_pct > (float)$sdA['pct'] + 0.0001) throw new \Exception('أقصى نسبة خصم مسموحة لك ' . rtrim(rtrim(number_format((float)$sdA['pct'], 2, '.', ''), '0'), '.') . '%.');
                    $staff_disc_pct_used = $sd_req_pct;
                    $final_staff_disc = round($server_calculated_total * $staff_disc_pct_used / 100, 3);
                    if ($final_staff_disc > $server_calculated_total) $final_staff_disc = $server_calculated_total;
                }

                // 2. التحقق من صحة الزبون والمحفظة (محصن ضد BOLA و Race Conditions)
                $final_wallet_deduction = 0.000;
                
                if ($c_id > 0) {
                    // 🛡️ قفل السجل بالـ FOR UPDATE مع التحقق المزدوج من معرف الزبون وهاتفه
                    $stmtCust = $pdo->prepare("SELECT c.wallet_balance, COALESCE(t.max_discount_pct, 5.00) AS max_discount_pct FROM customers c LEFT JOIN customer_tiers t ON c.tier_id = t.id WHERE c.id = ? AND c.phone = ? FOR UPDATE");
                    $stmtCust->execute([$c_id, $c_phone]);
                    $cDetails = $stmtCust->fetch(PDO::FETCH_ASSOC);

                    if (!$cDetails) {
                        // 🛡️ BOLA Protection: إلغاء ربط الفاتورة بالزبون المشبوه لتصبح فاتورة (زائر) عام
                        $c_id = 0; 
                        $final_wallet_deduction = 0.000;
                    } else if ($client_wallet_req > 0) {
                        $dbWalletBal = floatval($cDetails['wallet_balance'] ?? 0);
                        $maxPct = floatval($cDetails['max_discount_pct'] ?? 5.00);
                        $allowedMaxByTier = $server_calculated_total * ($maxPct / 100);
                        $absoluteLimit = min($dbWalletBal, $allowedMaxByTier, max(0, $server_calculated_total - $final_staff_disc));

                        $final_wallet_deduction = min($client_wallet_req, $absoluteLimit);
                    }
                }

                $final_net_amount = round($server_calculated_total - $final_staff_disc - $final_wallet_deduction, 3);
                if ($final_net_amount < 0) $final_net_amount = 0.000;
                // 🎁 بطاقة الهدية: خصم من رصيدها داخل نفس المعاملة (قفل FOR UPDATE)
                $final_gift_deduction = 0.000; $gift_code_used = '';
                if ($gift_code_in !== '' && $gift_enabled_now) {
                    $gift_want = min(floatval($_POST['gift_amount'] ?? 0), $final_net_amount);
                    if ($gift_want > 0) {
                        $final_gift_deduction = gift_redeem_in_tx($pdo, $gift_code_in, trim((string)($_POST['gift_pin'] ?? '')), $gift_want, 0, (int)$branch_id, (int)($_SESSION['user_id'] ?? 0));
                        $final_net_amount = round($final_net_amount - $final_gift_deduction, 3);
                        $gift_code_used = $gift_code_in;
                    }
                }
                $verified_cart_json_payload = json_encode($verified_cart_items, JSON_UNESCAPED_UNICODE);

                $point_rate = floatval($pdo->query("SELECT point_value_omr FROM loyalty_settings WHERE id = 1")->fetchColumn() ?? 0.0100);
                $earned_wallet_credit = ($c_id > 0 ? $server_calculated_points : 0) * $point_rate; 

                // ترقية الزبون إن أثبت هويته
                if ($c_id > 0) {
                    $stmtUpdate = $pdo->prepare("UPDATE customers 
                                                 SET name = ?, total_purchases = total_purchases + ?, wallet_balance = wallet_balance - ? + ?, 
                                                     car_plate = COALESCE(?, car_plate), 
                                                     car_model = COALESCE(?, car_model), 
                                                     car_color = COALESCE(?, car_color) 
                                                 WHERE id = ?");
                    $stmtUpdate->execute([$c_name, $server_calculated_total, $final_wallet_deduction, $earned_wallet_credit, $car_plate_param, $car_model_param, $car_color_param, $c_id]);

                    $stmtUpgrade = $pdo->prepare("UPDATE customers c 
                                                  SET c.tier_id = (
                                                      SELECT id FROM customer_tiers 
                                                      WHERE min_purchase <= c.total_purchases 
                                                      ORDER BY min_purchase DESC LIMIT 1
                                                  ) WHERE c.id = ?");
                    $stmtUpgrade->execute([$c_id]);
                }

                if ($pay_method === 'split') {
                    $split_cash = round($final_net_amount - $split_visa_in - $split_bank_in, 3);
                    if ($split_cash < -0.0005) throw new Exception('مجموع الفيزا والتحويل (' . number_format($split_visa_in + $split_bank_in, 3) . ') أكبر من صافي الفاتورة (' . number_format($final_net_amount, 3) . '). عدّل المبالغ.');
                    $split_parts = ['cash' => max(0, $split_cash), 'visa' => $split_visa_in, 'bank' => $split_bank_in];
                    $nz = array_keys(array_filter($split_parts, fn($v) => $v > 0.0005));
                    if (count($nz) <= 1) { $pay_method = $nz[0] ?? 'cash'; $split_parts = null; } // جزء واحد فقط ← طريقة عادية
                    else { require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo); }
                }
                $stmtPay = $pdo->prepare("INSERT INTO orders_payments (branch_id, customer_id, customer_name, customer_phone, total_amount, payment_method, earned_points_total, wallet_deduction, order_details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtPay->execute([$branch_id, ($c_id > 0 ? $c_id : null), $c_name, $c_phone, $final_net_amount, $pay_method, ($c_id > 0 ? $server_calculated_points : 0), $final_wallet_deduction, $verified_cart_json_payload]);

                $last_id = $pdo->lastInsertId();
                if ($split_parts) $pdo->prepare("UPDATE orders_payments SET pay_cash = ?, pay_visa = ?, pay_bank = ? WHERE id = ?")->execute([$split_parts['cash'], $split_parts['visa'], $split_parts['bank'], $last_id]);
                // 👤 توثيق الموظفين على الفاتورة (لا يوقف البيع إن تعذّر)
                $order_staff_names = implode('، ', array_slice(array_values(array_unique(array_filter(array_map(fn($vi) => (string)($vi['by'] ?? ''), $verified_cart_items)))), 0, 6));
                try {
                    $pdo->prepare("UPDATE orders_payments SET cashier_user_id = ?, cashier_name = ?, order_staff = ? WHERE id = ?")
                        ->execute([$pos_staff_id, $pos_staff_name, mb_substr($order_staff_names, 0, 255), $last_id]);
                } catch (\Throwable $e) { error_log('POS staff stamp: ' . $e->getMessage()); }
                if ($final_staff_disc > 0) {
                    $pdo->prepare("UPDATE orders_payments SET staff_disc_amount = ?, staff_disc_pct = ?, staff_disc_by = ?, staff_disc_name = ? WHERE id = ?")
                        ->execute([$final_staff_disc, $staff_disc_pct_used, $pos_staff_id, $pos_staff_name, $last_id]);
                    pos_staff_log($pdo, $branch_id, 'invoice', (int)$last_id, $pos_staff_id, $pos_staff_name, 'staff_discount',
                        'خصم موظف ' . rtrim(rtrim(number_format($staff_disc_pct_used, 2, '.', ''), '0'), '.') . '% = ' . number_format($final_staff_disc, 3) . ' من إجمالي ' . number_format($server_calculated_total, 3));
                }
                pos_staff_log($pdo, $branch_id, 'invoice', (int)$last_id, $pos_staff_id, $pos_staff_name, 'paid',
                    'حصّل الفاتورة' . ($recall_id > 0 ? ' من الطلب المعلّق #' . $recall_id : '') . ($online_order_id > 0 ? ' من الطلب الأونلاين #' . $online_order_id : '') . ' — أخذ الطلب: ' . ($order_staff_names ?: '-'));
                if ($gift_code_used !== '') {
                    $pdo->prepare("UPDATE orders_payments SET gift_deduction = ?, gift_code = ? WHERE id = ?")->execute([$final_gift_deduction, $gift_code_used, $last_id]);
                    $pdo->prepare("UPDATE gift_card_txns SET order_id = ? WHERE order_id = 0 AND type = 'redeem' AND card_id = (SELECT id FROM gift_cards WHERE code = ?)")->execute([$last_id, $gift_code_used]);
                }

                // 📦 خصم مكونات الأصناف المباعة من المخزون (يُسمح بالسالب)
                pos_deduct_sale_stock($pdo, (int)$branch_id, $verified_cart_items, (int)$last_id, (int)($_SESSION['user_id'] ?? 0));

                // ⏱️ توقيت بداية الطلب ومصدره (لقياس سرعة الإنجاز والتأخير في متابعة الإغلاق المالي)
                try {
                    $fc_start = null; $fc_src = 'direct'; $fc_oid = $online_order_id;
                    if ($recall_id > 0) {
                        $stR = $pdo->prepare("SELECT created_at, cart_meta_data, notes FROM reservations WHERE id = ? AND branch_id = ?");
                        $stR->execute([$recall_id, $branch_id]);
                        if ($rr = $stR->fetch(PDO::FETCH_ASSOC)) {
                            $fc_start = $rr['created_at'];
                            $rm = json_decode((string)$rr['cart_meta_data'], true) ?: [];
                            $fc_src = (($rm['order_type'] ?? '') === 'table') ? 'table' : 'hold';
                            if ($fc_oid <= 0 && !empty($rm['online_order_id'])) $fc_oid = (int)$rm['online_order_id'];
                        }
                    }
                    if ($fc_oid > 0) {
                        $stO = $pdo->prepare("SELECT created_at, table_number FROM online_orders WHERE id = ?");
                        $stO->execute([$fc_oid]);
                        if ($oo = $stO->fetch(PDO::FETCH_ASSOC)) {
                            if ($fc_start === null || strtotime($oo['created_at']) < strtotime($fc_start)) $fc_start = $oo['created_at'];
                            $fc_src = !empty($oo['table_number']) ? 'table' : 'online';
                        }
                    }
                    $pdo->prepare("UPDATE orders_payments SET order_started_at = ?, order_source = ? WHERE id = ?")->execute([$fc_start, $fc_src, $last_id]);
                } catch (\Throwable $e) { error_log('POS order timing: ' . $e->getMessage()); }

                if ($recall_id > 0) {
                    $pdo->prepare("DELETE FROM reservations WHERE id = ? AND branch_id = ?")->execute([$recall_id, $branch_id]);
                }
                if ($online_order_id > 0) {
                    $pdo->prepare("UPDATE online_orders SET status = 'completed' WHERE id = ? AND branch_id = ?")->execute([$online_order_id, $branch_id]);
                    try { $pdo->prepare("UPDATE online_orders SET completed_at = NOW(), accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ?")->execute([$online_order_id]); } catch (\Throwable $e) {}
                }

                // 🧾 إصدار الفاتورة الإلكترونية: رقم تسلسلي + ضريبة + QR جهاز الضرائب (داخل نفس المعاملة)
                if (function_exists('einv_issue')) {
                    try { $einv = einv_issue($pdo, (int)$last_id); if ($einv) $einv['show_qr'] = (einv_settings($pdo)['show_qr'] ?? '1') !== '0'; } catch (\Throwable $e) { $einv = null; error_log('einv_issue #' . $last_id . ': ' . $e->getMessage()); }
                }

                $pdo->commit();
                // 🔔 فحص حدود المخزون وصلاحية الدفعات بعد إرسال الرد (لا يؤخر البيع)
                if (is_file(__DIR__ . '/inv_alert_lib.php')) { try { require_once __DIR__ . '/inv_alert_lib.php'; inva_tick_later($pdo, true); } catch (\Throwable $e) { error_log('POS inva: ' . $e->getMessage()); } }
                // بطاقة الولاء: طابع تلقائي إن كان للزبون بطاقة (لا يؤثر على البيع أبداً، والتحديث يصل لجواله بعد الرد)
                $loyalty_msg = null;
                if (is_file(__DIR__ . '/loyalty_lib.php') && ($c_id > 0 || ($c_phone !== '' && $c_phone !== $cashier_general_phone))) {
                    require_once __DIR__ . '/loyalty_lib.php';
                    $loyalty_msg = loyalty_on_sale($pdo, (int)$c_id, (string)$c_phone, (int)$last_id, (float)$final_net_amount, (int)$branch_id, (int)($_SESSION['user_id'] ?? 0));
                }
                if (!function_exists('invoice_rel_url')) require_once __DIR__ . '/invoice_lib.php';
                echo json_encode([
                    'status' => 'success', 
                    'inserted_id' => $last_id, 
                    'invoice_url' => invoice_rel_url((int)$last_id), 
                    'einv' => $einv,
                    'open_drawer' => ($split_parts ? $split_parts['cash'] > 0.0005 : ($pay_method === 'cash' && $final_net_amount > 0.0005)),
                    'pay_token' => $split_parts ? ('split|' . number_format($split_parts['cash'], 3, '.', '') . '|' . number_format($split_parts['visa'], 3, '.', '') . '|' . number_format($split_parts['bank'], 3, '.', '')) : $pay_method,
                    'message' => 'تم تحصيل الفاتورة وتصفير الشاشة بنجاح!' . ($final_gift_deduction > 0 ? ' 🎁 خُصم من بطاقة الهدية: ' . number_format($final_gift_deduction, 3) : '') . ($loyalty_msg ? ' ☕ بطاقة الولاء: ' . $loyalty_msg : ''),
                    'loyalty' => $loyalty_msg,
                    'gift_deduction' => round($final_gift_deduction, 3),
                    'staff_disc_amount' => round($final_staff_disc, 3),
                    'staff_disc_pct' => $staff_disc_pct_used,
                    'staff_disc_remaining' => ($final_staff_disc > 0 ? max(0, (int)$sdA['remaining'] - 1) : null),
                    'net_amount' => round($final_net_amount, 3)
                ]);
                exit;

            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                echo json_encode(['status' => 'error', 'message' => (mb_strpos($e->getMessage(), '🕒') === 0 ? '' : 'خطأ مالي أثناء معالجة السداد: ') . $e->getMessage()]);
                exit;
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'السلة فارغة أو غير صحيحة.']);
            exit;
        }
    }

    // 🛠️ المحرك الثاني: التحويل للحجز (باستخدام JSON معزول معمارياً)
    if (isset($_POST['action_convert_to_reservation'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        $c_id    = intval($_POST['customer_id'] ?? 0);
        $c_name  = trim($_POST['customer_name'] ?? '');
        if (empty($c_name)) { $c_name = 'زائر شاي سيّار'; }
        $c_phone = trim($_POST['customer_phone'] ?? '');
        $notes   = trim($_POST['notes'] ?? '');
        $cart_json = $_POST['cart_data'] ?? '[]';
        $recall_id = intval($_POST['recalled_reservation_id'] ?? 0);
        $recalled_online_id = intval($_POST['recalled_online_order_id'] ?? 0);
        // 🕒 تعليق طلب جديد فيه منتج خارج وقت توفره ممنوع
        if ($recall_id <= 0 && $recalled_online_id <= 0 && isset($pdo)) {
            try {
                require_once __DIR__ . '/avail_lib.php'; av_ensure($pdo);
                $avNames = array_values(array_unique(array_filter(array_map(fn($x) => is_array($x) ? trim((string)($x['product_name'] ?? '')) : '', (array)json_decode($cart_json, true)))));
                $avSt = $pdo->prepare("SELECT name_ar, avail_json FROM system_products WHERE (branch_id = ? OR branch_id = 0) AND avail_json IS NOT NULL AND avail_json <> ''");
                $avSt->execute([$branch_id]);
                foreach ($avSt->fetchAll(PDO::FETCH_ASSOC) as $avP) {
                    if (av_is_open($avP['avail_json'])) continue;
                    foreach ($avNames as $avN) if ($avN === $avP['name_ar'] || mb_strpos($avN, $avP['name_ar'] . ' — ') === 0) { echo json_encode(['status' => 'error', 'message' => '🕒 «' . $avP['name_ar'] . '» غير متوفر الآن (' . av_label($avP['avail_json']) . '). احذفه من السلة.'], JSON_UNESCAPED_UNICODE); exit; }
                }
            } catch (\Throwable $e) { error_log('POS hold avail: ' . $e->getMessage()); }
        }
        
        $order_type  = trim($_POST['order_type'] ?? 'table');
        $table_num   = trim($_POST['table_number'] ?? '');
        $car_plate   = trim($_POST['car_plate'] ?? '');
        $car_model   = trim($_POST['car_model'] ?? '');
        $car_color   = trim($_POST['car_color'] ?? '');

        // 🛡️ التحقق الفعلي من تطابق customer_id مع رقم الهاتف قبل حفظه بالحجز
        if ($c_id > 0 && isset($pdo)) {
            try {
                $stmtVerifyCust = $pdo->prepare("SELECT id FROM customers WHERE id = ? AND phone = ? LIMIT 1");
                $stmtVerifyCust->execute([$c_id, $c_phone]);
                if (!$stmtVerifyCust->fetchColumn()) { $c_id = 0; }
            } catch (\Exception $e) {
                $c_id = 0;
            }
        }

        // 👤 كل صنف جديد يُسجَّل باسم الموظف الذي أضافه
        $cart_items_tagged = pos_tag_items_staff(json_decode($cart_json, true), $pos_staff_name, $pos_staff_id);
        $new_items_note = '';
        foreach ((array)json_decode((string)($_POST['new_items'] ?? '[]'), true) as $ni) {
            if (!is_array($ni)) continue;
            $new_items_note .= ($new_items_note === '' ? '' : '، ') . pos_clean_staff($ni['n'] ?? '') . ' ×' . max(1, (int)($ni['q'] ?? 1));
            if (mb_strlen($new_items_note) > 900) break;
        }

        $meta_data = [
            'customer_id'  => $c_id,
            'order_type'   => $order_type,
            'table_number' => $table_num,
            'car_plate'    => $car_plate,
            'car_model'    => $car_model,
            'car_color'    => $car_color,
            'cart_items'   => $cart_items_tagged
        ];
        
        $meta_data_json = json_encode($meta_data, JSON_UNESCAPED_UNICODE);

        if (!empty($c_phone)) {
            try {
                if (isset($pdo)) {
                    $pdo->beginTransaction();

                    if ($recall_id > 0) {
                        $stmt = $pdo->prepare("UPDATE reservations SET customer_name = ?, customer_phone = ?, notes = ?, cart_meta_data = ?, status = 'pending' WHERE id = ? AND branch_id = ?");
                        $stmt->execute([$c_name, $c_phone, $notes, $meta_data_json, $recall_id, $branch_id]);
                        try { $pdo->prepare("UPDATE reservations SET updated_by_name = ? WHERE id = ? AND branch_id = ?")->execute([$pos_staff_name, $recall_id, $branch_id]); } catch (\Throwable $e) {}
                    } else {
                        // 🛡️ منع تكرار التعليق (ضغطتان سريعتان أو إعادة إرسال): نفس الطلب خلال 20 ثانية يُعاد رقمه بدل إنشاء نسخة ثانية
                        $hold_lock = 'sayyar_hold_' . (int)$branch_id;
                        try { $pdo->query("SELECT GET_LOCK(" . $pdo->quote($hold_lock) . ", 8)"); } catch (\Throwable $e) {}
                        $dupId = 0;
                        try {
                            $stDup = $pdo->prepare("SELECT id FROM reservations WHERE branch_id = ? AND customer_phone = ? AND cart_meta_data = ? AND status = 'pending' AND created_at >= (NOW() - INTERVAL 20 SECOND) ORDER BY id DESC LIMIT 1");
                            $stDup->execute([$branch_id, $c_phone, $meta_data_json]);
                            $dupId = (int)$stDup->fetchColumn();
                        } catch (\Throwable $e) { $dupId = 0; }
                        if ($dupId > 0) {
                            $pdo->rollBack();
                            try { $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($hold_lock) . ")"); } catch (\Throwable $e) {}
                            echo json_encode(['status' => 'success', 'duplicate' => true, 'reservation_id' => $dupId, 'message' => 'هذا الطلب معلّق مسبقاً (تم تجاهل الضغطة المكررة).'], JSON_UNESCAPED_UNICODE);
                            exit;
                        }
                        $stmt = $pdo->prepare("INSERT INTO reservations (branch_id, customer_name, customer_phone, reservation_date, reservation_time, party_size, notes, cart_meta_data, status) VALUES (?, ?, ?, ?, ?, 1, ?, ?, 'pending')");
                        $stmt->execute([$branch_id, $c_name, $c_phone, $today_date, date('H:i'), $notes, $meta_data_json]);
                        $new_hold_id = (int)$pdo->lastInsertId();
                        try { $pdo->prepare("UPDATE reservations SET created_by_id = ?, created_by_name = ? WHERE id = ?")->execute([$pos_staff_id, $pos_staff_name, $new_hold_id]); } catch (\Throwable $e) {}
                    }

                    if ($recalled_online_id > 0) {
                        $stmtOnlineUpd = $pdo->prepare("UPDATE online_orders SET status = 'completed' WHERE id = ? AND branch_id = ?");
                        $stmtOnlineUpd->execute([$recalled_online_id, $branch_id]);
                        try { $pdo->prepare("UPDATE online_orders SET accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ?")->execute([$recalled_online_id]); } catch (\Throwable $e) {}
                    }

                    $hold_id = $recall_id > 0 ? $recall_id : (int)($new_hold_id ?? 0);
                    pos_staff_log($pdo, $branch_id, 'hold', $hold_id, $pos_staff_id, $pos_staff_name, $recall_id > 0 ? 'add_to_hold' : 'new_hold', $new_items_note !== '' ? ('الأصناف: ' . $new_items_note) : 'حفظ الطلب بدون أصناف جديدة');
                    $pdo->commit();
                    if (isset($hold_lock)) { try { $pdo->query("SELECT RELEASE_LOCK(" . $pdo->quote($hold_lock) . ")"); } catch (\Throwable $e) {} }
                    echo json_encode(['status' => 'success', 'reservation_id' => $hold_id, 'message' => 'تم تحويل الطلب وإدراجه بطاولة الفرع وشطبه تلقائياً من الأونلاين بنجاح! 🪑✨']);
                    exit;
                }
            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                echo json_encode(['status' => 'error', 'message' => 'خطأ تشغيلي أثناء معالجة قيد الحجز.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'الرجاء ملء رقم الهاتف لتوثيق وحفظ الطلب بنجاح.']);
        }
        exit;
    }

    // 🛠️ المحرك الثالث: شطب الحجز (مع تحقق الفرع + إرجاع المخزون المحجوز له تلقائياً)
    if (isset($_POST['action_cancel_reservation_item'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        if (!in_array($user_role, ['executive', 'branch_manager'])) {
            echo json_encode(['status' => 'error', 'message' => 'عذراً! لا تمتلك الصلاحيات الإدارية الفورية لإلغاء طلبات الحجز.']);
            exit;
        }

        $cancel_id = intval($_POST['reservation_id'] ?? 0);
        if ($cancel_id > 0 && isset($pdo)) {
            try {
                // 🛡️ [مخزون] إرجاع كل المكونات المحجوزة لهذا الطلب قبل شطبه نهائياً
                $stmtFetchCancel = $pdo->prepare("SELECT cart_meta_data, notes FROM reservations WHERE id = ? AND branch_id = ?");
                $stmtFetchCancel->execute([$cancel_id, $branch_id]);
                $cancelRow = $stmtFetchCancel->fetch(PDO::FETCH_ASSOC);

                if ($cancelRow) {
                    $cancelCartItems = [];
                    if (!empty($cancelRow['cart_meta_data'])) {
                        try {
                            $mObj = json_decode($cancelRow['cart_meta_data'], true);
                            if (isset($mObj['cart_items']) && is_array($mObj['cart_items'])) { $cancelCartItems = $mObj['cart_items']; }
                        } catch (\Exception $e) {}
                    } elseif (!empty($cancelRow['notes']) && strpos($cancelRow['notes'], 'META_DATA:') !== false) {
                        try {
                            $jsonStr = explode(" | ", explode("META_DATA:", $cancelRow['notes'])[1])[0];
                            $mObj = json_decode($jsonStr, true);
                            if (isset($mObj['cart_items']) && is_array($mObj['cart_items'])) { $cancelCartItems = $mObj['cart_items']; }
                        } catch (\Exception $e) {}
                    }

                    // ⚠️ لا إرجاع للمخزون هنا: الحجز لا يخصم شيئاً، والخصم يحدث عند تحصيل الفاتورة فقط (pos_deduct_sale_stock).
                    // الإرجاع السابق كان يزيد الرصيد بكميات لم تُخصم أصلاً.
                }

                $stmtDel = $pdo->prepare("DELETE FROM reservations WHERE id = ? AND branch_id = ?");
                $stmtDel->execute([$cancel_id, $branch_id]);
                echo json_encode(['status' => 'success', 'message' => 'تم إلغاء وشطب طلب الحجز بنجاح.']);
            } catch (\Exception $e) {
                error_log("POS Reservation Cancel Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء إلغاء الحجز.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'معرّف الحجز غير صحيح أو منتهي مسبقاً.']);
        }
        exit;
    }

    // 🛠️ المحرك الرابع: حالة الطلب الأونلاين (مع تحقق الفرع IDOR)
    if (isset($_POST['action_update_online_order_status'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        $o_id = intval($_POST['order_id'] ?? 0);
        $target_status = trim($_POST['target_status'] ?? 'in_prep');

        if ($o_id > 0 && isset($pdo)) {
            try {
                $stmt = $pdo->prepare("UPDATE online_orders SET status = ? WHERE id = ? AND branch_id = ?");
                $stmt->execute([$target_status, $o_id, $branch_id]);
                // ⏱️ توثيق وقت القبول/الجاهزية (متابعة سرعة الإنجاز)
                try {
                    if (in_array($target_status, ['in_prep', 'ready', 'outside', 'completed'], true)) $pdo->prepare("UPDATE online_orders SET accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ? AND branch_id = ?")->execute([$o_id, $branch_id]);
                    if (in_array($target_status, ['ready', 'outside', 'completed'], true)) $pdo->prepare("UPDATE online_orders SET ready_at = COALESCE(ready_at, NOW()) WHERE id = ? AND branch_id = ?")->execute([$o_id, $branch_id]);
                } catch (\Throwable $e) {}
                echo json_encode(['status' => 'success', 'message' => 'تم تحديث حالة الطلب الأونلاين بنجاح!']);
            } catch (\Exception $e) {
                echo json_encode(['status' => 'error', 'message' => 'خطأ في التحديث.']);
            }
        }
        exit;
    }

    // 🍽️ [قبول طلب طاولة أونلاين] يحوّل الطلب تلقائياً إلى قائمة الحجز (طلب معلّق على الطاولة) ويُخرجه من قائمة الأونلاين
    if (isset($_POST['action_accept_table_online_order'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        $o_id = intval($_POST['order_id'] ?? 0);
        try {
            $st = $pdo->prepare("SELECT * FROM online_orders WHERE id = ? AND branch_id = ? LIMIT 1");
            $st->execute([$o_id, $branch_id]);
            $oo = $st->fetch(PDO::FETCH_ASSOC);
            if (!$oo || intval($oo['table_number'] ?? 0) <= 0) { echo json_encode(['status' => 'fallback']); exit; }
            if (in_array($oo['status'], ['completed', 'cancelled'], true)) { echo json_encode(['status' => 'error', 'message' => 'هذا الطلب منتهٍ أو ملغى مسبقاً.'], JSON_UNESCAPED_UNICODE); exit; }
            // 💳 طلب مدفوع/قيد الدفع أو فيه خصم محفظة: يبقى بالمسار المعتاد حتى لا يُحصَّل مرتين أو يضيع الخصم
            if (in_array((string)($oo['payment_status'] ?? ''), ['paid', 'awaiting'], true) || floatval($oo['wallet_deduction'] ?? 0) > 0) { echo json_encode(['status' => 'fallback']); exit; }

            $taker_name = 'الزبون (طاولة QR)'; $taker_id = 0;
            if (empty($oo['staff_user_id']) && !empty($oo['claimed_by_user'])) { $taker_name = pos_clean_staff((string)$oo['claimed_by_name']); $taker_id = (int)$oo['claimed_by_user']; }
            if (!empty($oo['staff_user_id'])) {
                try {
                    $su = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ? LIMIT 1");
                    $su->execute([(int)$oo['staff_user_id']]);
                    if ($u = $su->fetch(PDO::FETCH_ASSOC)) { $taker_name = pos_clean_staff($u['full_name'] ?: $u['username']); $taker_id = (int)$oo['staff_user_id']; }
                } catch (\Throwable $e) {}
            }
            $items = pos_tag_items_staff(json_decode((string)$oo['cart_details'], true), $taker_name, $taker_id);
            $table_no = (string)intval($oo['table_number']);

            // الحجز الذي أُنشئ مع الطلب الأونلاين (نفس الطلب) ← نحوّله بدل إنشاء نسخة مكررة
            $res_id = 0; $cust_id = 0;
            $sr = $pdo->prepare("SELECT id, notes FROM reservations WHERE branch_id = ? AND notes LIKE '%online_order_id%' ORDER BY id DESC LIMIT 300");
            $sr->execute([$branch_id]);
            while ($r = $sr->fetch(PDO::FETCH_ASSOC)) {
                if (!preg_match('/META_DATA:(.*?) \| END/su', (string)$r['notes'], $mm)) continue;
                $meta0 = json_decode($mm[1], true);
                if (is_array($meta0) && intval($meta0['online_order_id'] ?? 0) === $o_id) { $res_id = (int)$r['id']; $cust_id = intval($meta0['customer_id'] ?? 0); break; }
            }
            $meta = ['customer_id' => $cust_id, 'order_type' => 'table', 'table_number' => $table_no, 'car_plate' => '', 'car_model' => '', 'car_color' => '', 'cart_items' => $items, 'online_order_id' => $o_id];
            $meta_json = json_encode($meta, JSON_UNESCAPED_UNICODE);
            $notes = 'طلب طاولة ' . $table_no . ' (أونلاين #' . $o_id . ')';

            $pdo->beginTransaction();
            $lk = $pdo->prepare("SELECT status FROM online_orders WHERE id = ? AND branch_id = ? FOR UPDATE");
            $lk->execute([$o_id, $branch_id]);
            if (in_array($lk->fetchColumn(), ['completed', 'cancelled'], true)) { $pdo->rollBack(); echo json_encode(['status' => 'error', 'message' => 'تم قبول هذا الطلب مسبقاً.'], JSON_UNESCAPED_UNICODE); exit; }
            if ($res_id > 0) {
                $pdo->prepare("UPDATE reservations SET notes = ?, cart_meta_data = ?, status = 'pending', reservation_date = ? WHERE id = ? AND branch_id = ?")
                    ->execute([$notes, $meta_json, $today_date, $res_id, $branch_id]);
            } else {
                $pdo->prepare("INSERT INTO reservations (branch_id, customer_name, customer_phone, reservation_date, reservation_time, party_size, notes, cart_meta_data, status) VALUES (?, ?, ?, ?, ?, 1, ?, ?, 'pending')")
                    ->execute([$branch_id, $oo['customer_name'], $oo['customer_phone'], $today_date, date('H:i'), $notes, $meta_json]);
                $res_id = (int)$pdo->lastInsertId();
            }
            try { $pdo->prepare("UPDATE reservations SET created_by_id = ?, created_by_name = ? WHERE id = ?")->execute([$taker_id, $taker_name, $res_id]); } catch (\Throwable $e) {}
            $pdo->prepare("UPDATE online_orders SET status = 'completed' WHERE id = ? AND branch_id = ?")->execute([$o_id, $branch_id]);
            try { $pdo->prepare("UPDATE online_orders SET accepted_at = COALESCE(accepted_at, NOW()) WHERE id = ?")->execute([$o_id]); } catch (\Throwable $e) {}
            pos_staff_log($pdo, $branch_id, 'hold', $res_id, $pos_staff_id, $pos_staff_name, 'accept_table_online', 'قبول طلب الطاولة ' . $table_no . ' الأونلاين #' . $o_id . ' وتحويله لقائمة الحجز');
            $pdo->commit();
            echo json_encode(['status' => 'success', 'reservation_id' => $res_id, 'table' => $table_no, 'staff' => $taker_name, 'message' => 'تم قبول طلب الطاولة ' . $table_no . ' وتحويله لقائمة الحجز ✅'], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('POS accept table online: ' . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'تعذر قبول الطلب، حاول مرة أخرى.'], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // 🙈 إخفاء/إظهار فئة من شاشة الكاشير (لمن منحه المدير الصلاحية)
    if (isset($_POST['action_toggle_cat_cashier'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        if (!$can_hide_cats) { echo json_encode(['status' => 'error', 'message' => 'ليست لديك صلاحية إخفاء الفئات.']); exit; }
        try {
            [$ok, $m] = cafe_toggle_cat_cashier($pdo, (int)($_POST['cat_id'] ?? 0));
            echo json_encode(['status' => $ok ? 'success' : 'error', 'message' => $m], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('POS toggle category: ' . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'تعذر تغيير ظهور الفئة.']);
        }
        exit;
    }

    // 🧾 [إعادة طباعة فاتورة مدفوعة] للمدير التنفيذي ومدير الفرع ومن مُنح صلاحية «إعادة طباعة الفاتورة»
    // الكاشير: آخر N فاتورة فقط (يحدد N المدير التنفيذي)، والمدراء بلا حد
    if (isset($_POST['action_reprint_list']) || isset($_POST['action_reprint_get']) || isset($_POST['action_reprint_count'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        if (!in_array($user_role, ['executive', 'branch_manager'], true) && !cafe_action_allowed('invoice_reprint')) { echo json_encode(['status' => 'error', 'message' => 'ليست لديك صلاحية إعادة طباعة الفواتير.']); exit; }
        require_once __DIR__ . '/invoice_reprint_lib.php';
        $rpExec = ($user_role === 'executive');
        $rpMgr = in_array($user_role, ['executive', 'branch_manager'], true);
        try {
            if (isset($_POST['action_reprint_count'])) { // 🔢 المدير التنفيذي فقط يحدد عدد الفواتير المسموحة للكاشير
                if (!$rpExec) { echo json_encode(['status' => 'error', 'message' => 'تحديد العدد للمدير التنفيذي فقط.']); exit; }
                $ok = invr_save_count($pdo, (int)($_POST['count'] ?? 0));
                echo json_encode(['status' => $ok ? 'success' : 'error', 'count' => invr_count_limit($pdo)]); exit;
            }
            $minId = $rpMgr ? 0 : invr_min_id($pdo, (int)$branch_id);
            $lim = $rpMgr ? ' AND created_at >= (NOW() - INTERVAL 2 DAY)' : ' AND id >= ' . (int)$minId;
            if (isset($_POST['action_reprint_list'])) {
                $q = ltrim(trim((string)($_POST['q'] ?? '')), '#');
                $base = "SELECT id, created_at, customer_name, customer_phone, total_amount, payment_method, einv_number FROM orders_payments WHERE branch_id = ? AND (void_status IS NULL OR void_status = '')";
                if ($q !== '' && ctype_digit($q) && strlen($q) <= 9) {
                    $st = $pdo->prepare($base . ($rpMgr ? '' : ' AND id >= ' . (int)$minId) . " AND (id = ? OR customer_phone LIKE ?) ORDER BY id DESC LIMIT 30");
                    $st->execute([$branch_id, (int)$q, '%' . $q . '%']);
                } else {
                    $st = $pdo->prepare($base . $lim . " ORDER BY id DESC LIMIT " . ($rpMgr ? 30 : 100));
                    $st->execute([$branch_id]);
                }
                $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'time' => date('m-d H:i', strtotime((string)$r['created_at'])), 'cname' => (string)$r['customer_name'], 'phone' => (string)$r['customer_phone'],
                    'total' => number_format((float)$r['total_amount'], 3, '.', ''), 'pay' => (string)$r['payment_method'], 'einv' => (string)($r['einv_number'] ?? '')], $st->fetchAll(PDO::FETCH_ASSOC));
                echo json_encode(['status' => 'success', 'rows' => $rows, 'is_exec' => $rpExec, 'is_mgr' => $rpMgr, 'count' => invr_count_limit($pdo)], JSON_UNESCAPED_UNICODE); exit;
            }
            $st = $pdo->prepare("SELECT * FROM orders_payments WHERE id = ? AND branch_id = ?");
            $st->execute([(int)($_POST['id'] ?? 0), $branch_id]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o || (string)($o['void_status'] ?? '') !== '') { echo json_encode(['status' => 'error', 'message' => 'الفاتورة غير موجودة في هذا الفرع أو ملغاة.']); exit; }
            if (!invr_allowed($pdo, $o, $rpMgr)) { echo json_encode(['status' => 'error', 'message' => 'يمكنك إعادة طباعة آخر ' . invr_count_limit($pdo) . ' فواتير فقط. الفواتير الأقدم يعيد طباعتها مدير الفرع أو المدير التنفيذي.']); exit; }
            echo json_encode(['status' => 'success', 'payload' => invr_payload($pdo, $o, (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''))], JSON_UNESCAPED_UNICODE); exit;
        } catch (\Throwable $e) {
            error_log('pos reprint: ' . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'تعذر جلب الفاتورة.']); exit;
        }
    }

    // 🖨️ [طابور الطباعة] إضافة بونات من جهاز لا يطبع، وسحبها وتأكيدها من كمبيوتر الكاشير
    if (isset($_POST['action_print_queue_add']) || isset($_POST['action_print_queue_claim']) || isset($_POST['action_print_queue_done'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        try {
            if (isset($_POST['action_print_queue_add'])) {
                $pl = (string)($_POST['payload'] ?? '');
                $dec = json_decode($pl, true);
                if (!is_array($dec) || empty($dec['items']) || strlen($pl) > 200000) { echo json_encode(['status' => 'error']); exit; }
                $pdo->prepare("INSERT INTO print_queue (branch_id, payload, created_by) VALUES (?, ?, ?)")->execute([$branch_id, $pl, (int)($_SESSION['user_id'] ?? 0)]);
                echo json_encode(['status' => 'success', 'id' => (int)$pdo->lastInsertId()]); exit;
            }
            if (isset($_POST['action_print_queue_claim'])) {
                // ما عُلّق دون تأكيد منذ أكثر من دقيقتين يعود للطابور، والقديم جداً (أكثر من 6 ساعات) يُهمل
                $pdo->prepare("UPDATE print_queue SET status = 'pending', claim_token = NULL WHERE branch_id = ? AND status = 'claimed' AND claimed_at < (NOW() - INTERVAL 2 MINUTE) AND tries < 5")->execute([$branch_id]);
                $pdo->prepare("UPDATE print_queue SET status = 'expired' WHERE branch_id = ? AND status = 'pending' AND created_at < (NOW() - INTERVAL 6 HOUR)")->execute([$branch_id]);
                $tok = bin2hex(random_bytes(10));
                $pdo->prepare("UPDATE print_queue SET status = 'claimed', claim_token = ?, claimed_at = NOW(), tries = tries + 1 WHERE branch_id = ? AND status = 'pending' ORDER BY id LIMIT 5")->execute([$tok, $branch_id]);
                $st = $pdo->prepare("SELECT id, payload FROM print_queue WHERE claim_token = ? ORDER BY id");
                $st->execute([$tok]);
                $jobs = array_map(fn($r) => ['id' => (int)$r['id'], 'payload' => json_decode($r['payload'], true)], $st->fetchAll(PDO::FETCH_ASSOC));
                echo json_encode(['status' => 'success', 'jobs' => $jobs]); exit;
            }
            $qid = (int)($_POST['id'] ?? 0);
            $ok = !empty($_POST['ok']);
            $pdo->prepare($ok ? "UPDATE print_queue SET status = 'printed', printed_at = NOW() WHERE id = ? AND branch_id = ?" : "UPDATE print_queue SET status = IF(tries >= 5, 'failed', 'pending'), claim_token = NULL WHERE id = ? AND branch_id = ?")->execute([$qid, $branch_id]);
            echo json_encode(['status' => 'success']); exit;
        } catch (\Throwable $e) {
            error_log('print_queue: ' . $e->getMessage());
            echo json_encode(['status' => 'error']); exit;
        }
    }

    // 🛠️ [المحرك الخامس] تعديل المخزون الفوري: يُستدعى من واجهة الكاشير عند كل إضافة/زيادة/تقليل/حذف بالسلة الحية
    // 🛡️ يُلغي مفهوم "موافقة المطبخ" لخصم المخزون - الخصم/الإرجاع يحدث فوراً بالسلة نفسها
    if (isset($_POST['action_adjust_inventory'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        $adj_product_id = intval($_POST['product_id'] ?? 0);
        $adj_vessel_id  = intval($_POST['vessel_inventory_id'] ?? 0);
        $adj_qty_delta  = intval($_POST['qty_delta'] ?? 0);

        // أُلغي الخصم عند الإضافة للسلة: المخزون يُخصم عند تحصيل الفاتورة فقط (pos_deduct_sale_stock)
        echo json_encode(['status' => 'success', 'warning' => false]);
        exit;
    }

    // 🛠️ [المحرك السادس] شطب طلب أونلاين - مقيّد على المدير التنفيذي/مدير الفرع فقط
    if (isset($_POST['action_void_online_order'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        if (!in_array($user_role, ['executive', 'branch_manager'])) {
            echo json_encode(['status' => 'error', 'message' => 'عذراً! شطب الطلبات الأونلاين يتطلب صلاحية مدير الفرع أو المدير التنفيذي فقط.']);
            exit;
        }

        $void_order_id = intval($_POST['order_id'] ?? 0);
        if ($void_order_id > 0 && isset($pdo)) {
            try {
                $stmtVoid = $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ? AND branch_id = ?");
                $stmtVoid->execute([$void_order_id, $branch_id]);

                // 🧹 تنظيف: حذف صف الحجز المرتبط (إن وُجد) الذي كان يُستخدم سابقاً لعرض الطلب بشاشة المطبخ
                try {
                    $stmtVoidRes = $pdo->prepare("DELETE FROM reservations WHERE branch_id = ? AND notes LIKE ?");
                    $stmtVoidRes->execute([$branch_id, '%"online_order_id":' . $void_order_id . '%']);
                } catch (\Exception $e) {}

                echo json_encode(['status' => 'success', 'message' => 'تم شطب الطلب الأونلاين بنجاح.']);
            } catch (\Exception $e) {
                error_log("POS Void Online Order Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء شطب الطلب.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'معرّف الطلب غير صحيح.']);
        }
        exit;
    }

    // 🛠️ [المحرك السابع] إبلاغ الزبون بنقص أصناف وإرسال الطلب له للموافقة على المتوفر منها
    if (isset($_POST['action_flag_unavailable_items'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        $flag_order_id = intval($_POST['order_id'] ?? 0);
        $unavailable_raw = $_POST['unavailable_items'] ?? '[]';
        $unavailableList = json_decode($unavailable_raw, true);

        if ($flag_order_id > 0 && is_array($unavailableList) && !empty($unavailableList) && isset($pdo)) {
            try {
                $cleanUnavailable = array_values(array_map('strval', $unavailableList));
                $stmtFlag = $pdo->prepare("UPDATE online_orders SET status = 'awaiting_customer_approval', unavailable_items_json = ? WHERE id = ? AND branch_id = ?");
                $stmtFlag->execute([json_encode($cleanUnavailable, JSON_UNESCAPED_UNICODE), $flag_order_id, $branch_id]);
                echo json_encode(['status' => 'success', 'message' => 'تم إرسال الطلب للزبون لإبلاغه بالنقص وانتظار موافقته على المتوفر من الأصناف.']);
            } catch (\Exception $e) {
                error_log("POS Flag Unavailable Items Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'خطأ أثناء إرسال البلاغ للزبون.']);
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => 'يرجى تحديد صنف واحد على الأقل غير متوفر.']);
        }
        exit;
    }
}

// 🛜 [عمليات القراءة الـ GET الآمنة (AJAX)]
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // 🛜 [محرّك 1: اقتراح الهواتف والسيارات التلقائي عبر AJAX]
    if (isset($_GET['action_suggest_customers']) && isset($_GET['query'])) {
        header('Content-Type: application/json; charset=utf-8');
        $search_query = trim($_GET['query']);
        $suggestions = [];
        if (isset($pdo) && strlen($search_query) > 0) {
            $stmt = $pdo->prepare("SELECT id, name, phone, car_plate, car_model, car_color FROM customers WHERE phone LIKE ? LIMIT 8");
            $stmt->execute(['%' . $search_query . '%']);
            $suggestions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($suggestions);
        exit;
    }

    // 🛜 [محرّك 2: اقتراح أرقام اللوحات]
    if (isset($_GET['action_suggest_car_plates']) && isset($_GET['query'])) {
        header('Content-Type: application/json; charset=utf-8');
        $q = trim($_GET['query']);
        $plates = [];
        if (isset($pdo) && strlen($q) > 0) {
            $stmt = $pdo->prepare("SELECT DISTINCT car_plate, car_model, car_color FROM customers WHERE car_plate LIKE ? LIMIT 8");
            $stmt->execute([$q . '%']);
            $plates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($plates);
        exit;
    }

    // 🛜 [محرّك 3: اقتراح موديلات السيارات]
    if (isset($_GET['action_suggest_car_models']) && isset($_GET['query'])) {
        header('Content-Type: application/json; charset=utf-8');
        $q = trim($_GET['query']);
        $models = [];
        if (isset($pdo) && strlen($q) > 0) {
            $stmt = $pdo->prepare("SELECT DISTINCT car_model FROM customers WHERE car_model LIKE ? LIMIT 8");
            $stmt->execute([$q . '%']);
            $models = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        echo json_encode($models);
        exit;
    }

    // 🛜 [محرّك 4: جلب تفاصيل الولاء المحدثة]
    if (isset($_GET['action_fetch_customer_loyalty'])) {
        header('Content-Type: application/json; charset=utf-8');
        $customer_data = null;
        
        if (isset($pdo)) {
            if (!empty($_GET['customer_id'])) {
                $stmt = $pdo->prepare("SELECT c.*, t.tier_name, COALESCE(t.max_discount_pct, 5.00) AS max_discount_pct 
                                       FROM customers c 
                                       LEFT JOIN customer_tiers t ON c.tier_id = t.id 
                                       WHERE c.id = ? LIMIT 1");
                $stmt->execute([intval($_GET['customer_id'])]);
                $customer_data = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif (!empty($_GET['phone'])) {
                $stmt = $pdo->prepare("SELECT c.*, t.tier_name, COALESCE(t.max_discount_pct, 5.00) AS max_discount_pct 
                                       FROM customers c 
                                       LEFT JOIN customer_tiers t ON c.tier_id = t.id 
                                       WHERE c.phone = ? LIMIT 1");
                $stmt->execute([trim($_GET['phone'])]);
                $customer_data = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            
            if ($customer_data) {
                $stmtNext = $pdo->prepare("SELECT * FROM customer_tiers WHERE min_purchase > ? ORDER BY min_purchase ASC LIMIT 1");
                $stmtNext->execute([$customer_data['total_purchases']]);
                $next_tier = $stmtNext->fetch(PDO::FETCH_ASSOC);
                
                $remaining_for_upgrade = 0.000;
                $next_tier_name = "";
                if ($next_tier) {
                    $remaining_for_upgrade = floatval($next_tier['min_purchase']) - floatval($customer_data['total_purchases']);
                    $next_tier_name = $next_tier['tier_name'];
                }

                echo json_encode([
                    'status' => 'found', 
                    'data' => $customer_data,
                    'next_tier_name' => $next_tier_name,
                    'remaining_for_upgrade' => $remaining_for_upgrade
                ]);
                exit;
            } else {
                echo json_encode(['status' => 'new', 'message' => 'زبون جديد غير مسجل مسبقاً']);
                exit;
            }
        }
        echo json_encode(['status' => 'error']);
        exit;
    }

    // 🛜 [محرّك 5: الطلبات الأونلاين الحية (معزولة للفرع)]
    if (isset($_GET['action_fetch_live_online_orders'])) {
        header('Content-Type: application/json; charset=utf-8');
        $list = [];
        if (isset($pdo)) {
            $pdo->exec("UPDATE online_orders SET status = 'pending' WHERE status = 'grace_period' AND grace_expires_at <= NOW()");

            // 🍽️ تذكير مداومي الفرع بطلبات الطاولة غير المقبولة بعد دقيقة (مرة واحدة)
            if (is_file(__DIR__ . '/table_order_lib.php')) { require_once __DIR__ . '/table_order_lib.php'; to_ensure($pdo); if (is_file(__DIR__ . '/staff_schedule_lib.php')) { require_once __DIR__ . '/staff_schedule_lib.php'; to_repush_due($pdo, (int)$branch_id); } }
            $stmt = $pdo->prepare("SELECT *, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_sec FROM online_orders WHERE branch_id = ? AND status IN ('pending', 'in_prep', 'ready', 'outside') ORDER BY id DESC");
            $stmt->execute([$branch_id]);
            $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($list);
        exit;
    }
}

// 📊 🏢 [جلب بيانات الشركة والفرع لتهيئة واجهة الكاشير]
$reservations_list = [];
$categories_list = [];
$products_list   = [];
$branches_list   = [];
$current_branch_name = "الفرع الرئيسي";
$current_branch_name_en = "Main Branch";
$current_branch_phone = "96896690333";
$current_branch_email = "";
$global_company_name_ar = "شاي سيّار";
$global_company_name_en = "Sayyar Tea";
$global_cr_number = "1498522-CR";
$global_vat_number = "OM102938475";
$active_offer = null;

if (isset($pdo)) {
    try {
        // 🛡️ [إصلاح] جلب بيانات الفرع الصحيح المحدد فعلياً بدل أول صف بالجدول دائماً
        $c_row = null;
        try {
            $stmtComp = $pdo->prepare("SELECT * FROM branch_settings WHERE id = ? LIMIT 1");
            $stmtComp->execute([$branch_id]);
            $c_row = $stmtComp->fetch(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {}

        // احتياط: لو ما توفر صف مطابق للفرع الحالي، نستخدم أول صف متاح بدل إظهار بيانات فارغة
        if (!$c_row) {
            try {
                $stmtCompFallback = $pdo->query("SELECT * FROM branch_settings LIMIT 1");
                if ($stmtCompFallback) { $c_row = $stmtCompFallback->fetch(PDO::FETCH_ASSOC); }
            } catch (\Exception $e) {}
        }

        if ($c_row) {
            if (!empty($c_row['company_name_ar'])) { $global_company_name_ar = $c_row['company_name_ar']; }
            if (!empty($c_row['company_name_en'])) { $global_company_name_en = $c_row['company_name_en']; }
            if (!empty($c_row['commercial_register'])) { $global_cr_number = $c_row['commercial_register']; }
            elseif (!empty($c_row['cr_number'])) { $global_cr_number = $c_row['cr_number']; }
            if (!empty($c_row['tax_number'])) { $global_vat_number = $c_row['tax_number']; }
            elseif (!empty($c_row['vat_number'])) { $global_vat_number = $c_row['vat_number']; }
            if (!empty($c_row['phone_number'])) { $current_branch_phone = $c_row['phone_number']; }
            if (!empty($c_row['email_address'])) { $current_branch_email = $c_row['email_address']; }
            elseif (!empty($c_row['email'])) { $current_branch_email = $c_row['email']; }
            if (!empty($c_row['branch_name_en'])) { $current_branch_name_en = $c_row['branch_name_en']; }
        }

        try {
            $branches_list = $pdo->query("SELECT id, branch_name, manager_phone FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch(\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي', 'manager_phone' => '96896690333']];
        }

        foreach ($branches_list as $b) {
            if ($b['id'] == $branch_id) {
                $current_branch_name = $b['branch_name'];
                if (!empty($b['manager_phone'])) {
                    $current_branch_phone = $b['manager_phone'];
                }
                break;
            }
        }

        // 🛡️ [إصلاح حرج] استعلام العروض معزول بكتلة try مستقلة تماماً - أي فشل هنا مستقبلاً (جدول ناقص، عمود غير متوقع...) لن يُسقط بعد الآن استعلامات الحجوزات والفئات والمنتجات المرتبطة به بنفس الكتلة القديمة
        $active_offer = null;
        $active_offer_included_ids = [];
        try {
            $stmtCheckOffer = $pdo->prepare("SELECT * FROM system_offers 
                                             WHERE (branch_id = ? OR branch_id = 0)
                                               AND status = 'active'
                                               AND offer_scope IN ('pos_only', 'both')
                                               AND (start_datetime IS NULL OR start_datetime <= ?) 
                                               AND (end_datetime IS NULL OR end_datetime >= ?) 
                                             ORDER BY id DESC LIMIT 1");
            $stmtCheckOffer->execute([$branch_id, $now_datetime, $now_datetime]);
            $active_offer = $stmtCheckOffer->fetch(PDO::FETCH_ASSOC);

            if ($active_offer && !empty($active_offer['included_products_json'])) {
                $decoded_included = json_decode($active_offer['included_products_json'], true);
                if (is_array($decoded_included)) { $active_offer_included_ids = array_map('intval', $decoded_included); }
            }
        } catch (\Exception $e) {
            error_log("POS Active Offer Fetch Error: " . $e->getMessage());
        }

        $stmtFetchRes = $pdo->prepare("SELECT * FROM reservations WHERE branch_id = ? AND reservation_date = ? ORDER BY reservation_time ASC");
        $stmtFetchRes->execute([$branch_id, $today_date]);
        $reservations_list = $stmtFetchRes->fetchAll(PDO::FETCH_ASSOC);
        // 🌐 الطلبات الأونلاين (سيارة/استلام/طاولة لم تُقبل بعد) تُدار من «الطلبات أونلاين» فقط ولا تظهر في قائمة الحجز.
        // طلب الطاولة يظهر هنا بعد قبوله فقط (يُحفظ له cart_meta_data عند القبول)
        $reservations_list = array_values(array_filter($reservations_list, function ($r) {
            return !(empty($r['cart_meta_data']) && strpos((string)$r['notes'], 'online_order_id') !== false);
        }));

        $categories_list = $pdo->query("SELECT * FROM product_categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        // 🙈 الفئات المخفية من الكاشير: تُستبعد أزرارها ومنتجاتها
        $hidden_cats = [];
        $all_categories = $categories_list;
        foreach ($categories_list as $k => $c) { if (intval($c['hide_cashier'] ?? 0) === 1) { $hidden_cats[$c['category_name']] = true; unset($categories_list[$k]); } }
        $categories_list = array_values($categories_list);

        // 🎯 موقع إعداد كل منتج (مطبخ/نادل) لكل المنتجات حتى المخفية عن الكاشير — لتوجيه بونات طلبات الطاولة والأونلاين
        $prep_station_map = [];
        $prep_station_names = [];
        try { foreach ($pdo->query("SELECT id, name_ar, prep_station FROM system_products") as $pr) { $stv = ($pr['prep_station'] === 'waiter' ? 'waiter' : 'kitchen'); $prep_station_map[(int)$pr['id']] = $stv; $prep_station_names[trim((string)$pr['name_ar'])] = $stv; } } catch (\Exception $e) { error_log('prep map: ' . $e->getMessage()); }
        require_once __DIR__ . '/avail_lib.php'; av_ensure($pdo); // 🕒 وقت توفر المنتج
        $stmtProd = $pdo->prepare("SELECT * FROM system_products WHERE (branch_id = ? OR branch_id = 0) AND show_cashier = 1 ORDER BY name_ar ASC");
        $stmtProd->execute([$branch_id]);
        $products_list = $stmtProd->fetchAll(PDO::FETCH_ASSOC);
        if ($hidden_cats) $products_list = array_values(array_filter($products_list, function ($p) use ($hidden_cats) { return !isset($hidden_cats[$p['category_name'] ?? '']); }));

        // 📊 عدد مرات بيع كل منتج في الفرع خلال آخر 90 يوماً (لترتيب «الأكثر مبيعاً»)
        $sold_counts = [];
        try {
            $stSold = $pdo->prepare("SELECT order_details FROM orders_payments WHERE branch_id = ? AND created_at >= (NOW() - INTERVAL 90 DAY) ORDER BY id DESC LIMIT 20000");
            $stSold->execute([$branch_id]);
            while (($od = $stSold->fetchColumn()) !== false) {
                $items = json_decode((string)$od, true);
                if (!is_array($items)) continue;
                foreach ($items as $it) {
                    $pid = intval($it['product_id'] ?? 0);
                    if ($pid > 0) $sold_counts[$pid] = ($sold_counts[$pid] ?? 0) + max(1, intval($it['quantity'] ?? $it['qty'] ?? 1));
                }
            }
        } catch (\Throwable $e) { error_log('POS sold counts: ' . $e->getMessage()); }
    } catch (\Exception $e) {
        error_log("POS Init Fetch Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo htmlspecialchars($global_company_name_ar); ?> - شاشة نقاط البيع والكاشير (<?php echo htmlspecialchars($current_branch_name); ?>)</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- 📦 مكتبة توليد الـ QR Code المباشرة -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="sayyar_print.js?v=8"></script>

    <style>
        :root {
            --pos-bg-outer: #0E121A; --pos-bg-main: #EFEBE3; --pos-bg-card: #FFFFFF;
            --pos-red: #B82929; --pos-green: #0F754C; --pos-orange: #D97706; --pos-blue: #1D4ED8; --pos-text: #222222; --pos-border: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--pos-bg-outer); min-height: 100vh; overflow-x: hidden; transition: all 0.4s ease; position: relative; }
        
        .pos-content-container img.omr-official-svg-icon {
            height: 1.35em !important; width: auto !important; vertical-align: middle !important; margin-left: 4px !important; display: inline-block !important; background: transparent !important; background-color: transparent !important; border: none !important; border-radius: 0 !important; padding: 0 !important; box-shadow: none !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }
        
        .navbar-top { background-color: white; height: 60px; display: flex; align-items: center; justify-content: space-between; padding: 0 20px; box-shadow: 0 2px 5px rgba(0,0,0,0.05); position: fixed; top: 0; right: 0; left: 0; z-index: 100; }
        .cup-toggle-btn { background: none; border: none; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 12px; }
        .pos-cup-toggle-circle { width: 44px !important; height: 44px !important; display: inline-flex !important; justify-content: center !important; align-items: center !important; border-radius: 50% !important; background: rgba(184, 41, 41, 0.08) !important; border: 1px solid rgba(184, 41, 41, 0.15) !important; padding: 0 !important; }
        .pos-cup-toggle-circle img { width: 24px !important; height: 24px !important; object-fit: contain; }
        .brand-title-text { color: var(--pos-red); font-size: 22px; font-weight: 700; }

        .pos-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; margin-top: 60px; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        .pos-content-container { background-color: var(--pos-bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        @media (min-width: 992px) { body.sidebar-show .pos-content-container { right: 240px; width: calc(100% - 240px); } }

        .sayyar-live-datetime-banner { background: #1E293B; color: #FFFFFF; padding: 10px 18px; border-radius: 10px; font-size: 12px; font-weight: bold; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 15px; margin-bottom: 20px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); }

        .btn-reservation-trigger { background-color: var(--pos-orange); color: white; border: none; padding: 8px 16px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 10px rgba(217, 119, 6, 0.2); }
        
        .btn-online-orders-trigger { background-color: var(--pos-blue); color: white; border: none; padding: 8px 16px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 10px rgba(29, 78, 216, 0.2); transition: all 0.3s; }
        .btn-online-orders-trigger.pulsing-alert { animation: sayyarPulseBlink 1.2s infinite alternate; background-color: var(--pos-red) !important; box-shadow: 0 0 15px rgba(184, 41, 41, 0.6) !important; }

        .btn-reprint-head { background-color: #F1F5F9; color: #334155; border: 1px solid #CBD5E1; padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        .btn-quick-exp-head { background-color: #FEF3C7; color: #92400E; border: 1px solid #FDE68A; padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        .btn-accounts-head { background-color: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; font-family: inherit; }
        .btn-accounts-head:hover { background-color: #D1FAE5; }
        /* أزرار الشريط العلوي بنفس الارتفاع والتنسيق */
        .navbar-top > div > .btn-drawer-manual-head, .navbar-top > div > .btn-accounts-head, .navbar-top > div > .btn-quick-exp-head,
        .navbar-top > div > .btn-online-orders-trigger, .navbar-top > div > .btn-reservation-trigger {
            height: 38px; box-sizing: border-box; padding: 0 10px; border-radius: 8px; font-size: 12px; font-weight: 700; gap: 4px;
            line-height: 1; white-space: nowrap; justify-content: center; align-items: center; font-family: inherit;
        }
        .navbar-top > div > .btn-online-orders-trigger, .navbar-top > div > .btn-reservation-trigger { border: 1px solid transparent; }
        .btn-drawer-manual-head { background-color: #EFF6FF; color: var(--pos-blue); border: 1px solid #BFDBFE; padding: 8px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

        @keyframes sayyarPulseBlink {
            0% { transform: scale(1); }
            100% { transform: scale(1.05); opacity: 0.85; }
        }

        .pos-grid-layout { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1.1fr); gap: 20px; }
        .pos-grid-layout > * { min-width: 0; }
        @media (max-width: 1024px) { .pos-grid-layout { grid-template-columns: minmax(0, 1fr); } }

        /* 📱 [الجوال والتابلت - طولي وعرضي] كل الأزرار تظهر كاملة بدون قص ولا تمرير جانبي */
        @media (max-width: 1100px) {
            .navbar-top { height: auto; min-height: 60px; flex-wrap: wrap; padding: 8px 12px; gap: 8px; }
            .navbar-top > div { width: 100%; display: grid !important; grid-template-columns: repeat(auto-fit, minmax(105px, 1fr)); gap: 5px !important; }
            .navbar-top > div > button, .navbar-top > div > a { justify-content: center; text-align: center; white-space: normal !important; padding: 3px 5px !important; line-height: 1.25 !important; height: 40px !important; font-size: 11.5px !important; gap: 3px !important; }
            .brand-title-text { font-size: 19px; }
            .pos-content-container { padding: 14px 12px; }
            .vo-bar > button { flex: 1 1 auto; justify-content: center; }
            .vo-bar .vo-status { flex-basis: 100%; }
            .category-tab-btn { padding: 9px 14px; }
        }
        
        .sayyar-top-loyalty-dashboard-card { background: white; padding: 15px 20px; border-radius: 14px; border: 1px solid var(--pos-border); margin-bottom: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.02); }
        .loyalty-dashboard-inputs-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 15px; align-items: end; }
        .loyalty-dashboard-inputs-row label { font-size: 11px; font-weight: bold; color: #444; display: flex; align-items: center; gap: 4px; margin-bottom: 4px; }
        .loyalty-dashboard-inputs-row input { width: 100%; padding: 10px 12px; border: 1px solid #D1D1D1; border-radius: 8px; font-size: 13px; font-weight: bold; outline: none; background: #FFF; color: var(--pos-text); }
        .loyalty-dashboard-inputs-row input:focus { border-color: var(--pos-red); }
        .live-badge-status-box { background: #F8F9FA; border: 1px solid var(--pos-border); border-radius: 8px; padding: 9px 12px; font-size: 12px; font-weight: bold; min-height: 41px; display: flex; align-items: center; gap: 5px; }

        .sayyar-suggest-input-wrapper { position: relative; width: 100%; }
        .sayyar-dropdown-results-box { position: absolute; top: 100%; right: 0; left: 0; background: #FFFFFF; border: 1px solid #CBD5E1; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.15); z-index: 999999; max-height: 220px; overflow-y: auto; display: none; padding: 4px 0; list-style: none; }
        .sayyar-dropdown-results-box li { padding: 9px 12px; cursor: pointer; font-size: 12px; font-weight: bold; text-align: right; color: #334155; border-bottom: 1px solid #F1F5F9; display: flex; justify-content: space-between; align-items: center; }
        .sayyar-dropdown-results-box li:hover { background: #F8FAFC; color: var(--pos-red); }

        .pos-top-delivery-section { background: var(--pos-bg-card); padding: 15px 20px; border-radius: 12px; border: 1px solid var(--pos-border); margin-bottom: 15px; display: flex; align-items: center; gap: 20px; flex-wrap: wrap; }
        .pos-top-delivery-section .flex-toggle-container { margin-bottom: 0; width: auto; min-width: 250px; }

        .categories-tabs-container { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px; padding-bottom: 4px; width: 100%; }
        .category-tab-btn { background: var(--pos-bg-card); border: 1px solid var(--pos-border); padding: 10px 20px; border-radius: 8px; font-weight: bold; cursor: pointer; font-size: 13px; white-space: nowrap; color: var(--pos-text); }
        .category-tab-btn.active { background-color: var(--pos-red); color: white; border-color: var(--pos-red); }

        .products-card-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); gap: 12px; }
        .product-item-button { background: var(--pos-bg-card); border: 1px solid var(--pos-border); border-radius: 14px; padding: 10px; text-align: center; cursor: pointer; display: flex; flex-direction: column; align-items: center; gap: 6px; position: relative; overflow: hidden; }
        .product-item-button img { width: 100%; height: 75px; object-fit: cover; border-radius: 8px; border: 1px solid var(--pos-border); }
        .cashier-code-label { position: absolute; top: 4px; right: 4px; background: rgba(0,0,0,0.75); color: #fff; padding: 1px 6px; border-radius: 10px; font-size: 9px; font-weight: bold; }
        
        .offer-discount-badge { position: absolute; top: 4px; left: 4px; background: var(--pos-red); color: #fff; padding: 2px 6px; border-radius: 6px; font-size: 9px; font-weight: bold; z-index: 10; }
        .reward-points-indicator { font-size: 10px; font-weight: bold; color: var(--pos-orange); background: rgba(217, 119, 6, 0.08); padding: 2px 6px; border-radius: 6px; margin-top: 2px; display: inline-block; }

        .invoice-sidebar-card { background: white; padding: 22px; border-radius: 16px; border:1px solid var(--pos-border); display: flex; flex-direction: column; justify-content: space-between; gap: 15px; height: 100%; min-height: 540px; }
        .form-section-title { font-size: 13px; font-weight: 700; color: var(--pos-red); margin-bottom: 10px; border-bottom: 1px dashed var(--pos-border); padding-bottom: 5px; margin-top: 10px; }
        
        .flex-toggle-container { display: flex; gap: 8px; width: 100%; margin-bottom: 12px; }
        .toggle-btn-label { flex: 1; text-align: center; background: #F3F4F6; border: 1px solid var(--pos-border); padding: 10px; border-radius: 8px; font-size: 12px; font-weight: bold; cursor: pointer; }
        .toggle-btn-label input { display: none; }
        .toggle-btn-label:has(input:checked) { background-color: var(--pos-text); color: white; border-color: var(--pos-text); }
        .toggle-btn-label.pay-type:has(input:checked) { background-color: var(--pos-green); color: white; border-color: var(--pos-green); }
        #posPayMethodBox.pm-need { animation: pmNeed .9s ease 2; border-radius: 12px; box-shadow: 0 0 0 3px #EF4444; }
        @keyframes pmNeed { 0%,100% { transform: translateX(0); } 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }

        .cart-items-master-list { border: 1px solid var(--pos-border); border-radius: 10px; padding: 12px; min-height: 200px; max-height: 260px; overflow-y: auto; background: #FFF; margin-bottom: 15px; display: block !important; visibility: visible !important; width: 100%; }
        .cart-row-item { display: grid !important; grid-template-columns: 2fr 1.1fr 1fr auto !important; gap: 6px; align-items: center; border-bottom: 1px solid #F5F5F5; padding: 8px 4px; font-size: 11px; }
        .cart-qty-controls { display: flex; align-items: center; gap: 5px; background: #F3F4F6; border-radius: 6px; padding: 2px 4px; justify-content: space-between; }
        .cart-ctrl-btn { background: none; border: none; font-weight: bold; font-size: 14px; cursor: pointer; padding: 0 4px; color: var(--pos-red); }
        
        .modal-custom-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(14, 18, 26, 0.6); z-index: 1000000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .modal-custom-card { background: white; width: 100%; max-width: 1120px; border-radius: 20px; box-shadow: 0 12px 40px rgba(0,0,0,0.25); padding: 22px; text-align: right; border-top: 6px solid var(--pos-red); max-height: 90vh; overflow-y: auto; }
        .modal-custom-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; border-bottom: 2px solid #F1ECE4; padding-bottom: 8px; }
        .modal-custom-close { background: none; border: none; font-size: 24px; color: var(--pos-text); cursor: pointer; font-weight: bold; }

        .unified-modal-card { width: 95%; max-width: 440px; background: #FAF9F5; border-radius: 20px; position: relative; padding: 25px 20px; }
        .unified-modal-close { position: absolute; top: 15px; right: 20px; background: none; border: none; font-size: 26px; cursor: pointer; color: #666; font-weight: 300; }
        /* 📱 النوافذ المنبثقة الطويلة: تبقى داخل الشاشة، يتحرك محتواها هي فقط، وزر الإغلاق ظاهر دائماً */
        .modal-custom-overlay { overscroll-behavior: contain; padding: 10px; }
        .unified-modal-card { max-height: calc(100vh - 20px); max-height: calc(100dvh - 20px); overflow-y: auto; overscroll-behavior: contain; -webkit-overflow-scrolling: touch; }
        .unified-modal-card > .unified-modal-close { position: sticky; top: -10px; float: right; z-index: 5; width: 40px; height: 40px; margin: -12px -6px 0 0; display: flex; align-items: center; justify-content: center; border-radius: 50%; background: #FFFFFF; box-shadow: 0 2px 10px rgba(0,0,0,0.18); color: #B82929; font-size: 28px; font-weight: 400; line-height: 1; }
        html:has(.modal-custom-overlay[style*="flex"]), body:has(.modal-custom-overlay[style*="flex"]) { overflow: hidden !important; overscroll-behavior: none; }
        .unified-modal-title { font-size: 24px; font-weight: 700; text-align: center; margin-bottom: 25px; color: var(--pos-text); }
        
        .section-label { font-size: 14px; font-weight: 700; color: #555; margin-bottom: 12px; text-align: right; }
        .options-grid { display: grid; gap: 10px; margin-bottom: 25px; }
        .options-grid.vessels { grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); }
        
        .options-grid.addons { grid-template-columns: 1fr; }
        .addon-row-item { display: flex; justify-content: space-between; align-items: center; background: #EFEBE3; border: 1px solid #D1D1D1; border-radius: 12px; padding: 10px 14px; transition: all 0.2s ease; }
        .addon-row-item.selected { border-color: var(--pos-green); background: rgba(15, 117, 76, 0.04); }
        .addon-qty-controls { display: flex; align-items: center; gap: 12px; background: #FFF; border-radius: 20px; padding: 3px 12px; border: 1px solid #CBD5E0; }

        .opt-btn { background: #EFEBE3; border: 1px solid #D1D1D1; border-radius: 12px; padding: 12px 5px; text-align: center; cursor: pointer; display: flex; flex-direction: column; align-items: center; justify-content: center; transition: all 0.2s ease; }
        .opt-btn.selected { background: var(--pos-red); color: white; border-color: var(--pos-red); }
        .opt-btn .opt-name, .addon-row-item .opt-name { font-size: 15px; font-weight: bold; color: var(--pos-text); }
        .opt-btn .opt-price, .addon-row-item .opt-price { font-size: 12px; color: #555; font-weight: 500; }
        
        .qty-row { display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px; padding: 0 10px; }
        .qty-controls-large { display: flex; align-items: center; gap: 20px; background: #EFEBE3; border-radius: 25px; padding: 5px 20px; border: 1px solid #D1D1D1; }
        .qty-btn-large { background: none; border: none; font-size: 22px; cursor: pointer; color: var(--pos-text); font-weight: 500; }
        .qty-val-large { font-size: 18px; font-weight: bold; min-width: 20px; text-align: center; }
        
        .btn-add-order { background: var(--pos-red); color: white; width: 100%; border: none; padding: 16px; border-radius: 14px; font-size: 16px; font-weight: bold; cursor: pointer; display: flex; justify-content: space-between; align-items: center; }
        .btn-cancel-modal { background: none; border: none; width: 100%; padding: 12px; margin-top: 10px; font-size: 15px; font-weight: bold; color: #666; cursor: pointer; }

        .sayyar-alert-card { width: 90%; max-width: 400px; background: #FFFFFF; border-radius: 24px; padding: 30px 22px; text-align: center; box-shadow: 0 15px 45px rgba(0,0,0,0.2); border-top: 6px solid var(--pos-green); }
        .sayyar-alert-icon { font-size: 54px; color: var(--pos-green); margin-bottom: 15px; }
        .sayyar-alert-msg { font-size: 15px; font-weight: 700; color: var(--pos-text); line-height: 1.6; margin-bottom: 25px; }
        .btn-sayyar-alert-close { background: var(--pos-green); color: white; border: none; width: 100%; padding: 12px; border-radius: 12px; font-size: 15px; font-weight: bold; cursor: pointer; transition: opacity 0.2s; }
        .btn-sayyar-alert-close:hover { opacity: 0.9; }

        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; }
        table th, table td { padding: 10px; border: 1px solid var(--pos-border); text-align: right; }
        table th { background: #FAF8F4; color: var(--pos-red); font-weight: bold; }
        
        .btn-recall-order { background: var(--pos-green); color: white; border: none; padding: 4px 8px; border-radius: 6px; cursor: pointer; font-weight: bold; margin-left: 2px; font-size: 11px; }
        .btn-print-receipt { background: var(--pos-orange); color: white; border: none; padding: 4px 8px; border-radius: 6px; cursor: pointer; font-weight: bold; margin-left: 2px; font-size: 11px; }
        .btn-ready-order { background: var(--pos-blue); color: white; border: none; padding: 4px 8px; border-radius: 6px; cursor: pointer; font-weight: bold; margin-left: 2px; font-size: 11px; }
        .btn-reprint-online { background: #475569; color: white; border: none; padding: 4px 8px; border-radius: 6px; cursor: pointer; font-weight: bold; margin-left: 2px; font-size: 11px; }
        .btn-cancel-reservation { background: var(--pos-red); color: white; border: none; padding: 4px 8px; border-radius: 6px; cursor: pointer; font-weight: bold; font-size: 11px; }

        .online-status-badge { padding: 3px 8px; border-radius: 6px; font-weight: bold; font-size: 11px; display: inline-block; }
        .online-status-pending { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
        .online-status-in_prep { background: #E0E7FF; color: #3730A3; border: 1px solid #A5B4FC; }
        .online-status-ready { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
        .online-status-outside { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; animation: sayyarPulseBlink 1s infinite alternate; }
        .online-status-awaiting_customer_approval { background: #FFF7ED; color: #9A3412; border: 1px solid #FDBA74; animation: sayyarPulseBlink 1.5s infinite alternate; }

        .exec-branch-switcher-select { padding: 6px 12px; border-radius: 8px; border: 1px solid var(--pos-red); font-size: 12px; font-weight: bold; color: var(--pos-red); background: #FFF; outline: none; cursor: pointer; }
    </style>
</head>
<body>
<script>window.OMR_SYM_HTML = <?php echo json_encode(omr_sym(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>

<!-- 🔒 تمرير توكن الحماية للواجهة الأمامية لاستخدامه في طلبات الـ AJAX -->
<input type="hidden" id="globalCsrfToken" value="<?php echo htmlspecialchars($csrf_token); ?>">

<!-- 👑 [حاويات آيفريم مخفية مدمجة للطباعة الصامتة] -->
<iframe id="sayyarCashierSilentPrinterIframe" style="position:fixed; left:-9999px; top:-9999px; width:302px; height:500px; border:none; visibility:hidden;"></iframe>
<iframe id="sayyarKitchenSilentPrinterIframe" style="position:fixed; left:-9999px; top:-9999px; width:302px; height:500px; border:none; visibility:hidden;"></iframe>

<!-- 💵 [مودال قيد مصروف سريع من الدرج] -->
<div class="modal-custom-overlay" id="reprintInvoicesModal">
    <div class="unified-modal-card" style="background:#FFF; max-height:calc(100dvh - 24px); overflow-y:auto;">
        <button class="unified-modal-close" onclick="closeCustomModalView('reprintInvoicesModal')">&times;</button>
        <h3 dir="rtl" style="text-align:right; color:#334155; font-size:16px; font-weight:bold; margin-bottom:12px; padding-right:64px; border-bottom:1px dashed #DDD; padding-bottom:8px;">
            <i class="bi bi-printer-fill"></i> إعادة طباعة فاتورة مدفوعة
        </h3>
        <div style="display:flex; gap:6px; margin-bottom:10px;">
            <input type="search" id="reprintSearchInput" inputmode="numeric" placeholder="رقم الفاتورة أو هاتف الزبون" style="flex:1; padding:9px; border:1px solid var(--pos-border); border-radius:8px; font-family:inherit;" onkeydown="if(event.key==='Enter'){event.preventDefault();loadReprintInvoices();}">
            <button type="button" onclick="loadReprintInvoices()" style="background:#334155; color:#FFF; border:none; border-radius:8px; padding:0 14px; font-weight:700; cursor:pointer;"><i class="bi bi-search"></i></button>
        </div>
        <div id="reprintWindowZone" dir="rtl" style="text-align:right; font-size:12px; margin-bottom:8px; padding:8px; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px;"></div>
        <div style="font-size:11px; color:#666; margin-bottom:8px;">آخر فواتير هذا الفرع، أو ابحث برقم الفاتورة أو الهاتف. تُطبع نسخة مكتوب عليها «إعادة طباعة» على طابعة الكاشير فقط.</div>
        <div id="reprintListZone" dir="rtl" style="font-size:12px; text-align:right;">جاري التحميل...</div>
    </div>
</div>

<div class="modal-custom-overlay" id="quickExpenseModal">
    <div class="unified-modal-card" style="background:#FFF;">
        <button class="unified-modal-close" onclick="closeCustomModalView('quickExpenseModal')">&times;</button>
        <h3 style="color:var(--pos-orange); font-size:16px; font-weight:bold; margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;">
            <i class="bi bi-cash-coin"></i> قيد مصروف سريع من درج الكاشير
        </h3>
        <form id="quickExpenseForm" onsubmit="submitQuickDrawerExpenseAjax(event)">
            <div style="margin-bottom:12px; text-align:right;">
                <label style="font-size:11px; font-weight:bold; color:#444; display:block; margin-bottom:4px;">بيان / سبب المصروف النثري:</label>
                <input type="text" id="quickExpenseTitle" placeholder="مثال: شراء أكياس نظافة، دفعة سائق توصيل..." style="width:100%; padding:10px; border:1px solid var(--pos-border); border-radius:8px; font-size:13px;" required>
            </div>
            <div style="margin-bottom:15px; text-align:right;">
                <label style="font-size:11px; font-weight:bold; color:#444; display:block; margin-bottom:4px;">المبلغ المصروف (<?php echo get_omr_symbol(); ?>):</label>
                <input type="number" step="0.001" id="quickExpenseAmount" placeholder="0.000" style="width:100%; padding:10px; border:1px solid var(--pos-border); border-radius:8px; font-size:16px; font-weight:bold; color:var(--pos-red);" required>
            </div>
            <div style="display:flex; gap:10px;">
                <button type="submit" class="btn-quick-exp-head" style="flex:1; justify-content:center; padding:12px; background:var(--pos-orange); color:white;">قيد الخصم وفتح الدرج 🔓</button>
                <button type="button" style="background:#E2E8F0; color:#475569; border:none; padding:12px; border-radius:8px; font-weight:bold; cursor:pointer;" onclick="closeCustomModalView('quickExpenseModal')">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- 👑 الناڤبار الموحد والرئيسي -->
<div class="navbar-top">
    <button class="cup-toggle-btn" id="posCupBtn">
        <div class="pos-cup-toggle-circle">
            <?php if (file_exists('logo_cup.png')): ?>
                <img src="logo_cup.png" alt="شعار شاي سيار">
            <?php else: ?>
                <i class="bi bi-cup-hot-fill" style="color:var(--pos-red); font-size:20px;"></i>
            <?php endif; ?>
        </div>
        <span class="brand-title-text"><?php echo htmlspecialchars($global_company_name_ar); ?></span>
    </button>
    
    <div style="display:flex; align-items:center; gap:8px;">
        <button type="button" class="btn-drawer-manual-head" onclick="triggerHardwareCashDrawerKick()">
            <i class="bi bi-unlock-fill"></i> فتح الدرج 🔓
        </button>

        <?php if (in_array($user_role, ['executive', 'branch_manager'], true)): ?>
        <a href="accounts.php" class="btn-accounts-head" title="الدفاتر المالية والحسابات الفرعية">
            <i class="bi bi-journal-bookmark-fill"></i> الدفاتر المالية 📒
        </a>
        <?php endif; ?>

        <button type="button" class="btn-reservation-trigger" onclick="openCustomModalView('posReservationQueryModal')">
            <i class="bi bi-calendar-check-fill"></i> قائمة الحجز (<span id="lblLiveReservationsCounterOM"><?php echo count($reservations_list); ?></span>)
        </button>

        <button type="button" class="btn-quick-exp-head" onclick="openCustomModalView('quickExpenseModal')">
            <i class="bi bi-dash-circle"></i> مصروف من الدرج 💵
        </button>

        <button type="button" class="btn-online-orders-trigger btn-table-orders-trigger" id="btnTableOrdersMasterTrigger" onclick="posOpenOrdersTab('table')">
            🍽️ الطاولات (<span id="lblLiveTableOrdersCounter">0</span>)
        </button>
        <button type="button" class="btn-online-orders-trigger" id="btnOnlineOrdersMasterTrigger" onclick="posOpenOrdersTab('online')">
            <i class="bi bi-globe2"></i> الطلبات أونلاين (<span id="lblLiveOnlineOrdersCounter">0</span>)
        </button>

        <?php if (in_array($user_role, ['executive', 'branch_manager'], true) || cafe_action_allowed('invoice_reprint')): ?>
        <button type="button" class="btn-reprint-head" onclick="openReprintInvoicesModal()">
            <i class="bi bi-printer-fill"></i> إعادة طباعة فاتورة 🧾
        </button>
        <?php endif; ?>
    </div>
</div>

<div class="modal-custom-overlay" id="sayyarCustomAlertModal">
    <div class="sayyar-alert-card">
        <div class="sayyar-alert-icon" id="sayyarAlertIconZone"><i class="bi bi-check-circle-fill"></i></div>
        <div class="sayyar-alert-msg" id="sayyarAlertMessageTextZone">جاري معالجة العملية...</div>
        <button type="button" class="btn-sayyar-alert-close" id="sayyarAlertConfirmBtn" onclick="closeSayyarAlertAndReloadIfSuccess()">حسناً</button>
    </div>
</div>

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="pos-content-container">
        <!-- 👑 شريط تفاصيل الوردية والفرع والعروض النشطة -->
        <div class="sayyar-live-datetime-banner">
            <div style="display:flex; align-items:center; gap:10px;">
                <i class="bi bi-person-workspace" style="color:var(--pos-orange);"></i> الموظف: <span style="color:#4ADE80;"><?php echo htmlspecialchars($user_name); ?></span> 
                
                <?php if ($user_role === 'executive'): ?>
                    <span style="margin-right:10px; color:#94A3B8;">| معاينة الفرع:</span>
                    <select class="exec-branch-switcher-select" onchange="window.location.href='pos.php?switch_branch_id=' + this.value">
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo $b['id']; ?>" <?php echo ($b['id'] == $branch_id) ? 'selected' : ''; ?>>
                                📍 <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع #' . $b['id']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <span>(📍 <?php echo htmlspecialchars($current_branch_name); ?>)</span>
                <?php endif; ?>
            </div>

            <div style="display:flex; gap:15px; align-items:center;">
                <div><i class="bi bi-calendar3"></i> <?php echo $today_date; ?></div>
                <div><i class="bi bi-clock-history"></i> <span id="sayyarLiveClock">--:--:--</span></div>
            </div>

            <?php if (!empty($active_offer)): ?>
                <div style="background: var(--pos-red); color: white; padding: 2px 10px; border-radius: 6px; font-size: 11px;">
                    <i class="bi bi-lightning-fill"></i> العرض النشط بـ (<?php echo htmlspecialchars($current_branch_name); ?>): <?php echo htmlspecialchars($active_offer['offer_title']); ?> (خصم <?php echo number_format($active_offer['discount_percentage'], 2); ?>%)
                </div>
            <?php else: ?>
                <div style="background: #334155; color: #CBD5E1; padding: 2px 10px; border-radius: 6px; font-size: 11px;">
                    لا يوجد عرض نشط بـ (<?php echo htmlspecialchars($current_branch_name); ?>) حالياً
                </div>
            <?php endif; ?>
        </div>

        <div id="recallActiveAlertBanner" style="display:none; background:var(--pos-orange); color:white; padding:10px; border-radius:10px; margin-bottom:15px; font-weight:bold; font-size:13px; text-align:center;">
            <i class="bi bi-exclamation-triangle-fill"></i> تنبيه: واجهة الكاشير تقوم بتعديل الطلب المستدعى حالياً. إعادة الحفظ ستعدل نفس القيد!
        </div>

        <!-- 👑 [الشريط العلوي الممتد المحكم للولاء] -->
        <div class="sayyar-top-loyalty-dashboard-card">
            <div class="loyalty-dashboard-inputs-row">
                <div style="flex: 1.1;">
                    <label><i class="bi bi-telephone-fill" style="color:var(--pos-red);"></i> رقم هاتف الزبون للربط</label>
                    <div class="sayyar-suggest-input-wrapper">
                        <input type="text" id="posCustomerPhone" value="<?php echo htmlspecialchars($cashier_general_phone); ?>" placeholder="أدخل رقم الهاتف للتحقق..." onfocus="sayyarSelectPhone(this)" onmouseup="return false" onkeyup="checkCustomerLoyaltyWalletLive(this.value)" oninput="checkCustomerLoyaltyWalletLive(this.value)" autocomplete="off">
                        <ul class="sayyar-dropdown-results-box" id="sayyarPhoneDropdownContainer"></ul>
                    </div>
                </div>
                <div style="flex: 1.2;">
                    <label><i class="bi bi-person-badge-fill" style="color:var(--pos-green);"></i> اسم الزبون الكريم</label>
                    <input type="text" id="posCustomerName" value="زائر شاي سيّار">
                </div>
                <div>
                    <label><i class="bi bi-star-fill" style="color:var(--pos-orange);"></i> رصيد المحفظة الحالي</label>
                    <div class="live-badge-status-box" id="lblCustomerWalletBalance" style="color:var(--pos-green); font-size:13px;">0.000<?php echo omr_sym(); ?></div>
                </div>
                <div>
                    <label><i class="bi bi-shield-check" style="color:var(--pos-blue);"></i> فئة ومستوى الزبون</label>
                    <div class="live-badge-status-box" id="lblCustomerTierName" style="color:var(--pos-red);">عادي (زائر)</div>
                </div>
                <div style="flex: 1.3;" id="wrapperUpgradeRemainingLiveZone">
                    <label><i class="bi bi-graph-up-arrow" style="color:var(--pos-orange);"></i> نقاط مستوى الترقية</label>
                    <div class="live-badge-status-box" id="lblCustomerUpgradeProgress" style="color:var(--pos-orange); font-size:11px;">متاح التجميع للفاتورة</div>
                </div>

                <div style="flex: 1.2; display: none;" id="wrapperWalletDeductionInpZone">
                    <label style="color:var(--pos-green); font-weight:bold;">
                        <i class="bi bi-cash-coin"></i> خصم من المحفظة (<?php echo get_omr_symbol(); ?>)
                    </label>
                    <input type="number" step="0.001" id="inpWalletDeductionAmount" placeholder="0.000" 
                           onfocus="autoCalculateWalletDeductionOnFocus(this)" 
                           onclick="autoCalculateWalletDeductionOnFocus(this)" 
                           oninput="validateWalletDeductionLimitsLive()" 
                           onkeyup="validateWalletDeductionLimitsLive()" 
                           onchange="validateWalletDeductionLimitsLive()" 
                           onblur="formatWalletDeductionPrecisionOnBlur()" 
                           style="border-color:var(--pos-green); color:var(--pos-green); background:#F0FDF4;">
                </div>
            </div>
            <div id="lblCustomerMaxDiscountHint" style="display:none; font-size:11px; font-weight:bold; color:var(--pos-red); margin-top:10px; text-align:right;">سقف خصم فئة زبونك المسموح للفاتورة: 0%</div>
            <input type="hidden" id="posHiddenVerifiedCustomerId" value="0">
        </div>

        <div class="pos-top-delivery-section">
            <div style="display: flex; align-items: center; gap: 8px; font-weight: bold; color: var(--pos-red);">
                <i class="bi bi-geo-alt-fill"></i> مكان وطريقة الاستلام الحالية للطلب:
            </div>
            <div class="flex-toggle-container">
                <label class="toggle-btn-label">
                    <input type="radio" name="order_type" id="orderTypeTable" value="table" checked onchange="toggleOrderTypeFields(this.value)"> 🪑 الصالة
                </label>
                <label class="toggle-btn-label">
                    <input type="radio" name="order_type" id="orderTypeCar" value="car" onchange="toggleOrderTypeFields(this.value)"> 🚗 بالسيارة
                </label>
            </div>
            
            <div id="tableNumberFieldWrapper" style="display: flex; align-items: center; gap: 8px;">
                <label style="font-weight: bold; font-size: 13px;">رقم الطاولة:</label>
                <input type="number" id="posTableNumber" placeholder="الطاولة" style="padding: 6px 12px; border: 1px solid #D1D1D1; border-radius: 8px; width: 120px;">
            </div>

            <div id="carDetailsFieldsWrapper" style="display: none; align-items: center; gap: 8px; background: #FAF9F5; padding: 6px 12px; border-radius: 8px; border:1px solid var(--pos-border);">
                <div class="sayyar-suggest-input-wrapper" style="width:110px;">
                    <input type="text" id="carPlateNumber" placeholder="رقم اللوحة" style="padding: 6px; border: 1px solid #D1D1D1; border-radius: 6px; width: 100%;" onkeyup="checkCarPlateSuggestionsLive(this.value)" autocomplete="off">
                    <ul class="sayyar-dropdown-results-box" id="sayyarPlateDropdownContainer"></ul>
                </div>

                <div class="sayyar-suggest-input-wrapper" style="width:120px;">
                    <input type="text" id="carModelType" placeholder="نوع السيارة" style="padding: 6px; border: 1px solid #D1D1D1; border-radius: 6px; width: 100%;" onkeyup="checkCarModelSuggestionsLive(this.value)" autocomplete="off">
                    <ul class="sayyar-dropdown-results-box" id="sayyarModelDropdownContainer"></ul>
                </div>

                <input type="text" id="carColor" placeholder="لون السيارة" style="padding: 6px; border: 1px solid #D1D1D1; border-radius: 6px; width: 100px;">
            </div>
        </div>

        <div class="pos-grid-layout">
            <div>
                <!-- 🎙️ الطلب الصوتي بالذكاء الاصطناعي -->
                <div class="vo-bar">
                    <button type="button" class="vo-mic-btn" id="voMicBtn" onclick="SayyarVoiceOrder.toggle()"><i class="bi bi-mic-fill"></i> طلب صوتي <kbd>F2</kbd></button>
                    <button type="button" class="vo-type-btn" onclick="SayyarVoiceOrder.typed()" title="كتابة الطلب بدل التحدث"><i class="bi bi-keyboard"></i> كتابة</button>
                    <button type="button" class="vo-me-btn" id="voMeBtn" onclick="SayyarVoiceOrder.enroll()"><span class="dot"></span><i class="bi bi-person-badge"></i> <span class="lbl">بصمة صوتي</span></button>
                    <span class="vo-status" id="voStatus"></span>
                </div>
                <div class="categories-tabs-container">
                    <button type="button" class="category-tab-btn active" onclick="filterProductsByCat('all', this)">⭐ الكل</button>
                    <?php foreach ($categories_list as $cat): ?>
                        <button type="button" class="category-tab-btn" onclick="filterProductsByCat('<?php echo htmlspecialchars($cat['category_name']); ?>', this)">
                            📂 <?php echo htmlspecialchars($cat['category_name']); ?>
                        </button>
                    <?php endforeach; ?>
                    <select id="posProductSortSel" class="category-tab-btn" onchange="sayyarSortProducts(this.value, true)" title="ترتيب المنتجات" style="font-family:inherit; cursor:pointer;">
                        <option value="best">↕️ الأكثر مبيعاً</option>
                        <option value="newest">↕️ الأحدث إضافة</option>
                        <option value="oldest">↕️ الأقدم إضافة</option>
                        <option value="name">↕️ أبجدي</option>
                    </select>
                    <?php if (!empty($can_hide_cats)): ?>
                        <button type="button" class="category-tab-btn" onclick="document.getElementById('catVisModal').style.display='flex'" title="إخفاء وإظهار الفئات في شاشة الكاشير">👁️ الفئات</button>
                    <?php endif; ?>
                </div>
                <?php if (!empty($can_hide_cats)): ?>
                <div id="catVisModal" onclick="if(event.target===this)this.style.display='none'" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,.45); z-index:99999; align-items:center; justify-content:center; padding:16px;">
                    <div style="background:#fff; border-radius:12px; padding:16px; width:100%; max-width:420px; max-height:80vh; overflow:auto;">
                        <div style="font-weight:800; margin-bottom:4px;">👁️ ظهور الفئات في شاشة الكاشير</div>
                        <div style="font-size:12px; color:#777; margin-bottom:10px;">اضغط على الفئة لإخفائها أو إظهارها. المنتجات لا تُحذف.</div>
                        <?php foreach (($all_categories ?? []) as $cat): $hid = intval($cat['hide_cashier'] ?? 0) === 1; ?>
                            <button type="button" onclick="sayyarToggleCat(<?php echo intval($cat['id']); ?>, this)" style="display:block; width:100%; text-align:right; margin-bottom:6px; border:1px solid <?php echo $hid ? '#E5B4B4' : '#B7DFC3'; ?>; background:<?php echo $hid ? '#FDECEC' : '#EAF7EE'; ?>; color:<?php echo $hid ? '#9B1C1C' : '#166534'; ?>; border-radius:8px; padding:8px 10px; font-weight:bold; cursor:pointer; font-family:inherit;">
                                <?php echo $hid ? '⛔ مخفية' : '✅ ظاهرة'; ?> — <?php echo htmlspecialchars($cat['category_name']); ?>
                            </button>
                        <?php endforeach; ?>
                        <button type="button" onclick="document.getElementById('catVisModal').style.display='none'" style="width:100%; margin-top:6px; border:0; background:#6B7280; color:#fff; border-radius:8px; padding:8px; cursor:pointer; font-family:inherit;">إغلاق</button>
                    </div>
                </div>
                <script>
                async function sayyarToggleCat(id, btn) {
                    btn.disabled = true;
                    const fd = new FormData();
                    fd.append('action_toggle_cat_cashier', '1');
                    fd.append('cat_id', id);
                    fd.append('csrf_token', document.getElementById('globalCsrfToken').value);
                    try {
                        const r = await (await fetch('pos.php', { method: 'POST', body: fd })).json();
                        if (r.status !== 'success') throw new Error(r.message || 'تعذر التغيير');
                        location.reload();
                    } catch (e) { alert('⚠️ ' + e.message); btn.disabled = false; }
                }
                </script>
                <?php endif; ?>

                <div class="products-card-grid">
                    <?php foreach ($products_list as $prod): 
                        $original_price = floatval($prod['sale_price']);
                        
                        // 🛡️ [إصلاح حرج] الخصم يُطبَّق فقط على المنتجات المُحدَّدة فعلياً بالعرض (قائمة فارغة = يشمل كل المنتجات، كما هو مُتَّبع بواجهة الإدارة)
                        $product_is_included_in_offer = empty($active_offer_included_ids) || in_array(intval($prod['id']), $active_offer_included_ids, true);
                        $discount_pct = (!empty($active_offer) && $product_is_included_in_offer) ? floatval($active_offer['discount_percentage']) : 0.00;
                        $final_price = $original_price - ($original_price * ($discount_pct / 100));
                        $reward_pts = intval($prod['reward_points_earned'] ?? 0);
                    ?>
                        <!-- 🛡️ تمرير بيانات المنتج بأمان للـ JS عبر data attribute -->
                        <div class="product-item-button" data-pid="<?php echo intval($prod['id']); ?>" data-sold="<?php echo intval($sold_counts[intval($prod['id'])] ?? 0); ?>" data-name="<?php echo htmlspecialchars($prod['name_ar']); ?>" data-category="<?php echo htmlspecialchars($prod['category_name']); ?>" data-prod='<?php echo htmlspecialchars(json_encode(array_merge($prod, ["computed_final_price" => $final_price, "computed_reward_points" => $reward_pts]), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="handleProductClickSelectionFromAttr(this)">
                            <div class="cashier-code-label">#<?php echo $prod['id']; ?></div>
                            
                            <?php if ($discount_pct > 0): ?>
                                <div class="offer-discount-badge">خصم <?php echo number_format($discount_pct, 0); ?>%</div>
                            <?php endif; ?>

                            <?php if (!empty($prod['product_image'])): ?>
                                <img src="<?php echo htmlspecialchars($prod['product_image']); ?>" alt="صورة">
                            <?php else: ?>
                                <img src="product_placeholder.png" style="height:75px; object-fit:contain; padding:4px;">
                            <?php endif; ?>
                            <span style="font-size:12px; font-weight:bold; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; width:100%;"><?php echo htmlspecialchars($prod['name_ar']); ?></span>
                            
                            <div style="display:flex; flex-direction:column; align-items:center;">
                                <?php if ($discount_pct > 0): ?>
                                    <span style="font-size:10px; color:#999; text-decoration:line-through;"><?php echo number_format($original_price, 3); ?></span>
                                    <span style="font-size:12px; color:var(--pos-green); font-weight:bold; display:inline-flex; align-items:center; flex-direction:row-reverse;"><?php echo get_omr_symbol(); ?><?php echo number_format($final_price, 3); ?></span>
                                <?php else: ?>
                                    <span style="font-size:12px; color:var(--pos-green); font-weight:bold; display:inline-flex; align-items:center; flex-direction:row-reverse;"><?php echo get_omr_symbol(); ?><?php echo number_format($original_price, 3); ?></span>
                                <?php endif; ?>

                                <?php if ($reward_pts > 0): ?>
                                    <span class="reward-points-indicator">+<?php echo $reward_pts; ?> نقطة</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="invoice-sidebar-card">
                <div>
                    <h3 style="font-size:13px; margin-bottom:12px; border-bottom:1px solid #EEE; padding-bottom:6px;"><i class="bi bi-cart-check"></i> سلة وحساب الزبون</h3>
                    <div class="cart-items-master-list" id="customerCartItemsContainer">
                        <div style="text-align: center; color: #999; padding: 50px 0;">السلة فارغة حالياً.</div>
                    </div>

                    <input type="hidden" id="recalledReservationHiddenID" value="0">
                    <input type="hidden" id="recalledOnlineOrderHiddenID" value="0">

                    <div class="form-section-title"><i class="bi bi-credit-card-fill"></i> طريقة السداد</div>
                    <div class="flex-toggle-container" id="posPayMethodBox">
                        <label class="toggle-btn-label pay-type"><input type="radio" name="payment_method_pos" value="cash" autocomplete="off"> 💵 نقدي</label>
                        <label class="toggle-btn-label pay-type"><input type="radio" name="payment_method_pos" value="visa" autocomplete="off"> 💳 فيزا</label>
                        <label class="toggle-btn-label pay-type"><input type="radio" name="payment_method_pos" value="bank" autocomplete="off"> 🏦 تحويل</label>
                        <label class="toggle-btn-label pay-type" title="جزء نقدي وجزء فيزا أو تحويل"><input type="radio" name="payment_method_pos" value="split" autocomplete="off"> 🔀 مقسّم</label>
                    </div>
                    <div id="posSplitBox" style="display:none; margin:-4px 0 10px; background:#F0FDF4; border:1px dashed var(--pos-green); border-radius:10px; padding:8px 10px; font-size:13px;">
                        <div style="font-weight:bold; color:var(--pos-green); margin-bottom:6px;">🔀 دفع مقسّم: اكتب جزء الفيزا و/أو التحويل، والباقي نقداً</div>
                        <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                            <label style="display:flex; align-items:center; gap:4px; margin:0;">💳 فيزا <input type="number" id="posSplitVisa" min="0" step="0.001" inputmode="decimal" placeholder="0.000" oninput="posSplitUpdate()" style="width:90px; padding:6px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit; font-weight:bold;"></label>
                            <label style="display:flex; align-items:center; gap:4px; margin:0;">🏦 تحويل <input type="number" id="posSplitBank" min="0" step="0.001" inputmode="decimal" placeholder="0.000" oninput="posSplitUpdate()" style="width:90px; padding:6px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit; font-weight:bold;"></label>
                        </div>
                        <div style="margin-top:6px;">💵 نقدي (الباقي): <b id="posSplitCash" dir="ltr">0.000</b> <span id="posSplitHint" style="color:#B91C1C; font-size:12px;"></span></div>
                    </div>
                    <?php
                    // 🏷️ صلاحية خصم الموظف الحالي (يحددها المدير من صفحة الموظفين): يُدخل الموظف النسبة بجانب طريقة السداد حتى الحد الأقصى
                    $pos_sd = ['pct' => 0, 'count' => 0, 'remaining' => 0, 'period' => 'day'];
                    if (isset($pdo) && is_file(__DIR__ . '/staff_discount_lib.php')) { require_once __DIR__ . '/staff_discount_lib.php'; sd_ensure($pdo); $pos_sd = sd_allowance($pdo, (int)$pos_staff_id); }
                    ?>
                    <div id="posStaffDiscBox" style="display:<?php echo ($pos_sd['pct'] > 0 && $pos_sd['count'] > 0) ? 'block' : 'none'; ?>; margin-top:8px; background:#FFF7ED; border:1px dashed #F97316; border-radius:10px; padding:8px 10px;">
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            <label for="inpStaffDiscPct" style="font-weight:bold; color:#9A3412; font-size:13px; margin:0;">🏷️ خصم موظف %</label>
                            <input type="number" id="inpStaffDiscPct" min="0" max="<?php echo (float)$pos_sd['pct']; ?>" step="0.5" inputmode="decimal" placeholder="0" oninput="onStaffDiscInput()" onchange="onStaffDiscInput(true)" style="width:80px; padding:6px 8px; border:1px solid #F97316; border-radius:8px; font-weight:bold; text-align:center; font-family:inherit;">
                            <span id="lblStaffDiscHint" style="font-size:11px; color:#9A3412;"></span>
                        </div>
                        <div id="lblStaffDiscLine" style="display:none; justify-content:space-between; font-size:13px; font-weight:bold; color:#C2410C; padding:4px 2px 0;"></div>
                    </div>
                </div>

                <div>
                    <div id="rewardPointsCartContainer" style="display:none; background:#FFFBEB; border:1px solid #FDE68A; padding:8px 12px; border-radius:8px; margin-bottom:8px; font-size:12px; font-weight:bold; color:var(--pos-orange); text-align:center;">
                        <i class="bi bi-star-fill"></i> إجمالي نقاط المكافأة المكتسبة: <span id="cartTotalRewardPointsValue">0</span> نقطة
                    </div>

                    <div style="background: #FAF8F4; padding:12px; border-radius:10px; border:1px solid var(--pos-border); margin-bottom:12px;">
                        <div style="display: flex; justify-content: space-between; font-weight: bold; align-items: center;">
                            <span>صافي الإجمالي:</span>
                            <div style="color:var(--pos-green); font-size:16px; display:inline-flex; align-items:center; flex-direction:row-reverse;" id="posTotalAmountView">
                                <?php echo get_omr_symbol(); ?> <span id="grandTotalNumber">0.000</span>
                            </div>
                        </div>
                    </div>
                    <?php if (is_file(__DIR__ . '/gift_lib.php')) { require_once __DIR__ . '/gift_lib.php'; $pos_gift_set = gift_settings($pdo); } ?>
                    <?php if (!empty($pos_gift_set['enabled'])): ?>
                    <div id="posGiftBox" style="display:flex; gap:6px; margin-bottom:6px;">
                        <button type="button" class="btn-reservation-trigger" onclick="posGiftRedeemOpen()" style="flex:1; justify-content:center; padding:9px; background:#7C3AED;">🎁 دفع ببطاقة هدية</button>
                        <button type="button" class="btn-reservation-trigger" onclick="posGiftSellOpen()" style="flex:1; justify-content:center; padding:9px; background:#B82929;">🎁 بيع بطاقة هدية</button>
                    </div>
                    <div id="posGiftApplied" style="display:none; background:#F3E8FF; color:#5B21B6; padding:8px 10px; border-radius:10px; margin-bottom:6px; font-size:13px; font-weight:bold;"></div>
                    <?php endif; ?>
                    <button type="button" id="btnHoldOrder" class="btn-reservation-trigger" onclick="convertCurrentOrderToReservation()" style="width:100%; justify-content:center; padding:11px; margin-bottom:6px; background:var(--pos-orange);"><i class="bi bi-pause-fill"></i> تعليق / حفظ الطلب معلقاً (طاولة)</button>
                    <!-- 🛡️ إضافة ID للزر لتطبيق حماية الـ Double Submit -->
                    <button type="button" id="btnFinalPayOrder" class="btn-reservation-trigger" onclick="executeFinalOrderCloseAndPayment()" style="width:100%; justify-content:center; padding:11px; background:var(--pos-green);"><i class="bi bi-printer-fill"></i> إغلاق وتحصيل الفاتورة</button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal-custom-overlay" id="unifiedProductModal">
    <div class="unified-modal-card">
        <button class="unified-modal-close" onclick="closeCustomModalView('unifiedProductModal')">&times;</button>
        <h3 class="unified-modal-title" id="uniModalTitle">اسم المنتج</h3>

        <div id="uniModalVariantsSection" style="display:none;">

            <div class="section-label">اختر الصنف</div>

            <div class="options-grid vessels" id="uniModalVariantsGrid"></div>
            <div id="uniMixPanel" style="display:none;margin-top:10px;padding:10px;border-radius:12px;background:#FAF5FF;border:1px dashed #C4B5FD"></div>

        </div>


        <div id="uniModalVesselsSection" style="display:none;">
            <div class="section-label">الوعاء / الحجم</div>
            <div class="options-grid vessels" id="uniModalVesselsGrid"></div>
        </div>

        <div id="uniModalAddonsSection" style="display:none;">
            <div class="section-label">الإضافات المتاحة للطلب</div>
            <div class="options-grid addons" id="uniModalAddonsGrid"></div>
        </div>

        <div class="qty-row">
            <div class="section-label" style="margin:0;">الكمية الكلية للوجبة</div>
            <div class="qty-controls-large">
                <button class="qty-btn-large" onclick="updateUniModalQty(1)">&plus;</button>
                <span class="qty-val-large" id="uniModalQtyValue">1</span>
                <button class="qty-btn-large" onclick="updateUniModalQty(-1)">&minus;</button>
            </div>
        </div>

        <button class="btn-add-order" id="uniModalSubmitBtn" onclick="submitUnifiedModal()">
            <span style="font-size: 15px;">إضافة للطلب</span>
            <span id="uniModalTotalPrice" style="font-size: 18px;">0.000</span>
        </button>
        <button class="btn-cancel-modal" onclick="closeCustomModalView('unifiedProductModal')">إلغاء</button>
    </div>
</div>

<div class="modal-custom-overlay" id="posOnlineOrdersQueryModal">
    <div class="modal-custom-card" style="max-width:1120px;">
        <div class="modal-custom-header">
            <h3 style="font-size:15px; font-weight:700; color:var(--pos-blue);"><span id="posOrdersTabTitle"><i class="bi bi-globe2"></i> الطلبات الأونلاين</span> (<?php echo htmlspecialchars($current_branch_name); ?>)</h3>
            <div class="pos-otabs"><button type="button" id="posTabBtnTable" onclick="posOpenOrdersTab('table')">🍽️ الطاولات (<span id="lblTabTableCnt">0</span>)</button><button type="button" id="posTabBtnOnline" onclick="posOpenOrdersTab('online')">📱 أونلاين (<span id="lblTabOnlineCnt">0</span>)</button></div>
            <button type="button" class="modal-custom-close" onclick="closeCustomModalView('posOnlineOrdersQueryModal')">&times;</button>
        </div>
        
        <div class="modal-table-container" style="display:block;">
            <table>
                <thead>
                    <tr>
                        <th>رقم الطلب</th>
                        <th>اسم الزبون</th>
                        <th>الهاتف</th>
                        <th>السيارة</th>
                        <th>وقت الوصول</th>
                        <th>المحتويات والسلة</th>
                        <th>صافي المبلغ</th>
                        <th>الحالة</th>
                        <th style="text-align:center; min-width:310px;">الإجراء</th>
                    </tr>
                </thead>
                <tbody id="onlineOrdersTableBodyDOM">
                    <!-- تشحن حياً بـ AJAX -->
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal-custom-overlay" id="posReservationQueryModal">
    <div class="modal-custom-card" style="max-width:980px;">
        <div class="modal-custom-header">
            <h3 style="font-size:15px; font-weight:700;"><i class="bi bi-layers-half"></i> لوحة متابعة الطلبات المعلقة (<?php echo htmlspecialchars($current_branch_name); ?>)</h3>
            <button type="button" class="modal-custom-close" onclick="closeCustomModalView('posReservationQueryModal')">&times;</button>
        </div>
        
        <div class="modal-table-container" style="display:block;">
            <table id="sayyarReservationsDOMTableOM">
                <thead>
                    <tr>
                        <th>رقم القيد</th>
                        <th>اسم الزبون</th>
                        <th>رقم الهاتف</th>
                        <th>وقت الطلب</th>
                        <th>المحتويات والأوعية المحددة</th>
                        <th>إجمالي الفاتورة</th>
                        <th style="text-align:center;">الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reservations_list as $res): ?>
                        <?php 
                        $computed_grand_total = 0.000;
                        $items_output_html = "";
                        
                        // 🛡️ استخدام البيانات المعمارية المهيكلة الجديدة (cart_meta_data) أولاً إن توفرت للتوافقية والأمان
                        $cart_data_source = [];
                        $metaObj = [];
                        if (!empty($res['cart_meta_data'])) {
                            try {
                                $metaObj = json_decode($res['cart_meta_data'], true);
                                if (isset($metaObj['cart_items'])) {
                                    $cart_data_source = $metaObj['cart_items'];
                                }
                            } catch(\Exception $e) {}
                        } elseif (strpos($res['notes'], 'META_DATA:') !== false) {
                            // التوافقية مع البيانات القديمة
                            try {
                                $jsonStr = explode(" | ", explode("META_DATA:", $res['notes'])[1])[0];
                                $metaObj = json_decode($jsonStr, true);
                                if (isset($metaObj['cart_items'])) {
                                    $cart_data_source = $metaObj['cart_items'];
                                }
                            } catch(\Exception $e) {}
                        }

                        if (!empty($cart_data_source)) {
                            foreach ($cart_data_source as $ci) {
                                $item_price = floatval($ci['price'] ?? 0);
                                $item_qty = intval($ci['quantity'] ?? $ci['qty'] ?? 1);
                                $item_total = $item_price * $item_qty;
                                $computed_grand_total += $item_total;

                                $vName = !empty($ci['vessel_name']) ? " <span style='color:var(--pos-orange); font-weight:500;'>[🥤 " . htmlspecialchars($ci['vessel_name']) . "]</span>" : "";
                                
                                $addHint = "";
                                if (!empty($ci['selected_addons_with_qty'])) {
                                    $addArr = [];
                                    foreach($ci['selected_addons_with_qty'] as $aName => $aQty) {
                                        $addArr[] = htmlspecialchars($aName) . " (" . intval($aQty) . "x)";
                                    }
                                    $addHint = " <span style='color:var(--pos-green); font-weight:500;'>+ إضافات: " . implode(', ', $addArr) . "</span>";
                                }
                                
                                $items_output_html .= "• " . htmlspecialchars($ci['product_name']) . $vName . $addHint . " <strong style='color:#444;'> (" . number_format($item_price, 3) . " × " . $item_qty . ") </strong><br>";
                            }
                        } else {
                            $items_output_html = "بيانات السلة غير متوفرة أو معطوبة";
                        }
                        ?>
                        <tr id="reservation_row_id_<?php echo $res['id']; ?>">
                            <td><strong>#<?php echo $res['id']; ?></strong></td>
                            <td><strong><?php echo htmlspecialchars($res['customer_name']); ?></strong></td>
                            <td><span dir="ltr"><?php echo htmlspecialchars($res['customer_phone']); ?></span>
                                <?php // 🚗 تفاصيل السيارة أو 🍽️ رقم الطاولة تحت رقم الهاتف
                                $resType = (string)($metaObj['order_type'] ?? '');
                                $carBits = array_filter([trim((string)($metaObj['car_plate'] ?? '')), trim((string)($metaObj['car_model'] ?? '')), trim((string)($metaObj['car_color'] ?? ''))], 'strlen');
                                $tblNo = trim((string)($metaObj['table_number'] ?? ''));
                                if ($resType === 'car' || ($resType === '' && $carBits)): ?>
                                    <div style="margin-top:4px; font-size:11.5px; font-weight:700; color:#1F2559; white-space:normal;">🚗 <?php echo $carBits ? htmlspecialchars(implode(' · ', $carBits)) : 'سيارة'; ?></div>
                                <?php elseif ($resType === 'table' || $tblNo !== ''): ?>
                                    <div style="margin-top:4px; font-size:11.5px; font-weight:700; color:#0F754C;">🍽️ طاولة <?php echo htmlspecialchars($tblNo !== '' ? $tblNo : '—'); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span style="color:var(--pos-red); font-weight:bold;"><?php echo date('H:i', strtotime($res['reservation_time'])); ?></span><?php if (!empty($res['created_by_name'])): ?><br><small style="color:#666; white-space:nowrap;" title="الموظف الذي سجّل الطلب">👤 <?php echo htmlspecialchars($res['created_by_name']); ?><?php if (!empty($res['updated_by_name']) && $res['updated_by_name'] !== $res['created_by_name']): ?> · أضاف: <?php echo htmlspecialchars($res['updated_by_name']); ?><?php endif; ?></small><?php endif; ?></td>
                            <td>
                                <div style="max-width:380px; white-space:normal; font-size:11px; line-height:1.5;">
                                    <?php echo !empty($items_output_html) ? $items_output_html : "بلا محتويات تفصيلية"; ?>
                                </div>
                            </td>
                            <td>
                                <strong style="color:var(--pos-green); font-size:13px; background:#EFF6FF; padding:4px 8px; border-radius:6px; border:1px solid #BFDBFE;">
                                    <?php echo get_omr_symbol() . number_format($computed_grand_total, 3); ?>
                                </strong>
                            </td>
                            <td style="text-align:center; white-space:nowrap;">
                                <!-- 🛡️ تمرير البيانات بأمان عبر data-res بدلاً من دمج JSON في خصائص الـ onclick لتلافي XSS وكسر الكود -->
                                <button type="button" class="btn-recall-order" data-res='<?php echo htmlspecialchars(json_encode($res, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="recallOrderToCashierFromAttr(this)">استدعاء</button>
                                
                                <button type="button" class="btn-print-receipt" onclick="printReservationReceipt(String('<?php echo $res['id']; ?>'), String('<?php echo htmlspecialchars(addslashes($res['customer_name'])); ?>'), String('<?php echo htmlspecialchars(addslashes($res['customer_phone'])); ?>'), '---', String('<?php echo number_format($computed_grand_total, 3); ?>'), '0.000', String('<?php echo number_format($computed_grand_total, 3); ?>'), '0', <?php echo htmlspecialchars(json_encode($cart_data_source, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>)">طباعة</button>
                                
                                <?php if (in_array($user_role, ['executive', 'branch_manager'])): ?>
                                <button type="button" class="btn-cancel-reservation" onclick="executeCancelReservationInline('<?php echo $res['id']; ?>', '<?php echo htmlspecialchars(addslashes($res['customer_name'])); ?>')">شطب</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
// تعريف التوكن العام لطلبات AJAX
const globalCsrfToken = document.getElementById('globalCsrfToken') ? document.getElementById('globalCsrfToken').value : '';

let customerInvoiceCartItemsPool = [];
let currentCartGrandTotalValue = 0.000;
let currentCartTotalPoints = 0;

let uniActiveProduct = null;
let uniActiveVesselId = null;
let uniActiveVesselName = "";
let uniActiveVesselPrice = 0;
// 🪑🥡🌐 توفر الوعاء (من «إدارة المنتجات»): الكاشير يعرض ما هو متاح داخل المقهى أو سفري، وطلب السيارة يعرض المتاح سفري فقط
function sayyarVesselAvailable(v) {
    const a = v && v.availability; if (!a || typeof a !== 'object') return true;
    const t = document.querySelector('input[name="order_type"]:checked');
    if (t && t.value === 'car') return !!a.takeaway && !a.dine_in_only;
    return !!a.dine_in || !!a.takeaway;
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

let isActionSuccessReloadTrigger = false;
let liveCustomerMaxDiscountPct = 0;
let liveCustomerWalletBalance = 0.000;
let isRecalledOnlineOrderWithDiscount = false;

let globalAudioBeepContext = null;
let lastKnownOnlineOrderCount = 0;
let lastOnlineOrdersRenderSig = '';
let posOrdersTab = 'online', posLastOrdersList = [];
function posOpenOrdersTab(tab) {
    posOrdersTab = tab === 'table' ? 'table' : 'online';
    const t = document.getElementById('posOrdersTabTitle');
    if (t) t.innerHTML = posOrdersTab === 'table' ? '🍽️ طلبات الطاولات (داخل المقهى)' : '<i class="bi bi-globe2"></i> الطلبات الأونلاين';
    const bT = document.getElementById('posTabBtnTable'), bO = document.getElementById('posTabBtnOnline');
    if (bT) bT.classList.toggle('on', posOrdersTab === 'table'); if (bO) bO.classList.toggle('on', posOrdersTab === 'online');
    openCustomModalView('posOnlineOrdersQueryModal');
    lastOnlineOrdersRenderSig = '';
    if (typeof fetchLiveOnlineOrdersQueue === 'function') fetchLiveOnlineOrdersQueue();
}
let unavailableSelectionState = {}; // { orderId: ['اسم المنتج المحدد', ...] } - يبقى محفوظاً عبر كل إعادة تحديث تلقائية للقائمة

const OFFICIAL_MANAGER_GENERAL_PHONE = '<?php echo htmlspecialchars(addslashes($cashier_general_phone)); ?>';

// 🏢 الثوابت الديناميكية لإعدادات الشركة والفرع لطباعتها في ترويسة الإيصال (ثنائية اللغة)
const CURRENT_BRANCH_NAME_STR = '<?php echo htmlspecialchars(addslashes($current_branch_name)); ?>';
const CURRENT_BRANCH_NAME_EN_STR = '<?php echo htmlspecialchars(addslashes($current_branch_name_en)); ?>';
const GLOBAL_COMPANY_NAME_STR = '<?php echo htmlspecialchars(addslashes($global_company_name_ar)); ?>';
const GLOBAL_COMPANY_NAME_EN_STR = '<?php echo htmlspecialchars(addslashes($global_company_name_en)); ?>';
const GLOBAL_CR_NUMBER_STR    = '<?php echo htmlspecialchars(addslashes($global_cr_number)); ?>';
const GLOBAL_VAT_NUMBER_STR   = '<?php echo htmlspecialchars(addslashes($global_vat_number)); ?>';
const CURRENT_BRANCH_PHONE_STR= '<?php echo htmlspecialchars(addslashes($current_branch_phone)); ?>';
const CURRENT_BRANCH_EMAIL_STR= '<?php echo htmlspecialchars(addslashes($current_branch_email)); ?>';
const CURRENT_USER_ROLE_STR = '<?php echo htmlspecialchars(addslashes($user_role)); ?>';

function openCustomModalView(id) { document.getElementById(id).style.display = 'flex'; }
function closeCustomModalView(id) { document.getElementById(id).style.display = 'none'; if (id === 'posOnlineOrdersQueryModal') { const w = document.getElementById('posOrderToasts'); if (w) w.style.visibility = ''; } }

function updateDisplayedGrandTotal() {
    let baseTotal = currentCartGrandTotalValue || 0;
    let deductionInp = document.getElementById('inpWalletDeductionAmount');
    let deduction = 0;
    
    if (deductionInp && !isNaN(parseFloat(deductionInp.value))) {
        deduction = parseFloat(deductionInp.value);
    }
    
    const staffDisc = staffDiscountAmountFor(baseTotal);
    const sdLine = document.getElementById('lblStaffDiscLine');
    if (sdLine) {
        sdLine.style.display = staffDiscountActive ? 'flex' : 'none';
        sdLine.innerHTML = '<span>🏷️ خصم موظف (' + staffDiscountPct + '%)</span><span dir="ltr">-' + staffDisc.toFixed(3) + '</span>';
    }
    let netTotal = baseTotal - staffDisc - deduction;
    if (netTotal < 0) netTotal = 0;
    
    const totalEl = document.getElementById('grandTotalNumber');
    if (totalEl) totalEl.innerText = netTotal.toFixed(3);
    try { if (document.getElementById('posSplitBox').style.display === 'block') posSplitUpdate(); } catch (e) {}
}

// 🏷️ خصم الموظف: نسبة وعدد أشخاص يحددهما المدير؛ السيرفر يتحقق ويحسب المبلغ الفعلي
const STAFF_DISC = <?php echo json_encode(['pct' => (float)$pos_sd['pct'], 'count' => (int)$pos_sd['count'], 'remaining' => (int)$pos_sd['remaining'], 'period' => $pos_sd['period']]); ?>;
let staffDiscountActive = false, staffDiscountPct = 0;
function staffDiscountAmountFor(base) {
    if (!staffDiscountActive || !(staffDiscountPct > 0)) return 0;
    return Math.min(base, Math.round(base * staffDiscountPct * 10) / 1000);
}
function refreshStaffDiscountButton() {
    const box = document.getElementById('posStaffDiscBox');
    const inp = document.getElementById('inpStaffDiscPct');
    const hint = document.getElementById('lblStaffDiscHint');
    if (!box || !inp) return;
    box.style.display = (STAFF_DISC.pct > 0 && STAFF_DISC.count > 0) ? 'block' : 'none';
    const per = STAFF_DISC.period === 'month' ? 'هذا الشهر' : 'اليوم';
    if (!staffDiscountActive) inp.value = '';
    inp.disabled = STAFF_DISC.remaining <= 0;
    if (hint) hint.innerHTML = 'الحد الأقصى ' + STAFF_DISC.pct + '% · متبقٍ ' + STAFF_DISC.remaining + ' من ' + STAFF_DISC.count + ' ' + per + (STAFF_DISC.remaining <= 0 ? ' — انتهى العدد' : '');
}
function onStaffDiscInput(final) {
    const inp = document.getElementById('inpStaffDiscPct');
    let v = parseFloat(inp.value);
    if (isNaN(v) || v <= 0) { staffDiscountPct = 0; staffDiscountActive = false; updateDisplayedGrandTotal(); return; }
    if (STAFF_DISC.remaining <= 0) {
        inp.value = ''; staffDiscountPct = 0; staffDiscountActive = false; updateDisplayedGrandTotal();
        fireSayyarCustomAlert('⚠️ انتهى عدد خصومات الموظف المسموحة ' + (STAFF_DISC.period === 'month' ? 'لهذا الشهر' : 'لهذا اليوم') + '.', 'error');
        return;
    }
    if (v > STAFF_DISC.pct) { v = STAFF_DISC.pct; inp.value = v; if (final) fireSayyarCustomAlert('⚠️ أقصى نسبة خصم مسموحة لك ' + STAFF_DISC.pct + '%', 'error'); }
    staffDiscountPct = Math.round(v * 100) / 100; staffDiscountActive = true;
    updateDisplayedGrandTotal();
}
// للتوافق: تفعيل/إلغاء بالحد الأقصى
function toggleStaffDiscount() {
    const inp = document.getElementById('inpStaffDiscPct');
    if (!inp) return;
    inp.value = staffDiscountActive ? '' : STAFF_DISC.pct; onStaffDiscInput(true);
}
document.addEventListener('DOMContentLoaded', refreshStaffDiscountButton);

// 🛡️ [إصلاح حرج] الدالة القديمة السابقة كانت تكتب أوامر خام بنافذة منبثقة فارغة - وهذا لا يتواصل مع أي جهاز فعلياً ولم يعمل يوماً
// الآن تعمل فعلياً عبر الخادم الوسيط المحلي (يتطلب تفعيل "التوزيع التلقائي" من إعدادات طباعة هذا الجهاز)
function triggerHardwareCashDrawerKick() {
    const localSettings = getLocalPrinterSettings();
    if (!localSettings || localSettings.method !== 'local_bridge') {
        fireSayyarCustomAlert("⚠️ فتح الدرج تلقائياً يتطلب اختيار \"كمبيوتر الكاشير\" من صفحة الطابعات أولاً.", "error");
        return;
    }
    SayyarPrint.agentCall('drawer', {})
        .then(() => fireSayyarCustomAlert("🔓 تم إرسال أمر فتح الدرج.", "success"))
        .catch(err => fireSayyarCustomAlert("⚠️ " + err.message, "error"));
}

function submitQuickDrawerExpenseAjax(event) {
    event.preventDefault();
    const title = document.getElementById('quickExpenseTitle').value.trim();
    const amount = parseFloat(document.getElementById('quickExpenseAmount').value) || 0;

    if (!title || amount <= 0) {
        fireSayyarCustomAlert("يرجى إدخال بيان وتحديد مبلغ المصروف بصورة صحيحة.", "error");
        return;
    }

    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_quick_drawer_expense', '1');
    fd.append('quick_expense_title', title);
    fd.append('quick_expense_amount', amount);

    fetch('pos.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(data => {
        closeCustomModalView('quickExpenseModal');
        fireSayyarCustomAlert(data.message, data.status);
        if (data.status === 'success') {
            document.getElementById('quickExpenseTitle').value = '';
            document.getElementById('quickExpenseAmount').value = '';
            triggerHardwareCashDrawerKick();
        }
    });
}

function fireSayyarCustomAlert(message, statusType = "success") {
    const alertModal = document.getElementById('sayyarCustomAlertModal');
    const msgZone = document.getElementById('sayyarAlertMessageTextZone');
    const cardElement = alertModal.querySelector('.sayyar-alert-card');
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
    openCustomModalView('sayyarCustomAlertModal');
}

function closeSayyarAlertAndReloadIfSuccess() {
    closeCustomModalView('sayyarCustomAlertModal');
    if (isActionSuccessReloadTrigger) { window.location.reload(); }
}

// ☎️ عند الضغط على خانة الهاتف يُظلَّل الرقم الحالي ليكتب الكاشير الرقم الجديد مباشرة
function sayyarSelectPhone(el) { setTimeout(function () { try { el.select(); } catch (e) {} }, 0); }
document.addEventListener('DOMContentLoaded', function () {
    const ph = document.getElementById('posCustomerPhone');
    if (ph && ph.value.trim() === OFFICIAL_MANAGER_GENERAL_PHONE && typeof checkCustomerLoyaltyWalletLive === 'function') checkCustomerLoyaltyWalletLive(ph.value.trim());
});

function resetPosInterfaceFields() {
    staffDiscountActive = false; staffDiscountPct = 0; try { refreshStaffDiscountButton(); } catch (e) {}
    customerInvoiceCartItemsPool = []; 
    isRecalledOnlineOrderWithDiscount = false;
    renderCustomerCartDOMRows();
    document.getElementById('posCustomerName').value = 'زائر شاي سيّار'; 
    document.getElementById('posCustomerPhone').value = OFFICIAL_MANAGER_GENERAL_PHONE; // الرقم الافتراضي للزبون غير الدائم يظهر مباشرة
    try { checkCustomerLoyaltyWalletLive(OFFICIAL_MANAGER_GENERAL_PHONE); } catch (e) {}
    document.getElementById('posHiddenVerifiedCustomerId').value = '0';
    document.getElementById('recalledReservationHiddenID').value = '0';
    document.getElementById('recalledOnlineOrderHiddenID').value = '0'; 
    document.querySelectorAll('input[name="payment_method_pos"]').forEach(r => { r.checked = false; }); // لا توجد طريقة دفع افتراضية
    try { document.getElementById('posSplitVisa').value = ''; document.getElementById('posSplitBank').value = ''; posSplitToggle(); } catch (e) {}
    document.getElementById('posTableNumber').value = '';
    document.getElementById('carPlateNumber').value = ''; 
    document.getElementById('carModelType').value = ''; 
    document.getElementById('carColor').value = '';
    document.getElementById('recallActiveAlertBanner').style.display = 'none';
    
    document.getElementById('lblCustomerWalletBalance').innerHTML = "0.000" + OMR_SYM_HTML;
    document.getElementById('lblCustomerTierName').innerText = "عادي (زائر)";
    document.getElementById('lblCustomerUpgradeProgress').innerText = "متاح التجميع للفاتورة";
    
    const deductionWrapper = document.getElementById('wrapperWalletDeductionInpZone');
    if(deductionWrapper) {
        deductionWrapper.style.display = 'none';
        const inp = document.getElementById('inpWalletDeductionAmount');
        if(inp) { inp.value = ""; inp.disabled = false; inp.readOnly = false; }
    }
    const hintDiscount = document.getElementById('lblCustomerMaxDiscountHint');
    if(hintDiscount) hintDiscount.style.display = 'none';

    document.getElementById('orderTypeTable').checked = true;
    toggleOrderTypeFields('table');
    updateDisplayedGrandTotal();
}

function autoCalculateWalletDeductionOnFocus(inputEl) {
    if (!inputEl) return;
    if (isRecalledOnlineOrderWithDiscount) {
        updateDisplayedGrandTotal();
        return;
    }

    let grossTotal = currentCartGrandTotalValue;
    if (grossTotal <= 0) {
        inputEl.value = "";
        updateDisplayedGrandTotal();
        return;
    }

    let maxPct = parseFloat(liveCustomerMaxDiscountPct) || 0;
    let allowedMaxByTierPct = grossTotal * (maxPct / 100);
    let calculatedVal = Math.min(liveCustomerWalletBalance, allowedMaxByTierPct);
    
    if (calculatedVal > 0) {
        inputEl.value = calculatedVal.toFixed(3);
    }
    setTimeout(() => inputEl.select(), 50);
    updateDisplayedGrandTotal();
}

function validateWalletDeductionLimitsLive() {
    const inp = document.getElementById('inpWalletDeductionAmount');
    if (!inp || isRecalledOnlineOrderWithDiscount) {
        updateDisplayedGrandTotal();
        return;
    }
    
    let rawStr = inp.value;
    if (rawStr === "" || currentCartGrandTotalValue <= 0) {
        updateDisplayedGrandTotal();
        return;
    }

    let currentVal = parseFloat(rawStr);
    if (isNaN(currentVal) || currentVal < 0) {
        inp.value = "";
        updateDisplayedGrandTotal();
        return;
    }

    let maxPct = parseFloat(liveCustomerMaxDiscountPct) || 0;
    let allowedMaxByTierPct = currentCartGrandTotalValue * (maxPct / 100);
    let absoluteLimit = Math.min(liveCustomerWalletBalance, allowedMaxByTierPct);

    if (currentVal > absoluteLimit) {
        inp.value = absoluteLimit.toFixed(3);
    }
    updateDisplayedGrandTotal();
}

function formatWalletDeductionPrecisionOnBlur() {
    const inp = document.getElementById('inpWalletDeductionAmount');
    if (!inp || inp.value === "" || isRecalledOnlineOrderWithDiscount) {
        updateDisplayedGrandTotal();
        return;
    }
    let val = parseFloat(inp.value) || 0;
    if (val > 0) {
        inp.value = val.toFixed(3);
    } else {
        inp.value = "";
    }
    updateDisplayedGrandTotal();
}

function playSoftChimeAlertSound() {
    try {
        if (!globalAudioBeepContext) {
            globalAudioBeepContext = new (window.AudioContext || window.webkitAudioContext)();
        }
        let osc = globalAudioBeepContext.createOscillator();
        let gain = globalAudioBeepContext.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(587.33, globalAudioBeepContext.currentTime);
        osc.frequency.exponentialRampToValueAtTime(880, globalAudioBeepContext.currentTime + 0.15);
        gain.gain.setValueAtTime(0.15, globalAudioBeepContext.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.01, globalAudioBeepContext.currentTime + 0.35);
        osc.connect(gain);
        gain.connect(globalAudioBeepContext.destination);
        osc.start();
        osc.stop(globalAudioBeepContext.currentTime + 0.35);
    } catch(e){}
}

function escapeHtml(text) {
    if (!text) return "";
    return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

// 🔔 [إشعار علوي] كل طلب أونلاين/طاولة ينتظر الكاشير (قيد الموافقة أو الزبون بالخارج) ينزل كإشعار من أعلى الشاشة
// ويختفي تلقائياً بمجرد التعامل معه (قبوله أو تحويله أو إلغاؤه). زر × يخفيه دقيقة ثم يعود إن لم يُعالج.
const posToastSnooze = {};
// 🔈 نغمة خفيفة (دينغ-دونغ هادئة) عند نزول إشعار طلب جديد
(function () { const st = document.createElement('style'); st.textContent =
    '.btn-table-orders-trigger{background:#0F754C!important;color:#fff!important;border-color:#0F754C!important}'
  + '.pos-otabs{display:flex;gap:6px;margin-inline-start:auto;margin-inline-end:10px}.pos-otabs button{border:2px solid #CBD5E1;background:#fff;border-radius:10px;padding:6px 12px;font-weight:bold;font-family:inherit;cursor:pointer;font-size:13px}'
  + '.pos-otabs button.on{background:#1D4ED8;color:#fff;border-color:#1D4ED8}#posTabBtnTable.on{background:#0F754C;border-color:#0F754C}'
  + '.pos-tblno{display:inline-block;background:#DCFCE7;color:#0F754C;border-radius:8px;padding:3px 8px;font-size:15px;font-weight:bold}';
  document.head.appendChild(st); })();
function playPosToastSound(isTable) {
    try {
        if (!globalAudioBeepContext) globalAudioBeepContext = new (window.AudioContext || window.webkitAudioContext)();
        const ctx = globalAudioBeepContext;
        if (ctx.state === 'suspended') ctx.resume();
        // 🍽️ نغمة طلب الطاولة (ثلاث نغمات صاعدة) مختلفة عن نغمة الأونلاين
        (isTable ? [[659.25, 0], [880, 0.15], [1318.5, 0.3]] : [[783.99, 0], [1046.5, 0.18]]).forEach(([f, d]) => {
            const o = ctx.createOscillator(), g = ctx.createGain(), t = ctx.currentTime + d;
            o.type = 'sine'; o.frequency.setValueAtTime(f, t);
            g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.09, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.6);
            o.connect(g); g.connect(ctx.destination); o.start(t); o.stop(t + 0.62);
        });
    } catch (e) {}
}
// المتصفح يمنع الصوت قبل أول لمسة: نجهّز الصوت عند أول نقرة على الصفحة
document.addEventListener('pointerdown', function posAudioUnlock() {
    try { if (!globalAudioBeepContext) globalAudioBeepContext = new (window.AudioContext || window.webkitAudioContext)(); if (globalAudioBeepContext.state === 'suspended') globalAudioBeepContext.resume(); } catch (e) {}
}, { once: true });
function posShowOnlineOrder(orderId) {
    const oo = (posLastOrdersList || []).find(x => parseInt(x.id) === parseInt(orderId));
    posOpenOrdersTab(oo && parseInt(oo.table_number) > 0 ? 'table' : 'online');
    const w = document.getElementById('posOrderToasts'); if (w) w.style.visibility = 'hidden';
    setTimeout(() => {
        const rows = document.querySelectorAll('#onlineOrdersTableBodyDOM tr');
        rows.forEach(tr => {
            const td = tr.querySelector('td');
            if (td && td.textContent.trim() === '#' + orderId) {
                tr.scrollIntoView({ block: 'center', behavior: 'smooth' });
                tr.style.transition = 'background .4s'; tr.style.background = '#FEF9C3';
                setTimeout(() => { tr.style.background = ''; }, 2500);
            }
        });
    }, 150);
}
function renderPosOrderToasts(list) {
    let wrap = document.getElementById('posOrderToasts');
    if (!wrap) {
        const st = document.createElement('style');
        st.textContent = '#posOrderToasts{position:fixed;top:10px;left:50%;transform:translateX(-50%);z-index:100000;display:flex;flex-direction:column;gap:8px;width:min(560px,94vw);pointer-events:none}'
            + '.pos-otoast{pointer-events:auto;display:flex;align-items:center;gap:10px;background:#fff;border-radius:14px;padding:11px 12px;box-shadow:0 12px 30px rgba(0,0,0,.22);border-right:6px solid var(--pos-blue,#1D4ED8);cursor:pointer;animation:posToastIn .45s cubic-bezier(.2,.9,.3,1.2);font-family:inherit;direction:rtl}'
            + '.pos-otoast.tbl{border-right-color:var(--pos-green,#0F754C)}.pos-otoast.out{border-right-color:var(--pos-orange,#D97706)}'
            + '.pos-otoast .ic{font-size:26px;line-height:1;animation:posToastRing 1.2s ease-in-out infinite}.pos-otoast .tx{flex:1;min-width:0}.pos-otoast b{display:block;font-size:14px;color:#111}'
            + '.pos-otoast small{display:block;font-size:12px;color:#555;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.pos-otoast .go{background:var(--pos-blue,#1D4ED8);color:#fff;border:0;border-radius:9px;padding:8px 12px;font-weight:800;font-size:12px;cursor:pointer;font-family:inherit;white-space:nowrap}'
            + '.pos-otoast.tbl .go{background:var(--pos-green,#0F754C)}.pos-otoast.out .go{background:var(--pos-orange,#D97706)}.pos-otoast .x{background:transparent;border:0;font-size:18px;color:#999;cursor:pointer;padding:0 4px}'
            + '.pos-otoast.bye{animation:posToastOut .35s ease forwards}'
            + '@keyframes posToastIn{from{transform:translateY(-120%);opacity:0}to{transform:translateY(0);opacity:1}}@keyframes posToastOut{to{transform:translateY(-120%);opacity:0}}'
            + '@keyframes posToastRing{0%,100%{transform:rotate(0)}15%{transform:rotate(-15deg)}30%{transform:rotate(12deg)}45%{transform:rotate(-8deg)}60%{transform:rotate(0)}}';
        document.head.appendChild(st);
        wrap = document.createElement('div'); wrap.id = 'posOrderToasts'; document.body.appendChild(wrap);
    }
    // الإشعارات لا تغطي نافذة الطلبات أونلاين وهي مفتوحة (حتى لا تُضغط أزرار القبول بالخطأ)
    const onlineModal = document.getElementById('posOnlineOrdersQueryModal');
    wrap.style.visibility = (onlineModal && onlineModal.style.display === 'flex') ? 'hidden' : '';
    const now = Date.now();
    const waiting = (list || []).filter(o => (o.status === 'pending' || o.status === 'outside') && !(posToastSnooze[o.id + ':' + o.status] > now));
    const keep = {};
    let addedNew = false, addedTbl = false;
    waiting.forEach(o => {
        const key = 'pt-' + parseInt(o.id) + '-' + o.status;
        keep[key] = 1;
        if (document.getElementById(key)) return;
        if (!(posToastSnooze[o.id + ':' + o.status])) { addedNew = true; if (parseInt(o.table_number) > 0 && o.status !== 'outside') addedTbl = true; }
        const isTbl = parseInt(o.table_number) > 0, isOut = o.status === 'outside';
        const el = document.createElement('div');
        el.id = key; el.className = 'pos-otoast' + (isOut ? ' out' : (isTbl ? ' tbl' : ''));
        const title = isOut ? ('🚗 الزبون وصل بالخارج — طلب #' + parseInt(o.id)) : (isTbl ? ('🍽️ طلب جديد من طاولة ' + parseInt(o.table_number)) : ('🛎️ طلب أونلاين جديد #' + parseInt(o.id)));
        let cnt = 0; try { (JSON.parse(o.cart_details) || []).forEach(ci => cnt += parseInt(ci.quantity || ci.qty || 1) || 1); } catch (e) {}
        const sub = [o.customer_name ? escapeHtml(o.customer_name) : '', cnt ? cnt + ' صنف' : '', (parseFloat(o.total_amount) || 0).toFixed(3) + (window.OMR_SYM_HTML || ''), isOut && (o.car_plate || o.car_model) ? '🚗 ' + escapeHtml([o.car_plate, o.car_model, o.car_color].filter(Boolean).join(' - ')) : ''].filter(Boolean).join(' · ');
        el.innerHTML = '<span class="ic">' + (isOut ? '🚗' : '🔔') + '</span><span class="tx"><b>' + title + '</b><small>' + sub + '</small></span>'
            + '<button type="button" class="go">👁️ عرض الطلب</button><button type="button" class="x" title="إخفاء دقيقة">×</button>';
        el.addEventListener('click', e => {
            e.preventDefault(); e.stopPropagation();
            if (e.target.classList.contains('x')) { posToastSnooze[o.id + ':' + o.status] = Date.now() + 60000; el.classList.add('bye'); setTimeout(() => el.remove(), 350); return; }
            // 👁️ يفتح صفحة الطلبات أونلاين فقط ويُبرز الطلب — القبول يبقى بيد الكاشير من زر «قبول وطباعة»
            posShowOnlineOrder(parseInt(o.id));
        });
        wrap.prepend(el);
    });
    if (addedNew) playPosToastSound(addedTbl);
    [...wrap.children].forEach(el => { if (!keep[el.id] && !el.classList.contains('bye')) { el.classList.add('bye'); setTimeout(() => el.remove(), 350); } });
}

function fetchLiveOnlineOrdersQueue() {
    fetch('pos.php?action_fetch_live_online_orders=1')
    .then(res => res.json())
    .then(list => {
        try { renderPosOrderToasts(list); } catch (e) { console.warn('toasts', e); }
        // 🍽️ طلبات الطاولة منفصلة عن الأونلاين (زر وتبويب وعداد وتنبيه خاص)
        const isTblO = o => parseInt(o.table_number) > 0;
        const tblList = list.filter(isTblO), onList = list.filter(o => !isTblO(o));
        posLastOrdersList = list;
        const btnTrigger = document.getElementById('btnOnlineOrdersMasterTrigger');
        const btnTbl = document.getElementById('btnTableOrdersMasterTrigger');
        const tbody = document.getElementById('onlineOrdersTableBodyDOM');
        document.getElementById('lblLiveOnlineOrdersCounter').innerText = onList.length;
        if (document.getElementById('lblLiveTableOrdersCounter')) document.getElementById('lblLiveTableOrdersCounter').innerText = tblList.length;
        ['lblTabTableCnt', 'lblTabOnlineCnt'].forEach((id, i) => { const e = document.getElementById(id); if (e) e.innerText = i ? onList.length : tblList.length; });
        const waitingO = l => l.some(o => o.status === 'pending' || o.status === 'outside');
        btnTrigger.classList.toggle('pulsing-alert', waitingO(onList));
        if (btnTbl) btnTbl.classList.toggle('pulsing-alert', waitingO(tblList));
        lastKnownOnlineOrderCount = list.length;
        list = posOrdersTab === 'table' ? tblList : onList;

        if (tbody) {
            // 👆 لا نعيد رسم الجدول إن لم يتغير شيء: إعادة الرسم كل 4 ثوانٍ كانت تُضيّع لمسة الكاشير على الأزرار
            const sig = posOrdersTab + JSON.stringify(list.map(o => Object.assign({}, o, { age_sec: Math.floor((parseInt(o.age_sec) || 0) / 60) })));
            if (sig === lastOnlineOrdersRenderSig && tbody.children.length) return;
            lastOnlineOrdersRenderSig = sig;
            if (list.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:20px; color:#888;">' + (posOrdersTab === 'table' ? 'لا توجد طلبات طاولات قائمة حالياً في هذا الفرع.' : 'لا توجد طلبات أونلاين قائمة حالياً في هذا الفرع.') + '</td></tr>';
                return;
            }
            tbody.innerHTML = '';
            list.forEach(o => {
                const tblMins = Math.max(0, Math.floor((parseInt(o.age_sec) || 0) / 60));
                let carInfo = parseInt(o.table_number) > 0 ? `<span class="pos-tblno">🍽️ طاولة ${parseInt(o.table_number)}</span><br><small>⏱️ منذ ${tblMins} د</small>${o.claimed_by_name ? `<br><small style="color:#0F754C;font-weight:bold;">✋ قبله ${escapeHtml(o.claimed_by_name)}</small>` : ''}` : ((o.car_plate || o.car_model) ? `🚗 ${escapeHtml(o.car_plate || '')} (${escapeHtml(o.car_model || '')} - ${escapeHtml(o.car_color || '')})` : 'بدون مركبة');
                let cartItemsArr = [];
                try { cartItemsArr = JSON.parse(o.cart_details); } catch(e){}
                let itemsHtml = "";
                const savedUnavailSelections = unavailableSelectionState[o.id] || [];
                if(Array.isArray(cartItemsArr)) {
                    cartItemsArr.forEach(ci => {
                        let itemQty = parseInt(ci.quantity || ci.qty || 1);
                        let vTxt = (ci.vessel_name && ci.vessel_name !== "بدون وعاء") ? ` [🥤 ${escapeHtml(ci.vessel_name)}]` : "";
                        let safeName = escapeHtml(ci.product_name);
                        let isChecked = savedUnavailSelections.includes(ci.product_name);
                        itemsHtml += `<label style="display:flex; align-items:center; gap:4px; margin-bottom:3px; cursor:pointer; font-weight:normal;"><input type="checkbox" class="unavail-item-chk" data-order-id="${o.id}" value="${safeName}" ${isChecked ? 'checked' : ''} style="cursor:pointer;" onchange="toggleUnavailableSelection(${o.id}, this)"> • ${safeName}${vTxt} (${itemQty}x)</label>`;
                    });
                }

                let statusBadgeMap = {
                    'pending': '<span class="online-status-badge online-status-pending">قيد الموافقة</span>',
                    'in_prep': '<span class="online-status-badge online-status-in_prep">قيد الإعداد</span>',
                    'ready': '<span class="online-status-badge online-status-ready">جاهز بالفرع</span>',
                    'outside': '<span class="online-status-badge online-status-outside">🚗 وصل بالخارج</span>',
                    'awaiting_customer_approval': '<span class="online-status-badge online-status-awaiting_customer_approval">⚠️ بانتظار موافقة الزبون</span>'
                };

                let badgeMarkup = statusBadgeMap[o.status] || escapeHtml(o.status);

                tbody.innerHTML += `
                    <tr>
                        <td><strong>#${escapeHtml(o.id)}</strong></td>
                        <td><strong>${escapeHtml(o.customer_name)}</strong></td>
                        <td dir="ltr">${escapeHtml(o.customer_phone)}</td>
                        <td style="font-size:11px;">${carInfo}</td>
                        <td style="color:var(--pos-orange); font-weight:bold;">${escapeHtml(o.pickup_time)}</td>
                        <td style="font-size:11px;">${itemsHtml}</td>
                        <td style="color:var(--pos-green); font-weight:bold;">${parseFloat(o.total_amount).toFixed(3)}${OMR_SYM_HTML}${o.payment_status === 'paid' ? `<br><span style="background:#DCFCE7;color:#0F754C;border-radius:6px;padding:2px 6px;font-size:11px;white-space:nowrap">💳 مدفوع ${parseFloat(o.pay_amount || 0).toFixed(3)}</span>` : (o.payment_status === 'awaiting' ? `<br><button type="button" onclick="posPayCheck(${parseInt(o.id)}, this)" style="background:#FEF3C7;color:#92400E;border:1px solid #FCD34D;border-radius:6px;padding:2px 6px;font-size:11px;cursor:pointer">⏳ تحقق من الدفع</button>` : '')}</td>
                        <td>${badgeMarkup}</td>
                        <td style="text-align:center; white-space:nowrap;">
                            <button type="button" class="btn-recall-order" data-order='${escapeHtml(JSON.stringify(o))}' onclick='recallOnlineOrderToCashierCartFromAttr(this)'>استدعاء</button>
                            <button type="button" class="btn-ready-order" data-order='${escapeHtml(JSON.stringify(o))}' onclick="acceptPrintAndReadyOnlineOrderFromAttr(this)">قبول وطباعة ✅</button>
                            <button type="button" class="btn-reprint-online" data-order='${escapeHtml(JSON.stringify(o))}' onclick='executeOnlineOrderOfficialPrintFromAttr(this, "${escapeHtml(carInfo)}")'>طباعة 🖨️</button>
                            <button type="button" class="btn-quick-exp-head" style="background:#FFF7ED; color:#9A3412; border-color:#FDBA74;" onclick="submitUnavailableItemsForOrder(${o.id})">إبلاغ نقص ⚠️</button>
                            ${(CURRENT_USER_ROLE_STR === 'executive' || CURRENT_USER_ROLE_STR === 'branch_manager') ? `<button type="button" class="btn-cancel-reservation" onclick="voidOnlineOrderInline(${o.id})">شطب</button>` : ''}
                        </td>
                    </tr>
                `;
            });
        }
    });
}

function recallOnlineOrderToCashierCartFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-order');
        const orderObj = JSON.parse(rawJson);

        document.getElementById('posCustomerName').value = orderObj.customer_name;
        document.getElementById('posCustomerPhone').value = orderObj.customer_phone;
        document.getElementById('recalledOnlineOrderHiddenID').value = orderObj.id;

        let onlineWalletDed = parseFloat(orderObj.wallet_deduction || 0);
        const inpDeduction = document.getElementById('inpWalletDeductionAmount');

        if (onlineWalletDed > 0) {
            isRecalledOnlineOrderWithDiscount = true;
            if (inpDeduction) {
                inpDeduction.value = onlineWalletDed.toFixed(3);
                inpDeduction.readOnly = true;
                inpDeduction.style.backgroundColor = "#E2E8F0";
            }
        } else {
            isRecalledOnlineOrderWithDiscount = false;
            if (inpDeduction) {
                inpDeduction.value = "";
                inpDeduction.readOnly = false;
                inpDeduction.style.backgroundColor = "#F0FDF4";
            }
        }

        if (orderObj.payment_status === 'paid') {
            // 💳 مدفوع إلكترونياً عبر بوابة الفرع: يُسجَّل كدفع بالبطاقة ولا يُحصَّل مرة ثانية
            const vr = document.querySelector('input[name="payment_method_pos"][value="visa"]'); if (vr) vr.checked = true; try { posSplitToggle(); } catch (e) {}
            fireSayyarCustomAlert('💳 هذا الطلب مدفوع إلكترونياً (' + parseFloat(orderObj.pay_amount || 0).toFixed(3) + ') — لا تحصّل من الزبون، فقط أغلق الفاتورة.', 'success');
        }
        if (parseInt(orderObj.table_number) > 0) {
            // 🍽️ طلب من الطاولة بـ QR
            document.getElementById('orderTypeTable').checked = true;
            toggleOrderTypeFields('table');
            document.getElementById('posTableNumber').value = parseInt(orderObj.table_number);
        } else if (orderObj.car_plate || orderObj.car_model) {
            document.getElementById('orderTypeCar').checked = true;
            toggleOrderTypeFields('car');
            document.getElementById('carPlateNumber').value = orderObj.car_plate || '';
            document.getElementById('carModelType').value = orderObj.car_model || '';
            document.getElementById('carColor').value = orderObj.car_color || '';
        }

        customerInvoiceCartItemsPool = [];
        let items = JSON.parse(orderObj.cart_details);
        if (Array.isArray(items)) {
            items.forEach(ci => {
                let parsedQty = parseInt(ci.quantity || ci.qty || 1);
                let parsedPrice = parseFloat(ci.price || ci.sale_price || 0);

                customerInvoiceCartItemsPool.push({
                    product_id: parseInt(ci.product_id || 0),
                    product_name: ci.product_name, price: parsedPrice, quantity: parsedQty,
                    vessel_inventory_id: ci.vessel_inventory_id || 0, vessel_name: ci.vessel_name || "بدون وعاء", variant_name: ci.variant_name || '', variant_mix: ci.variant_mix || null,
                    selected_addons_with_qty: ci.selected_addons_with_qty || (ci.selected_addons ? ci.selected_addons.reduce((o, key) => ({...o, [key]: 1}), {}) : {}),
                    reward_points_per_unit: ci.reward_points_per_unit || 0
                });
            });
        }

        checkCustomerLoyaltyWalletLive(orderObj.customer_phone);
        renderCustomerCartDOMRows(); closeCustomModalView('posOnlineOrdersQueryModal');
        document.getElementById('recallActiveAlertBanner').style.display = 'block';
    } catch(e){
        console.error("Failed to parse online order", e);
    }
}

function executeOnlineOrderOfficialPrintFromAttr(btnEl, carInfo) {
    try {
        const rawJson = btnEl.getAttribute('data-order');
        const o = JSON.parse(rawJson);
        let cartItemsArr = [];
        try { cartItemsArr = JSON.parse(o.cart_details); } catch(e){}

        printReservationReceipt( // 🖨️ من الجوال/الجهاز غير المربوط تُرسل لطابعة الكاشير، ومن كمبيوتر الكاشير تُطبع مباشرة
            String(o.id),
            o.customer_name,
            o.customer_phone,
            carInfo,
            parseFloat(o.total_amount).toFixed(3),
            parseFloat(o.wallet_deduction || 0).toFixed(3),
            parseFloat(o.total_amount).toFixed(3),
            '0',
            cartItemsArr
        );
    } catch(e) {
        console.error("Error in print from attr", e);
        fireSayyarCustomAlert('⚠️ تعذرت الطباعة: ' + e.message, 'error');
    }
}

// ✅ [قبول وطباعة طلب أونلاين] يطبع نسخة المطبخ فوراً وينقل الحالة مباشرة لـ "جاهز" - بدون خطوة موافقة مطبخ وسيطة
function acceptPrintAndReadyOnlineOrderFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-order');
        const o = JSON.parse(rawJson);
        let cartItemsArr = [];
        try { cartItemsArr = JSON.parse(o.cart_details); } catch(e){}

        if (btnEl.dataset.busy === '1') return;
        btnEl.dataset.busy = '1'; const oldTxt = btnEl.innerHTML; btnEl.innerHTML = '⏳ جاري القبول...'; btnEl.disabled = true;
        const info = parseInt(o.table_number) > 0 ? ('🍽️ طاولة ' + parseInt(o.table_number)) : ((o.car_plate || o.car_model) ? ((o.car_plate || '') + ' ' + (o.car_model || '')).trim() : '');
        const restoreBtn = () => { btnEl.dataset.busy = ''; btnEl.disabled = false; btnEl.innerHTML = oldTxt; };
        if (parseInt(o.table_number) > 0) {
            // 🍽️ طلب طاولة: يُحوَّل لقائمة الحجز، يُطبع بون المطبخ، تُغلق النافذة وتُفتح قائمة الحجز
            const fdT = new FormData();
            fdT.append('csrf_token', globalCsrfToken); fdT.append('action_accept_table_online_order', '1'); fdT.append('order_id', o.id);
            fetch('pos.php', { method: 'POST', body: fdT }).then(r => r.json()).then(async data => {
                if (data && data.status === 'fallback') return acceptOnlineOrderAsReady(o, cartItemsArr, info, restoreBtn);
                if (!data || data.status !== 'success') throw new Error((data && data.message) || 'تعذر قبول الطلب');
                fireSayyarCustomAlert(data.message || '✅ تم قبول طلب الطاولة', 'success');
                closeCustomModalView('posOnlineOrdersQueryModal');
                try {
                    await Promise.race([dispatchHoldTickets({ order: 'H' + data.reservation_id, items: cartItemsArr, label: 'طاولة ' + parseInt(o.table_number), cname: o.customer_name || '', info: info, staff: data.staff || '', approved_by: POS_STAFF_NAME }), new Promise(r => setTimeout(r, 12000))]);
                } catch (pe) { console.error('table accept print', pe); }
                try { sessionStorage.setItem('posOpenReservationsAfterLoad', '1'); } catch (e) {}
                location.reload();
            }).catch(err => {
                fireSayyarCustomAlert('⚠️ ' + (err && err.message ? err.message : 'تعذر الاتصال بالسيرفر') + ' — حاول مرة أخرى.', 'error');
                restoreBtn();
            });
            return;
        }
        acceptOnlineOrderAsReady(o, cartItemsArr, info, restoreBtn);
    } catch(e) {
        console.error("Error accepting online order", e);
        fireSayyarCustomAlert('⚠️ تعذر قبول الطلب: ' + e.message, 'error');
    }
}
function acceptOnlineOrderAsReady(o, cartItemsArr, info, restoreBtn) {
    {
        // ✅ أولاً نقبل الطلب في السيرفر (لا يتوقف القبول على نجاح الطباعة)
        const fd = new FormData();
        fd.append('csrf_token', globalCsrfToken); fd.append('action_update_online_order_status', '1');
        fd.append('order_id', o.id); fd.append('target_status', 'ready');
        fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(data => {
            if (!data || data.status !== 'success') throw new Error((data && data.message) || 'تعذر قبول الطلب');
            fireSayyarCustomAlert('✅ تم قبول الطلب #' + o.id + ' وإرساله للطباعة.', 'success');
            // 🖨️ ثم الطباعة: جهاز مربوط بالطابعة يطبع مباشرة، والجوال/الجهاز غير المربوط يرسلها لكمبيوتر الكاشير
            const st = getLocalPrinterSettings();
            const direct = st && (st.method === 'local_bridge' || st.method === 'rawbt');
            try {
                if (!direct && (SAYYAR_IS_MOBILE || !st || st.method !== 'browser')) {
                    sayyarQueueTickets({ order: o.id, items: cartItemsArr, label: 'طلب أونلاين', cname: o.customer_name || '', info: info, staff: '', approved_by: POS_STAFF_NAME })
                        .then(r => { if (!(r && r.status === 'success')) fireSayyarCustomAlert('⚠️ قُبل الطلب لكن تعذر إرساله للطباعة. استخدم زر طباعة 🖨️.', 'error'); });
                } else {
                    SAYYAR_TICKET_STAFF = ''; SAYYAR_TICKET_APPROVER = POS_STAFF_NAME; // البون يُبنى فوراً داخل الدالة
                    try { printKitchenTicketOnly(o.id, cartItemsArr, 'طلب أونلاين', o.customer_name || '', info); } finally { SAYYAR_TICKET_STAFF = null; SAYYAR_TICKET_APPROVER = null; }
                }
            } catch (pe) { console.error('online accept print', pe); fireSayyarCustomAlert('⚠️ قُبل الطلب لكن تعذرت الطباعة: ' + pe.message, 'error'); }
            lastOnlineOrdersRenderSig = ''; fetchLiveOnlineOrdersQueue();
        }).catch(err => {
            fireSayyarCustomAlert('⚠️ ' + (err && err.message ? err.message : 'تعذر الاتصال بالسيرفر') + ' — حاول مرة أخرى.', 'error');
            restoreBtn();
        });
    }
}

// 🖨️ [طباعة نسخة المطبخ فقط] بدون طباعة إيصال الكاشير المالي، تُستخدم عند قبول طلب أونلاين وإرساله للمطبخ
const POS_STAFF_NAME = <?php echo json_encode($pos_staff_name, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>; // 👤 الموظف الحالي (يُطبع على بونات المطبخ والنادل)
// 🎯 موقع إعداد الصنف من بطاقة المنتج نفسها (طلبات الطاولة والأونلاين لا تحمل موقع الإعداد)، وإلا ما في الصنف، وإلا المطبخ
const SAYYAR_PREP_MAP = <?php echo json_encode((object)($prep_station_map ?? []), JSON_HEX_TAG); ?>;
const SAYYAR_PREP_NAMES = <?php echo json_encode((object)($prep_station_names ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>; // للطلبات القديمة بلا رقم منتج: الاسم قبل « — الصنف»
function sayyarStation(i) {
    const pid = i ? parseInt(i.product_id || 0) : 0;
    if (pid > 0 && SAYYAR_PREP_MAP[pid]) return SAYYAR_PREP_MAP[pid];
    const nm = String((i && i.product_name) || '').split(' — ')[0].trim();
    if (pid <= 0 && nm && SAYYAR_PREP_NAMES[nm]) return SAYYAR_PREP_NAMES[nm];
    return (i && i.prep_station === 'waiter') ? 'waiter' : 'kitchen';
}
let SAYYAR_TICKET_STAFF = null; // عند طباعة بونات جهاز آخر (طابور الطباعة) نستخدم اسم موظف ذلك الجهاز
let SAYYAR_TICKET_APPROVER = null; // 🌐 طلب أونلاين: اسم الموظف الذي وافق على الطلب (يُطبع بعد الأصناف)
// 👤 سطر الموظف بعد الأصناف: «استلم الطلب» للطلب العادي، و«وافق على الطلب» للطلب الأونلاين
function sayyarTicketStaffBlocks() {
    const staffName = (SAYYAR_TICKET_STAFF !== null) ? SAYYAR_TICKET_STAFF : POS_STAFF_NAME;
    const out = [];
    if (SAYYAR_TICKET_APPROVER) {
        out.push({ t: 'kv', k: 'وافق على الطلب', v: SAYYAR_TICKET_APPROVER, size: 22, weight: 800 });
        if (staffName && staffName !== SAYYAR_TICKET_APPROVER) out.push({ t: 'kv', k: 'أرسل الطلب', v: staffName, size: 20 });
    } else if (staffName) {
        out.push({ t: 'kv', k: 'استلم الطلب', v: staffName, size: 22, weight: 800 });
    }
    return out;
}
const HOLD_TICKET_MODE = <?php echo json_encode($hold_ticket_mode); ?>; // separate | merged (من صفحة الطابعات)

// 🧾 نسخة الكاشير/النادل للطلب المعلّق (ليست فاتورة): كل الأصناف الجديدة بأسعارها
function buildHoldCopyBlocks(title, orderId, cName, info, items, liveTimeStr) {
    const b = buildStationTicketBlocks(title, orderId, cName, info, [], liveTimeStr, { noStaff: true });
    b.pop(); // نزيل خط النهاية لنضيف الأصناف بالأسعار
    let total = 0;
    (items || []).forEach(item => {
        const q = parseInt(item.quantity || item.qty || 1), line = parseFloat(item.price || 0) * q; total += line;
        const vText = (item.vessel_name && item.vessel_name !== 'بدون وعاء') ? (' [' + item.vessel_name + ']') : '';
        const st = sayyarStation(item) === 'waiter' ? ' (نادل)' : ' (مطبخ)';
        b.push({ t: 'item', name: (item.product_name || '') + vText + st, en: sayyarProductEn(item), qty: q, total: line.toFixed(3), money: true, size: 24, sub: sayyarItemAddonsList(item) });
    });
    b.push({ t: 'line', thick: true });
    b.push({ t: 'kv', k: 'المجموع', v: total.toFixed(3), money: true, size: 24, weight: 800 });
    b.push({ t: 'text', text: 'طلب معلّق — ليست فاتورة', size: 18, align: 'center' });
    sayyarTicketStaffBlocks().forEach(x => b.push(x));
    return b;
}
function buildHoldJobs(p) {
    SAYYAR_TICKET_STAFF = (p && typeof p.staff === 'string') ? p.staff : '';
    SAYYAR_TICKET_APPROVER = (p && typeof p.approved_by === 'string' && p.approved_by) ? p.approved_by : null;
    try { return buildHoldJobsInner(p); } finally { SAYYAR_TICKET_STAFF = null; SAYYAR_TICKET_APPROVER = null; }
}
function buildHoldJobsInner(p) {
    const t = new Date().toLocaleString('ar-OM', { hour12: true });
    if (p.kind === 'paid') { // 🧾 فاتورة دُفعت من الجوال ← تُطبع على طابعة الكاشير مع QR الفاتورة الإلكترونية
        const oid = String(p.order);
        if (p.einv) { window.SAYYAR_EINV = window.SAYYAR_EINV || {}; window.SAYYAR_EINV[oid] = p.einv; }
        if (p.inv_url) { window.SAYYAR_INVOICE_URLS = window.SAYYAR_INVOICE_URLS || {}; window.SAYYAR_INVOICE_URLS[oid] = p.inv_url; }
        if (p.sdisc) { window.SAYYAR_STAFF_DISC_BY_ORDER = window.SAYYAR_STAFF_DISC_BY_ORDER || {}; window.SAYYAR_STAFF_DISC_BY_ORDER[oid] = p.sdisc; }
        const pj = [{ target: 'cashier', title: 'فاتورة الكاشير', blocks: buildCashierReceiptBlocks(oid, p.cname || '', p.phone || '', p.info || '---', p.items || [], p.gross || '0', p.wallet || '0.000', p.net || p.gross || '0', t, p.pay || null) }];
        const un = sayyarUnsentItems(p.items || []);
        const pk = un.filter(i => sayyarStation(i) === 'kitchen'), pw = un.filter(i => sayyarStation(i) === 'waiter');
        if (pk.length) pj.push({ target: 'kitchen', title: 'بون المطبخ', blocks: buildStationTicketBlocks('بون المطبخ', oid, p.cname || '', p.info || '', pk, t) });
        if (pw.length) pj.push({ target: 'waiter', title: 'بون النادل', blocks: buildStationTicketBlocks('بون النادل', oid, p.cname || '', p.info || '', pw, t) });
        return pj;
    }
    if (p.kind === 'reprint') { // 🖨️ إعادة طباعة فاتورة مدفوعة من صفحة الفواتير ← نسخة على طابعة الكاشير فقط (بلا بونات ولا درج)
        const oid = String(p.order);
        if (p.einv) { window.SAYYAR_EINV = window.SAYYAR_EINV || {}; window.SAYYAR_EINV[oid] = p.einv; }
        if (p.inv_url) { window.SAYYAR_INVOICE_URLS = window.SAYYAR_INVOICE_URLS || {}; window.SAYYAR_INVOICE_URLS[oid] = p.inv_url; }
        if (p.sdisc) { window.SAYYAR_STAFF_DISC_BY_ORDER = window.SAYYAR_STAFF_DISC_BY_ORDER || {}; window.SAYYAR_STAFF_DISC_BY_ORDER[oid] = p.sdisc; }
        const rb = buildCashierReceiptBlocks(oid, p.cname || '', p.phone || '', p.info || '---', p.items || [], p.gross || '0', p.wallet || '0.000', p.net || p.gross || '0', p.date || t, p.pay || null);
        const gift = parseFloat(p.gift || 0);
        if (gift > 0) { const ix = rb.findIndex(x => x.k === 'الصافي / Total'); rb.splice(ix < 0 ? rb.length : ix, 0, { t: 'kv', k: 'خصم بطاقة الهدية', v: '-' + gift.toFixed(3), money: true, size: 21 }); }
        rb.unshift({ t: 'text', text: '— نسخة: إعادة طباعة —', size: 22, weight: 800, align: 'center', invert: true });
        rb.push({ t: 'text', text: 'أُعيدت طباعتها: ' + t + (p.by ? ' — ' + p.by : ''), size: 17, align: 'center' });
        return [{ target: 'cashier', title: 'نسخة فاتورة', blocks: rb }];
    }
    if (p.kind === 'receipt') { // فاتورة طلب محجوز طُلبت طباعتها من الجوال ← طابعة الكاشير
        return [{ target: 'cashier', title: 'فاتورة الكاشير', blocks: buildCashierReceiptBlocks(p.order, p.cname || '', p.phone || '', p.info || '---', p.items || [], p.gross || '0', p.wallet || '0.000', p.net || p.gross || '0', t, null) }];
    }
    const items = p.items || [], label = p.label || 'طلب معلّق';
    const k = items.filter(i => sayyarStation(i) === 'kitchen'), w = items.filter(i => sayyarStation(i) === 'waiter');
    const jobs = [];
    if (k.length) jobs.push({ target: 'kitchen', title: 'بون المطبخ', blocks: buildStationTicketBlocks('بون المطبخ - ' + label, p.order, p.cname || '', p.info || '', k, t) });
    if ((p.mode || HOLD_TICKET_MODE) === 'merged') {
        jobs.push({ target: 'cashier', title: 'بون الكاشير والنادل', blocks: buildHoldCopyBlocks('بون الكاشير والنادل - ' + label, p.order, p.cname || '', p.info || '', items, t) });
    } else {
        if (w.length) jobs.push({ target: 'waiter', title: 'بون النادل', blocks: buildStationTicketBlocks('بون النادل - ' + label, p.order, p.cname || '', p.info || '', w, t) });
        jobs.push({ target: 'cashier', title: 'بون الكاشير', blocks: buildHoldCopyBlocks('بون الكاشير - ' + label, p.order, p.cname || '', p.info || '', items, t) });
    }
    return jobs;
}
const SAYYAR_IS_MOBILE = /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);
// 🧾 زر «طباعة» في قائمة الحجز: من الجوال تُرسل الفاتورة لطابعة الكاشير (عبر كمبيوتر الكاشير)، ومن الكمبيوتر تُطبع مباشرة
function printReservationReceipt(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems) {
    if (SAYYAR_IS_MOBILE) {
        sayyarQueueTickets({ kind: 'receipt', order: orderId, cname: cName, phone: cPhone, info: carInfo, gross: grossAmt, wallet: walletDed, net: netAmt, items: cartItems || [] })
            .then(r => fireSayyarCustomAlert(r && r.status === 'success' ? '🖨️ أُرسلت الفاتورة لطابعة الكاشير، وستُطبع خلال ثوانٍ.' : '⚠️ تعذر إرسال الفاتورة للطباعة.', r && r.status === 'success' ? 'success' : 'error'));
        return;
    }
    executeSilentThermalRoutingPrint(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems);
}
// يطبع بونات التعليق على هذا الجهاز إن كان مربوطاً بطابعة، وإلا يرسلها لطابور الطباعة ليطبعها كمبيوتر الكاشير
function dispatchHoldTickets(p) {
    const st = getLocalPrinterSettings();
    if (st && (st.method === 'local_bridge' || st.method === 'rawbt')) {
        return SayyarPrint.printJobs(buildHoldJobs(p)).catch(err => { notifyPrintFailure(err); return sayyarQueueTickets(p); });
    }
    if (SAYYAR_IS_MOBILE || !st || st.method !== 'browser') return sayyarQueueTickets(p);
    // كمبيوتر بطباعة المتصفح: بون المطبخ كالسابق
    return printKitchenTicketOnly(p.order, p.items, p.label, p.cname, p.info);
}
function sayyarQueueTickets(p) {
    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken); fd.append('action_print_queue_add', '1');
    fd.append('payload', JSON.stringify(Object.assign({ mode: HOLD_TICKET_MODE }, p)));
    return fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).catch(() => null);
}
// 🧾 إعادة طباعة فاتورة مدفوعة: على طابعة هذا الجهاز إن كان مربوطاً، وإلا تُرسل لطابور كمبيوتر الكاشير
function openReprintInvoicesModal() { openCustomModalView('reprintInvoicesModal'); const i = document.getElementById('reprintSearchInput'); if (i) i.value = ''; loadReprintInvoices(); }
function loadReprintInvoices() {
    const zone = document.getElementById('reprintListZone'); zone.textContent = 'جاري التحميل...';
    const fd = new FormData(); fd.append('csrf_token', globalCsrfToken); fd.append('action_reprint_list', '1'); fd.append('q', (document.getElementById('reprintSearchInput') || {}).value || '');
    fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
        if (!d || d.status !== 'success') { zone.textContent = (d && d.message) || 'تعذر التحميل.'; return; }
        renderReprintWindow(d);
        if (!d.rows.length) { zone.textContent = 'لا توجد فواتير مدفوعة مطابقة في هذا الفرع ضمن المسموح لك.'; return; }
        zone.innerHTML = d.rows.map(r => `<div style="display:flex; align-items:center; gap:8px; padding:8px; border:1px solid #E5E7EB; border-radius:8px; margin-bottom:6px;">
            <div style="flex:1; min-width:0;"><b>#${r.id}</b>${r.einv ? ' <small style="color:#666">(' + escapeHtml(r.einv) + ')</small>' : ''} · <span dir="ltr">${escapeHtml(r.time)}</span><br>
            <small style="color:#555">${escapeHtml(r.cname || '')}${r.phone ? ' · <span dir="ltr">' + escapeHtml(r.phone) + '</span>' : ''} · ${escapeHtml(payMethodLabel(r.pay) || r.pay || '')}</small></div>
            <b style="white-space:nowrap">${escapeHtml(r.total)}</b>
            <button type="button" onclick="reprintPaidInvoice(${parseInt(r.id)}, this)" style="background:#334155; color:#FFF; border:none; border-radius:8px; padding:7px 10px; font-weight:700; cursor:pointer; white-space:nowrap;"><i class="bi bi-printer"></i> طباعة</button></div>`).join('');
    }).catch(() => { zone.textContent = 'تعذر الاتصال.'; });
}
const REPRINT_COUNT_CHOICES = <?php require_once __DIR__ . '/invoice_reprint_lib.php'; echo json_encode(INVR_COUNT_CHOICES); ?>;
function renderReprintWindow(d) {
    const z = document.getElementById('reprintWindowZone'); if (!z) return;
    if (d.is_exec) {
        z.innerHTML = '<i class="bi bi-list-ol"></i> <b>الكاشير يعيد طباعة آخر</b> <select id="reprintCountSelect" onchange="saveReprintCount(this.value)" style="padding:5px; border-radius:6px; border:1px solid #CBD5E1; font-family:inherit; font-weight:700;">'
            + REPRINT_COUNT_CHOICES.map(c => '<option value="' + c + '"' + (+c === +d.count ? ' selected' : '') + '>' + c + '</option>').join('') + '</select> <b>فواتير</b> في فرعه'
            + '<br><small style="color:#666">الأقدم منها لا تظهر له، ويعيد طباعتها مدير الفرع أو المدير التنفيذي بلا حد.</small>';
    } else if (d.is_mgr) {
        z.innerHTML = '<i class="bi bi-shield-check"></i> أنت (مدير الفرع) تعيد طباعة أي فاتورة بلا حد. الكاشير يعيد آخر <b>' + (+d.count) + '</b> فواتير فقط.';
    } else {
        z.innerHTML = '<i class="bi bi-list-ol"></i> يمكنك إعادة طباعة آخر <b>' + (+d.count) + '</b> فواتير في الفرع. الأقدم يعيد طباعتها مدير الفرع أو المدير التنفيذي.';
    }
}
function saveReprintCount(n) {
    const fd = new FormData(); fd.append('csrf_token', globalCsrfToken); fd.append('action_reprint_count', '1'); fd.append('count', n);
    fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
        if (!d || d.status !== 'success') fireSayyarCustomAlert('⚠️ تعذر حفظ العدد.', 'error');
    }).catch(() => fireSayyarCustomAlert('⚠️ تعذر الاتصال.', 'error'));
}
function reprintPaidInvoice(id, btn) {
    if (btn) btn.disabled = true;
    const st0 = getLocalPrinterSettings();
    // طباعة المتصفح: تُفتح النافذة فوراً مع الضغطة حتى لا يحجبها المتصفح، ثم تُحمّل فيها الفاتورة
    const popup = (!SAYYAR_IS_MOBILE && st0 && st0.method === 'browser') ? window.open('', '_blank') : null;
    const fd = new FormData(); fd.append('csrf_token', globalCsrfToken); fd.append('action_reprint_get', '1'); fd.append('id', id);
    fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(async d => {
        if (!d || d.status !== 'success') { if (popup) popup.close(); fireSayyarCustomAlert((d && d.message) || '⚠️ تعذر جلب الفاتورة.', 'error'); return; }
        const st = st0;
        if (st && (st.method === 'local_bridge' || st.method === 'rawbt')) {
            try { await SayyarPrint.printJobs(buildHoldJobs(d.payload)); fireSayyarCustomAlert('🖨️ طُبعت نسخة الفاتورة #' + id + '.', 'success'); }
            catch (e) { notifyPrintFailure(e); }
        } else if (!SAYYAR_IS_MOBILE && st && st.method === 'browser') {
            if (popup) popup.location.href = d.payload.inv_url; else window.open(d.payload.inv_url, '_blank'); // طباعة المتصفح: تُفتح الفاتورة لطباعتها
        } else {
            const r = await sayyarQueueTickets(d.payload);
            fireSayyarCustomAlert(r && r.status === 'success' ? '🖨️ أُرسلت نسخة الفاتورة #' + id + ' لطابعة الكاشير.' : '⚠️ تعذر إرسال الفاتورة للطباعة.', r && r.status === 'success' ? 'success' : 'error');
        }
    }).catch(() => { if (popup) popup.close(); fireSayyarCustomAlert('⚠️ تعذر الاتصال.', 'error'); }).finally(() => { if (btn) btn.disabled = false; });
}
// 🖨️ كمبيوتر الكاشير المربوط ببرنامج الطباعة يسحب بونات الأجهزة الأخرى (الجوال) ويطبعها كل 5 ثوانٍ
let sayyarQueueBusy = false;
function sayyarPollPrintQueue() {
    const st = getLocalPrinterSettings();
    if (!st || st.method !== 'local_bridge' || sayyarQueueBusy) return;
    sayyarQueueBusy = true;
    const fd = new FormData(); fd.append('csrf_token', globalCsrfToken); fd.append('action_print_queue_claim', '1');
    fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(async data => {
        for (const job of (data && data.jobs) || []) {
            let ok = false;
            try { await SayyarPrint.printJobs(buildHoldJobs(job.payload || {})); ok = true; } catch (e) { console.warn('queue print failed', e); }
            const d = new FormData(); d.append('csrf_token', globalCsrfToken); d.append('action_print_queue_done', '1'); d.append('id', job.id); if (ok) d.append('ok', '1');
            await fetch('pos.php', { method: 'POST', body: d }).catch(() => {});
        }
    }).catch(() => {}).finally(() => { sayyarQueueBusy = false; });
}
document.addEventListener('DOMContentLoaded', function () { setTimeout(sayyarPollPrintQueue, 2000); setInterval(sayyarPollPrintQueue, 5000); });

// 🍳 الأصناف التي لم تُرسل للمطبخ بعد (sent_qty = ما طُبع سابقاً عند تعليق الطلب)
function sayyarUnsentItems(items) {
    return (items || []).map(it => {
        const q = parseInt(it.quantity || it.qty || 1) - parseInt(it.sent_qty || 0);
        return q > 0 ? Object.assign({}, it, { quantity: q }) : null;
    }).filter(Boolean);
}

function printKitchenTicketOnly(orderId, cartItems, label, cName, info) {
    label = label || 'طلب أونلاين';
    const st = getLocalPrinterSettings();
    if (st && (st.method === 'local_bridge' || st.method === 'rawbt')) {
        const liveTimeStr = new Date().toLocaleString('ar-OM', { hour12: true });
        const all = cartItems || [];
        const kItems = all.filter(item => sayyarStation(item) === 'kitchen');
        const wItems = all.filter(item => sayyarStation(item) === 'waiter');
        const jobs = [];
        if (kItems.length) jobs.push({ target: 'kitchen', title: 'بون المطبخ', blocks: buildStationTicketBlocks('بون المطبخ - ' + label, orderId, cName || '', info || '', kItems, liveTimeStr) });
        if (wItems.length) jobs.push({ target: 'waiter', title: 'بون النادل', blocks: buildStationTicketBlocks('بون النادل - ' + label, orderId, cName || '', info || '', wItems, liveTimeStr) });
        return SayyarPrint.printJobs(jobs).catch(err => {
            notifyPrintFailure(err);
            if (st.fallback_browser) legacyKitchenOnlyPrint(orderId, all.filter(item => sayyarStation(item) === 'kitchen'));
        });
    }
    const kOnly = (cartItems || []).filter(item => sayyarStation(item) === 'kitchen');
    if (kOnly.length) legacyKitchenOnlyPrint(orderId, kOnly);
    return new Promise(r => setTimeout(r, 1500)); // مهلة لنافذة طباعة المتصفح قبل إعادة تحميل الصفحة
}

function legacyKitchenOnlyPrint(orderId, cartItems) {
    let kitchenIframe = document.getElementById('sayyarKitchenSilentPrinterIframe');
    let liveTimeStr = new Date().toLocaleString('ar-OM', { hour12: true });

    let kitchenItemsMarkup = "";
    (cartItems || []).forEach(item => {
        let vHint = item.vessel_name && item.vessel_name !== "بدون وعاء" ? ` [🥤 ${escapeHtml(item.vessel_name)}]` : "";
        let qVal = parseInt(item.quantity || item.qty || 1);
        kitchenItemsMarkup += `• ${escapeHtml(item.product_name)}${vHint} (الكمية: ${qVal})\n<br>` + (sayyarProductEn(item) ? `<span dir="ltr" style="display:block; font-size:13px; margin:0 12px 2px 0;">${escapeHtml(sayyarProductEn(item))}</span>` : '') + (item.notes ? `<span style="display:inline-block; border:2px solid #000; padding:1px 6px; margin:2px 10px 4px 0;">📝 ${escapeHtml(item.notes)}</span><br>` : '');
    });

    let kitchenHtml = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <style>
                @page { size: 80mm auto; margin: 0; }
                body { 
                    font-family:'Tajawal',sans-serif; direction:rtl; text-align:center; color:#000; background:#FFF; 
                    font-size:14px; font-weight:bold; margin:0; padding:30mm 5px 40mm; height:auto; min-height:0; line-height:1.4; /* 3 سم قبل الترويسة و4 سم بعد آخر سطر */ 
                }
                .receipt-header-row { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #000; padding-bottom: 6px; margin-bottom: 6px; text-align: right; }
                .receipt-corner-logo { width: 50px; height: 50px; object-fit: cover; border-radius: 8px; border: 1px solid #000; }
                .branch-badge { font-size:13px; font-weight:bold; background:#000; color:#FFF; padding:2px 8px; border-radius:4px; display:inline-block; margin:2px 0; }
                .online-badge { font-size:12px; font-weight:bold; background:var(--pos-blue,#1D4ED8); color:#FFF; padding:2px 8px; border-radius:4px; display:inline-block; margin:4px 0; }
                @media print { body { width:100%; } }
            </style>
        </head>
        <body>
            <div class="receipt-header-row">
                <img src="logo_cup.png" class="receipt-corner-logo" alt="شعار">
                <div style="flex-grow: 1; padding-right: 8px;">
                    <h3 style="margin:0; font-size:18px;">${GLOBAL_COMPANY_NAME_STR}</h3>
                    <div><span class="branch-badge">📍 فرع: ${CURRENT_BRANCH_NAME_STR}</span></div>
                    <div style="font-size:12px; margin-top:2px;">بون تجهيز المطبخ ☕ (طلب أونلاين)</div>
                </div>
            </div>
            <div style="text-align:right; font-size:13px; border-bottom:2px solid #000; padding-bottom:5px; margin-bottom:6px;">
                <strong>رقم الطلب: #${escapeHtml(orderId)}</strong><br> الوقت: ${liveTimeStr}
            </div>
            <div style="text-align:right; margin-top:8px; font-size:14px; line-height:1.6;">${kitchenItemsMarkup}</div>
            <script>window.onload=function(){window.print();};<\/script>
        </body>
        </html>
    `;

    try {
        let kDoc = kitchenIframe.contentWindow.document; kDoc.open(); kDoc.write(kitchenHtml); kDoc.close();
    } catch(e) { console.log("Kitchen-Only Print Active", e); }
}

// 🖨️ ======================================================================
// [محرك الطباعة الحرارية v2] — راجع sayyar_print.js وصفحة printer_settings.php
// الإيصال يُرسم كصورة (عربي سليم + شعار + QR) ويُرسل صامتاً إلى:
//   • برنامج الطباعة المحلي (طابعات الكابل والواي فاي) مع توزيع المطبخ/النادل تلقائياً
//   • أو تطبيق RawBT على أندرويد
// وإن كان الجهاز على "طباعة المتصفح" تُستخدم الطريقة القديمة بالأسفل.
// ======================================================================
function getLocalPrinterSettings() { return (window.SayyarPrint ? SayyarPrint.getSettings() : null); }

// رمز الريال العُماني الرسمي لإيصال المتصفح
const RIAL_RECEIPT_HTML = '<img src="Ro/RO.svg" alt="" style="height:0.95em; width:auto; vertical-align:-0.12em; margin:0 3px;">';

const PAYMENT_METHOD_LABELS = { cash: 'نقدي', visa: 'فيزا / بطاقة', bank: 'تحويل بنكي', split: 'مقسّم' };
// 🔀 الدفع المقسّم يصل للطباعة بصيغة split|نقد|فيزا|تحويل
function payMethodParts(pm) {
    if (typeof pm !== 'string' || pm.indexOf('split|') !== 0) return null;
    const a = pm.split('|'); return { cash: parseFloat(a[1]) || 0, visa: parseFloat(a[2]) || 0, bank: parseFloat(a[3]) || 0 };
}
function payMethodLabel(pm) {
    const p = payMethodParts(pm);
    if (!p) return PAYMENT_METHOD_LABELS[pm] || '';
    const out = []; if (p.cash > 0.0005) out.push('نقدي ' + p.cash.toFixed(3)); if (p.visa > 0.0005) out.push('فيزا ' + p.visa.toFixed(3)); if (p.bank > 0.0005) out.push('تحويل ' + p.bank.toFixed(3));
    return 'مقسّم: ' + out.join(' + ');
}
function payMethodHasCash(pm) { const p = payMethodParts(pm); return p ? p.cash > 0.0005 : pm === 'cash'; }
function sayyarEinv(id) { return (window.SAYYAR_EINV || {})[String(id)] || null; }

function sayyarItemAddonsList(item) {
    let out = [];
    if (item.selected_addons_with_qty && typeof item.selected_addons_with_qty === 'object') {
        for (let aName in item.selected_addons_with_qty) out.push('+ ' + aName + ' (' + item.selected_addons_with_qty[aName] + 'x)');
    }
    if (item.notes) out.push('ملاحظة: ' + item.notes);
    return out;
}

function buildCashierReceiptBlocks(orderId, cName, cPhone, carInfo, cartItems, grossAmt, walletDed, netAmt, liveTimeStr, paymentMethod) {
    const st = SayyarPrint.getSettings();
    const b = [];
    if (st.print_logo && window.CAFE_OWN_LOGO !== false) b.push({ t: 'image', src: 'logo_cup.png', w: 130 });
    b.push({ t: 'text', text: GLOBAL_COMPANY_NAME_STR || 'شاي سيّار', size: 34, weight: 800, align: 'center' });
    if (GLOBAL_COMPANY_NAME_EN_STR) b.push({ t: 'text', text: GLOBAL_COMPANY_NAME_EN_STR, size: 20, align: 'center', dir: 'ltr' });
    if (CURRENT_BRANCH_NAME_STR) b.push({ t: 'text', text: 'فرع ' + CURRENT_BRANCH_NAME_STR + (CURRENT_BRANCH_NAME_EN_STR ? ' / ' + CURRENT_BRANCH_NAME_EN_STR : ''), size: 21, align: 'center', invert: true });
    b.push({ t: 'text', text: 'فاتورة ضريبية / Tax Invoice', size: 20, align: 'center' });
    b.push({ t: 'line' });
    if (GLOBAL_CR_NUMBER_STR) b.push({ t: 'kv', k: 'السجل التجاري C.R', v: GLOBAL_CR_NUMBER_STR, size: 19 });
    const einv = (window.SAYYAR_EINV || {})[String(orderId)];
    const vatNo = einv ? einv.vatin : GLOBAL_VAT_NUMBER_STR;
    if (vatNo) b.push({ t: 'kv', k: 'الرقم الضريبي VAT', v: vatNo, size: 19 });
    if (CURRENT_BRANCH_PHONE_STR) b.push({ t: 'kv', k: 'الهاتف', v: CURRENT_BRANCH_PHONE_STR, size: 19 });
    b.push({ t: 'line', dashed: true });
    if (einv) {
        b.push({ t: 'kv', k: 'رقم الفاتورة', v: einv.number, size: 26, weight: 800 });
        b.push({ t: 'kv', k: 'رقم الطلب', v: '#' + orderId, size: 19 });
    } else b.push({ t: 'kv', k: 'رقم الفاتورة', v: '#' + orderId, size: 26, weight: 800 });
    b.push({ t: 'kv', k: 'التاريخ', v: liveTimeStr, size: 19 });
    if (cName) b.push({ t: 'kv', k: 'العميل', v: cName, size: 20 });
    if (cPhone) b.push({ t: 'kv', k: 'الهاتف', v: cPhone, size: 20 });
    if (carInfo && carInfo !== '---') b.push({ t: 'text', text: (/طاولة/.test(carInfo) ? '' : 'المركبة: ') + carInfo, size: 20 });
    if (paymentMethod && payMethodLabel(paymentMethod)) b.push({ t: 'kv', k: 'طريقة الدفع', v: payMethodLabel(paymentMethod), size: 20 });
    b.push({ t: 'line' });
    (cartItems || []).forEach(item => {
        const uPrice = parseFloat(item.price || 0);
        const qVal = parseInt(item.quantity || item.qty || 1);
        const vText = (item.vessel_name && item.vessel_name !== 'بدون وعاء') ? (' [' + item.vessel_name + ']') : '';
        const sub = [uPrice.toFixed(3) + ' × ' + qVal].concat(sayyarItemAddonsList(item));
        b.push({ t: 'item', name: (item.product_name || '') + vText, qty: qVal, total: (uPrice * qVal).toFixed(3), money: true, sub: sub });
    });
    b.push({ t: 'line', thick: true });
    b.push({ t: 'kv', k: 'الإجمالي / Subtotal', v: parseFloat(grossAmt).toFixed(3), money: true, size: 21 });
    const sdInfo = (window.SAYYAR_STAFF_DISC_BY_ORDER || {})[String(orderId)];
    if (sdInfo && sdInfo.amt > 0) b.push({ t: 'kv', k: 'خصم موظف (' + sdInfo.pct + '%)', v: '-' + parseFloat(sdInfo.amt).toFixed(3), money: true, size: 21 });
    if (parseFloat(walletDed) > 0) b.push({ t: 'kv', k: 'خصم المحفظة', v: '-' + parseFloat(walletDed).toFixed(3), money: true, size: 21 });
    b.push({ t: 'kv', k: 'الصافي / Total', v: parseFloat(netAmt).toFixed(3), money: true, size: 30, weight: 800 });
    if (einv && +einv.rate > 0) {
        b.push({ t: 'line', dashed: true });
        b.push({ t: 'kv', k: 'الإجمالي قبل الضريبة', v: einv.net, money: true, size: 19 });
        b.push({ t: 'kv', k: 'ضريبة القيمة المضافة ' + (+einv.rate) + '%', v: einv.vat, money: true, size: 19 });
        b.push({ t: 'kv', k: 'الإجمالي شامل الضريبة', v: einv.total, money: true, size: 21, weight: 800 });
    }
    b.push({ t: 'line' });
    const invUrl = (window.SAYYAR_INVOICE_URLS || {})[String(orderId)];
    if (einv && einv.show_qr === false) {
        // المدير أخفى QR من الفاتورة المطبوعة (يبقى محفوظاً في السجل)
        if (st.print_qr) b.push({ t: 'qrs', size: 130, items: [{ text: window.location.origin + window.location.pathname.replace('pos.php', 'online_order.php'), label: 'اطلب أونلاين\nOrder Online' }] });
    } else if (einv) {
        // 🧾 QR الفاتورة الإلكترونية حسب مواصفات جهاز الضرائب (TLV Base64)
        // بجانب QR «اطلب أونلاين» وبنفس الحجم
        const eItems = [{ text: einv.qr, label: 'الفاتورة الإلكترونية\nE-Invoice' }];
        if (st.print_qr) eItems.push({ text: window.location.origin + window.location.pathname.replace('pos.php', 'online_order.php'), label: 'اطلب أونلاين\nOrder Online' });
        b.push({ t: 'qrs', size: (einv.qr.length > 320 ? 190 : 150), items: eItems });
    } else if (invUrl || st.print_qr) {
        const onlineUrl = window.location.origin + window.location.pathname.replace('pos.php', 'online_order.php');
        const qrItems = [];
        // 🧾 رابط الفاتورة الإلكترونية يُطبع دائماً في كل فاتورة مدفوعة
        if (invUrl) qrItems.push({ text: invUrl, label: 'الفاتورة الإلكترونية\nE-Invoice' });
        else qrItems.push({ text: 'SAYYAR-ORDER-#' + orderId + '-' + SayyarPrint.decodeEntities(CURRENT_BRANCH_NAME_STR) + '-' + parseFloat(netAmt).toFixed(3) + 'OMR', label: 'تحقق الفاتورة\nVerify Invoice' });
        if (st.print_qr) qrItems.push({ text: onlineUrl, label: 'اطلب أونلاين\nOrder Online' });
        b.push({ t: 'qrs', size: 150, items: qrItems });
    }
    b.push({ t: 'text', text: 'شكراً لزيارتكم ' + (GLOBAL_COMPANY_NAME_STR || 'شاي سيّار'), size: 22, weight: 800, align: 'center' });
    if (GLOBAL_COMPANY_NAME_EN_STR) b.push({ t: 'text', text: 'Thank you for visiting ' + GLOBAL_COMPANY_NAME_EN_STR, size: 18, align: 'center', dir: 'ltr' });
    return b;
}

function buildStationTicketBlocks(stationTitle, orderId, cName, carInfo, items, liveTimeStr, opts) {
    const b = [];
    b.push({ t: 'text', text: GLOBAL_COMPANY_NAME_STR || 'شاي سيّار', size: 24, weight: 800, align: 'center' });
    b.push({ t: 'text', text: stationTitle, size: 30, weight: 800, align: 'center', invert: true });
    if (CURRENT_BRANCH_NAME_STR) b.push({ t: 'text', text: 'فرع ' + CURRENT_BRANCH_NAME_STR, size: 20, align: 'center' });
    b.push({ t: 'line' });
    b.push({ t: 'kv', k: 'رقم الطلب', v: '#' + orderId, size: 32, weight: 800 });
    b.push({ t: 'kv', k: 'الوقت', v: liveTimeStr, size: 20 });
    if (cName) b.push({ t: 'kv', k: 'الزبون', v: cName, size: 22 });
    if (carInfo && /^(🍽️\s*)?طاولة(\s*رقم)?\s*$/.test(String(carInfo).trim())) carInfo = ''; // طاولة بدون رقم: لا نطبع سطراً فارغاً
    if (carInfo && carInfo !== '---') b.push({ t: 'text', text: (/طاولة/.test(carInfo) ? '' : 'المركبة: ') + carInfo, size: 22, weight: 800 });
    b.push({ t: 'line', thick: true });
    (items || []).forEach(item => {
        const qVal = parseInt(item.quantity || item.qty || 1);
        const vText = (item.vessel_name && item.vessel_name !== 'بدون وعاء') ? (' [' + item.vessel_name + ']') : '';
        b.push({ t: 'item', name: (item.product_name || '') + vText, en: sayyarProductEn(item), qty: qVal, size: 28, sub: sayyarItemAddonsList(item) });
    });
    b.push({ t: 'line', thick: true });
    if (!(opts && opts.noStaff)) sayyarTicketStaffBlocks().forEach(x => b.push(x));
    return b;
}

// 🔤 الاسم الإنجليزي للصنف (من السلة أو من بطاقات المنتجات في الصفحة للطلبات المستدعاة)
let sayyarEnNamesCache = null;
function sayyarProductEn(item) {
    if (item && item.name_en) return item.name_en;
    if (!sayyarEnNamesCache) {
        sayyarEnNamesCache = {};
        document.querySelectorAll('.product-item-button[data-prod]').forEach(el => {
            try { const p = JSON.parse(el.getAttribute('data-prod')); if (p && p.id && p.name_en) sayyarEnNamesCache[String(p.id)] = p.name_en; } catch (e) {}
        });
    }
    return (item && sayyarEnNamesCache[String(item.product_id)]) || '';
}

// تنبيه الكاشير عند فشل الطباعة الصامتة (بدون إيقاف عمله)
function notifyPrintFailure(err) {
    const msg = '⚠️ تعذرت الطباعة: ' + (err && err.message ? err.message : err);
    console.error(msg);
    if (typeof fireSayyarCustomAlert === 'function') { try { fireSayyarCustomAlert(msg, 'error'); return; } catch (e) {} }
    alert(msg);
}

function executeSilentThermalRoutingPrint(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems, paymentMethod = null) {
    let liveTimeStr = new Date().toLocaleString('ar-OM', { hour12: true });
    cartItems = cartItems || [];

    // 🎯 [توزيع حسب موقع الإعداد] فصل الأصناف حسب prep_station — ما أُرسل للمطبخ عند تعليق الطلب لا يُطبع مرة ثانية
    const unsentItems = sayyarUnsentItems(cartItems);
    const kitchenItems = unsentItems.filter(item => sayyarStation(item) === 'kitchen');
    const waiterItems = unsentItems.filter(item => sayyarStation(item) === 'waiter');

    // 💰 [فتح الدرج] فقط عند الدفع نقداً فعلياً
    const shouldOpenDrawer = payMethodHasCash(paymentMethod);

    const st = getLocalPrinterSettings();
    // 🧾 [بدون طباعة] في طباعة المتصفح لا يُطبع أي شيء
    if (window.SAYYAR_SKIP_CASHIER_RECEIPT && !(st && (st.method === 'local_bridge' || st.method === 'rawbt'))) return;
    // 🧾 «تأكيد بدون طباعة الفاتورة»: لا تُطبع فاتورة الكاشير، ويُطبع بون المطبخ/النادل ويُفتح الدرج للنقدي
    const skipCashier = !!window.SAYYAR_SKIP_CASHIER_RECEIPT;
    // 📱 الدفع من الجوال (بدون طابعة مربوطة): الفاتورة تُرسل لطابعة الكاشير مع QR الفاتورة الإلكترونية
    if (SAYYAR_IS_MOBILE && !(st && (st.method === 'local_bridge' || st.method === 'rawbt'))) {
        if (skipCashier) return;
        const oid = String(orderId);
        sayyarQueueTickets({ kind: 'paid', order: oid, cname: cName, phone: cPhone, info: carInfo, gross: grossAmt, wallet: walletDed, net: netAmt, pay: paymentMethod, items: cartItems,
            einv: (window.SAYYAR_EINV || {})[oid] || null, inv_url: (window.SAYYAR_INVOICE_URLS || {})[oid] || null, sdisc: (window.SAYYAR_STAFF_DISC_BY_ORDER || {})[oid] || null,
            staff: (typeof POS_STAFF_NAME === 'string' ? POS_STAFF_NAME : '') })
            .then(r => fireSayyarCustomAlert(r && r.status === 'success' ? '🖨️ أُرسلت الفاتورة لطابعة الكاشير.' : '⚠️ تعذر إرسال الفاتورة للطباعة.', r && r.status === 'success' ? 'success' : 'error'));
        return;
    }
    if (st && (st.method === 'local_bridge' || st.method === 'rawbt')) {
        const jobs = skipCashier ? [] : [{ target: 'cashier', title: 'فاتورة الكاشير', openDrawer: shouldOpenDrawer,
                        blocks: buildCashierReceiptBlocks(orderId, cName, cPhone, carInfo, cartItems, grossAmt, walletDed, netAmt, liveTimeStr, paymentMethod) }];
        if (skipCashier && shouldOpenDrawer && st.method === 'local_bridge') { SayyarPrint.agentCall('drawer', {}).catch(() => {}); }
        // «تأكيد بدون طباعة الفاتورة» يوقف كل الطباعة: الفاتورة وبون المطبخ وبون النادل
        if (kitchenItems.length > 0 && !skipCashier) jobs.push({ target: 'kitchen', title: 'بون المطبخ', blocks: buildStationTicketBlocks('بون المطبخ', orderId, cName, carInfo, kitchenItems, liveTimeStr) });
        if (waiterItems.length > 0 && !skipCashier) jobs.push({ target: 'waiter', title: 'بون النادل', blocks: buildStationTicketBlocks('بون النادل', orderId, cName, carInfo, waiterItems, liveTimeStr) });

        if (!jobs.length) return;
        SayyarPrint.printJobs(jobs).catch(err => {
            notifyPrintFailure(err);
            // إن لم تُطبع فاتورة الكاشير نهائياً نفتح طباعة المتصفح كبديل حتى لا يضيع الإيصال
            const failed = err.failedTargets || ['cashier'];
            if (!skipCashier && st.fallback_browser && failed.indexOf('cashier') !== -1) {
                legacyBrowserThermalPrint(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems);
            }
        });
        return;
    }

    legacyBrowserThermalPrint(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems);
}

// 🖥️ [طباعة المتصفح] الطريقة القديمة عبر iframe مخفي ونافذة الطباعة
function legacyBrowserThermalPrint(orderId, cName, cPhone, carInfo, grossAmt, walletDed, netAmt, earnedPoints, cartItems) {
    let liveTimeStr = new Date().toLocaleString('ar-OM', { hour12: true });
    const kitchenItems = sayyarUnsentItems(cartItems).filter(item => sayyarStation(item) === 'kitchen');

    // 🖥️ [الطريقة القديمة الاحتياطية] طباعة عادية بنافذة المتصفح عبر iframe مخفي (تشمل كل الأصناف بكلا النسختين كما كانت سابقاً)
    let cashierIframe = document.getElementById('sayyarCashierSilentPrinterIframe');
    let kitchenIframe = document.getElementById('sayyarKitchenSilentPrinterIframe');

    let itemsMarkup = "";
    cartItems.forEach(item => {
        let uPrice = parseFloat(item.price || 0);
        let qVal = parseInt(item.quantity || item.qty || 1);
        let rowTotal = uPrice * qVal;
        let vText = (item.vessel_name && item.vessel_name !== "بدون وعاء") ? ` [الوعاء: ${escapeHtml(item.vessel_name)}]` : "";

        itemsMarkup += `
            <div style="display:flex; justify-content:space-between; margin-bottom:5px; font-size:14px; font-weight:bold;">
                <span>• ${escapeHtml(item.product_name)}${vText} (${qVal}x)${item.notes ? `<br><small>📝 ${escapeHtml(item.notes)}</small>` : ''}</span>
                <span>${rowTotal.toFixed(3)}${RIAL_RECEIPT_HTML}</span>
            </div>
            <div style="font-size:12px; color:#333; margin-right:12px; margin-bottom:6px;">سعر الوحدة: ${uPrice.toFixed(3)}${RIAL_RECEIPT_HTML} × ${qVal}</div>
        `;
    });

    let discountHtml = "";
    const sdInfoL = (window.SAYYAR_STAFF_DISC_BY_ORDER || {})[String(orderId)];
    if (sdInfoL && sdInfoL.amt > 0) {
        discountHtml += `
            <div style="display:flex; justify-content:space-between; margin:4px 0; font-size:13px; font-weight:bold;">
                <span>خصم موظف (${parseFloat(sdInfoL.pct)}%):</span>
                <span><bdi dir="ltr">-${parseFloat(sdInfoL.amt).toFixed(3)}</bdi>${RIAL_RECEIPT_HTML}</span>
            </div>
        `;
    }
    if (parseFloat(walletDed) > 0) {
        discountHtml += `
            <div style="display:flex; justify-content:space-between; margin:4px 0; font-size:13px; font-weight:bold;">
                <span>خصم المحفظة:</span>
                <span><bdi dir="ltr">-${parseFloat(walletDed).toFixed(3)}</bdi>${RIAL_RECEIPT_HTML}</span>
            </div>
        `;
    }

    let onlineOrderPageUrl = window.location.origin + window.location.pathname.replace('pos.php', 'online_order.php');

    let kitchenItemsMarkup = "";
    kitchenItems.forEach(item => {
        let vHint = item.vessel_name && item.vessel_name !== "بدون وعاء" ? ` [🥤 ${escapeHtml(item.vessel_name)}]` : "";
        let qVal = parseInt(item.quantity || item.qty || 1);
        kitchenItemsMarkup += `• ${escapeHtml(item.product_name)}${vHint} (الكمية: ${qVal})\n<br>` + (sayyarProductEn(item) ? `<span dir="ltr" style="display:block; font-size:13px; margin:0 12px 2px 0;">${escapeHtml(sayyarProductEn(item))}</span>` : '') + (item.notes ? `<span style="display:inline-block; border:2px solid #000; padding:1px 6px; margin:2px 10px 4px 0;">📝 ${escapeHtml(item.notes)}</span><br>` : '');
    });

    let kitchenHtml = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <style>
                @page { size: 80mm auto; margin: 0; }
                body { 
                    font-family:'Tajawal',sans-serif; direction:rtl; text-align:center; color:#000; background:#FFF; 
                    font-size:14px; font-weight:bold; margin:0; padding:30mm 5px 40mm; height:auto; min-height:0; line-height:1.4; /* 3 سم قبل الترويسة و4 سم بعد آخر سطر */ 
                }
                .receipt-header-row { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #000; padding-bottom: 6px; margin-bottom: 6px; text-align: right; }
                .receipt-corner-logo { width: 50px; height: 50px; object-fit: cover; border-radius: 8px; border: 1px solid #000; }
                .branch-badge { font-size:13px; font-weight:bold; background:#000; color:#FFF; padding:2px 8px; border-radius:4px; display:inline-block; margin:2px 0; }
                @media print { body { width:100%; } }
            </style>
        </head>
        <body>
            <div class="receipt-header-row">
                <img src="logo_cup.png" class="receipt-corner-logo" alt="شعار">
                <div style="flex-grow: 1; padding-right: 8px;">
                    <h3 style="margin:0; font-size:18px;">${GLOBAL_COMPANY_NAME_STR}</h3>
                    <div><span class="branch-badge">📍 فرع: ${CURRENT_BRANCH_NAME_STR}</span></div>
                    <div style="font-size:12px; margin-top:2px;">بون تجهيز المطبخ ☕</div>
                </div>
            </div>
            <div style="text-align:right; font-size:13px; border-bottom:2px solid #000; padding-bottom:5px; margin-bottom:6px;">
                <strong>رقم الطلب: #${escapeHtml(orderId)}</strong><br> الوقت: ${liveTimeStr}
            </div>
            <div style="text-align:right; margin-top:8px; font-size:14px; line-height:1.6;">${kitchenItemsMarkup}</div>
            <script>window.onload=function(){window.print();};<\/script>
        </body>
        </html>
    `;

    let cashierHtml = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"><\/script>
            <style>
                @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@500;700;800&display=swap');
                @page { size: 80mm auto; margin: 0; }
                * { box-sizing: border-box; }
                body { 
                    font-family: 'Tajawal', sans-serif; direction: rtl; text-align: center; 
                    color: #000; background: #FFF; width: 76mm; margin: 0 auto; padding: 12px 6px; 
                    font-size: 13px; line-height: 1.4; height: auto; min-height: 0;
                }
                .receipt-header-row { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 8px; text-align: right; }
                .receipt-corner-logo { width: 56px; height: 56px; object-fit: cover; border-radius: 8px; border: 1px solid #000; }
                .brand-title { font-size: 20px; font-weight: 800; color: #000; margin-bottom: 2px; }
                .branch-badge { font-size: 12px; font-weight: 800; background: #000; color: #FFF; padding: 2px 8px; border-radius: 4px; display: inline-block; }
                .meta-box { text-align: right; font-size: 12px; font-weight: bold; border-bottom: 2px dashed #000; padding-bottom: 8px; margin-bottom: 8px; line-height: 1.5; }
                .items-box { text-align: right; border-bottom: 2px solid #000; padding-bottom: 8px; margin-bottom: 8px; }
                .totals-box { border: 2px solid #000; padding: 8px; margin-top: 8px; font-size: 13px; }
                .row { display: flex; justify-content: space-between; margin: 4px 0; }
                .qrs-container { display: flex; justify-content: space-around; align-items: center; margin-top: 15px; border-top: 1px dashed #000; padding-top: 10px; gap: 8px; }
                .qr-item { text-align: center; font-size: 11px; font-weight: bold; display: flex; flex-direction: column; align-items: center; }
                .qr-item div { margin-bottom: 4px; }
                @media print { body { width: 100%; margin: 0; padding: 5px; } }
            </style>
        </head>
        <body>
            <div class="receipt-header-row">
                <img src="logo_cup.png" class="receipt-corner-logo" alt="شعار شاي سيار">
                <div style="flex-grow: 1; padding-right: 8px;">
                    <div class="brand-title">${GLOBAL_COMPANY_NAME_STR}</div>
                    <div style="font-size:12px; font-weight:700; color:#444; direction:ltr; text-align:right;">${GLOBAL_COMPANY_NAME_EN_STR}</div>
                    <div><span class="branch-badge">📍 ${CURRENT_BRANCH_NAME_STR} / ${CURRENT_BRANCH_NAME_EN_STR}</span></div>
                    <div style="font-size:11px; font-weight:bold; color:#222; margin-top:2px;">مذكرة تحصيل مالي ضريبية معتمدة / Official Tax Invoice</div>
                </div>
            </div>

            <div class="meta-box">
                رقم السجل التجاري / C.R. No: ${GLOBAL_CR_NUMBER_STR}<br>
                الرقم الضريبي / VAT No: ${sayyarEinv(orderId) ? sayyarEinv(orderId).vatin : GLOBAL_VAT_NUMBER_STR}<br>
                هاتف الفرع / Phone: ${CURRENT_BRANCH_PHONE_STR}<br>
                ${CURRENT_BRANCH_EMAIL_STR ? ('البريد الإلكتروني / Email: ' + CURRENT_BRANCH_EMAIL_STR + '<br>') : ''}
                --------------------------------------------------<br>
                <span style="font-size:14px;"><strong>رقم الفاتورة / Invoice #: ${escapeHtml(sayyarEinv(orderId) ? sayyarEinv(orderId).number : orderId)}</strong></span><br>
                ${sayyarEinv(orderId) ? ('رقم الطلب / Order: #' + escapeHtml(orderId) + '<br>') : ''}
                العميل / Customer: ${escapeHtml(cName)}<br>
                الهاتف / Phone: ${escapeHtml(cPhone)}<br>
                المركبة / Vehicle: ${escapeHtml(carInfo)}<br>
                الوقت / Time: ${liveTimeStr}
            </div>

            <div class="items-box">
                <div style="font-weight:800; margin-bottom:6px; font-size:13px; border-bottom:1px solid #000; padding-bottom:3px;">المحتويات والأصناف / Items:</div>
                ${itemsMarkup}
            </div>

            <div class="totals-box">
                <div class="row"><span>إجمالي الأصناف / Subtotal:</span><span>${parseFloat(grossAmt).toFixed(3)}${RIAL_RECEIPT_HTML}</span></div>
                ${discountHtml}
                <div class="row" style="font-weight:800; border-top:2px solid #000; padding-top:6px; margin-top:4px; font-size:15px;">
                    <span>صافي المبلغ / Total:</span><span>${parseFloat(netAmt).toFixed(3)}${RIAL_RECEIPT_HTML}</span>
                </div>
                ${(sayyarEinv(orderId) && +sayyarEinv(orderId).rate > 0) ? ('<div class="row"><span>الإجمالي قبل الضريبة / Excl. VAT:</span><span>' + sayyarEinv(orderId).net + RIAL_RECEIPT_HTML + '</span></div>'
                  + '<div class="row"><span>ضريبة القيمة المضافة / VAT ' + (+sayyarEinv(orderId).rate) + '%:</span><span>' + sayyarEinv(orderId).vat + RIAL_RECEIPT_HTML + '</span></div>'
                  + '<div class="row" style="font-weight:800"><span>الإجمالي شامل الضريبة / Incl. VAT:</span><span>' + sayyarEinv(orderId).total + RIAL_RECEIPT_HTML + '</span></div>') : ''}
            </div>

            <div class="qrs-container">
                <div class="qr-item" ${(sayyarEinv(orderId) && sayyarEinv(orderId).show_qr === false) ? 'style="display:none"' : ''}>
                    <div id="qrOrderReceipt"></div>
                    <span>${sayyarEinv(orderId) ? 'الفاتورة الإلكترونية<br>Oman e-Invoice' : 'تحقق الفاتورة<br>Verify Invoice'}</span>
                </div>
                <div class="qr-item">
                    <div id="qrOnlineMenu"></div>
                    <span>اطلب أونلاين ☕<br>Order Online</span>
                </div>
            </div>

            <p style="font-size:12px; margin-top:12px; font-weight:800;">شكراً لزيارتكم ${GLOBAL_COMPANY_NAME_STR} الفخم الأصيل ☕✨<br>Thank you for visiting ${GLOBAL_COMPANY_NAME_EN_STR} ✨</p>

            <script>
                new QRCode(document.getElementById("qrOrderReceipt"), {
                    text: ${JSON.stringify(((window.SAYYAR_EINV || {})[String(orderId)] || {}).qr || (window.SAYYAR_INVOICE_URLS || {})[String(orderId)] || ('SAYYAR-ORDER-#' + orderId + '-' + CURRENT_BRANCH_NAME_STR + '-' + parseFloat(netAmt).toFixed(3) + 'OMR'))},
                    width: ${sayyarEinv(orderId) ? 110 : 72},
                    height: ${sayyarEinv(orderId) ? 110 : 72}
                });
                new QRCode(document.getElementById("qrOnlineMenu"), {
                    text: "${onlineOrderPageUrl}",
                    width: ${sayyarEinv(orderId) ? 110 : 72},
                    height: ${sayyarEinv(orderId) ? 110 : 72}
                });

                window.onload = function() {
                    setTimeout(function(){
                        window.print();
                        setTimeout(function(){ window.close(); }, 400);
                    }, 400);
                }
            <\/script>
        </body>
        </html>
    `;

    try {
        if (window.SAYYAR_SKIP_CASHIER_RECEIPT) return;
        let cDoc = cashierIframe.contentWindow.document; cDoc.open(); cDoc.write(cashierHtml); cDoc.close();
        let kDoc = kitchenIframe.contentWindow.document; kDoc.open(); kDoc.write(kitchenHtml); kDoc.close();
    } catch(e) { console.log("Silent Print Active", e); }
}

function updateOnlineOrderStatusAjax(orderId, statusVal) {
    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_update_online_order_status', '1');
    fd.append('order_id', orderId);
    fd.append('target_status', statusVal);

    fetch('pos.php', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(data => {
        fetchLiveOnlineOrdersQueue();
    });
}

// 🛡️ [شطب طلب أونلاين] مقيّد بصلاحية مدير الفرع/التنفيذي - يتحقق منها السيرفر بشكل نهائي
function voidOnlineOrderInline(orderId) {
    if (!confirm('هل أنت متأكد تماماً من شطب هذا الطلب الأونلاين؟ لا يمكن التراجع عن هذا الإجراء.')) return;

    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_void_online_order', '1');
    fd.append('order_id', orderId);

    fetch('pos.php', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(data => {
        fireSayyarCustomAlert(data.message, data.status);
        fetchLiveOnlineOrdersQueue();
    });
}

// ⚠️ [إبلاغ بنقص أصناف] يجمع الأصناف المحدَّدة كـ"غير متوفرة" لهذا الطلب ويرسلها للزبون طالباً موافقته على المتوفر
function submitUnavailableItemsForOrder(orderId) {
    const checks = document.querySelectorAll('.unavail-item-chk[data-order-id="' + orderId + '"]:checked');
    if (checks.length === 0) {
        fireSayyarCustomAlert('يرجى تحديد صنف واحد على الأقل غير متوفر أولاً من قائمة الأصناف.', 'error');
        return;
    }
    const unavailableNames = Array.from(checks).map(c => c.value);
    if (!confirm('سيتم إرسال هذا الطلب للزبون لإبلاغه بنقص (' + unavailableNames.length + ') صنف وطلب موافقته على المتابعة بالمتوفر منها. متابعة؟')) return;

    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_flag_unavailable_items', '1');
    fd.append('order_id', orderId);
    fd.append('unavailable_items', JSON.stringify(unavailableNames));

    fetch('pos.php', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(data => {
        fireSayyarCustomAlert(data.message, data.status);
        // 🧹 تنظيف حالة التحديد المحفوظة لهذا الطلب بعد إرساله بنجاح (سيختفي من القائمة على أي حال)
        if (data.status === 'success') { delete unavailableSelectionState[orderId]; }
        fetchLiveOnlineOrdersQueue();
    });
}

// 🧠 [حفظ حالة التحديد] يُستدعى عند كل تغيير بمربع اختيار "غير متوفر" حتى لا تُفقد حالته بإعادة التحديث التلقائية كل 4 ثوانٍ
function toggleUnavailableSelection(orderId, checkboxEl) {
    if (!unavailableSelectionState[orderId]) { unavailableSelectionState[orderId] = []; }
    const productName = checkboxEl.value;
    const idx = unavailableSelectionState[orderId].indexOf(productName);
    if (checkboxEl.checked) {
        if (idx === -1) { unavailableSelectionState[orderId].push(productName); }
    } else {
        if (idx !== -1) { unavailableSelectionState[orderId].splice(idx, 1); }
    }
}

function fetchCustomerLoyaltyProfileData(identifierType, value) {
    const deductionWrapper = document.getElementById('wrapperWalletDeductionInpZone');
    const hintDiscount = document.getElementById('lblCustomerMaxDiscountHint');
    let url = 'pos.php?action_fetch_customer_loyalty=1&' + identifierType + '=' + encodeURIComponent(value);

    return fetch(url)
    .then(res => res.json())
    .then(resObj => {
        if (resObj.status === 'found') {
            document.getElementById('posHiddenVerifiedCustomerId').value = resObj.data.id;
            document.getElementById('posCustomerName').value = resObj.data.name;
            document.getElementById('lblCustomerTierName').innerText = resObj.data.tier_name;
            
            liveCustomerWalletBalance = parseFloat(resObj.data.wallet_balance || 0);
            liveCustomerMaxDiscountPct = parseFloat(resObj.data.max_discount_pct || 5.00);
            
            document.getElementById('lblCustomerWalletBalance').innerHTML = liveCustomerWalletBalance.toFixed(3) + OMR_SYM_HTML;
            if(hintDiscount) {
                hintDiscount.innerText = "سقف خصم فئة زبونك المسموح للفاتورة: " + liveCustomerMaxDiscountPct + "%";
                hintDiscount.style.display = 'block';
            }
            
            if(resObj.next_tier_name !== "") {
                let rem = parseFloat(resObj.remaining_for_upgrade || 0).toFixed(3);
                document.getElementById('lblCustomerUpgradeProgress').innerHTML = `متبقي <strong style="color:var(--pos-red);">${rem}${OMR_SYM_HTML}</strong> لـ ${escapeHtml(resObj.next_tier_name)}`;
            } else {
                document.getElementById('lblCustomerUpgradeProgress').innerHTML = `<span style="color:var(--pos-green);">👑 أعلى مستوى VIP</span>`;
            }
            
            if (resObj.data.car_plate || resObj.data.car_model) {
                document.getElementById('orderTypeCar').checked = true;
                toggleOrderTypeFields('car');
                document.getElementById('carPlateNumber').value = resObj.data.car_plate || '';
                document.getElementById('carModelType').value = resObj.data.car_model || '';
                document.getElementById('carColor').value = resObj.data.car_color || '';
            }
            
            if(deductionWrapper) deductionWrapper.style.display = 'block';
        } else {
            document.getElementById('posHiddenVerifiedCustomerId').value = "0";
            document.getElementById('lblCustomerTierName').innerText = "عادي (جديد)";
            document.getElementById('lblCustomerWalletBalance').innerHTML = "0.000" + OMR_SYM_HTML;
            document.getElementById('lblCustomerUpgradeProgress').innerText = "تجميع تلقائي فوري";
            liveCustomerMaxDiscountPct = 5.00; 
            liveCustomerWalletBalance = 0;
            if(deductionWrapper) deductionWrapper.style.display = 'block';
            if(hintDiscount) hintDiscount.style.display = 'none';
        }
    });
}

function checkCustomerLoyaltyWalletLive(phoneVal) {
    phoneVal = phoneVal.trim();
    const dropdown = document.getElementById('sayyarPhoneDropdownContainer');
    
    if (phoneVal.length === 0) {
        dropdown.innerHTML = ''; dropdown.style.display = 'none';
        resetTopLoyaltyDashboardIndicators(); return;
    }

    fetch('pos.php?action_suggest_customers=1&query=' + encodeURIComponent(phoneVal))
    .then(res => res.json())
    .then(list => {
        if (list.length > 0) {
            dropdown.innerHTML = '';
            list.forEach(cust => {
                let li = document.createElement('li');
                li.innerHTML = `<span>📱 <span dir="ltr">${escapeHtml(cust.phone)}</span></span> <span style="opacity:0.7; font-size:11px;">👤 ${escapeHtml(cust.name)}</span>`;
                li.onclick = function() {
                    document.getElementById('posCustomerPhone').value = cust.phone;
                    dropdown.innerHTML = ''; dropdown.style.display = 'none';
                    
                    if(cust.car_plate || cust.car_model){
                        document.getElementById('orderTypeCar').checked = true;
                        toggleOrderTypeFields('car');
                        document.getElementById('carPlateNumber').value = cust.car_plate || '';
                        document.getElementById('carModelType').value = cust.car_model || '';
                        document.getElementById('carColor').value = cust.car_color || '';
                    }
                    fetchCustomerLoyaltyProfileData('customer_id', cust.id);
                };
                dropdown.appendChild(li);
            });
            dropdown.style.display = 'block';
        } else {
            dropdown.innerHTML = ''; dropdown.style.display = 'none';
        }
    });

    if (phoneVal.length >= 2) {
        if (phoneVal === OFFICIAL_MANAGER_GENERAL_PHONE) {
            dropdown.innerHTML = ''; dropdown.style.display = 'none';
            document.getElementById('posHiddenVerifiedCustomerId').value = "0";
            document.getElementById('posCustomerName').value = "زائر سريع (بدون نقاط)";
            document.getElementById('lblCustomerWalletBalance').innerHTML = "0.000" + OMR_SYM_HTML;
            document.getElementById('lblCustomerTierName').innerText = "حساب عام محظور";
            document.getElementById('lblCustomerUpgradeProgress').innerHTML = `<span style="color:var(--pos-red); font-weight:bold;">⚠️ مستبعد من النقاط</span>`;
            document.getElementById('wrapperWalletDeductionInpZone').style.display = 'none';
            document.getElementById('lblCustomerMaxDiscountHint').style.display = 'none';
            return;
        }
        fetchCustomerLoyaltyProfileData('phone', phoneVal);
    } else {
        resetTopLoyaltyDashboardIndicators();
    }
}

function checkCarPlateSuggestionsLive(plateVal) {
    plateVal = plateVal.trim();
    const dropdown = document.getElementById('sayyarPlateDropdownContainer');
    
    if (plateVal.length === 0) {
        dropdown.innerHTML = ''; dropdown.style.display = 'none'; return;
    }

    fetch('pos.php?action_suggest_car_plates=1&query=' + encodeURIComponent(plateVal))
    .then(res => res.json())
    .then(list => {
        if (list.length > 0) {
            dropdown.innerHTML = '';
            list.forEach(item => {
                let li = document.createElement('li');
                li.innerHTML = `<span>🚗 ${escapeHtml(item.car_plate)}</span> <span style="font-size:10px; opacity:0.8;">${escapeHtml(item.car_model || '')}</span>`;
                li.onclick = function() {
                    document.getElementById('carPlateNumber').value = item.car_plate;
                    if(item.car_model) document.getElementById('carModelType').value = item.car_model;
                    if(item.car_color) document.getElementById('carColor').value = item.car_color;
                    dropdown.innerHTML = ''; dropdown.style.display = 'none';
                };
                dropdown.appendChild(li);
            });
            dropdown.style.display = 'block';
        } else {
            dropdown.innerHTML = ''; dropdown.style.display = 'none';
        }
    });
}

function checkCarModelSuggestionsLive(modelVal) {
    modelVal = modelVal.trim();
    const dropdown = document.getElementById('sayyarModelDropdownContainer');
    
    if (modelVal.length === 0) {
        dropdown.innerHTML = ''; dropdown.style.display = 'none'; return;
    }

    fetch('pos.php?action_suggest_car_models=1&query=' + encodeURIComponent(modelVal))
    .then(res => res.json())
    .then(list => {
        if (list.length > 0) {
            dropdown.innerHTML = '';
            list.forEach(mName => {
                if(mName) {
                    let li = document.createElement('li');
                    li.innerHTML = `<span>🚘 ${escapeHtml(mName)}</span>`;
                    li.onclick = function() {
                        document.getElementById('carModelType').value = mName;
                        dropdown.innerHTML = ''; dropdown.style.display = 'none';
                    };
                    dropdown.appendChild(li);
                }
            });
            dropdown.style.display = 'block';
        } else {
            dropdown.innerHTML = ''; dropdown.style.display = 'none';
        }
    });
}

function handleProductClickSelectionFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-prod');
        const prodObj = JSON.parse(rawJson);
        if (window.sayyarAvBlocked && sayyarAvBlocked(prodObj)) return; // 🕒 خارج وقت التوفر

        uniActiveProduct = prodObj; uniSelectedAddonsWithQty = {}; uniCurrentQty = 1;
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
        let activeBasePrice = parseFloat(prodObj.computed_final_price);

        if (!hasVessels && !hasAddons && !hasVariants) {
            finalizePushToCart(0, "بدون وعاء", activeBasePrice, {}, 1, parseInt(prodObj.computed_reward_points));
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
        vGrid.innerHTML = ''; uniActiveVesselId = null; uniActiveVesselPrice = 0; uniActiveVesselName = "";

        if (hasVessels) {
            vSection.style.display = 'block';
            vessels.forEach((v, index) => {
                let vesselOriginalPrice = parseFloat(v.price);
                let discountFactor = parseFloat(prodObj.sale_price) > 0 ? (activeBasePrice / parseFloat(prodObj.sale_price)) : 1;
                let vesselFinalPrice = vesselOriginalPrice * discountFactor;
                if (index === 0) { uniActiveVesselId = v.inventory_id; uniActiveVesselPrice = vesselFinalPrice; uniActiveVesselName = v.vessel_name; }
                let isSelected = (index === 0) ? 'selected' : '';
                let vPriceStr = vesselFinalPrice > 0 ? '+' + vesselFinalPrice.toFixed(3) : 'مجاني';
                vGrid.innerHTML += `<div class="opt-btn ${isSelected}" id="vessel_btn_${v.inventory_id}" onclick="selectUniVessel('${v.inventory_id}', '${escapeHtml(v.vessel_name)}', ${vesselFinalPrice})"><div class="opt-name">${escapeHtml(v.vessel_name)}</div><div class="opt-price" dir="ltr">${vPriceStr}</div></div>`;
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
                aGrid.innerHTML += `<div class="addon-row-item" id="addon_row_${add.inventory_id}" data-max="${parseInt(add.max_qty||0,10)||0}"><div><div class="opt-name">${escapeHtml(add.addon_name)}</div><div class="opt-price" dir="rtl">${aPriceStr}</div></div><div class="addon-qty-controls"><button type="button" style="background:none; border:none; font-weight:bold; font-size:16px; cursor:pointer; color:var(--pos-red);" onclick="updateAddonQtyInline('${add.inventory_id}', '${escapeHtml(add.addon_name)}', ${add.price}, -1)">&minus;</button><span style="font-weight:bold; font-size:14px; min-width:15px; text-align:center;" id="addon_qty_val_${add.inventory_id}">0</span><button type="button" style="background:none; border:none; font-weight:bold; font-size:16px; cursor:pointer; color:var(--pos-green);" onclick="updateAddonQtyInline('${add.inventory_id}', '${escapeHtml(add.addon_name)}', ${add.price}, 1)">&plus;</button></div></div>`;
            });
        } else { aSection.style.display = 'none'; }
        updateUniModalTotal(); openCustomModalView('unifiedProductModal');
    } catch(e) {
        console.error("Failed to parse product data", e);
    }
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
    document.getElementById('vessel_btn_' + id).classList.add('selected'); updateUniModalTotal();
}

function updateAddonQtyInline(id, name, price, delta) {
    id = id.trim();
    if (!uniSelectedAddonsWithQty[id]) { uniSelectedAddonsWithQty[id] = { qty: 0, name: name, price: parseFloat(price) }; }
    uniSelectedAddonsWithQty[id].qty += delta;
    { const r = document.getElementById('addon_row_' + id), mx = r ? parseInt(r.dataset.max || '0', 10) : 0;
      if (mx > 0 && uniSelectedAddonsWithQty[id].qty > mx) { uniSelectedAddonsWithQty[id].qty = mx; if (r) { r.style.outline = '2px solid #DC2626'; setTimeout(() => r.style.outline = '', 600); } } }
    { const lim = uniAddonsTotalLimit(); if (delta > 0 && lim > 0 && uniAddonsTotalCount() > lim) { uniSelectedAddonsWithQty[id].qty -= delta; uniFlashAddonsLimit(document.getElementById('addon_row_' + id)); } }
    if (uniSelectedAddonsWithQty[id].qty <= 0) { uniSelectedAddonsWithQty[id].qty = 0; document.getElementById('addon_row_' + id).classList.remove('selected'); }
    else { document.getElementById('addon_row_' + id).classList.add('selected'); }
    document.getElementById('addon_qty_val_' + id).innerText = uniSelectedAddonsWithQty[id].qty; updateUniModalTotal();
}

function updateUniModalQty(delta) { uniCurrentQty += delta; if (uniCurrentQty < 1) uniCurrentQty = 1; document.getElementById('uniModalQtyValue').innerText = uniCurrentQty; updateUniModalTotal(); }

function updateUniModalTotal() {
    try { uniRefreshAddonsLimitHint(); } catch (e) {}
    let totalAddonsPrice = 0;
    for (let key in uniSelectedAddonsWithQty) { totalAddonsPrice += uniSelectedAddonsWithQty[key].price * uniSelectedAddonsWithQty[key].qty; }
    let grandTotal = (uniActiveVesselPrice + uniActiveVariantPrice + totalAddonsPrice) * uniCurrentQty;
    document.getElementById('uniModalTotalPrice').innerText = grandTotal.toFixed(3);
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
        if (uniSelectedAddonsWithQty[key].qty > 0) { cleanAddonsObj[uniSelectedAddonsWithQty[key].name] = uniSelectedAddonsWithQty[key].qty; addonSum += uniSelectedAddonsWithQty[key].price * uniSelectedAddonsWithQty[key].qty; }
    }
    finalizePushToCart(uniActiveVesselId || 0, uniActiveVesselName || "بدون وعاء", (uniActiveVesselPrice + uniActiveVariantPrice + addonSum), cleanAddonsObj, uniCurrentQty, parseInt(uniActiveProduct.computed_reward_points));
    closeCustomModalView('unifiedProductModal');
}

function finalizePushToCart(vId, vName, finalPrice, addonsWithQtyObj, qty, points, notes = '') {
    notes = String(notes || '').trim().slice(0, 120);
    // 🛡️ المطابقة باستخدام الـ Product ID الخاص بالمنشأة
    const varName = uniActiveVariantName || '';
    const mixSt = uniMixState() || null; uniMixVar = null; uniMix = {};
    const lineName = uniActiveProduct.name_ar + (varName ? ' — ' + varName + (mixSt ? mixSt.label : '') : '');
    const existingItem = customerInvoiceCartItemsPool.find(item => item.product_id === uniActiveProduct.id && (item.variant_name || '') === varName && JSON.stringify(item.variant_mix || null) === JSON.stringify(mixSt ? mixSt.mix : null) && item.vessel_inventory_id == vId && JSON.stringify(item.selected_addons_with_qty) === JSON.stringify(addonsWithQtyObj) && (item.notes || '') === notes);
    if (existingItem) { 
        existingItem.quantity += qty; 
    } else { 
        customerInvoiceCartItemsPool.push({ 
            product_id: uniActiveProduct.id,
            product_name: lineName, 
            variant_name: varName,
            variant_mix: mixSt ? mixSt.mix : null,
            price: finalPrice, 
            quantity: qty, 
            vessel_inventory_id: vId, 
            vessel_name: vName, 
            selected_addons_with_qty: addonsWithQtyObj, 
            reward_points_per_unit: points,
            notes: notes,
            prep_station: uniActiveProduct.prep_station || 'kitchen',
            name_en: uniActiveProduct.name_en || ''
        }); 
    }
    // 🏗️ [مخزون فوري] خصم المكونات فور الإضافة للسلة - يلغي الحاجة لموافقة مطبخ منفصلة
    adjustInventoryOnServer(uniActiveProduct.id, vId, qty);
    renderCustomerCartDOMRows();
}

// 🏗️ [مخزون فوري] يخصم (qtyDelta موجب) أو يرجع (qtyDelta سالب) مكونات المنتج فوراً بقاعدة البيانات
function adjustInventoryOnServer(productId, vesselId, qtyDelta) {
    return; // المخزون يُخصم عند تحصيل الفاتورة فقط، وليس عند الإضافة للسلة
    if (!productId || !qtyDelta) return;
    const fd = new FormData();
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_adjust_inventory', '1');
    fd.append('product_id', productId);
    fd.append('vessel_inventory_id', vesselId || 0);
    fd.append('qty_delta', qtyDelta);
    fetch('pos.php', { method: 'POST', body: fd })
    .then(res => res.json())
    .then(data => {
        if (data && data.warning) {
            console.warn('⚠️ تنبيه: نقص بمخزون أحد المكونات المطلوبة لهذا الصنف.');
        }
    })
    .catch(err => console.error('Inventory adjust error', err));
}

function renderCustomerCartDOMRows() {
    const container = document.getElementById('customerCartItemsContainer');
    const totalView = document.getElementById('grandTotalNumber');
    const pointsContainer = document.getElementById('rewardPointsCartContainer');
    const pointsView = document.getElementById('cartTotalRewardPointsValue');
    
    if (customerInvoiceCartItemsPool.length === 0) {
        container.innerHTML = '<div style="text-align: center; color: #999; padding: 50px 0;">السلة فارغة حالياً.</div>';
        totalView.innerText = '0.000'; currentCartGrandTotalValue = 0; pointsContainer.style.display = 'none'; currentCartTotalPoints = 0; return;
    }
    container.innerHTML = ''; currentCartGrandTotalValue = 0; currentCartTotalPoints = 0;
    customerInvoiceCartItemsPool.forEach((item, idx) => {
        const itemTotal = item.price * item.quantity; currentCartGrandTotalValue += itemTotal;
        currentCartTotalPoints += (item.reward_points_per_unit || 0) * item.quantity;
        const vHint = item.vessel_inventory_id > 0 ? '<br><small style="color:var(--pos-orange); font-weight:700;">[🥤 ' + escapeHtml(item.vessel_name) + ']</small>' : '';
        let addHint = "";
        if (item.selected_addons_with_qty && Object.keys(item.selected_addons_with_qty).length > 0) {
            let addArr = []; for (let aName in item.selected_addons_with_qty) { addArr.push(escapeHtml(aName) + " (" + item.selected_addons_with_qty[aName] + "x)"); }
            addHint = '<br><small style="color:var(--pos-green); font-weight:700;">+ الإضافات: ' + addArr.join(', ') + '</small>';
        }
        container.innerHTML += '<div class="cart-row-item"><div style="font-weight:700; color:var(--pos-text); line-height:1.2;">' + escapeHtml(item.product_name) + vHint + addHint + (item.notes ? '<br><small style="color:var(--pos-red); font-weight:800;">📝 ' + escapeHtml(item.notes) + '</small>' : '') + ' <button type="button" title="ملاحظة للمطبخ" style="background:none; border:none; cursor:pointer; font-size:12px; padding:0 2px;" onclick="editCartItemNote(' + idx + ')">' + (item.notes ? '✏️' : '📝') + '</button></div><div class="cart-qty-controls"><button type="button" class="cart-ctrl-btn" onclick="updateCartItemQtyInline(' + idx + ', -1)">&minus;</button><span style="font-weight:700;">' + item.quantity + '</span><button type="button" class="cart-ctrl-btn" style="color:var(--pos-green);" onclick="updateCartItemQtyInline(' + idx + ', 1)">&plus;</button></div><div style="font-weight:700; color:var(--pos-green); text-align:center; display:inline-flex; align-items:center; justify-content:center; flex-direction:row-reverse;">' + ((window.VOICE_ORDER_CFG && VOICE_ORDER_CFG.omrIcon) || '') + itemTotal.toFixed(3) + '</div><div><button type="button" style="background:none; border:none; color:var(--pos-red); cursor:pointer;" onclick="removeCartItemEntirely(' + idx + ')">&times;</button></div></div>';
    });
    
    updateDisplayedGrandTotal(); // 🎯 تحديث الإجمالي بعد خصم المحفظة
    
    const activeInp = document.activeElement;
    if (activeInp && activeInp.id === 'inpWalletDeductionAmount') {
        validateWalletDeductionLimitsLive();
    }

    if (document.getElementById('posCustomerPhone').value.trim() === OFFICIAL_MANAGER_GENERAL_PHONE) currentCartTotalPoints = 0;
    if (currentCartTotalPoints > 0) { pointsContainer.style.display = 'block'; pointsView.innerText = currentCartTotalPoints; } else { pointsContainer.style.display = 'none'; }
}

function updateCartItemQtyInline(index, delta) {
    const item = customerInvoiceCartItemsPool[index];
    if (!item) return;
    // 🏗️ [مخزون فوري] موجب = خصم إضافي، سالب = إرجاع الفرق فوراً
    adjustInventoryOnServer(item.product_id, item.vessel_inventory_id, delta);
    item.quantity += delta;
    if (item.quantity <= 0) customerInvoiceCartItemsPool.splice(index, 1);
    renderCustomerCartDOMRows();
}
// 📝 [ملاحظة الصنف للمطبخ] مثل: بدون سكر، سكر خفيف، حار
function editCartItemNote(index) {
    const item = customerInvoiceCartItemsPool[index];
    if (!item) return;
    let m = document.getElementById('cartNoteModal');
    if (!m) {
        m = document.createElement('div');
        m.id = 'cartNoteModal';
        m.className = 'modal-custom-overlay';
        m.innerHTML = '<div class="sayyar-alert-card" style="max-width:420px; border-top-color:var(--pos-orange);">'
            + '<h3 style="font-size:16px; color:var(--pos-orange); margin-bottom:10px;">📝 ملاحظة للمطبخ: <span id="cartNoteItemName"></span></h3>'
            + '<div id="cartNoteQuick" style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:8px;"></div>'
            + '<input type="text" id="cartNoteInput" maxlength="120" style="width:100%; padding:10px; border:1px solid #D1D5DB; border-radius:8px; font-size:14px; font-family:inherit;" placeholder="اكتب الملاحظة…">'
            + '<div style="display:flex; gap:8px; margin-top:12px;"><button type="button" class="btn-sayyar-alert-close" id="cartNoteSave" style="flex:1;">حفظ</button>'
            + '<button type="button" class="btn-sayyar-alert-close" style="flex:1; background:#666;" onclick="closeCustomModalView(\'cartNoteModal\')">إلغاء</button></div></div>';
        document.body.appendChild(m);
        ['بدون سكر', 'سكر خفيف', 'سكر زيادة', 'حار', 'بدون حليب', 'سفري'].forEach(t => {
            const b = document.createElement('button'); b.type = 'button'; b.textContent = t;
            b.style.cssText = 'background:#FFF7ED; border:1px solid #FCD9A8; color:#9A5B00; border-radius:16px; padding:4px 10px; cursor:pointer; font-family:inherit; font-weight:700; font-size:12px;';
            b.onclick = () => { const i = document.getElementById('cartNoteInput'); i.value = i.value ? (i.value + '، ' + t) : t; i.focus(); };
            document.getElementById('cartNoteQuick').appendChild(b);
        });
        document.getElementById('cartNoteInput').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); document.getElementById('cartNoteSave').click(); } });
    }
    document.getElementById('cartNoteItemName').textContent = item.product_name;
    const inp = document.getElementById('cartNoteInput');
    inp.value = item.notes || '';
    document.getElementById('cartNoteSave').onclick = function () {
        item.notes = inp.value.trim().slice(0, 120);
        closeCustomModalView('cartNoteModal');
        renderCustomerCartDOMRows();
    };
    openCustomModalView('cartNoteModal');
    setTimeout(() => inp.focus(), 50);
}

function removeCartItemEntirely(index) {
    const item = customerInvoiceCartItemsPool[index];
    if (item) {
        // 🏗️ [مخزون فوري] إرجاع كامل كمية هذا الصنف فور حذفه من السلة
        adjustInventoryOnServer(item.product_id, item.vessel_inventory_id, -item.quantity);
    }
    customerInvoiceCartItemsPool.splice(index, 1);
    renderCustomerCartDOMRows();
}

// 🔀 الدفع المقسّم: إظهار الحقول وحساب الباقي نقداً (تقديري، والخادم يحسب الصافي الفعلي)
function posNetEstimate() {
    const gross = parseFloat(currentCartGrandTotalValue) || 0;
    const staff = staffDiscountAmountFor(gross);
    const wallet = parseFloat(document.getElementById('inpWalletDeductionAmount')?.value) || 0;
    const gift = (window.posGift && window.posGift.code) ? (parseFloat(window.posGift.amount) || 0) : 0;
    return Math.max(0, Math.round((gross - staff - wallet - gift) * 1000) / 1000);
}
function posSplitUpdate() {
    const v = Math.max(0, parseFloat(document.getElementById('posSplitVisa').value) || 0), b = Math.max(0, parseFloat(document.getElementById('posSplitBank').value) || 0);
    const net = posNetEstimate(), cash = Math.round((net - v - b) * 1000) / 1000;
    document.getElementById('posSplitCash').textContent = Math.max(0, cash).toFixed(3);
    document.getElementById('posSplitHint').textContent = cash < -0.0005 ? 'المجموع أكبر من الصافي (' + net.toFixed(3) + ')' : '';
    return { visa: v, bank: b, cash: cash, net: net };
}
function posSplitToggle() {
    const c = document.querySelector('input[name="payment_method_pos"]:checked');
    const box = document.getElementById('posSplitBox'); if (!box) return;
    box.style.display = (c && c.value === 'split') ? 'block' : 'none';
    if (c && c.value === 'split') { posSplitUpdate(); setTimeout(() => document.getElementById('posSplitVisa').focus(), 30); }
}
document.addEventListener('change', e => { if (e.target && e.target.name === 'payment_method_pos') posSplitToggle(); });

// 🧾 نافذة تأكيد التحصيل: تأكيد مع طباعة الفاتورة، أو بدون طباعة، أو رفض
function executeFinalOrderCloseAndPayment() {
    if (customerInvoiceCartItemsPool.length === 0) { fireSayyarCustomAlert("⚠️ السلة فارغة تماماً!", "error"); return; }
    const btnPay = document.getElementById('btnFinalPayOrder');
    if (btnPay && btnPay.disabled) return;
    if (!document.querySelector('input[name="payment_method_pos"]:checked')) {
        // 💳 لا توجد طريقة دفع افتراضية: يجب على الكاشير اختيارها
        fireSayyarCustomAlert("⚠️ اختر طريقة السداد أولاً (نقدي / فيزا / تحويل)", "error");
        const pmBox = document.getElementById('posPayMethodBox');
        if (pmBox) { pmBox.classList.remove('pm-need'); void pmBox.offsetWidth; pmBox.classList.add('pm-need'); pmBox.scrollIntoView({ block: 'center', behavior: 'smooth' }); setTimeout(() => pmBox.classList.remove('pm-need'), 2600); }
        return;
    }
    if (document.querySelector('input[name="payment_method_pos"]:checked').value === 'split') {
        const sp = posSplitUpdate();
        if (sp.visa + sp.bank <= 0.0005) { fireSayyarCustomAlert("⚠️ اكتب مبلغ الفيزا أو التحويل في الدفع المقسّم.", "error"); document.getElementById('posSplitVisa').focus(); return; }
        if (sp.cash < -0.0005) { fireSayyarCustomAlert("⚠️ مجموع الفيزا والتحويل أكبر من صافي الفاتورة.", "error"); return; }
    }
    let m = document.getElementById('posPayConfirmModal');
    if (!m) {
        m = document.createElement('div');
        m.id = 'posPayConfirmModal';
        m.className = 'modal-custom-overlay';
        m.innerHTML = '<div class="sayyar-alert-card" style="max-width:420px; border-top-color:var(--pos-green); text-align:center;">'
            + '<div style="font-size:40px; line-height:1; margin-bottom:6px;">🧾</div>'
            + '<h3 style="font-size:17px; color:var(--pos-green); margin-bottom:6px;">تأكيد إغلاق وتحصيل الفاتورة</h3>'
            + '<div id="posPayConfirmSummary" style="background:#FAF8F4; border:1px solid var(--pos-border); border-radius:10px; padding:10px 12px; margin:8px 0 14px; font-size:14px; line-height:1.9; text-align:right;"></div>'
            + '<div style="display:flex; flex-direction:column; gap:8px;">'
            + '<button type="button" class="btn-sayyar-alert-close" id="posPayConfirmPrint" style="width:100%; background:var(--pos-green); padding:13px; font-size:15px;">🖨️ تأكيد وطباعة الفاتورة</button>'
            + '<button type="button" class="btn-sayyar-alert-close" id="posPayConfirmNoPrint" style="width:100%; background:#fff; color:var(--pos-green); border:2px solid var(--pos-green); padding:11px;">✅ تأكيد بدون طباعة الفاتورة</button>'
            + '<button type="button" class="btn-sayyar-alert-close" id="posPayConfirmCancel" style="width:100%; background:#fff; color:#B91C1C; border:2px solid #FCA5A5; padding:11px;">✖ رفض والرجوع للسلة</button>'
            + '</div></div>';
        document.body.appendChild(m);
        m.querySelector('#posPayConfirmPrint').onclick = function () { closeCustomModalView('posPayConfirmModal'); doFinalOrderCloseAndPayment(true); };
        m.querySelector('#posPayConfirmNoPrint').onclick = function () { closeCustomModalView('posPayConfirmModal'); doFinalOrderCloseAndPayment(false); };
        m.querySelector('#posPayConfirmCancel').onclick = function () { closeCustomModalView('posPayConfirmModal'); };
        m.addEventListener('click', function (e) { if (e.target === m) closeCustomModalView('posPayConfirmModal'); });
    }
    const pmEl = document.querySelector('input[name="payment_method_pos"]:checked');
    let pmLbl = { cash: '💵 نقدي', visa: '💳 فيزا', bank: '🏦 تحويل' }[pmEl ? pmEl.value : 'cash'] || '';
    if (pmEl && pmEl.value === 'split') { const sp = posSplitUpdate(); pmLbl = '🔀 ' + escapeHtml(payMethodLabel('split|' + Math.max(0, sp.cash).toFixed(3) + '|' + sp.visa.toFixed(3) + '|' + sp.bank.toFixed(3))); }
    const qty = customerInvoiceCartItemsPool.reduce((a, it) => a + (parseInt(it.quantity, 10) || 1), 0);
    const totalTxt = (document.getElementById('grandTotalNumber') || {}).textContent || '0.000';
    const custName = (document.getElementById('posCustomerName').value || '').trim();
    document.getElementById('posPayConfirmSummary').innerHTML =
        '<div style="display:flex; justify-content:space-between;"><span>صافي الإجمالي</span><b style="color:var(--pos-green); font-size:17px;">' + escapeHtml(totalTxt) + ' ' + <?php echo json_encode(get_omr_symbol(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?> + '</b></div>'
        + '<div style="display:flex; justify-content:space-between;"><span>طريقة السداد</span><b>' + pmLbl + '</b></div>'
        + '<div style="display:flex; justify-content:space-between;"><span>عدد الأصناف</span><b>' + qty + '</b></div>'
        + (custName ? '<div style="display:flex; justify-content:space-between;"><span>الزبون</span><b>' + escapeHtml(custName) + '</b></div>' : '')
        + '<div style="font-size:11px; color:#777; margin-top:4px;">«بدون طباعة» لا يطبع الفاتورة ولا بون المطبخ ولا النادل.</div>';
    openCustomModalView('posPayConfirmModal');
    setTimeout(() => { const b = document.getElementById('posPayConfirmPrint'); if (b) b.focus(); }, 50);
}

function doFinalOrderCloseAndPayment(printReceipt) {
    if (customerInvoiceCartItemsPool.length === 0) { fireSayyarCustomAlert("⚠️ السلة فارغة تماماً!", "error"); return; }
    {
        // 🛡️ تجميد الزر لمنع الضغط المزدوج (Idempotency UI Lock)
        const btnPay = document.getElementById('btnFinalPayOrder');
        if (btnPay) { 
            btnPay.disabled = true; 
            btnPay.style.opacity = '0.6'; 
            btnPay.innerHTML = '<i class="bi bi-hourglass-split"></i> جاري التحصيل...'; 
        }

        const name = document.getElementById('posCustomerName').value.trim() || 'زائر شاي سيّار';
        const phone = document.getElementById('posCustomerPhone').value.trim();
        const pmChecked = document.querySelector('input[name="payment_method_pos"]:checked');
        if (!pmChecked) { if (btnPay) { btnPay.disabled = false; btnPay.style.opacity = '1'; btnPay.innerHTML = '<i class="bi bi-printer-fill"></i> إغلاق وتحصيل الفاتورة'; } fireSayyarCustomAlert("⚠️ اختر طريقة السداد أولاً", "error"); return; }
        const pMethod = pmChecked.value;
        const recalledResID = document.getElementById('recalledReservationHiddenID').value;
        const recalledOnlineID = document.getElementById('recalledOnlineOrderHiddenID').value;
        const walletDeduction = parseFloat(document.getElementById('inpWalletDeductionAmount')?.value) || 0.000;
        const verifiedCustomerId = document.getElementById('posHiddenVerifiedCustomerId').value;

        const orderType = document.querySelector('input[name="order_type"]:checked').value;
        const plate = document.getElementById('carPlateNumber').value.trim();
        const model = document.getElementById('carModelType').value.trim();
        const color = document.getElementById('carColor').value.trim();
        const tableNum = document.getElementById('posTableNumber').value.trim();
        
        let carInfo = "";
        if (orderType === 'car' && (plate !== '' || model !== '')) {
            carInfo = (plate ? plate : '') + (model ? ' (' + model + ')' : '');
        } else if (orderType === 'table' && tableNum !== '') {
            carInfo = "طاولة " + tableNum;
        }

        let finalEarnedPointsToSend = currentCartTotalPoints;
        if (phone === OFFICIAL_MANAGER_GENERAL_PHONE || phone === "") finalEarnedPointsToSend = 0;

        const fd = new FormData(); 
        fd.append('csrf_token', globalCsrfToken);
        fd.append('action_close_and_pay_order', '1'); 
        fd.append('customer_id', verifiedCustomerId);
        fd.append('customer_name', name);
        fd.append('customer_phone', phone);
        fd.append('total_amount', (currentCartGrandTotalValue - walletDeduction)); 
        fd.append('payment_method', pMethod);
        if (pMethod === 'split') { const sp = posSplitUpdate(); fd.append('split_visa', sp.visa.toFixed(3)); fd.append('split_bank', sp.bank.toFixed(3)); }
        fd.append('earned_points_total', finalEarnedPointsToSend);
        fd.append('wallet_deduction_amount', walletDeduction); 
        fd.append('recalled_reservation_id', recalledResID); 
        fd.append('online_order_id', recalledOnlineID);
        fd.append('cart_details', JSON.stringify(customerInvoiceCartItemsPool));
        if (staffDiscountActive && staffDiscountPct > 0) { fd.append('staff_discount', '1'); fd.append('staff_discount_pct', String(staffDiscountPct)); }
        fd.append('car_plate', plate);
        fd.append('car_model', model);
        fd.append('car_color', color);
        if (window.posGift && window.posGift.code) { fd.append('gift_code', window.posGift.code); fd.append('gift_pin', window.posGift.pin); fd.append('gift_amount', window.posGift.amount); }

        fetch('pos.php', { method: 'POST', body: fd }).then(res => res.json()).then(data => {
            if (data.status === 'success') {
                const giftDed = parseFloat(data.gift_deduction || 0);
                const staffDiscAmt = parseFloat(data.staff_disc_amount || 0);
                if (staffDiscAmt > 0 && data.inserted_id) { window.SAYYAR_STAFF_DISC_BY_ORDER = window.SAYYAR_STAFF_DISC_BY_ORDER || {}; window.SAYYAR_STAFF_DISC_BY_ORDER[String(data.inserted_id)] = { amt: staffDiscAmt, pct: parseFloat(data.staff_disc_pct || 0) }; }
                if (data.staff_disc_remaining !== null && data.staff_disc_remaining !== undefined) STAFF_DISC.remaining = parseInt(data.staff_disc_remaining, 10) || 0;
                try { refreshStaffDiscountButton(); } catch (e) {}
                if (data.invoice_url && data.inserted_id) { window.SAYYAR_INVOICE_URLS = window.SAYYAR_INVOICE_URLS || {}; window.SAYYAR_INVOICE_URLS[String(data.inserted_id)] = new URL(data.invoice_url, window.location.href).href; }
                if (data.einv && data.inserted_id) { window.SAYYAR_EINV = window.SAYYAR_EINV || {}; window.SAYYAR_EINV[String(data.inserted_id)] = data.einv; }
                window.SAYYAR_SKIP_CASHIER_RECEIPT = (printReceipt === false);
                try { executeSilentThermalRoutingPrint(
                    String(data.inserted_id || Math.floor(Math.random() * 1000)),
                    name, phone, (carInfo ? carInfo : '---'), String(currentCartGrandTotalValue), String(walletDeduction + giftDed), String(data.net_amount !== undefined ? data.net_amount : (currentCartGrandTotalValue - staffDiscAmt - walletDeduction - giftDed)), String(finalEarnedPointsToSend), customerInvoiceCartItemsPool, (data.pay_token || pMethod)
                ); } finally { window.SAYYAR_SKIP_CASHIER_RECEIPT = false; }
                if (window.posGift && window.posGift.clear) window.posGift.clear(data);

                resetPosInterfaceFields();
                fetchLiveOnlineOrdersQueue();
                if (parseInt(recalledResID) > 0) window.location.reload();
                
                // إعادة الزر لشكله الطبيعي بعد نجاح العملية (تجهيزاً للزبون التالي)
                if (btnPay) { 
                    btnPay.disabled = false; 
                    btnPay.style.opacity = '1'; 
                    btnPay.innerHTML = '<i class="bi bi-printer-fill"></i> إغلاق وتحصيل الفاتورة'; 
                }

            } else {
                // فك تجميد الزر في حال رفض السيرفر للعملية (لإتاحة المحاولة مرة أخرى)
                if (btnPay) { 
                    btnPay.disabled = false; 
                    btnPay.style.opacity = '1'; 
                    btnPay.innerHTML = '<i class="bi bi-printer-fill"></i> إغلاق وتحصيل الفاتورة'; 
                }
                fireSayyarCustomAlert(data.message, "error");
            }
        }).catch(err => { window.location.reload(); });
    }
}

let sayyarHoldInFlight = false;
function convertCurrentOrderToReservation() {
    // 🛡️ منع الضغط المزدوج على زر التعليق
    if (sayyarHoldInFlight) return;
    if (customerInvoiceCartItemsPool.length === 0) { fireSayyarCustomAlert("⚠️ السلة فارغة!", "error"); return; }
    const phone = document.getElementById('posCustomerPhone').value.trim();
    if (phone === "") { fireSayyarCustomAlert("⚠️ يجب إدخال رقم الهاتف لتعليق الطلب وحفظه بالمنشأة.", "error"); return; }

    const name = document.getElementById('posCustomerName').value.trim() || "زائر شاي سيّار";
    const recalledResID = document.getElementById('recalledReservationHiddenID').value;
    const recalledOnlineID = document.getElementById('recalledOnlineOrderHiddenID').value;
    const verifiedCustomerId = document.getElementById('posHiddenVerifiedCustomerId').value;

    const orderType = document.querySelector('input[name="order_type"]:checked').value;
    let tableNum = ""; let plate = ""; let model = ""; let color = "";
    if (orderType === 'table') { tableNum = document.getElementById('posTableNumber').value; }
    else { plate = document.getElementById('carPlateNumber').value; model = document.getElementById('carModelType').value; color = document.getElementById('carColor').value; }

    const fd = new FormData(); 
    fd.append('csrf_token', globalCsrfToken);
    fd.append('action_convert_to_reservation', '1'); 
    fd.append('customer_id', verifiedCustomerId);
    fd.append('customer_name', name);
    fd.append('customer_phone', phone); 
    fd.append('order_type', orderType); 
    fd.append('table_number', tableNum);
    fd.append('car_plate', plate); 
    fd.append('car_model', model); 
    fd.append('car_color', color);
    // 🍳 الأصناف الجديدة (أو الكميات المضافة) منذ آخر إرسال للمطبخ
    const holdTicketItems = sayyarUnsentItems(customerInvoiceCartItemsPool);
    const holdCartToSave = customerInvoiceCartItemsPool.map(it => Object.assign({}, it, { sent_qty: parseInt(it.quantity || it.qty || 1) }));
    fd.append('cart_data', JSON.stringify(holdCartToSave)); 
    fd.append('new_items', JSON.stringify(holdTicketItems.map(i => ({ n: (i.product_name || '') + ((i.vessel_name && i.vessel_name !== 'بدون وعاء') ? ' [' + i.vessel_name + ']' : ''), q: parseInt(i.quantity || i.qty || 1) }))));
    fd.append('recalled_reservation_id', recalledResID);
    fd.append('recalled_online_order_id', recalledOnlineID);
    fd.append('notes', orderType === 'table' ? 'طاولة رقم ' + tableNum : 'سفري سيارة ' + model);

    sayyarHoldInFlight = true;
    const btnHold = document.getElementById('btnHoldOrder');
    const btnHoldHtml = btnHold ? btnHold.innerHTML : '';
    const unlockHold = () => { sayyarHoldInFlight = false; if (btnHold) { btnHold.disabled = false; btnHold.style.opacity = '1'; btnHold.innerHTML = btnHoldHtml; } };
    if (btnHold) { btnHold.disabled = true; btnHold.style.opacity = '0.6'; btnHold.innerHTML = '<i class="bi bi-hourglass-split"></i> جاري تعليق الطلب...'; }

    fetch('pos.php', { method: 'POST', body: fd }).then(res => res.json()).then(async data => {
        if(data.status === 'success') {
            if (holdTicketItems.length && !data.duplicate) {
                const info = orderType === 'table' ? ('طاولة رقم ' + tableNum) : [plate, model, color].filter(Boolean).join(' - ');
                const label = parseInt(recalledResID) > 0 ? 'إضافة لطلب معلّق' : 'طلب معلّق';
                try { await Promise.race([dispatchHoldTickets({ order: 'H' + (data.reservation_id || recalledResID || ''), items: holdTicketItems, label: label, cname: name, info: info, staff: POS_STAFF_NAME }), new Promise(r => setTimeout(r, 12000))]); } catch (e) {}
            }
            resetPosInterfaceFields();
            window.location.reload();
        } else {
            unlockHold();
            fireSayyarCustomAlert(data.message, "error");
        }
    }).catch(err => { window.location.reload(); });
}

function recallOrderToCashierFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-res');
        const res = JSON.parse(rawJson);
        
        document.getElementById('posCustomerName').value = res.customer_name; 
        document.getElementById('posCustomerPhone').value = res.customer_phone;
        document.getElementById('recalledReservationHiddenID').value = res.id; 
        document.getElementById('recallActiveAlertBanner').style.display = 'block';
        customerInvoiceCartItemsPool = [];

        let meta = null;
        if (res.cart_meta_data) {
            try { meta = JSON.parse(res.cart_meta_data); } catch(e){}
        } else if (res.notes && res.notes.includes("META_DATA:")) {
            try { meta = JSON.parse(res.notes.split("META_DATA:")[1].split(" | ")[0]); } catch(e){}
        }

        if (meta) {
            document.getElementById('posHiddenVerifiedCustomerId').value = meta.customer_id || "0";
            if (meta.order_type === 'car') {
                document.getElementById('orderTypeCar').checked = true; toggleOrderTypeFields('car');
                document.getElementById('carPlateNumber').value = meta.car_plate || ''; 
                document.getElementById('carModelType').value = meta.car_model || ''; 
                document.getElementById('carColor').value = meta.car_color || '';
            } else {
                document.getElementById('orderTypeTable').checked = true; toggleOrderTypeFields('table');
                document.getElementById('posTableNumber').value = meta.table_number || '';
            }
            if (meta.cart_items) {
                meta.cart_items.forEach(ci => {
                    let parsedQty = parseInt(ci.quantity || ci.qty || 1);
                    let parsedPrice = parseFloat(ci.price || ci.sale_price || 0);

                    customerInvoiceCartItemsPool.push({
                        product_id: parseInt(ci.product_id || 0),
                        product_name: ci.product_name, price: parsedPrice, quantity: parsedQty,
                        vessel_inventory_id: ci.vessel_inventory_id || 0, vessel_name: ci.vessel_name || "بدون وعاء", variant_name: ci.variant_name || '', variant_mix: ci.variant_mix || null,
                        selected_addons_with_qty: ci.selected_addons_with_qty || (ci.selected_addons ? ci.selected_addons.reduce((o, key) => ({...o, [key]: 1}), {}) : {}),
                        reward_points_per_unit: ci.reward_points_per_unit || 0,
                        notes: ci.notes || '',
                        prep_station: ci.prep_station || 'kitchen',
                        sent_qty: parseInt(ci.sent_qty || 0),
                        by: ci.by || '', by_id: parseInt(ci.by_id || 0)
                    });
                });
            }
        }
        if(res.customer_phone) { checkCustomerLoyaltyWalletLive(res.customer_phone); }
        renderCustomerCartDOMRows(); closeCustomModalView('posReservationQueryModal');
    } catch(e) {
        console.error("Failed to parse reservation data", e);
    }
}

function executeCancelReservationInline(id, customerName) {
    if (confirm('هل أنت متأكد تماماً من إلغاء قيد طلب الزبون (' + customerName + ')؟')) {
        const fd = new FormData(); 
        fd.append('csrf_token', globalCsrfToken);
        fd.append('action_cancel_reservation_item', '1'); 
        fd.append('reservation_id', id);
        
        fetch('pos.php', { method: 'POST', body: fd }).then(res => res.json()).then(data => {
            if (data.status === 'success') {
                document.getElementById('reservation_row_id_' + id).remove();
                if (document.getElementById('recalledReservationHiddenID').value == id) { resetPosInterfaceFields(); }
                let counterOM = document.getElementById('lblLiveReservationsCounterOM');
                if(counterOM) counterOM.innerText = parseInt(counterOM.innerText) - 1;
            }
            fireSayyarCustomAlert(data.message, data.status);
        });
    }
}

// ↕️ ترتيب منتجات الكاشير (أبجدي / الأحدث / الأقدم / الأكثر مبيعاً خلال 90 يوماً) — يُحفظ الاختيار على الجهاز
function sayyarSortProducts(mode, save) {
    const grid = document.querySelector('.products-card-grid');
    if (!grid) return;
    const items = Array.from(grid.querySelectorAll(':scope > .product-item-button'));
    const num = (el, k) => parseInt(el.getAttribute(k) || '0', 10);
    const byName = (a, b) => (a.getAttribute('data-name') || '').localeCompare(b.getAttribute('data-name') || '', 'ar');
    items.sort((a, b) => {
        if (mode === 'newest') return num(b, 'data-pid') - num(a, 'data-pid');
        if (mode === 'oldest') return num(a, 'data-pid') - num(b, 'data-pid');
        if (mode === 'best') return (num(b, 'data-sold') - num(a, 'data-sold')) || byName(a, b);
        return byName(a, b);
    });
    items.forEach(el => grid.appendChild(el));
    if (save) { try { localStorage.setItem('sayyar_pos_sort', mode); } catch (e) {} }
}
document.addEventListener('DOMContentLoaded', function () {
    let m = 'best';
    try { m = localStorage.getItem('sayyar_pos_sort') || 'best'; } catch (e) {}
    const sel = document.getElementById('posProductSortSel');
    if (!sel || !sel.querySelector('option[value="' + m + '"]')) m = 'best';
    if (sel) sel.value = m;
    sayyarSortProducts(m, false);
});

function filterProductsByCat(catName, btnElement) {
    document.querySelectorAll('.category-tab-btn').forEach(btn => btn.classList.remove('active')); btnElement.classList.add('active');
    document.querySelectorAll('.product-item-button').forEach(prod => {
        if (catName === 'all' || prod.getAttribute('data-category') === catName) { prod.style.display = 'flex'; }
        else { prod.style.display = 'none'; }
    });
}

function toggleOrderTypeFields(type) {
    document.getElementById('tableNumberFieldWrapper').style.display = type === 'table' ? 'inline-flex' : 'none';
    document.getElementById('carDetailsFieldsWrapper').style.display = type === 'car' ? 'inline-flex' : 'none';
}

document.addEventListener("DOMContentLoaded", function() {
    const posCupBtn = document.getElementById("posCupBtn");
    if (posCupBtn) {
        posCupBtn.addEventListener("click", function(e) { e.stopPropagation(); document.body.classList.toggle("sidebar-show"); });
    }

    setInterval(function() {
        const now = new Date(); document.getElementById('sayyarLiveClock').innerText = now.toLocaleTimeString('ar-OM', { hour12: false });
    }, 1000);

    fetchLiveOnlineOrdersQueue();
    setInterval(fetchLiveOnlineOrdersQueue, 4000);
    try { if (sessionStorage.getItem('posOpenReservationsAfterLoad') === '1') { sessionStorage.removeItem('posOpenReservationsAfterLoad'); openCustomModalView('posReservationQueryModal'); } } catch (e) {}

    document.addEventListener("click", function(e) {
        const pDrop = document.getElementById('sayyarPhoneDropdownContainer');
        const plDrop = document.getElementById('sayyarPlateDropdownContainer');
        const mDrop = document.getElementById('sayyarModelDropdownContainer');

        if (pDrop && e.target.id !== "posCustomerPhone") { pDrop.innerHTML = ''; pDrop.style.display = 'none'; }
        if (plDrop && e.target.id !== "carPlateNumber") { plDrop.innerHTML = ''; plDrop.style.display = 'none'; }
        if (mDrop && e.target.id !== "carModelType") { mDrop.innerHTML = ''; mDrop.style.display = 'none'; }
    });
});
</script>
<script>window.VOICE_ORDER_CFG = { endpoint: 'voice_order_ai.php', userName: <?php echo json_encode((string)($_SESSION['user_name'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>, omrIcon: <?php echo json_encode(get_omr_symbol(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?> };</script>
<script src="voice_order.js?v=<?php echo file_exists('voice_order.js') ? filemtime('voice_order.js') : 1; ?>"></script>
<script>
// 📱 مزامنة المسافة تحت الشريط العلوي مع ارتفاعه الفعلي (يتغير ارتفاعه في الجوال عند التدوير)
(function () {
    function syncNavbarOffset() {
        var nav = document.querySelector('.navbar-top'), wrap = document.querySelector('.pos-page-wrapper');
        if (nav && wrap) wrap.style.marginTop = nav.offsetHeight + 'px';
    }
    window.addEventListener('resize', syncNavbarOffset);
    window.addEventListener('orientationchange', function () { setTimeout(syncNavbarOffset, 300); });
    document.addEventListener('DOMContentLoaded', syncNavbarOffset);
    window.addEventListener('load', syncNavbarOffset);
    if (window.ResizeObserver) { document.addEventListener('DOMContentLoaded', function () { var n = document.querySelector('.navbar-top'); if (n) new ResizeObserver(syncNavbarOffset).observe(n); }); }
})();
</script>
<?php if (!empty($pos_gift_set['enabled'])): ?><script>window.POS_GIFT_AMOUNTS = <?php echo json_encode((string)$pos_gift_set['amounts']); ?>;</script><script src="qrcode.js"></script><script src="jsQR.js"></script><script src="gift_pos.js?v=1"></script><?php endif; ?>
<script>
function posPayCheck(id, btn) {
    if (btn) { btn.disabled = true; btn.textContent = '...'; }
    const fd = new FormData(); fd.append('csrf_token', document.getElementById('globalCsrfToken').value); fd.append('action_pay_check', '1'); fd.append('order_id', id);
    fetch('pos.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
        fireSayyarCustomAlert(d.message, d.payment_status === 'paid' ? 'success' : 'error');
        if (typeof fetchLiveOnlineOrdersQueue === 'function') fetchLiveOnlineOrdersQueue();
    }).catch(() => { if (btn) { btn.disabled = false; btn.textContent = '⏳ تحقق من الدفع'; } });
}
</script>
<?php if (function_exists('av_js')) echo av_js(); ?>
</body>
</html>
