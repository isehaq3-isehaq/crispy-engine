<?php
// purchases.php
// نظام المشتريات الذكية بالذكاء الاصطناعي والاعتماد المخزني والمالي - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 التحقق من صلاحية المدير التنفيذي (executive) حصرياً وحجب بقية الطواقم
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'executive' && !cafe_page_allowed('purchases'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع تزوير الطلبات الحساسة (تحليل الفاتورة وترحيلها مالياً)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// استدعاء ملف الاتصال الآمن
if (file_exists('db.php')) {
    include_once 'db.php';
}
include_once __DIR__ . '/inventory_lib.php';
include_once __DIR__ . '/purchase_edit_lib.php';
include_once __DIR__ . '/purchase_unit_lib.php';
$PE_CAN = cafe_action_allowed('purchases_edit');
$PD_CAN = cafe_action_allowed('purchases_delete');
$PE_IS_EXEC = (($_SESSION['role'] ?? '') === 'executive');

// 🏬 فرع الاستلام: نفس الفرع المختار في شاشة المخازن (للمدير التنفيذي) أو فرع المستخدم
$receive_branch_id = intval($_SESSION['selected_inventory_branch_id'] ?? ($_SESSION['branch_id'] ?? 1));
$purchase_branches = [];
if (isset($pdo)) {
    try {
        inv_ensure_movements_table($pdo);
        $purchase_branches = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) { error_log('Purchases init: ' . $e->getMessage()); }
}
if (empty($purchase_branches)) { $purchase_branches = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']]; }

$success_message = '';
$error_message = '';
$ai_result = null;

// 🔑 مفتاح الـ API يُقرأ الآن من متغير بيئة النظام وليس مكتوباً صراحة بالكود
// يجب ضبطه على السيرفر عبر: putenv() في ملف تهيئة، أو إعداد Apache/Nginx/PHP-FPM،
// أو ملف .env مستبعد تماماً من Git ومحمي خارج نطاق الويب public_html
define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');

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

// 🎬 [قراءة توقيت فيديو التحميل تلقائياً لمنع احتجاز الكاش عند الاستبدال]
$video_path = 'tea_loading.mp4';
$video_version_param = file_exists($video_path) ? filemtime($video_path) : time();

// 🏗️ تأسيس الجداول الموحدة للمشتريات وذاكرة التحويلات تلقائياً مع نظام الـ 3 خانات عشرية
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        // 1. جدول الفواتير الكلية للمشتريات
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
            id INT AUTO_INCREMENT PRIMARY KEY,
            supplier_name VARCHAR(150) NOT NULL,
            invoice_date DATE NOT NULL,
            total_amount DECIMAL(10,3) NOT NULL,
            payment_method VARCHAR(50) NOT NULL,
            invoice_image VARCHAR(255) DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 2. جدول تفاصيل الفاتورة ومواد الصرف التشغيلية والمخزنية
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            purchase_id INT NOT NULL,
            item_name VARCHAR(150) NOT NULL,
            purchased_qty DECIMAL(10,3) NOT NULL,
            purchase_unit VARCHAR(30) NOT NULL DEFAULT 'قطعة',
            consumption_qty DECIMAL(10,3) NOT NULL,
            unit VARCHAR(30) NOT NULL,
            item_type VARCHAR(30) NOT NULL,
            price DECIMAL(10,3) NOT NULL,
            FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 3. جدول الذاكرة الذكية للنظام لتذكر التحويلات التشغيلية للمدير مستقبلاً
        $pdo->exec("CREATE TABLE IF NOT EXISTS ai_inventory_memory (
            id INT AUTO_INCREMENT PRIMARY KEY,
            raw_item_name VARCHAR(150) NOT NULL UNIQUE,
            mapped_purchase_unit VARCHAR(30) NOT NULL DEFAULT 'قطعة',
            mapped_unit VARCHAR(30) NOT NULL,
            conversion_factor DECIMAL(10,3) NOT NULL DEFAULT 1.000,
            mapped_type VARCHAR(30) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛠️ تحديث الجداول القائمة مسبقاً (قبل هذا التعديل) بإضافة عمود وحدة الشراء إن لم يكن موجوداً
        $colCheck1 = $pdo->query("SHOW COLUMNS FROM purchase_items LIKE 'purchase_unit'")->fetch();
        if (!$colCheck1) {
            $pdo->exec("ALTER TABLE purchase_items ADD COLUMN purchase_unit VARCHAR(30) NOT NULL DEFAULT 'قطعة' AFTER purchased_qty");
        }
        $colCheck2 = $pdo->query("SHOW COLUMNS FROM ai_inventory_memory LIKE 'mapped_purchase_unit'")->fetch();
        if (!$colCheck2) {
            $pdo->exec("ALTER TABLE ai_inventory_memory ADD COLUMN mapped_purchase_unit VARCHAR(30) NOT NULL DEFAULT 'قطعة' AFTER raw_item_name");
        }

        pe_ensure($pdo);
    } catch (\PDOException $e) {
        error_log("Purchases DB Init Error: " . $e->getMessage());
        $error_message = 'خطأ في تأسيس الجداول الحسابية، يرجى مراجعة سجلات النظام.';
    }
}

// 🛡️ التحقق الموحّد من CSRF لكل عمليات POST الحساسة بهذه الصفحة
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_message = 'خطأ أمني: طلب غير صالح (CSRF)، يرجى إعادة تحميل الصفحة والمحاولة مجدداً.';
        $_SERVER['REQUEST_METHOD'] = 'GET'; // منع تنفيذ أي منطق POST لاحق بهذا الطلب
    }
}

