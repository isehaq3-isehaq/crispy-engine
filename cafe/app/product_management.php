<?php
// product_management.php
// إدارة وتوثيق المنتجات وصلاحيات الكاشير - محصن أمنياً (RCE/CSRF/XSS/Rollbacks) ومزود بالتوجيه الذكي للمحطات - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 التحقق من صلاحية الدخول
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('product_management'))) {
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

$user_role = $_SESSION['role'];
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1);

// 🎯 تحديد نطاق العرض: المدير التنفيذي يمكنه التبديل، مدير الفرع مقفل على فرعه
if ($user_role === 'executive') {
    if (isset($_GET['switch_branch_id'])) {
        $sw_val = $_GET['switch_branch_id'];
        if ($sw_val === 'all' || ctype_digit((string)$sw_val)) {
            $_SESSION['selected_pm_branch_id'] = $sw_val;
        }
    }
    $branch_id = $_SESSION['selected_pm_branch_id'] ?? 'all';
} else {
    $branch_id = $actual_branch_id; // إغلاق قسري لمدير الفرع
}

$success_msg = "";
$error_msg = "";

// ⚡ استخدام نظام الجلسات لعرض الرسائل وتأمينها من الـ XSS
if (isset($_SESSION['success_flash'])) {
    $success_msg = htmlspecialchars($_SESSION['success_flash']);
    unset($_SESSION['success_flash']);
}
if (isset($_SESSION['error_flash'])) {
    $error_msg = htmlspecialchars($_SESSION['error_flash']);
    unset($_SESSION['error_flash']);
}

// 🏗️ تأمين وجود الحقول والجداول وإضافة عزل الفروع وتوجيه المحطات
if (isset($pdo)) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS product_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category_name VARCHAR(100) NOT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $checkCats = $pdo->query("SELECT COUNT(*) FROM product_categories")->fetchColumn();
        if ($checkCats == 0) {
            $pdo->exec("INSERT INTO product_categories (category_name) VALUES ('مشروبات ساخنة'), ('مشروبات باردة'), ('مأكولات وخفائف'), ('عروض خاصة')");
        }

        // إضافة الأعمدة بشكل متوافق آمن
        $columns_to_add = [
            "ALTER TABLE system_products ADD COLUMN branch_id INT NOT NULL DEFAULT 1",
            "ALTER TABLE system_products ADD COLUMN vessels_json TEXT NULL",
            "ALTER TABLE system_products ADD COLUMN addons_json TEXT NULL",
            "ALTER TABLE system_products ADD COLUMN variants_json TEXT NULL", // 🧩 أصناف المنتج (جبن/لحم/دجاج...) وعدد كل صنف في كل وعاء
            "ALTER TABLE system_products ADD COLUMN show_cashier INT NOT NULL DEFAULT 1",
            "ALTER TABLE system_products ADD COLUMN show_online INT NOT NULL DEFAULT 1",
            "ALTER TABLE system_products ADD COLUMN category_name VARCHAR(100) NULL",
            "ALTER TABLE system_products ADD COLUMN reward_points_earned INT NOT NULL DEFAULT 0",
            "ALTER TABLE system_products ADD COLUMN prep_station VARCHAR(50) NOT NULL DEFAULT 'kitchen'", // 🎯 عمود توجيه البونات
            "ALTER TABLE system_products ADD COLUMN name_en VARCHAR(150) NULL", // 🔤 الاسم بالإنجليزي
            "ALTER TABLE system_products ADD COLUMN addons_total_max INT NOT NULL DEFAULT 0", // 🔢 الحد الأقصى لمجموع الإضافات (0 = بلا حد)
            "ALTER TABLE product_categories ADD COLUMN hide_cashier TINYINT NOT NULL DEFAULT 0" // 🙈 إخفاء الفئة من الكاشير
        ];
        foreach ($columns_to_add as $sql) {
            try { $pdo->exec($sql); } catch(\PDOException $e) {}
        }
    } catch (\PDOException $e) {
        error_log("PM DB Init Error: " . $e->getMessage());
    }
}

require_once __DIR__ . '/avail_lib.php'; // 🕒 وقت توفر المنتج
if (isset($pdo)) av_ensure($pdo);
require_once __DIR__ . '/category_perm_lib.php';
$can_hide_cats = isset($pdo) && cafe_can_hide_cats($pdo);