// Phase 1: استقبال الصورة وإرسالها لـ Google AI Studio بالمسار الأحدث والمستقر
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['analyze_invoice'])) {

    if (empty(GEMINI_API_KEY)) {
        $error_message = 'مفتاح خدمة الذكاء الاصطناعي غير مُهيأ على السيرفر. يرجى مراجعة مسؤول النظام.';
    } elseif (isset($_FILES['invoice_img']) && $_FILES['invoice_img']['error'] === 0) {

        // 🛡️ حدود وتحقق فعلي من الملف المرفوع (وليس فقط الاعتماد على النوع المُرسل من المتصفح)
        $max_file_size = 8 * 1024 * 1024; // 8 ميجابايت كحد أقصى
        $tmp_path = $_FILES['invoice_img']['tmp_name'];
        $allowed_mimes = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $real_mime = finfo_file($finfo, $tmp_path);
        finfo_close($finfo);

        if ($_FILES['invoice_img']['size'] > $max_file_size) {
            $error_message = 'حجم الصورة كبير جداً، الحد الأقصى المسموح به 8 ميجابايت.';
        } elseif (!in_array($real_mime, $allowed_mimes, true)) {
            $error_message = 'صيغة الملف غير مدعومة، يرجى رفع صورة فاتورة بصيغة JPG أو PNG أو WEBP فقط.';
        } else {
            $img_data = base64_encode(file_get_contents($tmp_path));

            // بناء أمر التوجيه الهيكلي الصارم لـ Gemini لبث البيانات كـ JSON صافي ومحمي
            $prompt = "قم بتحليل فاتورة المشتريات العربية المرفقة واستخرج البيانات بدقة بصيغة JSON فقط بدون أي نصوص أو علامات ماركداون خارج الجيسون وبدون إضافة وسم الخصائص المرجعية. الهيكل المطلوب كالتالي:
            {
              \"supplier\": \"اسم المورد المكتوب الفعلي\",
              \"date\": \"تاريخ الفاتورة بصيغة YYYY-MM-DD (إذا لم تجده ضع تاريخ اليوم)\",
              \"total\": \"الإجمالي النهائي كرقّم مجرد\",
              \"items\": [
                 { \"name\": \"اسم المنتج المستخرج الفعلي\", \"qty\": \"الكمية كرقّم\", \"price\": \"السعر الإجمالي للمنتج\" }
              ]
            }
            مهم: اكتب اسم المنتج كاملاً كما هو مطبوع في الفاتورة، بما فيه الوزن أو الحجم أو عدد العبوات (مثل 500 جرام، 1 كيلو، 2*425 جرام، 17 لتر، 300 مل) ولا تحذفه.";

            $payload = [
                "contents" => [
                    [
                        "parts" => [
                            ["text" => $prompt],
                            [
                                "inlineData" => [
                                    "mimeType" => $real_mime,
                                    "data" => $img_data
                                ]
                            ]
                        ]
                    ]
                ]
            ];

            // المسمى المستقر سحابياً لـ Gemini 2.5 Flash للتحليل وحفظ الفاتورة سحابياً
            $api_url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . GEMINI_API_KEY;

            $ch = curl_init($api_url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json'
            ]);

            // 🛡️ التحقق من شهادة SSL مُفعّل الآن (لا تُعطّل هذين السطرين أبداً في بيئة الإنتاج)
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);

            $response = curl_exec($ch);
            $curl_error = curl_error($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false) {
                error_log("Gemini cURL Error: " . $curl_error);
                $error_message = 'تعذر الاتصال بخدمة الذكاء الاصطناعي، يرجى المحاولة لاحقاً.';
            } elseif ($http_code === 200) {
                $res_arr = json_decode($response, true);
                $raw_json = $res_arr['candidates'][0]['content']['parts'][0]['text'] ?? '';

                $clean_json = trim($raw_json);
                if (preg_match('/^```json(.*)```$/ss', $clean_json, $matches)) {
                    $clean_json = trim($matches[1]);
                } elseif (preg_match('/^```(.*)```$/ss', $clean_json, $matches)) {
                    $clean_json = trim($matches[1]);
                }

                $parsed = json_decode($clean_json, true);
                if (!$parsed) {
                    $parsed = json_decode(trim($raw_json), true);
                }

                // 🛡️ التحقق من اكتمال بنية البيانات المُستخرجة قبل الاعتماد عليها بالواجهة
                if (!$parsed || !isset($parsed['items']) || !is_array($parsed['items']) || empty($parsed['items'])) {
                    $error_message = 'نجح الاتصال بالذكاء الاصطناعي لكنه فشل في استخراج بنود فاتورة صالحة. حاول برفع صورة أوضح.';
                } else {
                    $ai_result = $parsed;
                    $success_message = 'تمت قراءة الفاتورة بنجاح! راجع بنود الحسابات بالأسفل واعتمدها للمخزن 🎯';
                }
            } else {
                error_log("Gemini API HTTP Error: " . $http_code . " - " . $response);
                $error_message = 'فشل السيرفر في فحص الفاتورة عبر خدمة الذكاء الاصطناعي، يرجى المحاولة مجدداً.';
            }
        }
    } else {
        $error_message = 'الرجاء اختيار صورة فاتورة واضحة لرفعها وفحصها.';
    }
}