// 🛜 [نقطة نهاية AJAX] جلب مخزون فرع محدد ديناميكياً عند تبديل "الفرع المخصص للصنف"
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action_fetch_branch_inventory'])) {
    header('Content-Type: application/json; charset=utf-8');
    $req_branch_id = intval($_GET['branch_id'] ?? 0);
    $result = [];

    // 🛡️ مدير الفرع مقفل على فرعه فقط، بينما المدير التنفيذي يمكنه الاستعلام عن أي فرع صالح
    if ($user_role !== 'executive') {
        $req_branch_id = $actual_branch_id;
    }

    if ($req_branch_id > 0 && isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT id, item_name, unit, inventory_type FROM inventory WHERE branch_id = ? ORDER BY item_name ASC");
            $stmt->execute([$req_branch_id]);
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            error_log("PM Fetch Branch Inventory Error: " . $e->getMessage());
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

// ➕ [إضافة وعاء/مادة جديدة من القائمة المنسدلة مباشرة] تُنشأ في مخزن الفرع برصيد صفر (يُسوّى لاحقاً بالمشتريات أو الجرد)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_quick_add_vessel'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) { echo json_encode(['ok' => false, 'error' => 'انتهت الجلسة، حدّث الصفحة.']); exit; }
    $qb = intval($_POST['branch_id'] ?? 0);
    if ($user_role !== 'executive' || $qb <= 0) $qb = $actual_branch_id;
    $qname = mb_substr(trim((string)($_POST['item_name'] ?? '')), 0, 150);
    $qunit = mb_substr(trim((string)($_POST['unit'] ?? '')), 0, 30) ?: 'حبة';
    $qcat = ($_POST['kind'] ?? '') === 'addon' ? 'food' : 'packaging';
    if ($qname === '' || !isset($pdo)) { echo json_encode(['ok' => false, 'error' => 'اكتب اسم الوعاء.']); exit; }
    try {
        $chk = $pdo->prepare("SELECT id, item_name, unit FROM inventory WHERE branch_id = ? AND item_name = ? LIMIT 1");
        $chk->execute([$qb, $qname]);
        if ($row = $chk->fetch(PDO::FETCH_ASSOC)) { echo json_encode(['ok' => true, 'id' => (int)$row['id'], 'item_name' => $row['item_name'], 'unit' => $row['unit'], 'existed' => true]); exit; }
        // 🥤 الوعاء الجديد يدخل «مخزن الأوعية والتغليف»، والإضافة تبقى في مخزن المطبخ
        $qstore = ($qcat === 'packaging') ? 'packaging_store' : 'kitchen_fluid';
        $ins = $pdo->prepare("INSERT INTO inventory (branch_id, item_name, inventory_type, main_category, sub_category, quantity, unit, min_limit, avg_unit_cost) VALUES (?, ?, ?, ?, '', 0, ?, 0, 0)");
        $ins->execute([$qb, $qname, $qstore, $qcat, $qunit]);
        echo json_encode(['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'item_name' => $qname, 'unit' => $qunit, 'existed' => false]);
    } catch (\Throwable $e) {
        error_log('PM quick add vessel: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'تعذر إضافة المادة للمخزن.']);
    }
    exit;
}

// ➕ [إضافة فئة جديدة من القائمة المنسدلة مباشرة]
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_quick_add_category'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) { echo json_encode(['ok' => false, 'error' => 'انتهت الجلسة، حدّث الصفحة.']); exit; }
    $cname = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($_POST['category_name'] ?? ''))), 0, 100);
    if ($cname === '' || !isset($pdo)) { echo json_encode(['ok' => false, 'error' => 'اكتب اسم الفئة.']); exit; }
    try {
        $chk = $pdo->prepare("SELECT category_name FROM product_categories WHERE category_name = ? LIMIT 1");
        $chk->execute([$cname]);
        if ($row = $chk->fetch(PDO::FETCH_ASSOC)) { echo json_encode(['ok' => true, 'category_name' => $row['category_name'], 'existed' => true], JSON_UNESCAPED_UNICODE); exit; }
        $pdo->prepare("INSERT INTO product_categories (category_name) VALUES (?)")->execute([$cname]);
        echo json_encode(['ok' => true, 'category_name' => $cname, 'existed' => false], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        error_log('PM quick add category: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'تعذر إضافة الفئة.']);
    }
    exit;
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['error_flash'] = 'خطأ أمني: طلب غير صالح (CSRF). يرجى المحاولة مجدداً.';
        header("Location: product_management.php");
        exit;
    }

    // 🛠️ المحرك الأول: إضافة أو تحديث منتج
    if (isset($_POST['action_save_product'])) {
        $target_branch_post = ($user_role === 'executive') ? intval($_POST['target_branch_id'] ?? 1) : $actual_branch_id;
        
        $product_id    = intval($_POST['product_id'] ?? 0);
        $name_ar       = trim($_POST['name_ar'] ?? '');
        $name_en       = mb_substr(trim($_POST['name_en'] ?? ''), 0, 150);
        $category      = trim($_POST['category_name'] ?? '');
        $sale_price    = max(0, floatval($_POST['sale_price'] ?? 0.000));
        $reward_points = max(0, intval($_POST['reward_points_earned'] ?? 0));
        $prep_station  = in_array($_POST['prep_station'] ?? '', ['kitchen', 'waiter']) ? $_POST['prep_station'] : 'kitchen'; // 🎯 فلترة التوجيه
        $show_cashier  = isset($_POST['show_cashier']) ? 1 : 0;
        $show_online   = isset($_POST['show_online']) ? 1 : 0;

        // 🔒 تحقق من الملكية (IDOR) وجلب مسار الصورة القديمة للحذف
        $old_image_path = '';
        if ($product_id > 0 && isset($pdo)) {
            $stmtCheck = $pdo->prepare("SELECT branch_id, product_image FROM system_products WHERE id = ?");
            $stmtCheck->execute([$product_id]);
            $prodData = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            
            if (!$prodData) {
                $_SESSION['error_flash'] = 'المنتج المحدد غير موجود.';
                header("Location: product_management.php");
                exit;
            }
            if ($user_role !== 'executive' && intval($prodData['branch_id']) !== $actual_branch_id) {
                $_SESSION['error_flash'] = 'غير مصرح لك بتعديل منتجات هذا الفرع.';
                header("Location: product_management.php");
                exit;
            }
            $old_image_path = $prodData['product_image'] ?? '';
            $target_branch_post = intval($prodData['branch_id']); 
        }

        // 🥤 تجميع مصفوفة الأوعية
        $vessels_input = $_POST['vessels'] ?? [];
        $vessels_clean = [];
        $cross_branch_violation = false;
        if (is_array($vessels_input) && isset($pdo)) {
            foreach ($vessels_input as $v) {
                $inv_id = intval($v['inventory_id'] ?? 0);
                $price  = max(0, floatval($v['price'] ?? 0.000));
                
                if ($inv_id > 0) {
                    // 🛡️ [إصلاح حرج] التحقق أن المادة تخص فعلاً نفس فرع المنتج المستهدف، وإلا نرفض الحفظ بالكامل
                    $stmtInv = $pdo->prepare("SELECT item_name FROM inventory WHERE id = ? AND branch_id = ? LIMIT 1");
                    $stmtInv->execute([$inv_id, $target_branch_post]);
                    $vessel_real_name = $stmtInv->fetchColumn();
                    if ($vessel_real_name) {
                        // 🆕 [توفر الوعاء] التقاط وتعقيم خانات الاختيار الأربع (كل واحدة مستقلة، اختيار متعدد مسموح)
                        $raw_avail = $v['availability'] ?? [];
                        $availability_clean = [
                            'dine_in'      => !empty($raw_avail['dine_in']),
                            'takeaway'     => !empty($raw_avail['takeaway']),
                            'online'       => !empty($raw_avail['online']),
                            'dine_in_only' => !empty($raw_avail['dine_in_only']),
                        ];

                        $vessels_clean[] = [
                            'inventory_id' => $inv_id,
                            'vessel_name'  => trim($vessel_real_name),
                            'price'        => $price,
                            'availability' => $availability_clean,
                            'addons_max'   => max(0, min(99, intval($v['addons_max'] ?? 0))) // 🔢 حد مجموع الإضافات لهذا الوعاء (0 = حد المنتج)
                        ];
                    } else {
                        $cross_branch_violation = true;
                    }
                }
            }
        }
        $vessels_json_str = json_encode($vessels_clean, JSON_UNESCAPED_UNICODE);

        // ➕ تجميع مصفوفة الإضافات
        $addons_input = $_POST['addons'] ?? [];
        $addons_clean = [];
        if (is_array($addons_input) && isset($pdo)) {
            foreach ($addons_input as $a) {
                $inv_id = intval($a['inventory_id'] ?? 0);
                $price  = max(0, floatval($a['price'] ?? 0.000));
                $max_qty = max(0, min(99, intval($a['max_qty'] ?? 0))); // 0 = بلا حد
                $stock_qty = max(0, min(9999, round(floatval($a['stock_qty'] ?? 0), 3))); // كمية الخصم من المخزون لكل وحدة إضافة (0 = بلا خصم)
                
                if ($inv_id > 0) {
                    // 🛡️ [إصلاح حرج] نفس التحقق لعزل الفرع على الإضافات أيضاً
                    $stmtInv = $pdo->prepare("SELECT item_name FROM inventory WHERE id = ? AND branch_id = ? LIMIT 1");
                    $stmtInv->execute([$inv_id, $target_branch_post]);
                    $addon_real_name = $stmtInv->fetchColumn();
                    if ($addon_real_name) {
                        $addons_clean[] = [
                            'inventory_id' => $inv_id,
                            'addon_name'   => trim($addon_real_name),
                            'price'        => $price
                            ,'max_qty'      => $max_qty
                            ,'stock_qty'    => $stock_qty
                        ];
                    } else {
                        $cross_branch_violation = true;
                    }
                }
            }
        }
        $addons_json_str = json_encode($addons_clean, JSON_UNESCAPED_UNICODE);

        // 🧩 تجميع أصناف المنتج: كل صنف مربوط بصنف مخزون، وله سعر إضافي، وكمية الخصم لكل وعاء (0 = بدون وعاء)
        $variants_input = $_POST['variants'] ?? [];
        $variants_clean = [];
        $valid_vessel_ids = array_map(fn($vv) => (int)$vv['inventory_id'], $vessels_clean);
        if (is_array($variants_input) && isset($pdo)) {
            $seen_variant_names = [];
            foreach ($variants_input as $vr) {
                $inv_id = intval($vr['inventory_id'] ?? 0);
                if ($inv_id <= 0) continue;
                $stmtInv = $pdo->prepare("SELECT item_name FROM inventory WHERE id = ? AND branch_id = ? LIMIT 1");
                $stmtInv->execute([$inv_id, $target_branch_post]);
                $item_real_name = $stmtInv->fetchColumn();
                if (!$item_real_name) { $cross_branch_violation = true; continue; }
                $label = trim(mb_substr(strip_tags((string)($vr['label'] ?? '')), 0, 40));
                if ($label === '') $label = trim($item_real_name);
                if (isset($seen_variant_names[$label])) continue; // اسم الصنف فريد داخل المنتج
                $seen_variant_names[$label] = true;
                $qty_map = [];
                foreach ((array)($vr['qty'] ?? []) as $vk => $qv) {
                    $vk = intval($vk);
                    if ($vk !== 0 && !in_array($vk, $valid_vessel_ids, true)) continue;
                    if (trim((string)$qv) === '') continue;
                    $qty_map[(string)$vk] = max(0, min(9999, round(floatval($qv), 3)));
                }
                $variants_clean[] = [
                    'inventory_id' => $inv_id,
                    'variant_name' => $label,
                    'price'        => max(0, round(floatval($vr['price'] ?? 0), 3)),
                    'qty'          => (object)$qty_map,
                ] + (!empty($vr['mix']) ? ['mix' => 1] : []);
            }
        }
        $variants_json_str = json_encode($variants_clean, JSON_UNESCAPED_UNICODE);

        if ($cross_branch_violation) {
            $_SESSION['error_flash'] = "خطأ: بعض الأوعية/الإضافات المختارة تخص مخزون فرع مختلف عن الفرع المستهدف للمنتج. يرجى تحديث الفرع بالقائمة أولاً حتى تظهر مواد مخزنه الصحيحة، ثم أعد الاختيار.";
            header("Location: product_management.php");
            exit;
        }

        // 🛡️ معالجة رفع الصورة 
        $product_image_path = trim($_POST['existing_image'] ?? '');
        $new_uploaded_file = '';

        if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
            
            if ($_FILES['product_image']['size'] > 2 * 1024 * 1024) {
                $_SESSION['error_flash'] = "حجم الصورة يتجاوز الحد المسموح به (2 ميجابايت).";
                header("Location: product_management.php");
                exit;
            }

            $allowed_ext = ['jpg', 'jpeg', 'png', 'webp'];
            $allowed_mime = ['image/jpeg', 'image/png', 'image/webp'];
            
            $file_tmp = $_FILES['product_image']['tmp_name'];
            $file_name_original = $_FILES['product_image']['name'];
            $ext = strtolower(pathinfo($file_name_original, PATHINFO_EXTENSION));
            
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if (!$finfo) {
                error_log("Finfo DB Open Error during product upload.");
                $_SESSION['error_flash'] = "خطأ في السيرفر أثناء معالجة الملف. يرجى مراجعة الدعم الفني.";
                header("Location: product_management.php");
                exit;
            }
            $real_mime = finfo_file($finfo, $file_tmp);
            finfo_close($finfo);
            
            if (in_array($ext, $allowed_ext) && in_array($real_mime, $allowed_mime)) {
                $dest_dir = function_exists('cafe_path') ? cafe_path('uploads/products/') : 'uploads/products/';
                if (!is_dir($dest_dir)) { 
                    mkdir($dest_dir, 0755, true); 
                    file_put_contents($dest_dir . '.htaccess', "php_flag engine off\n<FilesMatch \"\.(php|phtml|php3|php4|php5|pl|py|jsp|asp|html|htm|shtml|sh|cgi)$\">\nOrder allow,deny\nDeny from all\n</FilesMatch>");
                    file_put_contents($dest_dir . 'index.html', "");
                }
                
                $new_file_name = bin2hex(random_bytes(16)) . '.' . $ext;
                $target_path = $dest_dir . $new_file_name;

                if (move_uploaded_file($file_tmp, $target_path)) {
                    $product_image_path = 'uploads/products/' . $new_file_name;
                    $new_uploaded_file = $target_path; 
                }
            } else {
                $_SESSION['error_flash'] = "امتداد أو نوع الصورة غير مسموح به أمنياً. يرجى رفع (JPG, PNG, WEBP).";
                header("Location: product_management.php");
                exit;
            }
        }

        if (!empty($name_ar) && isset($pdo)) {
            try {
                if ($product_id > 0) {
                    $stmt = $pdo->prepare("UPDATE system_products SET branch_id = ?, name_ar = ?, name_en = ?, category_name = ?, sale_price = ?, product_image = ?, vessels_json = ?, addons_json = ?, variants_json = ?, show_cashier = ?, show_online = ?, reward_points_earned = ?, prep_station = ? WHERE id = ?");
                    $stmt->execute([$target_branch_post, $name_ar, $name_en, $category, $sale_price, $product_image_path, $vessels_json_str, $addons_json_str, $variants_json_str, $show_cashier, $show_online, $reward_points, $prep_station, $product_id]);
                    $saved_product_id = $product_id;
                    $_SESSION['success_flash'] = "✅ تم تحديث وتعديل الصنف الحالي بنجاح!";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO system_products (branch_id, name_ar, name_en, category_name, sale_price, product_image, vessels_json, addons_json, variants_json, show_cashier, show_online, reward_points_earned, prep_station) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$target_branch_post, $name_ar, $name_en, $category, $sale_price, $product_image_path, $vessels_json_str, $addons_json_str, $variants_json_str, $show_cashier, $show_online, $reward_points, $prep_station]);
                    $saved_product_id = (int)$pdo->lastInsertId();
                    $_SESSION['success_flash'] = "🎉 تم إضافة الصنف الجديد بنجاح مع توجيهه لمحطة الإعداد المناسبة!";
                }

                // 🕒 وقت توفر المنتج (فارغ = طوال الوقت)
                try { $pdo->prepare("UPDATE system_products SET avail_json = ? WHERE id = ?")->execute([av_clean_post($_POST), (int)($saved_product_id ?? 0)]); } catch (\Throwable $e) { error_log('PM avail: ' . $e->getMessage()); }
                if (($_POST['avail_mode'] ?? '') === 'time' && av_clean_post($_POST) === null) $_SESSION['success_flash'] .= ' ⚠️ لم يُحفظ وقت التوفر لأن الفترة غير مكتملة، فالمنتج متوفر طوال الوقت.';
                // 🔢 الحد الأقصى لمجموع الإضافات (للوحدة/الوعاء الواحد)
                try { $pdo->prepare("UPDATE system_products SET addons_total_max = ? WHERE id = ?")->execute([max(0, min(99, intval($_POST['addons_total_max'] ?? 0))), (int)($saved_product_id ?? 0)]); } catch (\Throwable $e) { error_log('PM addons_total_max: ' . $e->getMessage()); }

                if (!empty($new_uploaded_file) && !empty($old_image_path) && file_exists(function_exists('cafe_path') ? cafe_path($old_image_path) : $old_image_path)) {
                    unlink(function_exists('cafe_path') ? cafe_path($old_image_path) : $old_image_path);
                }

            } catch (\Exception $e) {
                if (!empty($new_uploaded_file) && file_exists($new_uploaded_file)) {
                    unlink($new_uploaded_file);
                }
                error_log("Product Save Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في النظام أثناء حفظ بيانات المنتج.";
            }
        } else {
            $_SESSION['error_flash'] = "عذراً، يجب ملء اسم المنتج بالكامل.";
        }
        
        session_write_close();
        header("Location: product_management.php");
        exit;
    }

    // 🛠️ المحرك الثالث: تبديل فوري لظهور المنتج بالكاشير أو الأونلاين (زر 🔳 السريع)
    if (isset($_POST['action_toggle_visibility'])) {
        $toggle_id    = intval($_POST['toggle_id'] ?? 0);
        $toggle_field = $_POST['toggle_field'] ?? '';

        // 🛡️ Whitelist صارم لاسم العمود لمنع أي حقن أو تعديل عمود غير مقصود
        if (!in_array($toggle_field, ['show_cashier', 'show_online'], true)) {
            $_SESSION['error_flash'] = "طلب تبديل غير صالح.";
            header("Location: product_management.php");
            exit;
        }

        if ($toggle_id > 0 && isset($pdo)) {
            try {
                $stmtCheck = $pdo->prepare("SELECT branch_id, show_cashier, show_online FROM system_products WHERE id = ?");
                $stmtCheck->execute([$toggle_id]);
                $prodData = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                if (!$prodData) {
                    $_SESSION['error_flash'] = "المنتج المحدد غير موجود.";
                } elseif ($user_role !== 'executive' && intval($prodData['branch_id']) !== $actual_branch_id) {
                    $_SESSION['error_flash'] = "غير مصرح لك بتعديل منتجات هذا الفرع.";
                } else {
                    $new_value = intval($prodData[$toggle_field]) === 1 ? 0 : 1;
                    $stmtUpd = $pdo->prepare("UPDATE system_products SET `$toggle_field` = ? WHERE id = ?");
                    $stmtUpd->execute([$new_value, $toggle_id]);

                    $field_label = ($toggle_field === 'show_cashier') ? 'الكاشير' : 'الأونلاين';
                    $status_label = $new_value === 1 ? 'إظهار' : 'إخفاء';
                    $_SESSION['success_flash'] = "✅ تم $status_label المنتج من شاشة $field_label بنجاح.";
                }
            } catch (\Exception $e) {
                error_log("Product Toggle Visibility Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ أثناء تبديل حالة الظهور.";
            }
        }
        header("Location: product_management.php");
        exit;
    }

    // 🙈 إظهار/إخفاء فئة كاملة من شاشة الكاشير (بدون حذف أو تعديل المنتجات) — لمن يملك الصلاحية
    if (isset($_POST['action_toggle_cat_cashier'])) {
        $cat_id = intval($_POST['cat_id'] ?? 0);
        if (!$can_hide_cats) {
            $_SESSION['error_flash'] = "ليست لديك صلاحية إخفاء الفئات. اطلبها من المدير التنفيذي.";
        } elseif ($cat_id > 0 && isset($pdo)) {
            try {
                [$ok, $m] = cafe_toggle_cat_cashier($pdo, $cat_id);
                $_SESSION[$ok ? 'success_flash' : 'error_flash'] = $m;
            } catch (\Throwable $e) {
                error_log('PM toggle category: ' . $e->getMessage());
                $_SESSION['error_flash'] = "تعذر تغيير ظهور الفئة.";
            }
        }
        header("Location: product_management.php");
        exit;
    }

    // 🛠️ المحرك الثاني: معالجة حذف المنتج الفوري 
    if (isset($_POST['action_delete_product'])) {
        $del_id = intval($_POST['delete_id'] ?? 0);
        if ($del_id > 0 && isset($pdo)) {
            try {
                $stmtCheck = $pdo->prepare("SELECT branch_id, product_image FROM system_products WHERE id = ?");
                $stmtCheck->execute([$del_id]);
                $prodData = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                
                if ($prodData) {
                    if ($user_role !== 'executive' && intval($prodData['branch_id']) !== $actual_branch_id) {
                        $_SESSION['error_flash'] = "غير مصرح لك بشطب منتجات هذا الفرع.";
                    } else {
                        $pdo->prepare("DELETE FROM system_products WHERE id = ?")->execute([$del_id]);
                        
                        if (!empty($prodData['product_image']) && file_exists(function_exists('cafe_path') ? cafe_path($prodData['product_image']) : $prodData['product_image'])) {
                            unlink(function_exists('cafe_path') ? cafe_path($prodData['product_image']) : $prodData['product_image']);
                        }
                        $_SESSION['success_flash'] = "💥 تم شطب الصنف المحدد نهائياً بنجاح!";
                    }
                }
            } catch (\Exception $e) {
                error_log("Product Delete Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في النظام أثناء محاولة شطب المنتج.";
            }
        }
        session_write_close();
        header("Location: product_management.php");
        exit;
    }
}

// 📊 جلب كشوفات البيانات مع تطبيق العزل (Branch Isolation)
$categories_list = [];
$inventory_pool  = [];
$products_list   = [];
$branches_list   = [];
$current_branch_name = "الفرع الرئيسي";

if (isset($pdo)) {
    try {
        $categories_list = $pdo->query("SELECT * FROM product_categories ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

        // 🛡️ [إصلاح حرج] تصفية مخزون قائمة الأوعية/الإضافات الابتدائية بفرع محدد بدل جلب كل الفروع مجتمعة
        $initial_inventory_branch = ($user_role === 'executive')
            ? (($branch_id === 'all') ? 1 : intval($branch_id))
            : $actual_branch_id;
        $stmtInvPool = $pdo->prepare("SELECT id, item_name, unit, quantity, inventory_type FROM inventory WHERE branch_id = ? ORDER BY item_name ASC");
        $stmtInvPool->execute([$initial_inventory_branch]);
        $inventory_pool = $stmtInvPool->fetchAll(PDO::FETCH_ASSOC);
        
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch(\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        if ($branch_id === 'all') {
            $current_branch_name = "🌐 كافة الفروع";
            $stmtProd = $pdo->query("SELECT p.*, COALESCE(b.branch_name, 'الفرع الرئيسي') AS branch_name FROM system_products p LEFT JOIN branches b ON p.branch_id = b.id ORDER BY p.id DESC");
            $products_list = $stmtProd->fetchAll(PDO::FETCH_ASSOC);
        } else {
            foreach ($branches_list as $b) {
                if ($b['id'] == $branch_id) { $current_branch_name = $b['branch_name']; break; }
            }
            $stmtProd = $pdo->prepare("SELECT p.*, COALESCE(b.branch_name, 'الفرع الرئيسي') AS branch_name FROM system_products p LEFT JOIN branches b ON p.branch_id = b.id WHERE p.branch_id = ? ORDER BY p.id DESC");
            $stmtProd->execute([intval($branch_id)]);
            $products_list = $stmtProd->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (\Exception $e) {
        error_log("Fetch Dashboard PM Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>إدارة منتجات وأوعية المخزن - شاي سيّار</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --pm-bg-outer: #0E121A; --pm-bg-main: #EFEBE3; --pm-bg-card: #FFFFFF;
            --pm-red: #B82929; --pm-green: #0F754C; --pm-orange: #D97706; --pm-blue: #1D4ED8; --pm-text: #222222; --pm-border: #E2E8F0;
            --sidebar-width: 240px;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--pm-bg-outer); min-height: 100vh; overflow-x: hidden; position: relative; transition: all 0.4s ease; }
        
        .pm-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; overflow-x: hidden !important; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; left: auto !important; bottom: 0; width: var(--sidebar-width); z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .sidebar-overlay { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0, 0, 0, 0.5); z-index: 9998 !important; display: none; opacity: 0; transition: opacity 0.4s ease; }
        body.sidebar-show .sidebar-overlay { display: block; opacity: 1; }

        .pm-content-container { background-color: var(--pm-bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        @media (min-width: 992px) { body.sidebar-show .pm-content-container { right: var(--sidebar-width); width: calc(100% - var(--sidebar-width)); } }
        
        .pm-header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap:wrap; gap:10px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 12px; }
        
        .cup-toggle-btn { width: 44px !important; height: 44px !important; min-width: 44px !important; max-width: 44px !important; display: inline-flex !important; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); transition: all 0.3s; z-index: 10000; border: 1px solid rgba(184, 41, 41, 0.15); padding: 0; margin: 0; }
        .cup-toggle-btn:hover { background: rgba(184, 41, 41, 0.15); transform: scale(1.05); }
        .cup-toggle-btn img { width: 24px !important; height: 24px !important; object-fit: contain; }

        .exec-branch-switcher-select { padding: 8px 12px; border-radius: 8px; border: 1px solid var(--pm-red); font-size: 13px; font-weight: bold; color: var(--pm-red); background: #FFF; outline: none; cursor: pointer; }

        .alert-box { padding: 12px 18px; border-radius: 8px; font-weight: bold; font-size: 13px; margin-bottom: 20px; text-align: center; }
        .alert-success { background: #DCFCE7; color: var(--pm-green); border: 1px solid #BBF7D0; }
        .alert-error { background: #FEE2E2; color: var(--pm-red); border: 1px solid #FCA5A5; }

        .pm-grid-layout { display: grid; grid-template-columns: 1fr 1.2fr; gap: 25px; }
        @media (max-width: 992px) { .pm-grid-layout { grid-template-columns: 1fr; } }

        .pm-card { background: var(--pm-bg-card); border-radius: 16px; border: 1px solid var(--pm-border); padding: 22px; box-shadow: 0 4px 6px rgba(0,0,0,0.02); height: fit-content; }
        .pm-card-title { font-size: 15px; font-weight: 700; color: var(--pm-red); margin-bottom: 18px; border-bottom: 2px solid #F1ECE4; padding-bottom: 6px; display: flex; align-items: center; gap: 8px; justify-content: space-between; }

        .form-group-inline { display: flex; flex-direction: column; gap: 6px; margin-bottom: 15px; width: 100%; }
        .form-group-inline label { font-size: 13px; font-weight: 700; color: var(--pm-text); }
        .form-group-inline input, .form-group-inline select { padding: 11px; border: 1px solid #D1D1D1; border-radius: 8px; font-size: 13px; outline: none; background: #FFF; width: 100%; }
        
        .dynamic-row-box { background: #FAF9F5; border: 1px dashed var(--pm-border); padding: 12px; border-radius: 10px; margin-bottom: 15px; }
        .dynamic-input-item { display: grid; grid-template-columns: 1.8fr 1fr auto; gap: 10px; align-items: center; margin-bottom: 8px; }
        /* 📱 أسماء المواد الطويلة في القوائم كانت توسّع النموذج أكبر من الشاشة (مثل شاي كرك بعدة أوعية) */
        .dynamic-input-item > * { min-width: 0; }
        .dynamic-input-item select, .vessel-row-wrapper select, .variant-row-wrapper select { width: 100%; max-width: 100%; min-width: 0; text-overflow: ellipsis; }
        .vessel-row-wrapper, .variant-row-wrapper, .dynamic-row-box, #mainProductFormElement { min-width: 0; max-width: 100%; }
        .vessel-row-wrapper label, .variant-row-wrapper label { white-space: normal !important; }
        
        .btn-action-master { background: var(--pm-red); color: #FFF; border: none; padding: 11px 20px; border-radius: 8px; font-weight: bold; font-size: 13px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 4px 10px rgba(184, 41, 41, 0.2); justify-content: center; width: 100%; transition: all 0.3s; }
        .btn-action-secondary { background: var(--pm-green); color: white; padding: 5px 10px; border: none; border-radius: 6px; font-size: 11px; font-weight: bold; cursor: pointer; }

        table { width: 100%; border-collapse: collapse; margin-top: 10px; background: white; font-size: 11px; border-radius: 8px; overflow: hidden; }
        table th, table td { padding: 12px 10px; text-align: right; border-bottom: 1px solid var(--pm-border); }
        table th { background: #FAF8F4; font-weight: 700; color: var(--pm-text); }
        table tr:hover { background: #FAF9F6; }
        
        .btn-table-edit { background: var(--pm-orange); color: white; border: none; padding: 5px 10px; border-radius: 6px; font-size: 11px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
        .btn-visibility-toggle { border: none; padding: 4px 8px; border-radius: 6px; font-size: 10px; font-weight: bold; cursor: pointer; width: 100%; }
        .btn-visibility-toggle.is-visible { background: #DCFCE7; color: var(--pm-green); border: 1px solid #BBF7D0; }
        .btn-visibility-toggle.is-hidden { background: #FEE2E2; color: var(--pm-red); border: 1px solid #FCA5A5; }
        .btn-table-delete { background: var(--pm-red); color: white; border: none; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }

        .search-products-inp { width: 100%; padding: 8px 12px; border: 1px solid var(--pm-border); border-radius: 8px; font-size: 12px; outline: none; margin-bottom: 10px; }
        .search-products-inp:focus { border-color: var(--pm-red); }
        .prep-badge { padding: 3px 6px; border-radius: 4px; font-size: 10px; font-weight: bold; }
        .prep-kitchen { background: #FEF3C7; color: #92400E; border: 1px solid #FDE68A; }
        .prep-waiter { background: #E0E7FF; color: #3730A3; border: 1px solid #A5B4FC; }

        /* 📱 الجوال/التابلت بالوضع الأفقي: الجدول يناسب عرض الشاشة بدون تمرير جانبي */
        html { -webkit-text-size-adjust: 100%; text-size-adjust: 100%; }
        @media (max-width: 1100px) {
            .pm-card { padding: 12px; }
            #masterProductsListTable { font-size: 10.5px; }
            #masterProductsListTable th, #masterProductsListTable td { padding: 8px 5px; }
            #masterProductsListTable th { white-space: normal; }
            #masterProductsListTable th:nth-child(7), #masterProductsListTable th:nth-child(8) { min-width: 0 !important; }
            #masterProductsListTable td:nth-child(6) { min-width: 180px; word-break: break-word; line-height: 1.6; }
            #masterProductsListTable td:nth-child(8) { white-space: normal !important; }
            #masterProductsListTable td:nth-child(8) > * { display: flex !important; width: 100%; justify-content: center; margin: 3px 0 !important; }
            #masterProductsListTable td:nth-child(8) button, #masterProductsListTable td:nth-child(8) a { width: 100%; justify-content: center; padding: 6px 8px; }
            #masterProductsListTable .btn-visibility-toggle { padding: 4px 5px; white-space: nowrap; }
            #masterProductsListTable td.p-name-td strong { font-size: 12px !important; }
        }
    </style>
</head>
<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<div class="pm-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="pm-content-container">
        <div class="pm-header-zone">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="cupToggle" title="اضغط لإزاحة القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color: var(--pm-red); font-size: 20px;"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 style="font-size:22px; color:var(--pm-red); font-weight:700; margin-bottom:4px;">إدارة منتجات وعروض "شاي سيّار"</h1>
                    <span style="font-size:12px; font-weight:500; color:#666;">تحديث وتعيين الأسعار التفاعلية والأوعية المربوطة بالمخزن - (<?php echo htmlspecialchars($current_branch_name); ?>)</span>
                </div>
            </div>

            <?php if ($user_role === 'executive'): ?>
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:12px; font-weight:bold;">اختر النطاق:</span>
                    <select class="exec-branch-switcher-select" onchange="window.location.href='product_management.php?switch_branch_id=' + this.value">
                        <option value="all" <?php echo ($branch_id === 'all') ? 'selected' : ''; ?>>🌐 كافة الفروع</option>
                        <option disabled>───────────────</option>
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo htmlspecialchars($b['id']); ?>" <?php echo ($branch_id == $b['id'] && $branch_id !== 'all') ? 'selected' : ''; ?>>
                                📍 <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع #' . $b['id']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($success_msg)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo $success_msg; ?></div>
        <?php endif; ?>
        <?php if (!empty($error_msg)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-triangle-fill"></i> <?php echo $error_msg; ?></div>
        <?php endif; ?>

        <div class="pm-grid-layout">
            <div class="pm-card">
                <div class="pm-card-title" id="formDynamicTitleZone">
                    <span><i class="bi bi-plus-circle-fill"></i> إضافة منتج جديد للفروع</span>
                </div>
                
                <form action="product_management.php" method="POST" enctype="multipart/form-data" id="mainProductFormElement">
                    <!-- 🛡️ حقل حماية مخفي -->
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    
                    <input type="hidden" name="product_id" id="form_product_id" value="0">
                    <input type="hidden" name="existing_image" id="form_existing_image" value="">

                    <?php if ($user_role === 'executive'): ?>
                        <div class="form-group-inline">
                            <label><i class="bi bi-building"></i> الفرع المخصص للصنف *</label>
                            <select name="target_branch_id" id="form_target_branch_id" required onchange="refreshInventoryDropdownTemplate(this.value)">
                                <?php foreach ($branches_list as $b): ?>
                                    <option value="<?php echo htmlspecialchars($b['id']); ?>" <?php echo ($b['id'] == ($branch_id === 'all' ? 1 : $branch_id)) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($b['branch_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                        <div class="form-group-inline">
                            <label>اسم المنتج (عربي) *</label>
                            <input type="text" name="name_ar" id="form_name_ar" required placeholder="مثال: شاي كرك">
                        </div>
                        <div class="form-group-inline">
                            <label>اسم المنتج (English)</label>
                            <input type="text" name="name_en" id="form_name_en" dir="ltr" maxlength="150" placeholder="e.g. Karak Tea">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                        <div class="form-group-inline">
                            <label>الفئة التابع لها الصنف</label>
                            <select name="category_name" id="form_category_name" required>
                                <option value="">-- اختر الفئة --</option>
                                <?php foreach ($categories_list as $cat): ?>
                                    <option value="<?php echo htmlspecialchars($cat['category_name']); ?>"><?php echo htmlspecialchars($cat['category_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group-inline">
                            <label>السعر الافتراضي العام (<?php echo omr_sym(); ?>)</label>
                            <input type="number" name="sale_price" id="form_sale_price" step="0.001" min="0" value="0.400" required>
                        </div>
                    </div>
                    
                    <!-- 🎯 حقل توجيه التحضير -->
                    <div class="form-group-inline">
                        <label><i class="bi bi-diagram-2"></i> محطة التحضير (توجيه البونات) *</label>
                        <select name="prep_station" id="form_prep_station" required>
                            <option value="kitchen">🍳 المطبخ الرئيسي (المأكولات)</option>
                            <option value="waiter">☕ كاونتر النادل / الباريستا (المشروبات)</option>
                        </select>
                    </div>

                    <div class="form-group-inline">
                        <label style="color:var(--pm-green);"><i class="bi bi-star-fill"></i> عدد نقاط مكافأة الصنف المباشرة</label>
                        <input type="number" name="reward_points_earned" id="form_reward_points_earned" value="0" min="0" required placeholder="مثال: 5">
                    </div>

                    <div class="form-group-inline">
                        <label>صورة المنتج التعريفية (jpg, png, webp) - يفضل ألا تتجاوز 2MB</label>
                        <input type="file" name="product_image" accept="image/jpeg,image/png,image/webp">
                    </div>

                    <div class="dynamic-row-box">
                        <label style="font-size:12px; font-weight:700; color:#7C3AED; display:block; margin-bottom:8px;"><i class="bi bi-ui-checks-grid"></i> أصناف المنتج (مثل: جبن، لحم، دجاج) — اختياري:</label>
                        <p style="font-size:11px; color:#666; margin:0 0 8px;">إذا أضفت أصنافاً يختار الكاشير <b>الصنف أولاً</b> ثم الوعاء والإضافات. اربط كل صنف بصنف المخزون الذي يُخصم منه (مثل «سمبوسة جبن»)، واكتب <b>عدد الحبات في كل وعاء</b> (مثلاً جبن 5 في العلبة، لحم 4). والوعاء نفسه (العلبة) يُخصم من وصفة المنتج في «تأسيس المكونات والوصفات».</p>
                        <div id="variantsDynamicPoolContainer"></div>
                        <button type="button" class="btn-action-secondary" style="background:#7C3AED; color:white;" onclick="addNewVariantRow()">➕ إضافة صنف</button>
                    </div>

                    <div class="dynamic-row-box">
                        <label style="font-size:12px; font-weight:700; color:var(--pm-red); display:block; margin-bottom:8px;"><i class="bi bi-cup-straw"></i> ربط خيارات أحجام الأوعية (من المخزن) — اختياري:</label>
                        <p style="font-size:11px; color:#666; margin:0 0 8px;">يمكن حفظ المنتج بدون أوعية أو مكونات، ويُباع بسعره الأساسي. المخزون لا يمنع البيع: يُخصم عند البيع وقد يصبح سالباً حتى تسوّيه بالمشتريات أو الجرد.</p>
                        <div id="vesselsDynamicRowsPoolContainer"></div>
                        <button type="button" class="btn-action-secondary" onclick="addNewVesselRowToDOM()">➕ إضافة وعاء وحجم مخصص للمنتج</button>
                    </div>

                    <div class="dynamic-row-box">
                        <label style="font-size:12px; font-weight:700; color:var(--pm-green); display:block; margin-bottom:8px;"><i class="bi bi-plus-circle-fill"></i> ربط الإضافات والتحسينات المتاحة (من المخزن):</label>
                        <p style="font-size:11px; color:#666; margin:0 0 8px;">لكل إضافة: السعر، و<b>الحد الأقصى</b> لعدد ما يُطلب منها في الوجبة الواحدة (فارغ = بلا حد)، و<b>خصم المخزون</b> = كم يُخصم من صنف المخزون المختار لكل وحدة إضافة عند البيع (مثال: إضافة «حبة» مرتبطة بصنف «مصانف» وخصمها 1). فارغ = لا خصم.</p>
                        <div id="addonsDynamicPoolContainer"></div>
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; background:#FFFBEB; border:1px dashed #F59E0B; border-radius:8px; padding:8px 10px; margin:6px 0 10px;">
                            <label for="form_addons_total_max" style="font-size:12px; font-weight:700; color:#92400E;">🔢 الحد الأقصى لمجموع الإضافات في الوعاء/الوجبة الواحدة:</label>
                            <input type="number" name="addons_total_max" id="form_addons_total_max" min="0" max="99" step="1" placeholder="بلا حد" style="width:90px; padding:7px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
                            <small style="color:#92400E; font-size:11px; width:100%;">مثال: 2 ← يمكن اختيار جبن 1 + لحم 1، ولا يمكن إضافة ثالثة. فارغ = بلا حد. ويمكن تحديد حد مختلف لكل وعاء من خانة «حد الإضافات» في الأوعية أعلاه.</small>
                        </div>
                        <button type="button" class="btn-action-secondary" style="background:var(--pm-text); color:white;" onclick="addNewAddonRowToPool()">➕ إضافة خيار تعديل / نكهة إضافية</button>
                    </div>

                    <div style="margin-bottom:15px; display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" name="show_cashier" value="1" id="form_show_cashier" checked style="width:16px; height:16px; accent-color:var(--pm-red);">
                        <label for="form_show_cashier" style="font-size:12px; font-weight:bold; cursor:pointer;">العرض والبيع الفوري في شاشة الكاشير (POS)</label>
                    </div>

                    <div style="margin-bottom:15px; display:flex; align-items:center; gap:8px;">
                        <input type="checkbox" name="show_online" value="1" id="form_show_online" checked style="width:16px; height:16px; accent-color:var(--pm-blue);">
                        <label for="form_show_online" style="font-size:12px; font-weight:bold; cursor:pointer;">العرض والطلب عبر صفحة الأونلاين</label>
                    </div>

                    <!-- 🕒 وقت توفر المنتج -->
                    <div style="margin-bottom:15px; background:#FFFBEB; border:1px dashed #F59E0B; border-radius:10px; padding:10px;">
                        <div style="font-weight:bold; color:#92400E; font-size:13px; margin-bottom:6px;">🕒 وقت التوفر</div>
                        <div style="display:flex; gap:14px; flex-wrap:wrap; font-size:12px; margin-bottom:6px;">
                            <label style="display:flex; align-items:center; gap:4px; margin:0; cursor:pointer;"><input type="radio" name="avail_mode" value="open" id="form_avail_open" checked onchange="pmAvailToggle()"> مفتوح طوال الوقت</label>
                            <label style="display:flex; align-items:center; gap:4px; margin:0; cursor:pointer;"><input type="radio" name="avail_mode" value="time" id="form_avail_time" onchange="pmAvailToggle()"> في وقت محدد</label>
                        </div>
                        <div id="pmAvailBox" style="display:none; font-size:12px;">
                            <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap; margin-bottom:6px;"><b>الفترة 1:</b> من <input type="time" name="avail_from1" id="form_avail_from1" style="padding:5px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit;"> إلى <input type="time" name="avail_to1" id="form_avail_to1" style="padding:5px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit;"></div>
                            <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap; margin-bottom:6px;"><b>الفترة 2 (اختياري):</b> من <input type="time" name="avail_from2" id="form_avail_from2" style="padding:5px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit;"> إلى <input type="time" name="avail_to2" id="form_avail_to2" style="padding:5px; border:1px solid #CBD5E1; border-radius:6px; font-family:inherit;"></div>
                            <div style="margin-bottom:4px;"><b>الأيام</b> <small style="color:#666;">(بدون اختيار = كل الأيام)</small></div>
                            <div style="display:flex; gap:8px; flex-wrap:wrap;"><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="0" class="av-day" style="width:14px; height:14px;"> الأحد</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="1" class="av-day" style="width:14px; height:14px;"> الاثنين</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="2" class="av-day" style="width:14px; height:14px;"> الثلاثاء</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="3" class="av-day" style="width:14px; height:14px;"> الأربعاء</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="4" class="av-day" style="width:14px; height:14px;"> الخميس</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="5" class="av-day" style="width:14px; height:14px;"> الجمعة</label><label style="display:flex; align-items:center; gap:3px; font-size:12px; margin:0; cursor:pointer;"><input type="checkbox" name="avail_days[]" value="6" class="av-day" style="width:14px; height:14px;"> السبت</label></div>
                            <small style="color:#92400E; display:block; margin-top:6px;">خارج هذا الوقت يظهر المنتج باهتاً مع وقته ولا يمكن إضافته في الكاشير ولا في طلب الزبون. فترة مثل 10 م إلى 2 ص تعبر منتصف الليل.</small>
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                        <button type="submit" name="action_save_product" class="btn-action-master" id="formMasterSubmitBtn"><span id="submitBtnTextLabelZone">حفظ واعتماد المنتج</span></button>
                        <button type="button" class="btn-action-master" style="background:#6B7280;" onclick="resetFormToInsertState()">إلغاء وتصفير</button>
                    </div>
                </form>
            </div>

            <div class="pm-card" style="overflow-x:auto;">
                <div class="pm-card-title">
                    <span><i class="bi bi-table"></i> سجل أصناف ومنيو شاي سيار الحالية</span>
                </div>
                
                <!-- 🙈 ظهور الفئات في شاشة الكاشير -->
                <?php if ($can_hide_cats): ?>
                <div style="background:#FAF8F4; border:1px solid #E2E8F0; border-radius:8px; padding:8px 10px; margin-bottom:10px;">
                    <div style="font-size:12px; font-weight:bold; margin-bottom:6px;">📂 ظهور الفئات في شاشة الكاشير <small style="color:#888; font-weight:normal;">(اضغط على الفئة لإخفائها أو إظهارها — المنتجات لا تُحذف)</small></div>
                    <div style="display:flex; flex-wrap:wrap; gap:6px;">
                        <?php foreach ($categories_list as $cat): $hid = intval($cat['hide_cashier'] ?? 0) === 1; ?>
                            <form method="POST" style="margin:0;">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="cat_id" value="<?php echo intval($cat['id']); ?>">
                                <button type="submit" name="action_toggle_cat_cashier" value="1" title="<?php echo $hid ? 'مخفية من الكاشير - اضغط للإظهار' : 'ظاهرة في الكاشير - اضغط للإخفاء'; ?>" style="border:1px solid <?php echo $hid ? '#E5B4B4' : '#B7DFC3'; ?>; background:<?php echo $hid ? '#FDECEC' : '#EAF7EE'; ?>; color:<?php echo $hid ? '#9B1C1C' : '#166534'; ?>; border-radius:20px; padding:4px 10px; font-size:12px; font-weight:bold; cursor:pointer; font-family:inherit;">
                                    <?php echo $hid ? '⛔' : '✅'; ?> <?php echo htmlspecialchars($cat['category_name']); ?>
                                </button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- 🎯 شريط البحث الحي السريع داخل قائمة المنتجات -->
                <input type="text" class="search-products-inp" id="inpProductSearchTable" onkeyup="filterProductsLiveTable()" placeholder="🔍 ابحث بالاسم، الفئة، أو السعر...">

                <table id="masterProductsListTable">
                    <thead>
                        <tr>
                            <th>الفرع</th>
                            <th>اسم الصنف المعتمد</th>
                            <th>المحطة</th>
                            <th>الفئة التنظيمية</th>
                            <th>السعر العام</th>
                            <th>خيارات الأوعية والأسعار</th>
                            <th style="text-align:center; min-width:110px;">الظهور</th>
                            <th style="text-align:center; min-width:140px;">الإجراء</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($products_list)): ?>
                            <tr><td colspan="8" style="text-align:center; color:#888; padding:30px;">لا توجد منتجات منشأة حالياً في هذا النطاق.</td></tr>
                        <?php else: ?>
                            <?php foreach ($products_list as $p): ?>
                                <tr class="prod-row-item">
                                    <td style="font-size:10px; font-weight:bold; color:var(--pm-blue);"><i class="bi bi-geo-alt-fill"></i> <?php echo htmlspecialchars($p['branch_name'] ?? ''); ?></td>
                                    <td class="p-name-td">
                                        <?php if(!empty($p['product_image']) && file_exists($p['product_image'])): ?>
                                            <img src="<?php echo htmlspecialchars($p['product_image']); ?>" style="width:24px; height:24px; object-fit:cover; border-radius:4px; vertical-align:middle; margin-left:4px;">
                                        <?php else: ?>
                                            <img src="logo_cup.png" style="width:20px; height:20px; vertical-align:middle; margin-left:4px;" onerror="this.style.display='none';">
                                        <?php endif; ?>
                                        <strong style="color:var(--pm-red); font-size:13px; <?php echo (intval($p['show_cashier'])===0)?'text-decoration:line-through; opacity:0.5;':''; ?>"><?php echo htmlspecialchars($p['name_ar']); ?></strong><?php if (!empty($p['name_en'])): ?><br><small dir="ltr" style="color:#666; font-size:11px;"><?php echo htmlspecialchars($p['name_en']); ?></small><?php endif; ?>
                                    <?php $pmAvl = av_label($p['avail_json'] ?? null); if ($pmAvl !== '') echo '<div style="font-size:10px; color:#92400E; margin-top:2px;">🕒 ' . htmlspecialchars($pmAvl) . '</div>'; ?>
                                    </td>
                                    <td>
                                        <?php if (($p['prep_station'] ?? 'kitchen') === 'waiter'): ?>
                                            <span class="prep-badge prep-waiter"><i class="bi bi-cup-hot"></i> النادل</span>
                                        <?php else: ?>
                                            <span class="prep-badge prep-kitchen"><i class="bi bi-egg-fried"></i> المطبخ</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="p-cat-td"><span style="background:#FAF8F4; padding:3px 6px; border-radius:4px; border:1px solid #E2E8F0;"><?php echo htmlspecialchars($p['category_name'] ? $p['category_name'] : 'عام'); ?></span></td>
                                    <td class="p-price-td"><strong><?php echo number_format($p['sale_price'], 3); ?></strong></td>
                                    <td>
                                        <div style="font-size:11px; line-height:1.4; color:#555;">
                                            <?php 
                                            $vArr = json_decode($p['vessels_json'] ?? '[]', true);
                                            if (!empty($vArr)) {
                                                echo "<span style='color:var(--pm-red); font-weight:bold;'>🥤 الأوعية: </span>";
                                                foreach($vArr as $v) {
                                                    echo htmlspecialchars($v['vessel_name'])." (".number_format($v['price'],3).omr_sym().")";
                                                    $vAvail = $v['availability'] ?? null;
                                                    if ($vAvail) {
                                                        $tags = [];
                                                        if (!empty($vAvail['dine_in_only'])) { $tags[] = '⚠️ داخل فقط'; }
                                                        else {
                                                            if (!empty($vAvail['dine_in'])) { $tags[] = '🪑 داخل'; }
                                                            if (!empty($vAvail['takeaway'])) { $tags[] = '🥡 سفري'; }
                                                            if (!empty($vAvail['online'])) { $tags[] = '🌐 أونلاين'; }
                                                        }
                                                        if (!empty($tags)) { echo " <small style='color:#888;'>[".implode(' ، ', $tags)."]</small>"; }
                                                    }
                                                    echo "، ";
                                                }
                                                echo "<br>";
                                            }
                                            $vrArr = json_decode($p['variants_json'] ?? '[]', true);
                                            if (!empty($vrArr) && is_array($vrArr)) {
                                                echo "<span style='color:#7C3AED; font-weight:bold;'>🧩 الأصناف: </span>";
                                                foreach ($vrArr as $vr) echo htmlspecialchars($vr['variant_name'] ?? '') . ((float)($vr['price'] ?? 0) > 0 ? " (+" . number_format((float)$vr['price'], 3) . ")" : "") . "، ";
                                                echo "<br>";
                                            }
                                            $aArr = json_decode($p['addons_json'] ?? '[]', true);
                                            if (!empty($aArr)) {
                                                echo "<span style='color:var(--pm-green); font-weight:bold;'>➕ الإضافات: </span>";
                                                foreach($aArr as $a) echo htmlspecialchars($a['addon_name'])." (".number_format($a['price'],3).omr_sym().(!empty($a['max_qty']) ? " · حد ".(int)$a['max_qty'] : "").(!empty($a['stock_qty']) ? " · يخصم ".(0+$a['stock_qty']) : "").")، ";
                                            }
                                            ?>
                                        </div>
                                    </td>
                                    <td style="text-align:center; white-space:nowrap;">
                                        <!-- 🔳 [تبديل فوري للظهور] كاشير وأونلاين كل واحد بزر مستقل -->
                                        <form method="POST" action="product_management.php" style="display:inline-block; margin-bottom:3px;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                            <input type="hidden" name="action_toggle_visibility" value="1">
                                            <input type="hidden" name="toggle_id" value="<?php echo htmlspecialchars($p['id']); ?>">
                                            <input type="hidden" name="toggle_field" value="show_cashier">
                                            <button type="submit" class="btn-visibility-toggle <?php echo intval($p['show_cashier']) === 1 ? 'is-visible' : 'is-hidden'; ?>" title="<?php echo intval($p['show_cashier']) === 1 ? 'ظاهر بالكاشير - اضغط للإخفاء' : 'مخفي عن الكاشير - اضغط للإظهار'; ?>">
                                                🔳 كاشير <?php echo intval($p['show_cashier']) === 1 ? '✅' : '⛔'; ?>
                                            </button>
                                        </form>
                                        <br>
                                        <form method="POST" action="product_management.php" style="display:inline-block;">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                            <input type="hidden" name="action_toggle_visibility" value="1">
                                            <input type="hidden" name="toggle_id" value="<?php echo htmlspecialchars($p['id']); ?>">
                                            <input type="hidden" name="toggle_field" value="show_online">
                                            <button type="submit" class="btn-visibility-toggle <?php echo intval($p['show_online'] ?? 1) === 1 ? 'is-visible' : 'is-hidden'; ?>" title="<?php echo intval($p['show_online'] ?? 1) === 1 ? 'ظاهر بالأونلاين - اضغط للإخفاء' : 'مخفي عن الأونلاين - اضغط للإظهار'; ?>">
                                                🔳 أونلاين <?php echo intval($p['show_online'] ?? 1) === 1 ? '✅' : '⛔'; ?>
                                            </button>
                                        </form>
                                    </td>
                                    <td style="text-align:center; white-space:nowrap;">
                                        <!-- 🛡️ تمرير آمن للكائنات عبر data attribute لمنع الـ XSS -->
                                        <button type="button" class="btn-table-edit" data-prod='<?php echo htmlspecialchars(json_encode($p, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="populateProductToFormFromData(this)"><i class="bi bi-pencil-square"></i> تعديل</button>
                                        
                                        <!-- 🛡️ الحذف عبر POST محمي بـ CSRF بدلاً من رابط GET المكشوف -->
                                        <form method="POST" action="product_management.php" style="display:inline;" onsubmit="return confirm('هل أنت متأكد تماماً من شطب هذا المنتج نهائياً من قاعدة البيانات والصور المرفقة؟');">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                            <input type="hidden" name="action_delete_product" value="1">
                                            <input type="hidden" name="delete_id" value="<?php echo htmlspecialchars($p['id']); ?>">
                                            <button type="submit" class="btn-table-delete"><i class="bi bi-trash-fill"></i> شطب</button>
                                        </form>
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

<div id="hiddenInventoryItemsSelectOptionsTemplate" style="display: none;">
    <select style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px; background:white; outline:none;">
        <option value="">-- بدون (اختياري) / اختر من المخزن --</option>
        <?php foreach ($inventory_pool as $invItem): ?>
            <option value="<?php echo htmlspecialchars($invItem['id']); ?>">📦 <?php echo htmlspecialchars($invItem['item_name']); ?> (الوحدة: <?php echo htmlspecialchars($invItem['unit']); ?><?php $__st = ['main_hub'=>'المخزن الرئيسي','kitchen_fluid'=>'المطبخ/طاولة النادل','pre_made_chilled'=>'الثلاجة','ready_unbaked'=>'الجاهز للبيع'][$invItem['inventory_type'] ?? ''] ?? ''; if ($__st) echo ' · ' . $__st; ?>)</option>
        <?php endforeach; ?>
    </select>
</div>

<script>
let vesselRowGlobalCounter = 0;
let addonRowGlobalCounter = 0;
let currentInventoryBranchId = <?php echo intval($initial_inventory_branch); ?>;
const isExecutiveRole = <?php echo ($user_role === 'executive') ? 'true' : 'false'; ?>;

// 🛡️ [إصلاح حرج] يجلب مخزون الفرع المستهدف فعلياً ويعيد بناء قالب الاختيار قبل إضافة أي صف وعاء/إضافة جديد
async function refreshInventoryDropdownTemplate(branchId) {
    if (!branchId || parseInt(branchId) === currentInventoryBranchId) return;
    try {
        const res = await fetch('product_management.php?action_fetch_branch_inventory=1&branch_id=' + encodeURIComponent(branchId));
        const items = await res.json();

        let optionsHtml = '<option value="">-- بدون (اختياري) / اختر من المخزن --</option>';
        items.forEach(function(it) {
            const safeName = String(it.item_name).replace(/</g, "&lt;").replace(/>/g, "&gt;");
            const safeUnit = String(it.unit).replace(/</g, "&lt;").replace(/>/g, "&gt;");
            const stName = ({main_hub:'المخزن الرئيسي', packaging_store:'الأوعية', kitchen_fluid:'المطبخ', waiter_station:'طاولة النادل', pre_made_chilled:'الثلاجة', ready_unbaked:'الجاهز للبيع'})[it.inventory_type] || '';
            optionsHtml += `<option value="${it.id}">📦 ${safeName} (الوحدة: ${safeUnit}${stName ? ' · ' + stName : ''})</option>`;
        });

        const templateSelect = document.querySelector('#hiddenInventoryItemsSelectOptionsTemplate select');
        if (templateSelect) { templateSelect.innerHTML = optionsHtml; }
        currentInventoryBranchId = parseInt(branchId);

        // 🧹 الفروع مخزونها منفصل تماماً - أي صفوف أوعية/إضافات محدَّدة مسبقاً من الفرع القديم لم تعد صالحة، يجب تفريغها
        document.getElementById('vesselsDynamicRowsPoolContainer').innerHTML = '';
        document.getElementById('addonsDynamicPoolContainer').innerHTML = '';
        document.getElementById('variantsDynamicPoolContainer').innerHTML = '';
        addNewVesselRowToDOM();
    } catch (e) {
        console.error('Failed to refresh branch inventory', e);
    }
}

// ➕ خيار «إضافة فئة جديدة» في آخر قائمة الفئات: يحفظ الفئة ويختارها مباشرة
(function () {
    const sel = document.getElementById('form_category_name');
    if (!sel) return;
    const opt = document.createElement('option');
    opt.value = '__new_cat__';
    opt.textContent = '➕ إضافة فئة جديدة...';
    opt.style.fontWeight = 'bold';
    sel.appendChild(opt);
    let prev = sel.value;
    sel.addEventListener('focus', function () { if (this.value !== '__new_cat__') prev = this.value; });
    sel.addEventListener('change', async function () {
        if (this.value !== '__new_cat__') { prev = this.value; return; }
        const name = (prompt('اسم الفئة الجديدة (مثال: حلويات):') || '').trim();
        if (!name) { this.value = prev; return; }
        const fd = new FormData();
        fd.append('action_quick_add_category', '1');
        fd.append('csrf_token', <?php echo json_encode($csrf_token); ?>);
        fd.append('category_name', name);
        try {
            const r = await (await fetch('product_management.php', { method: 'POST', body: fd })).json();
            if (!r.ok) throw new Error(r.error || 'تعذر الإضافة');
            let o = Array.from(sel.options).find(x => x.value === r.category_name);
            if (!o) { o = document.createElement('option'); o.value = r.category_name; o.textContent = r.category_name; sel.insertBefore(o, opt); }
            sel.value = r.category_name; prev = sel.value;
            if (r.existed) alert('هذه الفئة موجودة مسبقاً، وتم اختيارها.');
        } catch (e) {
            alert('⚠️ ' + e.message);
            sel.value = prev;
        }
    });
})();

// ➕ خيار «إضافة جديد» في آخر القائمة: يُنشئ الوعاء/الإضافة في مخزن الفرع ويختاره مباشرة
function pmAttachQuickAdd(select, kind) {
    const opt = document.createElement('option');
    opt.value = '__new__';
    opt.textContent = kind === 'addon' ? '➕ إضافة جديدة غير موجودة في المخزن...' : '➕ إضافة وعاء جديد غير موجود في المخزن...';
    opt.style.fontWeight = 'bold';
    select.appendChild(opt);
    select.addEventListener('change', async function () {
        if (this.value !== '__new__') return;
        const sel = this;
        const name = (prompt(kind === 'addon' ? 'اسم الإضافة الجديدة (مثال: شوت إسبريسو إضافي):' : 'اسم الوعاء الجديد (مثال: كوب ورقي 8 أونص):') || '').trim();
        if (!name) { sel.value = ''; sel.dispatchEvent(new Event('change')); return; }
        const unit = (prompt('وحدة القياس (مثال: حبة، مل، جرام):', 'حبة') || 'حبة').trim();
        const fd = new FormData();
        fd.append('action_quick_add_vessel', '1');
        fd.append('csrf_token', <?php echo json_encode($csrf_token); ?>);
        fd.append('branch_id', (document.getElementById('form_target_branch_id') || {}).value || currentInventoryBranchId);
        fd.append('item_name', name); fd.append('unit', unit); fd.append('kind', kind);
        try {
            const r = await (await fetch('product_management.php', { method: 'POST', body: fd })).json();
            if (!r.ok) throw new Error(r.error || 'تعذر الإضافة');
            const label = '📦 ' + r.item_name + ' (الوحدة: ' + r.unit + ')';
            // إضافة الخيار للقالب ولكل القوائم المفتوحة (قبل خيار «إضافة جديد»)
            const lists = [document.querySelector('#hiddenInventoryItemsSelectOptionsTemplate select')].concat(Array.from(document.querySelectorAll('#vesselsDynamicRowsPoolContainer select, #addonsDynamicPoolContainer select, #variantsDynamicPoolContainer select')));
            lists.forEach(s => {
                if (!s || s.querySelector('option[value="' + r.id + '"]')) return;
                const o = document.createElement('option'); o.value = r.id; o.textContent = label;
                const newOpt = s.querySelector('option[value="__new__"]');
                newOpt ? s.insertBefore(o, newOpt) : s.appendChild(o);
            });
            sel.value = String(r.id);
            sel.dispatchEvent(new Event('change'));
            if (r.existed) alert('هذا الاسم موجود مسبقاً في المخزن، وتم اختياره.');
        } catch (e) {
            alert('⚠️ ' + e.message);
            sel.value = ''; sel.dispatchEvent(new Event('change'));
        }
    });
}

// 🧩 أصناف المنتج: صف لكل صنف + خانات «العدد في كل وعاء» تُبنى من الأوعية المختارة حالياً
let variantRowGlobalCounter = 0;
function pmCurrentVessels() {
    const out = [];
    document.querySelectorAll('#vesselsDynamicRowsPoolContainer .vessel-row-wrapper').forEach(w => {
        const id = parseInt((w.querySelector('.vessel-hidden-id-cls') || {}).value || '0', 10);
        const sel = w.querySelector('select');
        if (id > 0 && !out.some(o => o.id === id)) out.push({ id: id, name: sel && sel.selectedIndex > 0 ? sel.options[sel.selectedIndex].text.replace(/📦|\(.*\)/g, '').trim() : ('وعاء ' + id) });
    });
    return out.length ? out : [{ id: 0, name: '' }];
}
function pmRefreshVariantQty() {
    const vessels = pmCurrentVessels();
    document.querySelectorAll('#variantsDynamicPoolContainer .variant-row-wrapper').forEach(w => {
        const idx = w.dataset.idx, zone = w.querySelector('.variant-qty-zone');
        let map = {}; try { map = JSON.parse(w.dataset.map || '{}') || {}; } catch (e) {}
        zone.querySelectorAll('input[data-vid]').forEach(i => { map[i.dataset.vid] = i.value; });
        w.dataset.map = JSON.stringify(map);
        zone.innerHTML = vessels.map(v => {
            const val = (map[v.id] !== undefined && map[v.id] !== null) ? String(map[v.id]) : '';
            const lbl = v.id > 0 ? ('العدد في «' + v.name.replace(/</g, '&lt;') + '»') : 'الكمية المخصومة لكل وحدة';
            return `<label style="display:flex; align-items:center; gap:5px; font-size:11px; white-space:nowrap;">${lbl}<input type="number" data-vid="${v.id}" name="variants[${idx}][qty][${v.id}]" value="${val.replace(/"/g, '')}" step="0.001" min="0" placeholder="0" style="width:70px; padding:6px; font-size:12px; border:1px solid #DDD; border-radius:6px;"></label>`;
        }).join('');
    });
}
function addNewVariantRow(invId = "", label = "", price = "", qtyMap = null, isMix = false) {
    const container = document.getElementById('variantsDynamicPoolContainer');
    const selectTemplateHtml = document.getElementById('hiddenInventoryItemsSelectOptionsTemplate').innerHTML;
    const index = variantRowGlobalCounter++;
    const w = document.createElement('div');
    w.className = 'variant-row-wrapper'; w.dataset.idx = index; w.dataset.map = JSON.stringify(qtyMap || {});
    w.style.cssText = 'border:1px solid #DDD6FE; border-radius:8px; padding:8px; margin-bottom:10px; background:#FAF5FF;';
    w.innerHTML = `
        <div class="dynamic-input-item" style="margin-bottom:6px; grid-template-columns:1.4fr 1fr 0.8fr auto;">
            ${selectTemplateHtml}
            <input type="text" name="variants[${index}][label]" class="variant-label-cls" maxlength="40" placeholder="الاسم للكاشير (مثل: جبن)" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
            <input type="number" name="variants[${index}][price]" step="0.001" min="0" placeholder="سعر إضافي" title="يُضاف لسعر المنتج/الوعاء عند اختيار هذا الصنف (اتركه فارغاً = بدون زيادة)" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
            <button type="button" style="background:none; border:none; color:var(--pm-red); font-size:18px; cursor:pointer;" onclick="this.closest('.variant-row-wrapper').remove()">&times;</button>
        </div>
        <input type="hidden" name="variants[${index}][inventory_id]" class="variant-hidden-id-cls" value="${invId}">
        <div class="variant-qty-zone" style="display:flex; flex-wrap:wrap; gap:12px; padding-right:4px;"></div>
        <label style="display:flex; align-items:center; gap:6px; font-size:11.5px; margin-top:6px; color:#6D28D9; cursor:pointer;" title="مثل سمبوسة مشكّلة: الكاشير أو الزبون يحدد القطع من أصناف هذا المنتج الأخرى (جبن×2 + بيض×3)، وتُخصم من مخزون كل صنف. بدون تحديد تبقى مشكّلة عادية">
            <input type="checkbox" name="variants[${index}][mix]" value="1" class="variant-mix-cls"> 🧩 تشكيلة يختارها الزبون (من الأصناف الأخرى، بعدد قطع هذا الصنف)
        </label>`;
    container.appendChild(w);
    w.querySelector('.variant-label-cls').value = label || '';
    if (isMix) w.querySelector('.variant-mix-cls').checked = true;
    if (price !== '' && parseFloat(price) > 0) w.querySelector('input[name$="[price]"]').value = parseFloat(price).toFixed(3);
    const select = w.querySelector('select');
    pmAttachQuickAdd(select, 'addon');
    select.addEventListener('change', function () {
        if (this.value === '__new__') return;
        w.querySelector('.variant-hidden-id-cls').value = this.value;
    });
    if (invId !== "") { select.value = invId; select.dispatchEvent(new Event('change')); }
    pmRefreshVariantQty();
}
document.addEventListener('DOMContentLoaded', function () {
    const vc = document.getElementById('vesselsDynamicRowsPoolContainer');
    if (!vc) return;
    vc.addEventListener('change', () => setTimeout(pmRefreshVariantQty, 0));
    new MutationObserver(() => setTimeout(pmRefreshVariantQty, 0)).observe(vc, { childList: true });
});

function addNewVesselRowToDOM(invId = "", price = "0.000", availability = null, addonsMax = "") {
    const container = document.getElementById('vesselsDynamicRowsPoolContainer');
    const selectTemplateHtml = document.getElementById('hiddenInventoryItemsSelectOptionsTemplate').innerHTML;
    const index = vesselRowGlobalCounter++;

    // 🆕 [توفر الوعاء] القيم الافتراضية: متاح للكل ما لم يُحدَّد خلاف ذلك عند التعديل
    const avail = availability || { dine_in: true, takeaway: true, online: true, dine_in_only: false };

    const wrapper = document.createElement('div');
    wrapper.className = 'vessel-row-wrapper';
    wrapper.id = `vessel_dom_row_idx_${index}`;
    wrapper.style.cssText = 'border:1px solid #E2E8F0; border-radius:8px; padding:8px; margin-bottom:10px; background:#FAFAFA;';
    wrapper.innerHTML = `
        <div class="dynamic-input-item" style="margin-bottom:6px;">
            ${selectTemplateHtml}
            <input type="hidden" name="vessels[${index}][vessel_name]" class="vessel-hidden-name-cls">
            <input type="hidden" name="vessels[${index}][inventory_id]" class="vessel-hidden-id-cls" value="${invId}">
            <input type="number" name="vessels[${index}][price]" value="${parseFloat(price).toFixed(3)}" step="0.001" min="0" placeholder="سعر البيع" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
            <button type="button" style="background:none; border:none; color:var(--pm-red); font-size:18px; cursor:pointer;" onclick="this.closest('.vessel-row-wrapper').remove()">&times;</button>
        </div>
        <div style="display:flex; flex-wrap:wrap; gap:10px; font-size:11px; padding-right:4px;">
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; white-space:nowrap;">
                <input type="checkbox" name="vessels[${index}][availability][dine_in]" value="1" ${avail.dine_in ? 'checked' : ''} style="width:14px; height:14px;"> 🪑 داخل المقهى
            </label>
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; white-space:nowrap;">
                <input type="checkbox" name="vessels[${index}][availability][takeaway]" value="1" ${avail.takeaway ? 'checked' : ''} style="width:14px; height:14px;"> 🥡 سفري
            </label>
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; white-space:nowrap;">
                <input type="checkbox" name="vessels[${index}][availability][online]" value="1" ${avail.online ? 'checked' : ''} style="width:14px; height:14px;"> 🌐 أونلاين
            </label>
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; white-space:nowrap; color:var(--pm-orange);">
                <input type="checkbox" name="vessels[${index}][availability][dine_in_only]" value="1" ${avail.dine_in_only ? 'checked' : ''} style="width:14px; height:14px;"> ⚠️ داخل المقهى فقط (بدون سفري)
            </label>
            <label style="display:flex; align-items:center; gap:4px; white-space:nowrap; color:#92400E;" title="أقصى مجموع للإضافات في هذا الوعاء (فارغ = حد المنتج العام)">
                🔢 حد الإضافات <input type="number" name="vessels[${index}][addons_max]" value="${parseInt(addonsMax,10) > 0 ? parseInt(addonsMax,10) : ''}" min="0" max="99" step="1" placeholder="عام" style="width:60px; padding:4px; font-size:11px; border:1px solid #DDD; border-radius:5px;">
            </label>
        </div>
    `;

    container.appendChild(wrapper);
    const select = wrapper.querySelector('select');
    pmAttachQuickAdd(select, 'vessel');
    
    select.addEventListener('change', function() {
        if (this.value === '__new__') return;
        wrapper.querySelector('.vessel-hidden-id-cls').value = this.value;
        wrapper.querySelector('.vessel-hidden-name-cls').value = this.selectedIndex > 0 ? this.options[this.selectedIndex].text.replace(/📦|\(.*\)/g, '').trim() : "";
    });

    if (invId !== "") {
        select.value = invId;
        select.dispatchEvent(new Event('change'));
    }
}

function addNewAddonRowToPool(invId = "", price = "0.000", maxQty = "", stockQty = "") {
    const container = document.getElementById('addonsDynamicPoolContainer');
    const selectTemplateHtml = document.getElementById('hiddenInventoryItemsSelectOptionsTemplate').innerHTML;
    const index = addonRowGlobalCounter++;
    
    const row = document.createElement('div');
    row.className = 'dynamic-input-item';
    row.id = `addon_dom_row_idx_${index}`;
    row.style.gridTemplateColumns = '1.5fr 1fr 0.9fr 0.9fr auto';
    row.innerHTML = `
        ${selectTemplateHtml}
        <input type="hidden" name="addons[${index}][addon_name]" class="addon-hidden-name-cls">
        <input type="hidden" name="addons[${index}][inventory_id]" class="addon-hidden-id-cls" value="${invId}">
        <input type="number" name="addons[${index}][price]" value="${parseFloat(price).toFixed(3)}" step="0.001" min="0" placeholder="سعر البيع" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
        <input type="number" name="addons[${index}][max_qty]" value="${parseInt(maxQty,10) > 0 ? parseInt(maxQty,10) : ''}" step="1" min="0" max="99" placeholder="الحد الأقصى" title="أقصى عدد يمكن طلبه من هذه الإضافة في الوجبة الواحدة (اتركه فارغاً بلا حد)" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
        <input type="number" name="addons[${index}][stock_qty]" value="${parseFloat(stockQty) > 0 ? parseFloat(stockQty) : ''}" step="0.001" min="0" placeholder="خصم المخزون" title="كم يُخصم من صنف المخزون المرتبط لكل وحدة من هذه الإضافة عند البيع (مثال: 1 = حبة واحدة). اتركه فارغاً لعدم الخصم" style="padding:8px; font-size:12px; border:1px solid #DDD; border-radius:6px;">
        <button type="button" style="background:none; border:none; color:var(--pm-red); font-size:18px; cursor:pointer;" onclick="this.parentElement.remove()">&times;</button>
    `;
    
    container.appendChild(row);
    const select = row.querySelector('select');
    pmAttachQuickAdd(select, 'addon');
    
    select.addEventListener('change', function() {
        if (this.value === '__new__') return;
        row.querySelector('.addon-hidden-id-cls').value = this.value;
        row.querySelector('.addon-hidden-name-cls').value = this.selectedIndex > 0 ? this.options[this.selectedIndex].text.replace(/📦|\(.*\)/g, '').trim() : "";
    });

    if (invId !== "") {
        select.value = invId;
        select.dispatchEvent(new Event('change'));
    }
}

// 🛡️ فك تشفير الكائن من السمة وتعبئة الفورم
async function populateProductToFormFromData(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-prod');
        const prodObj = JSON.parse(rawJson);
        await populateProductToFormForEdit(prodObj);
    } catch(e) {
        console.error("Failed to parse product data", e);
    }
}

async function populateProductToFormForEdit(prodObj) {
    const safeTitle = document.createElement('div');
    safeTitle.innerText = prodObj.name_ar;

    document.getElementById('formDynamicTitleZone').innerHTML = `<span><i class="bi bi-pencil-square" style="color:var(--pm-blue);"></i> تعديل بيانات المنتج: ${safeTitle.innerHTML}</span>`;
    document.getElementById('form_product_id').value = prodObj.id;
    document.getElementById('form_existing_image').value = prodObj.product_image || '';
    
    const branchSel = document.getElementById('form_target_branch_id');
    if (branchSel) {
        branchSel.value = prodObj.branch_id;
        // 🛡️ تحديث قائمة المخزون لتطابق فرع هذا المنتج فعلياً قبل تحميل أوعيته/إضافاته المحفوظة
        if (isExecutiveRole) {
            await refreshInventoryDropdownTemplate(prodObj.branch_id);
        }
    }

    document.getElementById('form_name_ar').value = prodObj.name_ar;
    document.getElementById('form_name_en').value = prodObj.name_en || '';
    document.getElementById('form_category_name').value = prodObj.category_name;
    document.getElementById('form_sale_price').value = parseFloat(prodObj.sale_price).toFixed(3);
    document.getElementById('form_prep_station').value = prodObj.prep_station || 'kitchen'; // 🎯 تحديث حقل التوجيه
    document.getElementById('form_reward_points_earned').value = parseInt(prodObj.reward_points_earned || 0);
    document.getElementById('form_show_cashier').checked = (parseInt(prodObj.show_cashier) === 1);
    document.getElementById('form_show_online').checked = (parseInt(prodObj.show_online ?? 1) === 1);
    document.getElementById('form_addons_total_max').value = parseInt(prodObj.addons_total_max || 0, 10) > 0 ? parseInt(prodObj.addons_total_max, 10) : '';
    pmAvailFill(prodObj.avail_json);
    
    const submitBtn = document.getElementById('formMasterSubmitBtn');
    submitBtn.style.backgroundColor = "var(--pm-blue)";
    submitBtn.style.boxShadow = "0 4px 10px rgba(29, 78, 216, 0.2)";
    document.getElementById('submitBtnTextLabelZone').innerText = "تحديث وتعديل الصنف الحالي";

    document.getElementById('vesselsDynamicRowsPoolContainer').innerHTML = '';
    let vessels = []; try { if(prodObj.vessels_json) vessels = JSON.parse(prodObj.vessels_json); } catch(e){}
    if(Array.isArray(vessels)) {
        vessels.forEach(v => addNewVesselRowToDOM(v.inventory_id, v.price, v.availability || null, v.addons_max || ''));
    }

    document.getElementById('variantsDynamicPoolContainer').innerHTML = '';
    let variants = []; try { if(prodObj.variants_json) variants = JSON.parse(prodObj.variants_json); } catch(e){}
    if(Array.isArray(variants)) {
        variants.forEach(vr => addNewVariantRow(vr.inventory_id, vr.variant_name || '', vr.price || '', vr.qty || {}, !!vr.mix));
    }

    document.getElementById('addonsDynamicPoolContainer').innerHTML = '';
    let addons = []; try { if(prodObj.addons_json) addons = JSON.parse(prodObj.addons_json); } catch(e){}
    if(Array.isArray(addons)) {
        addons.forEach(a => addNewAddonRowToPool(a.inventory_id, a.price, a.max_qty || '', a.stock_qty || ''));
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// 🕒 وقت التوفر في النموذج
function pmAvailToggle() { document.getElementById('pmAvailBox').style.display = document.getElementById('form_avail_time').checked ? 'block' : 'none'; }
function pmAvailFill(j) {
    let a = null; try { a = j ? JSON.parse(j) : null; } catch (e) {}
    const on = !!(a && Array.isArray(a.p) && a.p.length);
    document.getElementById(on ? 'form_avail_time' : 'form_avail_open').checked = true;
    [1, 2].forEach(i => { const p = on && a.p[i - 1] ? a.p[i - 1] : ['', '']; document.getElementById('form_avail_from' + i).value = p[0]; document.getElementById('form_avail_to' + i).value = p[1]; });
    const d = on && Array.isArray(a.d) ? a.d.map(Number) : [];
    document.querySelectorAll('.av-day').forEach(c => { c.checked = d.indexOf(+c.value) !== -1; });
    pmAvailToggle();
}
function resetFormToInsertState() {
    document.getElementById('formDynamicTitleZone').innerHTML = `<span><i class="bi bi-plus-circle-fill"></i> إضافة منتج جديد للفروع</span>`;
    document.getElementById('mainProductFormElement').reset();
    document.getElementById('form_product_id').value = "0";
    document.getElementById('form_existing_image').value = "";
    document.getElementById('form_reward_points_earned').value = "0";
    document.getElementById('form_prep_station').value = "kitchen"; // 🎯 تصفير التوجيه
    document.getElementById('form_addons_total_max').value = '';
    pmAvailFill(null);
    document.getElementById('vesselsDynamicRowsPoolContainer').innerHTML = '';
    document.getElementById('addonsDynamicPoolContainer').innerHTML = '';
    document.getElementById('variantsDynamicPoolContainer').innerHTML = '';
    
    const submitBtn = document.getElementById('formMasterSubmitBtn');
    submitBtn.style.backgroundColor = "var(--pm-red)";
    submitBtn.style.boxShadow = "0 4px 10px rgba(184, 41, 41, 0.2)";
    document.getElementById('submitBtnTextLabelZone').innerText = "حفظ واعتماد المنتج";

    addNewVesselRowToDOM();
}

function filterProductsLiveTable() {
    const q = document.getElementById('inpProductSearchTable').value.toLowerCase().trim();
    const rows = document.querySelectorAll('#masterProductsListTable .prod-row-item');
    rows.forEach(r => {
        const name = r.querySelector('.p-name-td')?.innerText.toLowerCase() || '';
        const cat  = r.querySelector('.p-cat-td')?.innerText.toLowerCase() || '';
        const price= r.querySelector('.p-price-td')?.innerText.toLowerCase() || '';
        if (name.includes(q) || cat.includes(q) || price.includes(q)) {
            r.style.display = '';
        } else {
            r.style.display = 'none';
        }
    });
}

document.addEventListener("DOMContentLoaded", function() {
    if(document.getElementById('vesselsDynamicRowsPoolContainer').children.length === 0){
        addNewVesselRowToDOM();
    }

    const cupToggle = document.getElementById("cupToggle");
    const sidebarOverlay = document.getElementById("sidebarOverlay");

    if (cupToggle) {
        cupToggle.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
    if (sidebarOverlay) {
        sidebarOverlay.addEventListener("click", function() {
            document.body.classList.remove("sidebar-show");
        });
    }
});
</script>

<!-- 🔎 بحث في قوائم أصناف المخزن (الأوعية والإضافات والأصناف): نافذة اختيار بحقل بحث بدل القائمة الطويلة -->
<style>
#invPickOv { position: fixed; inset: 0; background: rgba(15,23,42,.55); z-index: 99999; display: none; align-items: flex-end; justify-content: center; }
#invPickOv.open { display: flex; }
#invPickCard { background: #fff; width: 100%; max-width: 560px; max-height: 86vh; border-radius: 16px 16px 0 0; display: flex; flex-direction: column; direction: rtl; font-family: inherit; box-shadow: 0 -6px 30px rgba(0,0,0,.25); }
@media (min-width: 700px) { #invPickOv { align-items: center; } #invPickCard { border-radius: 16px; } }
#invPickHead { display: flex; gap: 8px; align-items: center; padding: 12px 12px 8px; border-bottom: 1px solid #E2E8F0; }
#invPickQ { flex: 1; padding: 11px 12px; font-size: 16px; border: 2px solid #CBD5E1; border-radius: 10px; font-family: inherit; outline: none; }
#invPickQ:focus { border-color: #0F766E; }
#invPickClose { border: none; background: #F1F5F9; color: #B91C1C; font-size: 20px; width: 42px; height: 42px; border-radius: 10px; cursor: pointer; }
#invPickList { overflow-y: auto; padding: 6px 8px 14px; -webkit-overflow-scrolling: touch; }
.invPickItem { display: block; width: 100%; text-align: right; background: #fff; border: none; border-bottom: 1px solid #F1F5F9; padding: 12px 10px; font-size: 14px; font-family: inherit; cursor: pointer; line-height: 1.5; color: #0F172A; }
.invPickItem:hover, .invPickItem.cur { background: #F0FDFA; }
.invPickItem.cur { font-weight: bold; color: #0F766E; }
.invPickItem.new { color: #1D4ED8; font-weight: bold; }
#invPickEmpty { padding: 18px; text-align: center; color: #64748B; display: none; }
</style>
<div id="invPickOv"><div id="invPickCard">
    <div id="invPickHead"><input type="search" id="invPickQ" placeholder="🔎 ابحث باسم الصنف أو المخزن..." autocomplete="off"><button type="button" id="invPickClose" aria-label="إغلاق">✕</button></div>
    <div id="invPickList"></div><div id="invPickEmpty">لا يوجد صنف مطابق</div>
</div></div>
<script>
(function () {
    const ov = document.getElementById('invPickOv'), q = document.getElementById('invPickQ'), list = document.getElementById('invPickList'), empty = document.getElementById('invPickEmpty');
    let cur = null;
    const norm = t => String(t || '').toLowerCase().replace(/[\u064B-\u0652\u0640]/g, '').replace(/[أإآ]/g, 'ا').replace(/ة/g, 'ه').replace(/ى/g, 'ي').replace(/📦/g, '').trim();
    function isInvSelect(s) {
        if (!s || s.tagName !== 'SELECT' || s.disabled || s.closest('#hiddenInventoryItemsSelectOptionsTemplate')) return false;
        const f = s.options[0]; return !!(f && f.value === '' && f.textContent.indexOf('اختر من المخزن') !== -1);
    }
    function render() {
        const words = norm(q.value).split(/\s+/).filter(Boolean); let n = 0;
        list.querySelectorAll('.invPickItem').forEach(b => { const ok = !words.length || b.dataset.v === '' || b.dataset.v === '__new__' || words.every(w => b.dataset.k.indexOf(w) !== -1); b.style.display = ok ? '' : 'none'; if (ok && b.dataset.v !== '' && b.dataset.v !== '__new__') n++; });
        empty.style.display = (words.length && !n) ? 'block' : 'none';
    }
    function open(s) {
        cur = s; list.innerHTML = '';
        Array.from(s.options).forEach(o => {
            if (o.disabled) return;
            const b = document.createElement('button'); b.type = 'button'; b.className = 'invPickItem' + (o.value === s.value ? ' cur' : '') + (o.value === '__new__' ? ' new' : '');
            b.textContent = o.textContent; b.dataset.v = o.value; b.dataset.k = norm(o.textContent);
            b.onclick = () => { const changed = cur.value !== o.value; cur.value = o.value; close(); if (changed || o.value === '__new__') cur.dispatchEvent(new Event('change', { bubbles: true })); };
            list.appendChild(b);
        });
        q.value = ''; render(); ov.classList.add('open'); document.body.style.overflow = 'hidden';
        setTimeout(() => { q.focus(); const c = list.querySelector('.cur'); if (c) c.scrollIntoView({ block: 'center' }); }, 30);
    }
    function close() { ov.classList.remove('open'); document.body.style.overflow = ''; }
    q.addEventListener('input', render);
    q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); const f = Array.from(list.querySelectorAll('.invPickItem')).find(b => b.style.display !== 'none' && b.dataset.v !== '' && b.dataset.v !== '__new__'); if (f) f.click(); } else if (e.key === 'Escape') close(); });
    document.getElementById('invPickClose').onclick = close;
    ov.addEventListener('click', e => { if (e.target === ov) close(); });
    // نمنع قائمة الجوال الأصلية ونفتح نافذة البحث بدلها
    const grab = e => { const s = e.target.closest && e.target.closest('select'); if (!isInvSelect(s)) return; e.preventDefault(); s.blur(); open(s); };
    document.addEventListener('mousedown', grab, true);
    document.addEventListener('touchstart', grab, { capture: true, passive: false });
    document.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') && isInvSelect(document.activeElement)) { e.preventDefault(); open(document.activeElement); } }, true);
    window.invPickOpen = open;
})();
</script>
</body>
</html>