// Phase 2: اعتماد المشتريات، ضرب المعاملات، ترحيلها للمخزن وتحديث ذاكرة النظام الذكية
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_final_invoice'])) {
    $supplier_name  = trim($_POST['supplier_name'] ?? '');
    $invoice_date   = $_POST['invoice_date'] ?? date('Y-m-d');
    $total_amount   = floatval($_POST['total_amount'] ?? 0);
    $payment_method = $_POST['payment_method'] ?? 'نقدي';
    $posted_branch  = intval($_POST['receive_branch_id'] ?? $receive_branch_id);
    if (in_array($posted_branch, array_map('intval', array_column($purchase_branches, 'id')), true)) {
        $receive_branch_id = $posted_branch;
    }

    if (!isset($pdo)) {
        $error_message = 'تعذر الاتصال بقاعدة البيانات، لم يتم ترحيل الفاتورة.';
    } elseif (empty($supplier_name)) {
        $error_message = 'اسم المورد حقل إلزامي ولا يمكن تركه فارغاً.';
    } elseif (empty($_POST['items'])) {
        $error_message = 'لا توجد بنود لترحيلها، يرجى مراجعة الفاتورة أولاً.';
    } else {
        try {
            // فتح ترانزأكشن واحد فقط لحماية القيد المالي
            $pdo->beginTransaction();

            // 1. إدخال رأس الفاتورة الكلية في جدول المشتريات العامة
            $stmt = $pdo->prepare("INSERT INTO purchases (supplier_name, invoice_date, total_amount, payment_method) VALUES (?, ?, ?, ?)");
            $stmt->execute([$supplier_name, $invoice_date, $total_amount, $payment_method]);
            $purchase_id = $pdo->lastInsertId();
            $purchase_voucher = inv_next_voucher_no($pdo, $receive_branch_id, 'purchase');
            try { $pdo->prepare("UPDATE purchases SET branch_id = ?, voucher_no = ? WHERE id = ?")->execute([$receive_branch_id, $purchase_voucher, $purchase_id]); } catch (\Exception $e) {}

            // 2. معالجة البنود المحللة وتطبيق معاملات التحويل بدقة الـ 3 خانات
            foreach ($_POST['items'] as $index => $item) {
                $raw_name      = trim($item['raw_name'] ?? '');
                $qty           = floatval($item['qty'] ?? 0);
                $price         = floatval($item['price'] ?? 0);

                $purchase_unit = trim($_POST['purchase_unit'][$index] ?? 'قطعة');
                $unit          = $_POST['unit'][$index] ?? 'جرام';
                $factor        = floatval($_POST['factor'][$index] ?? 1.000);
                $item_type     = $_POST['item_type'][$index] ?? 'consumable';

                if (empty($raw_name)) {
                    continue; // تخطي أي بند بلا اسم صنف صالح
                }

                if (empty($purchase_unit)) {
                    $purchase_unit = 'قطعة';
                }

                // 🛡️ حماية من معامل تحويل صفري أو سالب يؤدي لتصفير الكمية المحفوظة بالمخزون
                if ($factor <= 0) {
                    $factor = 1.000;
                }

                // ضرب الكمية الموردة (بوحدة الشراء: كرتون/لتر/إلخ) في معامل التحويل
                // لتصبح كمية الصرف الدقيقة بوحدة المخزون (جرام/حبة/ملي)
                // مثال: 2 كرتون × معامل 3000 (12 علبة × 250 جرام) = 6000 جرام
                $consumption_qty = $qty * $factor;

                // أ. حفظ تفاصيل البند وجزيئات الصرف
                $stmtItem = $pdo->prepare("INSERT INTO purchase_items (purchase_id, item_name, purchased_qty, purchase_unit, consumption_qty, unit, item_type, price) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtItem->execute([$purchase_id, $raw_name, $qty, $purchase_unit, $consumption_qty, $unit, $item_type, $price]);
                $purchase_item_row_id = (int)$pdo->lastInsertId();

                // ب. توريد البند إلى المخزن الرئيسي لفرع الاستلام فقط، مع تحديث تكلفة الوحدة بالمتوسط المرجّح
                //    (سابقاً: كانت الكمية تُضاف لكل الفروع التي بها صنف بنفس الاسم، والصنف الجديد يُنشأ دائماً في الفرع 1 بدون تكلفة)
                if ($consumption_qty > 0) {
                    $main_cat = ($item_type === 'consumable') ? 'food' : 'packaging';
                    $sub_cat  = ($item_type === 'consumable') ? 'dry' : '';
                    $line_unit_cost = ($price > 0) ? $price / $consumption_qty : 0;
                    $recv = inv_receive_stock($pdo, $receive_branch_id, $raw_name, 'main_hub', $consumption_qty, $unit, $line_unit_cost, $main_cat, $sub_cat);
                    try { $pdo->prepare("UPDATE purchase_items SET inv_item_id = ? WHERE id = ?")->execute([$recv['id'], $purchase_item_row_id]); } catch (\Exception $e) {}
                    inv_log_movement($pdo, [
                        'branch_id' => $receive_branch_id, 'voucher_no' => $purchase_voucher, 'movement_type' => 'purchase',
                        'item_id' => $recv['id'], 'item_name' => $raw_name, 'from_store' => null, 'to_store' => 'main_hub',
                        'qty' => $consumption_qty, 'unit' => $unit, 'unit_cost' => $line_unit_cost, 'balance_after' => $recv['balance'],
                        'note' => mb_substr('فاتورة ' . $supplier_name . ' #' . $purchase_id, 0, 250), 'created_by' => intval($_SESSION['user_id']),
                    ]);
                }

                // ج. تحديث ذاكرة النظام الذكية لتذكر هذه المMapping تلقائياً في المرات القادمة للسرعة
                $stmtMem = $pdo->prepare("INSERT INTO ai_inventory_memory (raw_item_name, mapped_purchase_unit, mapped_unit, conversion_factor, mapped_type) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE mapped_purchase_unit = ?, mapped_unit = ?, conversion_factor = ?, mapped_type = ?");
                $stmtMem->execute([$raw_name, $purchase_unit, $unit, $factor, $item_type, $purchase_unit, $unit, $factor, $item_type]);
            }

            // اعتماد الترحيل نهائياً في قاعدة البيانات
            $pdo->commit();
            $success_message = 'تم ترحيل الفاتورة وتوريد الكميات للمخزن الرئيسي للفرع المختار (سند ' . $purchase_voucher . ') وتحديث تكلفة الأصناف والذاكرة الذكية! 🚀📊';
        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
            error_log("Purchase Posting Error: " . $e->getMessage());
            $error_message = 'حدث خطأ مالي تشغيلي أثناء ترحيل الفاتورة، لم يتم اعتماد أي بيانات.';
        }
    }
}

// ✏️ حفظ تعديل فاتورة محفوظة — للمدير التنفيذي أو من مُنح صلاحية «تعديل فواتير المشتريات المحفوظة»
$my_branch_id = intval($_SESSION['branch_id'] ?? 1);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_edit_invoice']) && isset($pdo)) {
    $pe_id = intval($_POST['pe_id'] ?? 0);
    if (!$PE_CAN) {
        $error_message = '🔐 تعديل فواتير المشتريات للمدير التنفيذي أو لمن مُنح هذه الصلاحية فقط.';
    } else {
        $pe_cur = pe_load($pdo, $pe_id);
        $pe_branch = intval($_POST['pe_branch_id'] ?? 0);
        if (!$PE_IS_EXEC) $pe_branch = $my_branch_id; // غير التنفيذي يبقى على فرعه
        if (!in_array($pe_branch, array_map('intval', array_column($purchase_branches, 'id')), true)) $pe_branch = intval($pe_cur['branch_id'] ?? 1);
        if (!$pe_cur) {
            $error_message = 'الفاتورة غير موجودة.';
        } elseif (!$PE_IS_EXEC && intval($pe_cur['branch_id'] ?? 1) !== $my_branch_id) {
            $error_message = 'خطأ أمني: لا يمكنك تعديل فاتورة تخص فرعاً آخر.';
        } else {
            $pe_items = [];
            foreach ((array)($_POST['pe_items'] ?? []) as $row) { if (is_array($row)) $pe_items[] = $row; }
            $pe_res = pe_update($pdo, $pe_id, [
                'supplier_name' => $_POST['pe_supplier'] ?? '', 'invoice_date' => $_POST['pe_date'] ?? '',
                'payment_method' => $_POST['pe_method'] ?? 'نقدي', 'total_amount' => $_POST['pe_total'] ?? 0,
                'branch_id' => $pe_branch, 'items' => $pe_items,
            ], intval($_SESSION['user_id']), (string)($_SESSION['full_name'] ?? ($_SESSION['user_name'] ?? ($_SESSION['username'] ?? ''))));
            if ($pe_res['ok']) { $success_message = $pe_res['msg']; $_GET['edit'] = ''; }
            else { $error_message = $pe_res['msg']; $_GET['edit'] = (string)$pe_id; }
        }
    }
}

// 🗑️ حذف فاتورة محفوظة — للمدير التنفيذي أو من مُنح صلاحية «حذف فواتير المشتريات المحفوظة»
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_purchase_invoice']) && isset($pdo)) {
    $pd_id = intval($_POST['pd_id'] ?? 0);
    $pd_cur = $pd_id > 0 ? pe_load($pdo, $pd_id) : null;
    if (!$PD_CAN) {
        $error_message = '🔐 حذف فواتير المشتريات للمدير التنفيذي أو لمن مُنح هذه الصلاحية فقط.';
    } elseif (!$pd_cur) {
        $error_message = 'الفاتورة غير موجودة.';
    } elseif (!$PE_IS_EXEC && intval($pd_cur['branch_id'] ?? 1) !== $my_branch_id) {
        $error_message = 'خطأ أمني: لا يمكنك حذف فاتورة تخص فرعاً آخر.';
    } else {
        $pd_res = pe_delete($pdo, $pd_id, intval($_SESSION['user_id']), (string)($_SESSION['full_name'] ?? ($_SESSION['user_name'] ?? ($_SESSION['username'] ?? ''))));
        if ($pd_res['ok']) { $success_message = $pd_res['msg']; $_GET['edit'] = ''; } else { $error_message = $pd_res['msg']; }
    }
}

// 🧾 قائمة الفواتير المحفوظة + الفاتورة المفتوحة للتعديل
$pe_list = []; $pe_edit = null; $pe_history = [];
$pe_q = trim((string)($_GET['pq'] ?? ''));
if (isset($pdo)) {
    try {
        $w = []; $pr = [];
        if (!$PE_IS_EXEC) { $w[] = 'p.branch_id = ?'; $pr[] = $my_branch_id; }
        if ($pe_q !== '') { $w[] = '(p.supplier_name LIKE ? OR p.id = ?)'; $pr[] = '%' . $pe_q . '%'; $pr[] = intval($pe_q); }
        $sql = "SELECT p.id, p.supplier_name, p.invoice_date, p.total_amount, p.payment_method, p.branch_id, p.edited_at,
                       (SELECT COALESCE(SUM(pp.amount_paid),0) FROM purchase_payments pp WHERE pp.purchase_id = p.id) AS paid,
                       (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = p.id) AS n_items
                FROM purchases p" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY p.id DESC LIMIT 40";
        $st = $pdo->prepare($sql); $st->execute($pr); $pe_list = $st->fetchAll(PDO::FETCH_ASSOC);
        $pe_edit_id = intval($_GET['edit'] ?? 0);
        if ($pe_edit_id > 0 && $PE_CAN) {
            $pe_edit = pe_load($pdo, $pe_edit_id);
            if ($pe_edit && !$PE_IS_EXEC && intval($pe_edit['branch_id'] ?? 1) !== $my_branch_id) { $pe_edit = null; $error_message = 'لا يمكنك تعديل فاتورة تخص فرعاً آخر.'; }
            if ($pe_edit) {
                $sh = $pdo->prepare("SELECT e.created_at, COALESCE(NULLIF(e.editor_name,''), u.full_name, u.username) AS who FROM purchase_edits e LEFT JOIN users u ON u.id = e.edited_by WHERE e.purchase_id = ? ORDER BY e.id DESC LIMIT 10");
                $sh->execute([$pe_edit_id]); $pe_history = $sh->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } catch (\Exception $e) { error_log('Purchases list: ' . $e->getMessage()); }
}
$pe_methods = ['نقدي' => 'نقدي (Cash)', 'فيزا' => 'فيزا / بطاقة المنشأة', 'حوالة/شيك' => 'حوالة بنكية / شيك', 'دائن' => 'دائن / حساب آجل للمورد'];
$pe_pu = ['قطعة', 'علبة', 'كيس', 'كرتون', 'صندوق', 'لتر', 'كيلو'];
$pe_units = ['جرام', 'حبة', 'ملي', 'كيلو', 'لتر'];
$pe_branch_names = array_column($purchase_branches, 'branch_name', 'id');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - إدارة المشتريات والاعتماد الذكي</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg-outer: #0E121A; --bg-main: #EFEBE3; --bg-card: #FFFFFF;
            --primary-red: #B82929; --success-green: #0F754C;
            --text-dark: #222222; --text-muted: #666666; --border-color: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--bg-outer); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; overflow-x: hidden !important; }
        
        .sys-sidebar {
            position: fixed !important; top: 0; right: -240px !important; left: auto !important; bottom: 0; width: 240px; z-index: 99999 !important;
            transition: right 0.4s cubic-bezier(0.4, 0, 0.2, 1) !important; box-shadow: -5px 0 25px rgba(0,0,0,0.3);
        }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .dashboard-container { 
            background-color: var(--bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0;
        }
        @media (min-width: 992px) { 
            body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } 
        }
        
        .header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 12px; }
        .logo-text { color: var(--primary-red); font-size: 24px; font-weight: 700; margin: 0; }
        
        .cup-toggle-btn { width: 44px !important; height: 44px !important; min-width: 44px !important; max-width: 44px !important; display: inline-flex !important; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); transition: all 0.3s; z-index: 100000; border: 1px solid rgba(184, 41, 41, 0.15); padding: 0; margin: 0; }
        .cup-toggle-btn:hover { background: rgba(184, 41, 41, 0.15); transform: scale(1.05); }
        .cup-toggle-btn img { width: 24px !important; height: 24px !important; object-fit: contain; }

        .section-card { background-color: var(--bg-card); border-radius: 16px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); margin-bottom: 25px; border: 1px solid var(--border-color); }
        .section-title { font-size: 14px; font-weight: 700; color: var(--primary-red); margin-bottom: 18px; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed #E2E8F0; padding-bottom: 8px; }

        .uploader-zone { 
            border: 2px dashed #B82929; background-color: transparent; border-radius: 24px; padding: 40px 20px; text-align: center; cursor: pointer; transition: all 0.3s ease; position: relative; overflow: hidden; min-height: 200px; display: flex; flex-direction: column; justify-content: center; align-items: center; 
        }
        .uploader-zone i { font-size: 44px; color: var(--primary-red); margin-bottom: 12px; }
        .uploader-zone .main-txt { font-size: 16px; font-weight: 700; color: var(--text-dark); margin-bottom: 6px; }
        .uploader-zone .sub-txt { font-size: 12px; color: var(--text-muted); }
        
        .loading-video-container {
            display: none; position: absolute; top: 0; left: 0; width: 100%; height: 100%; background-color: var(--bg-card); flex-direction: column; align-items: center; justify-content: center; z-index: 10;
        }
        .ai-loading-video { height: 100%; max-height: 160px; object-fit: contain; border-radius: 12px; background-color: transparent; }
        .loading-text-glow { font-size: 13px; font-weight: 700; color: var(--primary-red); margin-top: 8px; animation: pulse 1.5s infinite; }

        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .form-group { display: flex; flex-direction: column; gap: 5px; }
        .form-group label { font-size: 12px; font-weight: bold; color: var(--text-dark); display: flex; align-items: center; gap: 4px; }
        .form-grid input, .form-grid select { width: 100%; padding: 11px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; outline: none; background-color: white; }

        .btn-submit { background-color: var(--primary-red); color: white; border: none; padding: 12px 24px; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        
        .table-responsive { background: white; border-radius: 12px; border: 1px solid var(--border-color); overflow-x: auto; box-shadow: 0 4px 15px rgba(0,0,0,0.02); }
        table { width: 100%; border-collapse: collapse; text-align: right; font-size: 13px; min-width: 950px; }
        th { background-color: #F1ECE4; color: var(--text-dark); padding: 14px 12px; font-weight: 700; border-bottom: 2px solid var(--border-color); }
        td { padding: 12px; border-bottom: 1px solid #EDF2F7; vertical-align: middle; }
        .pu-hint { font-size: 10.5px; color: var(--text-muted); margin-top: 3px; line-height: 1.5; }
        .pu-auto { color: #0F754C; font-weight: bold; }
        .pu-prev b { color: var(--text-dark); }
        .pu-bad { color: #B82929; font-weight: bold; }
        .pe-note { font-size: 12px; color: var(--text-muted); margin: -6px 0 12px; }
        .pe-paid { font-size: 12px; font-weight: bold; color: #92400E; background: #FEF3C7; border-radius: 8px; padding: 10px; }
        .pe-table td { padding: 6px 4px; } .pe-table th { white-space: nowrap; }
        .pe-table td:first-child { min-width: 150px; }
        .pe-del { background: none; border: none; color: #B82929; font-size: 22px; cursor: pointer; line-height: 1; }
        .pe-actions { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-top: 12px; }
        .pe-add { background: #F1ECE4; border: 1px dashed #B8A98F; border-radius: 8px; padding: 8px 14px; font-weight: bold; cursor: pointer; font-family: inherit; }
        .pe-sum { font-size: 13px; font-weight: bold; }
        .pe-cancel { color: var(--text-muted); font-weight: bold; text-decoration: none; padding: 10px; }
        .pe-hist { margin-top: 14px; font-size: 12px; color: var(--text-muted); border-top: 1px dashed #E2D9CC; padding-top: 10px; line-height: 1.9; }
        .pe-search { display: flex; gap: 6px; margin-bottom: 12px; }
        .pe-search input { flex: 1; min-width: 0; padding: 10px; border: 1px solid #CBD5E0; border-radius: 8px; font-family: inherit; }
        .pe-search button { border: none; background: var(--primary-red, #B82929); color: #fff; border-radius: 8px; padding: 0 14px; cursor: pointer; }
        .pe-list { display: flex; flex-direction: column; gap: 8px; }
        .pe-item { display: flex; align-items: center; gap: 10px; background: #FAF8F4; border: 1px solid #EAE3D8; border-radius: 10px; padding: 10px 12px; }
        .pe-item-main { flex: 1; min-width: 0; display: flex; flex-direction: column; font-size: 13px; }
        .pe-item-main b { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pe-item-main small { color: var(--text-muted); font-size: 11px; }
        .pe-item-amt { font-weight: 800; font-size: 14px; white-space: nowrap; }
        .pe-edited { color: #D97706; font-weight: bold; }
        .pe-btns { display: flex; flex-direction: column; gap: 6px; align-items: stretch; }
        .pe-del-form { margin: 0; }
        .btn-del-pe { width: 100%; background: #fff; color: #B82929; border: 1px solid #F3B4B4; border-radius: 7px; padding: 5px 10px; font-size: 12px; font-weight: bold; cursor: pointer; font-family: inherit; white-space: nowrap; }
        .btn-edit-pe { text-align: center; background: #D97706; color: #fff; border-radius: 7px; padding: 6px 10px; font-size: 12px; font-weight: bold; text-decoration: none; white-space: nowrap; }
        .table-input { padding: 8px; border: 1px solid #CBD5E0; border-radius: 6px; width: 100%; font-size: 13px; background: white; outline: none; color: var(--text-dark); }
        
        .alert-box { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-size: 13px; font-weight: bold; text-align: center; display: flex; align-items: center; justify-content: center; gap: 8px; }
        .alert-success { background-color: #D1FAE5; color: var(--success-green); border: 1px solid #A7F3D0; }
        .alert-error { background-color: #FEE2E2; color: var(--primary-red); border: 1px solid #FCA5A5; }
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
                        <i class="bi bi-cup-hot-fill"></i>
                    <?php endif; ?>
                </div>
                <h1 class="logo-text">المشتريات والتحليل الذكي بالفواتير (AI)</h1>
            </div>
            <span style="font-size:12px; background:#E5E1D8; padding:6px 12px; border-radius:20px; font-weight:bold; color:var(--text-dark);">إدارة الموردين والاعتماد الذكي بقوة 2.5 🔮</span>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-octagon-fill"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <div class="section-card" id="uploadCardSection">
            <h2 class="section-title"><i class="bi bi-cloud-arrow-up"></i> رفع وصورة فاتورة الموردين</h2>
            
            <form method="POST" action="purchases.php" enctype="multipart/form-data" id="invoiceForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <div class="uploader-zone" id="dropZone" onclick="triggerFileInput()">
                    
                    <div id="defaultUploaderContent">
                        <i class="bi bi-file-earmark-image"></i>
                        <p class="main-txt">اضغط هنا لاختيار أو تصوير فاتورة المشتريات بالجوال</p>
                        <p class="sub-txt">يدعم الصور والمستندات المطبوعة واليدوية</p>
                    </div>

                    <!-- 🎬 [حاوية فيديو التحميل المحدث بالكسر الآلي لذاكرة التخزين Cache] -->
                    <div class="loading-video-container" id="videoLoadingContainer">
                        <video class="ai-loading-video" id="aiActionVideo" loop muted playsinline preload="auto">
                            <source src="<?php echo $video_path . '?v=' . $video_version_param; ?>" type="video/mp4">
                            الاستعراض غير مدعوم بمتصفحك.
                        </video>
                        <p class="loading-text-glow">🔮 يجري تحليل وفك الفاتورة الحين عبر الـ AI...</p>
                    </div>

                    <input type="file" name="invoice_img" id="fileInput" accept="image/*" style="display:none;" onchange="executeAiAnalysis()">
                </div>
                <button type="submit" name="analyze_invoice" id="submitUploadBtn" style="display:none;"></button>
            </form>
        </div>

        <?php if ($ai_result): ?>
            <div class="section-card" style="border: 2px solid var(--success-green);">
                <h2 class="section-title" style="color:var(--success-green);"><i class="bi bi-cpu"></i> مراجعة مخرجات الذكاء الاصطناعي واعتماد السداد والمخزن</h2>
                <form method="POST" action="purchases.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>اسم المورد (الفواتير)</label>
                            <input type="text" name="supplier_name" value="<?php echo htmlspecialchars($ai_result['supplier'] ?? ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>تاريخ الفاتورة الفعلي</label>
                            <input type="date" name="invoice_date" value="<?php echo htmlspecialchars($ai_result['date'] ?? date('Y-m-d')); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>إجمالي قيمة الفاتورة (<?php echo get_omr_symbol(); ?>)</label>
                            <input type="number" step="0.001" name="total_amount" value="<?php echo number_format(floatval($ai_result['total'] ?? 0), 3, '.', ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label>🏬 فرع الاستلام (المخزن الرئيسي)</label>
                            <select name="receive_branch_id" required>
                                <?php foreach ($purchase_branches as $pb): ?>
                                    <option value="<?php echo intval($pb['id']); ?>" <?php echo intval($pb['id']) === $receive_branch_id ? 'selected' : ''; ?>>📍 <?php echo htmlspecialchars($pb['branch_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>💳 نوع السداد المالي للعملية</label>
                            <select name="payment_method" required>
                                <option value="نقدي">1. نقدي (Cash)</option>
                                <option value="فيزا">2. فيزا / بطاقة المنشأة</option>
                                <option value="حوالة/شيك">3. حوالة بنكية / شيك</option>
                                <option value="دائن">4. دائن / حساب آجل للمورد</option>
                            </select>
                        </div>
                    </div>

                    <h3 style="font-size:14px; font-weight:700; color:var(--text-dark); margin-bottom:6px; margin-top:20px;">📦 تشريح البنود وربط معاملات الصرف بالمخزن (جرام / حبة):</h3>
                    <p style="font-size:12px; color:var(--text-muted); margin-bottom:10px;">
                        حدد <strong>وحدة الشراء</strong> كما وردت بالفاتورة (كرتون، لتر، كيلو...)، ثم <strong>وحدة الصرف</strong> الدقيقة المستخدمة بالمخزون (جرام، حبة، ملي)، ثم <strong>معامل التحويل</strong>: كم يساوي "1" من وحدة الشراء بوحدة الصرف؟
                        <br>مثال: كرتون شاي فيه 12 علبة، كل علبة 250 جرام → معامل التحويل = 12 × 250 = <strong>3000</strong>.
                    </p>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>اسم البند المستخرج</th>
                                    <th style="width:100px;">الكمية (فاتورة)</th>
                                    <th style="width:130px;">وحدة الشراء</th>
                                    <th style="width:160px;">نوع الصنف مخزنياً</th>
                                    <th style="width:120px;">وحدة الصرف</th>
                                    <th style="width:170px;">معامل التحويل (1 وحدة شراء = ؟ وحدة صرف)</th>
                                    <th style="width:140px;">السعر الإجمالي (<?php echo get_omr_symbol(); ?>)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ai_result['items'] as $index => $item):
                                    $raw_name = trim($item['name'] ?? '');
                                    if ($raw_name === '') { continue; }

                                    $mem = null;
                                    if (isset($pdo)) {
                                        $stmtCheck = $pdo->prepare("SELECT * FROM ai_inventory_memory WHERE raw_item_name = ? LIMIT 1");
                                        $stmtCheck->execute([$raw_name]);
                                        $mem = $stmtCheck->fetch() ?: null;
                                    }
                                    // 📏 الاقتراح: ذاكرة المدير لهذا الصنف، وإلا الحجم المكتوب في اسم الصنف (500 جرام، 1 كيلو، 2*425 جرام، 17 لتر...)
                                    $sug = pu_suggest($pdo ?? null, $raw_name, $receive_branch_id, $mem);
                                    $saved_purchase_unit = $sug['purchase_unit']; $saved_unit = $sug['unit']; $saved_factor = rtrim(rtrim(number_format($sug['factor'], 3, '.', ''), '0'), '.'); $saved_type = $sug['type'];
                                ?>
                                    <tr>
                                        <td>
                                            <input type="text" name="items[<?php echo $index; ?>][raw_name]" class="table-input" value="<?php echo htmlspecialchars($raw_name); ?>" readonly style="background:#F9F9F9; font-weight:bold; color:var(--text-dark);">
                                        </td>
                                        <td>
                                            <input type="number" step="0.001" name="items[<?php echo $index; ?>][qty]" class="table-input" value="<?php echo htmlspecialchars($item['qty'] ?? '1'); ?>" required oninput="puPreview(this)">
                                        </td>
                                        <td>
                                            <select name="purchase_unit[<?php echo $index; ?>]" class="table-input" onchange="puPreview(this)">
                                                <option value="قطعة" <?php echo $saved_purchase_unit === 'قطعة' ? 'selected' : ''; ?>>قطعة</option>
                                                <option value="علبة" <?php echo $saved_purchase_unit === 'علبة' ? 'selected' : ''; ?>>علبة</option>
                                                <option value="كيس" <?php echo $saved_purchase_unit === 'كيس' ? 'selected' : ''; ?>>كيس</option>
                                                <option value="كرتون" <?php echo $saved_purchase_unit === 'كرتون' ? 'selected' : ''; ?>>كرتون</option>
                                                <option value="صندوق" <?php echo $saved_purchase_unit === 'صندوق' ? 'selected' : ''; ?>>صندوق</option>
                                                <option value="لتر" <?php echo $saved_purchase_unit === 'لتر' ? 'selected' : ''; ?>>لتر</option>
                                                <option value="كيلو" <?php echo $saved_purchase_unit === 'كيلو' ? 'selected' : ''; ?>>كيلو</option>
                                            </select>
                                        </td>
                                        <td>
                                            <select name="item_type[<?php echo $index; ?>]" class="table-input">
                                                <option value="consumable" <?php echo $saved_type === 'consumable' ? 'selected' : ''; ?>>مواد مستهلكة (مرة واحدة)</option>
                                                <option value="reusable" <?php echo $saved_type === 'reusable' ? 'selected' : ''; ?>>أصول تشغيلية (تعاد وتستخدم)</option>
                                            </select>
                                        </td>
                                        <td>
                                            <select name="unit[<?php echo $index; ?>]" class="table-input" onchange="puPreview(this)">
                                                <option value="جرام" <?php echo $saved_unit === 'جرام' ? 'selected' : ''; ?>>جرام</option>
                                                <option value="حبة" <?php echo $saved_unit === 'حبة' ? 'selected' : ''; ?>>حبة</option>
                                                <option value="ملي" <?php echo $saved_unit === 'ملي' ? 'selected' : ''; ?>>ملي</option>
                                                <option value="كيلو" <?php echo $saved_unit === 'كيلو' ? 'selected' : ''; ?>>كيلو</option>
                                                <option value="لتر" <?php echo $saved_unit === 'لتر' ? 'selected' : ''; ?>>لتر</option>
                                            </select>
                                        </td>
                                        <td>
                                            <input type="number" step="0.001" min="0.001" name="factor[<?php echo $index; ?>]" class="table-input pu-factor" value="<?php echo htmlspecialchars($saved_factor); ?>" placeholder="مثال: 12×250=3000" required oninput="puPreview(this)">
                                            <?php if ($sug['source'] === 'name'): ?><div class="pu-hint pu-auto">📏 من اسم الصنف: <?php echo htmlspecialchars($sug['label']); ?></div><?php elseif ($sug['source'] === 'memory'): ?><div class="pu-hint">🧠 من اختيارك السابق</div><?php else: ?><div class="pu-hint" style="color:#B45309; font-weight:bold;">✋ لم يُذكر الحجم في الاسم: حدّد الوحدة والمعامل</div><?php endif; ?>
                                            <div class="pu-hint pu-prev"></div>
                                        </td>
                                        <td>
                                            <input type="number" step="0.001" name="items[<?php echo $index; ?>][price]" class="table-input" value="<?php echo number_format(floatval($item['price'] ?? 0), 3, '.', ''); ?>" required>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div style="margin-top:20px; text-align:left;">
                        <button type="submit" name="save_final_invoice" class="btn-submit" style="background-color:var(--success-green);">
                            <span>ترحيل الفاتورة وتغذية المستودع والذاكرة</span>
                            <i class="bi bi-check2-all"></i>
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($pe_edit): $pe_paid = (float)$pe_edit['paid']; ?>
            <div class="section-card pe-edit-card" id="peForm">
                <h2 class="section-title" style="color:var(--primary-orange, #D97706);"><i class="bi bi-pencil-square"></i> تعديل فاتورة المشتريات #<?php echo (int)$pe_edit['id']; ?></h2>
                <p class="pe-note">عند الحفظ يُعكس أثر البنود القديمة على المخزون وتكلفة الأصناف، ثم تُطبَّق البنود الجديدة، ويُحفظ التعديل باسمك في سجل الفاتورة.</p>
                <form method="POST" action="purchases.php" onsubmit="return peConfirm(this)">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="pe_id" value="<?php echo (int)$pe_edit['id']; ?>">
                    <div class="form-grid">
                        <div class="form-group"><label>اسم المورد</label><input type="text" name="pe_supplier" value="<?php echo htmlspecialchars($pe_edit['supplier_name']); ?>" required></div>
                        <div class="form-group"><label>تاريخ الفاتورة</label><input type="date" name="pe_date" value="<?php echo htmlspecialchars($pe_edit['invoice_date']); ?>" required></div>
                        <div class="form-group"><label>إجمالي قيمة الفاتورة (<?php echo get_omr_symbol(); ?>)</label><input type="number" step="0.001" min="0" name="pe_total" id="peTotal" value="<?php echo number_format((float)$pe_edit['original_total'], 3, '.', ''); ?>" required></div>
                        <div class="form-group"><label>🏬 فرع الاستلام</label>
                            <select name="pe_branch_id" <?php echo $PE_IS_EXEC ? '' : 'disabled'; ?>>
                                <?php foreach ($purchase_branches as $pb): ?><option value="<?php echo (int)$pb['id']; ?>" <?php echo (int)$pb['id'] === (int)($pe_edit['branch_id'] ?? 1) ? 'selected' : ''; ?>>📍 <?php echo htmlspecialchars($pb['branch_name']); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group"><label>💳 نوع السداد</label>
                            <?php if ($pe_paid > 0.0005): ?>
                                <input type="hidden" name="pe_method" value="دائن">
                                <div class="pe-paid">آجل — سُدِّد منه <?php echo number_format($pe_paid, 3); ?>، ويُحسب المتبقي من الإجمالي الجديد.</div>
                            <?php else: ?>
                                <select name="pe_method">
                                    <?php $cm = $pe_edit['payment_method'] === 'نقدي/مسدد' ? 'نقدي' : $pe_edit['payment_method']; foreach ($pe_methods as $mk => $ml): ?><option value="<?php echo htmlspecialchars($mk); ?>" <?php echo $cm === $mk ? 'selected' : ''; ?>><?php echo htmlspecialchars($ml); ?></option><?php endforeach; ?>
                                    <?php if (!isset($pe_methods[$cm])): ?><option value="<?php echo htmlspecialchars($cm); ?>" selected><?php echo htmlspecialchars($cm); ?></option><?php endif; ?>
                                </select>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="pe-table">
                            <thead><tr>
                                <th>اسم الصنف</th><th style="width:90px;">الكمية</th><th style="width:110px;">وحدة الشراء</th><th style="width:120px;">نوع الصنف</th>
                                <th style="width:100px;">وحدة الصرف</th><th style="width:110px;">معامل التحويل</th><th style="width:110px;">السعر الإجمالي</th><th style="width:40px;"></th>
                            </tr></thead>
                            <tbody id="peRows">
                                <?php $peRowsData = $pe_edit['items'] ?: [['item_name' => '', 'purchased_qty' => 1, 'purchase_unit' => 'قطعة', 'item_type' => 'consumable', 'unit' => 'جرام', 'consumption_qty' => 1, 'price' => 0]];
                                foreach ($peRowsData as $i => $it):
                                    $pq = (float)$it['purchased_qty']; $fac = $pq > 0 ? (float)$it['consumption_qty'] / $pq : 1; ?>
                                <tr>
                                    <td><input type="text" class="table-input" name="pe_items[<?php echo $i; ?>][name]" value="<?php echo htmlspecialchars($it['item_name']); ?>" required></td>
                                    <td><input type="number" step="0.001" min="0" class="table-input" name="pe_items[<?php echo $i; ?>][qty]" value="<?php echo rtrim(rtrim(number_format($pq, 3, '.', ''), '0'), '.'); ?>" required></td>
                                    <td><select class="table-input" name="pe_items[<?php echo $i; ?>][purchase_unit]"><?php $opts = $pe_pu; if (!in_array($it['purchase_unit'], $opts, true)) $opts[] = $it['purchase_unit']; foreach ($opts as $o): ?><option <?php echo $o === $it['purchase_unit'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($o); ?></option><?php endforeach; ?></select></td>
                                    <td><select class="table-input" name="pe_items[<?php echo $i; ?>][item_type]"><option value="consumable" <?php echo $it['item_type'] !== 'reusable' ? 'selected' : ''; ?>>مواد مستهلكة</option><option value="reusable" <?php echo $it['item_type'] === 'reusable' ? 'selected' : ''; ?>>أصول تشغيلية</option></select></td>
                                    <td><select class="table-input" name="pe_items[<?php echo $i; ?>][unit]"><?php $opts = $pe_units; if (!in_array($it['unit'], $opts, true)) $opts[] = $it['unit']; foreach ($opts as $o): ?><option <?php echo $o === $it['unit'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($o); ?></option><?php endforeach; ?></select></td>
                                    <td><input type="number" step="0.001" min="0.001" class="table-input" name="pe_items[<?php echo $i; ?>][factor]" value="<?php echo rtrim(rtrim(number_format($fac, 3, '.', ''), '0'), '.'); ?>" required></td>
                                    <td><input type="number" step="0.001" min="0" class="table-input pe-price" name="pe_items[<?php echo $i; ?>][price]" value="<?php echo number_format((float)$it['price'], 3, '.', ''); ?>" oninput="peSum()" required></td>
                                    <td><button type="button" class="pe-del" title="حذف البند" onclick="peDel(this)">&times;</button></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="pe-actions">
                        <button type="button" class="pe-add" onclick="peAdd()"><i class="bi bi-plus-circle"></i> إضافة بند</button>
                        <span class="pe-sum">مجموع البنود: <b id="peSumVal">0.000</b></span>
                    </div>
                    <div class="pe-actions" style="justify-content:flex-start;">
                        <button type="submit" name="save_edit_invoice" class="btn-submit" style="background-color:var(--success-green);"><span>حفظ التعديل وتصحيح المخزون</span> <i class="bi bi-check2-all"></i></button>
                        <a href="purchases.php#peList" class="pe-cancel">إلغاء</a>
                    </div>
                </form>
                <?php if ($pe_history): ?>
                    <div class="pe-hist"><b><i class="bi bi-clock-history"></i> سجل التعديلات:</b>
                        <?php foreach ($pe_history as $hh): ?><div>✏️ <?php echo htmlspecialchars($hh['who'] ?: '—'); ?> — <?php echo htmlspecialchars($hh['created_at']); ?></div><?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="section-card" id="peList">
            <h2 class="section-title"><i class="bi bi-receipt"></i> فواتير المشتريات المحفوظة</h2>
            <form method="GET" action="purchases.php#peList" class="pe-search">
                <input type="text" name="pq" value="<?php echo htmlspecialchars($pe_q); ?>" placeholder="ابحث باسم المورد أو رقم الفاتورة">
                <button type="submit"><i class="bi bi-search"></i></button>
            </form>
            <?php if (empty($pe_list)): ?>
                <p style="color:var(--text-muted); font-size:13px; text-align:center; padding:12px;">لا توجد فواتير محفوظة.</p>
            <?php else: ?>
                <div class="pe-list">
                    <?php foreach ($pe_list as $pl): $orig = (float)$pl['total_amount'] + (float)$pl['paid']; ?>
                    <div class="pe-item">
                        <div class="pe-item-main">
                            <b>#<?php echo (int)$pl['id']; ?> · <?php echo htmlspecialchars($pl['supplier_name']); ?></b>
                            <small><?php echo htmlspecialchars($pl['invoice_date']); ?> · <?php echo (int)$pl['n_items']; ?> بند · <?php echo htmlspecialchars($pl['payment_method']); ?><?php if ($PE_IS_EXEC && count($pe_branch_names) > 1): ?> · 📍 <?php echo htmlspecialchars($pe_branch_names[$pl['branch_id']] ?? ''); ?><?php endif; ?>
                            <?php if (!empty($pl['edited_at'])): ?> · <span class="pe-edited">معدّلة</span><?php endif; ?></small>
                        </div>
                        <div class="pe-item-amt"><?php echo number_format($orig, 3); ?></div>
                        <?php if ($PE_CAN || $PD_CAN): ?><div class="pe-btns">
                            <?php if ($PE_CAN): ?><a class="btn-edit-pe" href="purchases.php?edit=<?php echo (int)$pl['id']; ?>#peForm"><i class="bi bi-pencil-square"></i> تعديل</a><?php endif; ?>
                            <?php if ($PD_CAN): ?><form method="POST" action="purchases.php#peList" class="pe-del-form" onsubmit="return pdConfirm(this)" data-paid="<?php echo (float)$pl['paid'] > 0.0005 ? '1' : '0'; ?>" data-label="#<?php echo (int)$pl['id']; ?> · <?php echo htmlspecialchars($pl['supplier_name']); ?> · <?php echo number_format($orig, 3); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="pd_id" value="<?php echo (int)$pl['id']; ?>">
                                <button type="submit" name="delete_purchase_invoice" class="btn-del-pe" title="حذف الفاتورة"><i class="bi bi-trash3"></i> حذف</button>
                            </form><?php endif; ?>
                        </div><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
// 📏 معاينة ما سيدخل المخزن لكل بند + تنبيه عند معامل 1 مع وحدتين مختلفتين (كيلو ← جرام)
function puPreview(el){ const tr=el.closest('tr'); if(!tr) return;
  const q=parseFloat((tr.querySelector('[name$="[qty]"]')||{}).value)||0, f=parseFloat((tr.querySelector('.pu-factor')||{}).value)||0;
  const pu=(tr.querySelector('[name^="purchase_unit"]')||{}).value||'', u=(tr.querySelector('[name^="unit["]')||{}).value||'';
  const box=tr.querySelector('.pu-prev'); if(!box) return;
  const n=Math.round(q*f*1000)/1000; let txt='يدخل المخزن: <b>'+n.toLocaleString('en-US')+' '+u+'</b>'; let bad=false;
  if (Math.abs(f-1)<0.0005 && ((pu==='كيلو'&&u==='جرام')||(pu==='لتر'&&u==='ملي'))) { bad=true; txt+='<br>⚠️ الكيلو = 1000 جرام واللتر = 1000 ملي: اكتب المعامل 1000 أو غيّر وحدة الصرف'; }
  box.innerHTML=txt; box.classList.toggle('pu-bad', bad); }
document.addEventListener('DOMContentLoaded', ()=>document.querySelectorAll('.pu-factor').forEach(puPreview));
function pdConfirm(f){ if (f.dataset.paid==='1') { alert('لا يمكن حذف هذه الفاتورة: سُجّلت عليها دفعات سداد. يمكنك تعديلها بدلاً من ذلك.'); return false; }
  return confirm('🗑️ حذف الفاتورة '+f.dataset.label+' ؟\n\nستُخصم كمياتها من المخزن وتُصحَّح تكلفة الأصناف، ولا يمكن التراجع.'); }
function peSum(){ let t=0; document.querySelectorAll('#peRows .pe-price').forEach(i=>t+=parseFloat(i.value)||0); const e=document.getElementById('peSumVal'); if(e) e.textContent=t.toFixed(3); }
function peDel(b){ const rows=document.querySelectorAll('#peRows tr'); if(rows.length<=1){ alert('لا بد من بند واحد على الأقل.'); return; } b.closest('tr').remove(); peSum(); }
let peIdx = 1000;
function peAdd(){ const tb=document.getElementById('peRows'); const src=tb.querySelector('tr'); const tr=src.cloneNode(true); const i=peIdx++;
  tr.querySelectorAll('[name]').forEach(el=>{ el.name=el.name.replace(/pe_items\[\d+\]/,'pe_items['+i+']'); if(el.tagName==='INPUT'){ el.value = el.name.endsWith('[factor]')||el.name.endsWith('[qty]') ? '1' : (el.classList.contains('pe-price') ? '0.000' : ''); } });
  tb.appendChild(tr); tr.querySelector('input').focus(); peSum(); }
function peConfirm(f){ const t=parseFloat(document.getElementById('peTotal').value)||0, s=parseFloat(document.getElementById('peSumVal').textContent)||0;
  let m='حفظ التعديل؟ سيُصحَّح المخزون وتكلفة الأصناف تلقائياً.'; if(Math.abs(t-s)>0.0005) m='⚠️ إجمالي الفاتورة ('+t.toFixed(3)+') لا يساوي مجموع البنود ('+s.toFixed(3)+').\n\n'+m; return confirm(m); }
document.addEventListener('DOMContentLoaded', peSum);
</script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const cupToggle = document.getElementById("cupToggle");
    if (cupToggle) {
        cupToggle.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
});

function triggerFileInput() {
    const videoContainer = document.getElementById('videoLoadingContainer');
    if (videoContainer.style.display !== 'flex') {
        document.getElementById('fileInput').click();
    }
}

function executeAiAnalysis() {
    const fileInput = document.getElementById('fileInput');
    const defaultContent = document.getElementById('defaultUploaderContent');
    const videoContainer = document.getElementById('videoLoadingContainer');
    const loadingVideo = document.getElementById('aiActionVideo');

    if (fileInput.files.length > 0) {
        if (defaultContent) defaultContent.style.display = 'none';
        if (videoContainer) videoContainer.style.display = 'flex';
        if (loadingVideo) {
            loadingVideo.muted = true;
            loadingVideo.play().catch(error => {
                console.log("خطأ تشغيل الفيديو التلقائي: ", error);
            });
        }
        document.getElementById('submitUploadBtn').click();
    }
}
</script>
</body>
</html>
