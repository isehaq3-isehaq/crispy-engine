<?php
// company_settings.php
// إدارة الإعدادات والهوية المالية لفروع شاي سيّار - محصن أمنياً ومعمارياً

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 تأمين وحماية الصلاحيات: يسمح بالدخول للمدير التنفيذي العام فقط (executive)
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'executive') {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات الحساسة
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

if (file_exists('db.php')) {
    include_once 'db.php';
}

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

// 🏗️ 1. تأسيس وهندسة الجداول المالية للفروع والحسابات البنكية إن لم تكن موجودة
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        // جدول إعدادات الفروع والترويسات الثنائية والعربية
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_name_ar VARCHAR(150) NOT NULL,
            branch_name_en VARCHAR(150) NOT NULL,
            company_name_ar VARCHAR(150) NOT NULL,
            company_name_en VARCHAR(150) NOT NULL,
            cr_number VARCHAR(100) NOT NULL,
            tax_number VARCHAR(100) NOT NULL,
            phone_number VARCHAR(50) NOT NULL,
            email_address VARCHAR(100) NOT NULL,
            invoice_header_ar TEXT,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // جدول الحسابات البنكية المتعددة المنفصلة لكل فرع
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_banks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            bank_name_ar VARCHAR(150) NOT NULL,
            bank_name_en VARCHAR(150) NOT NULL,
            account_title VARCHAR(150) NOT NULL,
            account_number VARCHAR(100) NOT NULL,
            iban_number VARCHAR(100) NOT NULL,
            is_default TINYINT(1) DEFAULT 0,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0,
            FOREIGN KEY (branch_id) REFERENCES branch_settings(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🆕 [حذف منطقي] إضافة العمود لقواعد البيانات القديمة الموجودة مسبقاً بدون هذا الحقل
        $checkDeletedCol = $pdo->query("SHOW COLUMNS FROM branch_banks LIKE 'is_deleted'")->fetch();
        if (!$checkDeletedCol) {
            try { $pdo->exec("ALTER TABLE branch_banks ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0"); }
            catch (\Exception $e) { error_log("branch_banks ALTER (is_deleted) Error: " . $e->getMessage()); }
        }

        // ضخ فرع افتراضي أولي في النظام إذا كان الجدول فارغاً تماماً
        $checkBranches = $pdo->query("SELECT COUNT(*) FROM branch_settings")->fetchColumn();
        if ($checkBranches == 0) {
            $pdo->exec("INSERT INTO branch_settings (branch_name_ar, branch_name_en, company_name_ar, company_name_en, cr_number, tax_number, phone_number, email_address, invoice_header_ar) 
            VALUES ('فرع نزوى الرئيسي', 'Nizwa Main Branch', 'شاي سيّار', 'Sayyar Tea', '1234567', '987654321', '96890000000', 'info@sayyartea.com', 'شاي سيّار - فرع نزوى ترحب بكم')");
            
            $last_id = $pdo->lastInsertId();
            
            $pdo->exec("INSERT INTO branch_banks (branch_id, bank_name_ar, bank_name_en, account_title, account_number, iban_number, is_default) 
            VALUES ($last_id, 'بنك مسقط', 'Bank Muscat', 'شركة شاي سيار', '03450000000000', 'OM83BMSC00000000000000', 1)");
        }

        // 🛡️ [مزامنة تلقائية حرجة] جدول "branches" التشغيلي (يُدار من executive_dashboard.php) منفصل عن "branch_settings" المالي هنا
        // أي فرع جديد يُضاف هناك يجب أن يحصل تلقائياً على صف افتراضي هنا، وإلا ستنقصه بيانات الفوترة بصمت
        try {
            $stmtOpBranches = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC");
            $opBranches = $stmtOpBranches->fetchAll(PDO::FETCH_ASSOC);

            $stmtExistingIds = $pdo->query("SELECT id FROM branch_settings");
            $existingSettingsIds = array_column($stmtExistingIds->fetchAll(PDO::FETCH_ASSOC), 'id');

            foreach ($opBranches as $opB) {
                if (!in_array($opB['id'], $existingSettingsIds, true)) {
                    // 🎯 إنشاء صف افتراضي بنفس الـ id لضمان التطابق التام بين الجدولين
                    $stmtSync = $pdo->prepare("INSERT INTO branch_settings (id, branch_name_ar, branch_name_en, company_name_ar, company_name_en, cr_number, tax_number, phone_number, email_address, invoice_header_ar) VALUES (?, ?, ?, ?, ?, '', '', '', '', '')");
                    $stmtSync->execute([$opB['id'], $opB['branch_name'], $opB['branch_name'], 'شاي سيّار', 'Sayyar Tea']);
                }
            }
        } catch (\Exception $e) {
            error_log("Branch Settings Sync Error: " . $e->getMessage());
        }
    } catch (\PDOException $e) {
        error_log("Settings DB Init Error: " . $e->getMessage());
    }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF وتوافر قاعدة البيانات
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $_SESSION['error_flash'] = 'خطأ أمني: طلب غير صالح (CSRF). يرجى المحاولة مجدداً.';
        header("Location: company_settings.php");
        exit;
    }

    if (!isset($pdo)) {
        $_SESSION['error_flash'] = 'خطأ في الاتصال بقاعدة البيانات.';
        header("Location: company_settings.php");
        exit;
    }

    // 🛠️ 2. محرك استقبال وحفظ التعديلات وإعدادات الفروع
    if (isset($_POST['action_save_branch_settings'])) {
        $branch_id     = intval($_POST['branch_id'] ?? 0);
        $comp_name_ar  = trim($_POST['company_name_ar'] ?? '');
        $comp_name_en  = trim($_POST['company_name_en'] ?? '');
        $b_name_ar     = trim($_POST['branch_name_ar'] ?? '');
        $b_name_en     = trim($_POST['branch_name_en'] ?? '');
        $cr_num        = trim($_POST['cr_number'] ?? '');
        $tax_num       = trim($_POST['tax_number'] ?? '');
        $phone         = trim($_POST['phone_number'] ?? '');
        $email         = trim($_POST['email_address'] ?? '');
        $inv_head_ar   = trim($_POST['invoice_header_ar'] ?? '');

        // فلترة البريد الإلكتروني
        if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['error_flash'] = "تنسيق البريد الإلكتروني غير صحيح.";
            header("Location: company_settings.php?selected_branch_id=" . $branch_id);
            exit;
        }

        // 🛡️ التحقق من عدم ترك اسم الشركة أو الفرع فارغاً (بالعربي أو الإنجليزي)
        if (empty($comp_name_ar) || empty($comp_name_en) || empty($b_name_ar) || empty($b_name_en)) {
            $_SESSION['error_flash'] = "اسم الشركة واسم الفرع (بالعربي والإنجليزي) حقول إلزامية ولا يمكن تركها فارغة.";
            header("Location: company_settings.php?selected_branch_id=" . $branch_id);
            exit;
        }

        if (!empty($b_name_ar) && $branch_id > 0) {
            try {
                // التحقق من وجود الفرع
                $stmtCheck = $pdo->prepare("SELECT id FROM branch_settings WHERE id = ? LIMIT 1");
                $stmtCheck->execute([$branch_id]);
                if (!$stmtCheck->fetchColumn()) {
                    $_SESSION['error_flash'] = "الفرع المحدد غير موجود في سجلات النظام.";
                    header("Location: company_settings.php?selected_branch_id=" . $branch_id);
                    exit;
                }

                $stmtUp = $pdo->prepare("UPDATE branch_settings SET company_name_ar = ?, company_name_en = ?, branch_name_ar = ?, branch_name_en = ?, cr_number = ?, tax_number = ?, phone_number = ?, email_address = ?, invoice_header_ar = ? WHERE id = ?");
                $stmtUp->execute([$comp_name_ar, $comp_name_en, $b_name_ar, $b_name_en, $cr_num, $tax_num, $phone, $email, $inv_head_ar, $branch_id]);
                
                $_SESSION['success_flash'] = "📥 تم حفظ وتحديث الإعدادات الرسمية والهوية المالية للفرع بنجاح تام!";
            } catch (\Exception $e) {
                error_log("Branch Update Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في النظام أثناء تحديث بيانات الفرع.";
            }
        } else {
            $_SESSION['error_flash'] = "يرجى تعبئة الحقول الأساسية وتحديد الفرع بصورة صحيحة.";
        }
        header("Location: company_settings.php?selected_branch_id=" . $branch_id);
        exit;
    }

    // 🛠️ 3. محرك ضخ وإضافة حساب بنكي جديد تابع لفرع معين
    if (isset($_POST['action_add_branch_bank'])) {
        $b_id       = intval($_POST['link_branch_id'] ?? 0);
        $bank_ar    = trim($_POST['bank_name_ar'] ?? '');
        $bank_en    = trim($_POST['bank_name_en'] ?? '');
        $acc_title  = trim($_POST['account_title'] ?? '');
        $acc_num    = preg_replace('/[\s\-]+/', '', trim($_POST['account_number'] ?? '')); // 🛡️ إزالة المسافات والشرطات (شائعة بأرقام الحسابات المعروضة)
        $iban       = strtoupper(preg_replace('/[\s\-]+/', '', trim($_POST['iban_number'] ?? ''))); // إزالة المسافات والشرطات والتحويل لحروف كبيرة

        // 🛡️ التحقق الصارم من التنسيقات المالية (أرقام الحسابات والآيبان)
        if (!preg_match('/^[0-9]{8,24}$/', $acc_num)) {
            $_SESSION['error_flash'] = "رقم الحساب يجب أن يحتوي على أرقام فقط (من 8 إلى 24 رقماً) - أُزيلت المسافات والشرطات تلقائياً.";
            header("Location: company_settings.php?selected_branch_id=" . $b_id);
            exit;
        }

        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) {
            $_SESSION['error_flash'] = "تنسيق رقم الآيبان (IBAN) غير صحيح. يجب أن يبدأ بحرفين (مثال: OM) متبوعاً بالأرقام.";
            header("Location: company_settings.php?selected_branch_id=" . $b_id);
            exit;
        }

        if ($b_id > 0 && !empty($bank_ar) && !empty($acc_num)) {
            try {
                // التحقق من أن الفرع موجود فعلياً
                $stmtCheck = $pdo->prepare("SELECT id FROM branch_settings WHERE id = ? LIMIT 1");
                $stmtCheck->execute([$b_id]);
                if (!$stmtCheck->fetchColumn()) {
                    $_SESSION['error_flash'] = "لا يمكن ربط حساب بنكي بفرع غير موجود.";
                    header("Location: company_settings.php?selected_branch_id=" . $b_id);
                    exit;
                }

                $stmtBank = $pdo->prepare("INSERT INTO branch_banks (branch_id, bank_name_ar, bank_name_en, account_title, account_number, iban_number, is_default) VALUES (?, ?, ?, ?, ?, ?, 0)");
                $stmtBank->execute([$b_id, $bank_ar, $bank_en, $acc_title, $acc_num, $iban]);
                $_SESSION['success_flash'] = "🏦 تم إضافة وتأمين الحساب البنكي الجديد للفرع ليدرج في هيدر التقارير!";
            } catch (\Exception $e) {
                error_log("Add Bank Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في النظام أثناء إضافة الحساب البنكي.";
            }
        } else {
            $_SESSION['error_flash'] = "يرجى ملء الحقول الأساسية للحساب البنكي بصورة صحيحة.";
        }
        header("Location: company_settings.php?selected_branch_id=" . $b_id);
        exit;
    }

    // 🛠️ 4. محرك حذف الحساب البنكي الفوري (مؤمن بـ POST و CSRF والملكية)
    if (isset($_POST['action_delete_bank'])) {
        $del_id = intval($_POST['delete_bank_id'] ?? 0);
        $del_branch_id_for_redirect = 0;
        if ($del_id > 0) {
            try {
                // 🛡️ التحقق من وجود الحساب البنكي فعلياً كطبقة حماية إضافية (Defense in Depth)
                $stmtCheck = $pdo->prepare("SELECT id, branch_id FROM branch_banks WHERE id = ? AND is_deleted = 0 LIMIT 1");
                $stmtCheck->execute([$del_id]);
                $bankRowForDel = $stmtCheck->fetch(PDO::FETCH_ASSOC);
                if ($bankRowForDel) {
                    $del_branch_id_for_redirect = intval($bankRowForDel['branch_id']);
                    // 🆕 [حذف منطقي] لا نحذف الصف فعلياً - نخفيه فقط عن قوائم الاختيار المستقبلية، بينما تبقى كل السجلات المالية السابقة (سحب/إيداع/مطابقة/مصاريف/سداد ديون) تعرض اسم البنك ورقم الحساب الصحيحين تاريخياً دون أي فقدان للبيانات
                    $stmtDel = $pdo->prepare("UPDATE branch_banks SET is_deleted = 1, is_default = 0 WHERE id = ?");
                    $stmtDel->execute([$del_id]);
                    $_SESSION['success_flash'] = "✅ تم إخفاء الحساب البنكي من قوائم الاختيار المستقبلية بنجاح، مع الحفاظ الكامل على كل سجلاته المالية السابقة.";
                } else {
                    $_SESSION['error_flash'] = "الحساب البنكي المحدد غير موجود أو تم حذفه مسبقاً.";
                }
            } catch (\Exception $e) {
                error_log("Delete Bank Error: " . $e->getMessage());
                $_SESSION['error_flash'] = "حدث خطأ في النظام أثناء محاولة حذف الحساب.";
            }
        }
        header("Location: company_settings.php?selected_branch_id=" . $del_branch_id_for_redirect);
        exit;
    }
}

// 📊 جلب كشف الفروع المسجلة حالياً
$branches_pool = [];

if (isset($pdo)) {
    try {
        $branches_pool = $pdo->query("SELECT * FROM branch_settings ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        error_log("Fetch Settings Error: " . $e->getMessage());
    }
}

// 🎯 [قائمة منسدلة لاختيار الفرع] عرض فرع واحد فقط بدل تكديس كل الفروع بصفحة طويلة
$selected_branch_id = intval($_GET['selected_branch_id'] ?? 0);
$selected_branch = null;
foreach ($branches_pool as $b) {
    if ($b['id'] == $selected_branch_id) { $selected_branch = $b; break; }
}
// احتياط: لو لم يُحدَّد فرع صالح، نعرض أول فرع بالقائمة تلقائياً
if (!$selected_branch && !empty($branches_pool)) {
    $selected_branch = $branches_pool[0];
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>الإدارة العامة لـ شاي سيّار - إعدادات الفروع</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --sys-outer: #0E121A; --sys-main: #EFEBE3; --sys-card: #FFFFFF;
            --sys-red: #B82929; --sys-green: #0F754C; --sys-text: #222222; --sys-border: #E2E8F0;
            --sys-orange: #D97706;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        
        html, body { background-color: var(--sys-outer); min-height: 100vh; width: 100%; overflow-x: hidden !important; position: relative; }
        
        .settings-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; overflow-x: hidden !important; }
        
        .sys-sidebar {
            position: fixed !important; top: 0; right: -240px !important; left: auto !important; bottom: 0; width: 240px; z-index: 99999 !important;
            transition: right 0.4s cubic-bezier(0.4, 0, 0.2, 1) !important; box-shadow: -5px 0 25px rgba(0,0,0,0.3);
        }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .settings-content-container { 
            background-color: var(--sys-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0;
        }
        @media (min-width: 992px) { 
            body.sidebar-show .settings-content-container { right: 240px; width: calc(100% - 240px); } 
        }

        .settings-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 12px; flex-direction: row-reverse; }
        .cup-toggle-btn { width: 44px !important; height: 44px !important; min-width: 44px !important; max-width: 44px !important; display: inline-flex !important; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); transition: all 0.3s; z-index: 100000; border: 1px solid rgba(184, 41, 41, 0.15); padding: 0; margin: 0; }
        .cup-toggle-btn:hover { background: rgba(184, 41, 41, 0.15); transform: scale(1.05); }
        .cup-toggle-btn img { width: 24px !important; height: 24px !important; object-fit: contain; }
        .cup-toggle-btn i { color: var(--sys-red); font-size: 20px; }

        .alert-box { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-weight: bold; font-size: 14px; display: flex; align-items: center; gap: 8px; }
        .alert-success { background: #D1FAE5; color: var(--sys-green); border: 1px solid #A7F3D0; }
        .alert-error { background: #FEE2E2; color: var(--sys-red); border: 1px solid #FCA5A5; }

        .branch-setting-master-card { background: var(--sys-card); border-radius: 16px; border: 1px solid var(--sys-border); padding: 25px; margin-bottom: 30px; box-shadow: 0 4px 20px rgba(0,0,0,0.02); }
        .card-block-title { font-size: 16px; font-weight: 700; color: var(--sys-red); margin-bottom: 20px; border-bottom: 2px solid #F1ECE4; padding-bottom: 8px; display: flex; align-items: center; gap: 8px; }
        
        .fields-grid-layout { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px; }
        
        .input-item-group { display: flex; flex-direction: column; gap: 6px; width: 100%; }
        .input-item-group label { font-size: 13px; font-weight: 700; color: #4A5568; }
        .input-item-group label span { font-size: 11px; color: #718096; font-weight: 500; }
        .input-item-group input, .input-item-group textarea, .input-item-group select { padding: 12px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; outline: none; background: #FFF; width: 100%; transition: border 0.2s; }
        .input-item-group input:focus { border-color: var(--sys-red); }

        .btn-submit-action { background-color: var(--sys-red); color: white; border: none; padding: 12px 25px; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; transition: background 0.2s; }
        .btn-submit-action:hover { background-color: #961F1F; }
        .btn-secondary-bank { background-color: var(--sys-text); color: white; }

        .modal-table-container { background: white; border-radius: 12px; border: 1px solid var(--sys-border); overflow: hidden; box-shadow: 0 4px 15px rgba(0,0,0,0.02); margin-top: 15px; }
        .bank-records-table { width: 100%; border-collapse: collapse; font-size: 13px; text-align: right; }
        .bank-records-table th { background: #FAF9F5; padding: 12px; font-weight: 700; border-bottom: 2px solid var(--sys-border); color: #4A5568; }
        .bank-records-table td { padding: 12px; border-bottom: 1px solid #EDF2F7; vertical-align: middle; }
    </style>
</head>
<body>

<div class="settings-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="settings-content-container">
        <div class="settings-header">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="settingsCupToggleBtn">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="شعار المقهى">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill"></i>
                    <?php endif; ?>
                </div>
                <h1 style="color:var(--sys-red); font-size:24px; font-weight:700;">الإدارة العامة - شاي سيّار</h1>
            </div>
            <span style="font-size:12px; background:#E5E1D8; padding:6px 12px; border-radius:20px; font-weight:bold; color:var(--sys-text);">الإعدادات والهوية المالية 👑</span>
        </div>

        <a href="brand_settings.php" style="display:flex;align-items:center;gap:10px;background:white;border-radius:14px;padding:14px 20px;margin-bottom:20px;border:1px solid var(--sys-border);text-decoration:none;color:var(--sys-text);font-weight:700;font-size:14px;"><i class="bi bi-palette" style="color:var(--sys-red);font-size:20px;"></i> هوية النظام: غيّر صورة القائمة الجانبية (الشعار) وفيديو شاشة التحميل <i class="bi bi-chevron-left" style="margin-inline-start:auto"></i></a>

        <?php if (!empty($branches_pool)): ?>
            <div style="background:white; border-radius:14px; padding:16px 20px; margin-bottom:20px; border:1px solid var(--sys-border); display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <label style="font-size:13px; font-weight:700; color:var(--sys-text); white-space:nowrap;"><i class="bi bi-geo-alt-fill" style="color:var(--sys-red);"></i> اختر الفرع لعرض/تعديل بياناته:</label>
                <select onchange="window.location.href='company_settings.php?selected_branch_id=' + this.value" style="padding:10px 14px; border-radius:8px; border:1px solid var(--sys-red); font-size:13px; font-weight:bold; color:var(--sys-red); background:#FFF; outline:none; cursor:pointer; flex:1; min-width:200px;">
                    <?php foreach ($branches_pool as $bOpt): ?>
                        <option value="<?php echo htmlspecialchars($bOpt['id']); ?>" <?php echo ($selected_branch && $selected_branch['id'] == $bOpt['id']) ? 'selected' : ''; ?>>
                            📍 <?php echo htmlspecialchars($bOpt['branch_name_ar']); ?> (معرّف #<?php echo htmlspecialchars($bOpt['id']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <?php if (!empty($success_message)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo $success_message; ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-triangle-fill"></i> <?php echo $error_message; ?></div>
        <?php endif; ?>

        <?php if (empty($branches_pool)): ?>
            <div style="text-align:center; padding:50px; color:#888; background:white; border-radius:12px; font-weight:bold;">لا توجد إعدادات فروع مسجلة. النظام بحاجة للتهيئة المبدئية.</div>
        <?php endif; ?>

        <?php if ($selected_branch): $branch = $selected_branch; ?>
            <?php if (empty($branch['cr_number']) && empty($branch['phone_number'])): ?>
                <div class="alert-box alert-error" style="background:#FFF7ED; color:var(--sys-orange); border-color:#FDBA74;">
                    <i class="bi bi-exclamation-triangle-fill"></i> هذا الفرع مُضاف حديثاً ولم تُستكمل بياناته المالية بعد (السجل التجاري، الرقم الضريبي، الهاتف). يرجى تعبئتها أدناه ليتم استخدامها بشكل صحيح في الفواتير والإيصالات.
                </div>
            <?php endif; ?>
            <div class="branch-setting-master-card">
                
                <form action="company_settings.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="branch_id" value="<?php echo htmlspecialchars($branch['id']); ?>">
                    
                    <div class="card-block-title">
                        <i class="bi bi-shop-window"></i> 
                        الملف الإداري والقانوني لـ: <?php echo htmlspecialchars($branch['branch_name_ar']); ?> (معرّف مالي: #<?php echo htmlspecialchars($branch['id']); ?>)
                    </div>

                    <div class="fields-grid-layout">
                        <div class="input-item-group">
                            <label>اسم الشركة <span>(باللغة العربية - للفواتير والمراسلات)</span></label>
                            <input type="text" name="company_name_ar" value="<?php echo htmlspecialchars($branch['company_name_ar']); ?>" required>
                        </div>
                        <div class="input-item-group">
                            <label>Company Name <span>(باللغة الإنجليزية - للترويسة والتقارير)</span></label>
                            <input type="text" name="company_name_en" value="<?php echo htmlspecialchars($branch['company_name_en']); ?>" dir="ltr" required>
                        </div>
                        <div class="input-item-group">
                            <label>اسم الفرع الحالي <span>(باللغة العربية)</span></label>
                            <input type="text" name="branch_name_ar" value="<?php echo htmlspecialchars($branch['branch_name_ar']); ?>" required>
                        </div>
                        <div class="input-item-group">
                            <label>Branch Name <span>(باللغة الإنجليزية)</span></label>
                            <input type="text" name="branch_name_en" value="<?php echo htmlspecialchars($branch['branch_name_en']); ?>" dir="ltr" required>
                        </div>
                    </div>

                    <div class="fields-grid-layout">
                        <div class="input-item-group">
                            <label><i class="bi bi-file-earmark-text"></i> رقم السجل التجاري (CR)</label>
                            <input type="text" name="cr_number" value="<?php echo htmlspecialchars($branch['cr_number']); ?>">
                        </div>
                        <div class="input-item-group">
                            <label><i class="bi bi-percent"></i> الرقم الضريبي المعتمد (VAT)</label>
                            <input type="text" name="tax_number" value="<?php echo htmlspecialchars($branch['tax_number']); ?>">
                        </div>
                        <div class="input-item-group">
                            <label><i class="bi bi-telephone"></i> رقم هاتف التواصل</label>
                            <input type="text" name="phone_number" value="<?php echo htmlspecialchars($branch['phone_number']); ?>">
                        </div>
                        <div class="input-item-group">
                            <label><i class="bi bi-envelope"></i> البريد الإلكتروني للفرع</label>
                            <input type="email" name="email_address" value="<?php echo htmlspecialchars($branch['email_address']); ?>" dir="ltr">
                        </div>
                    </div>

                    <div class="input-item-group" style="margin-bottom: 20px;">
                        <label><i class="bi bi-printer-fill"></i> نص ترويسة وملاحظات تذييل الفاتورة الحرارية للكاشير <span>(باللغة العربية فقط - تظهر بـ pos.php)</span></label>
                        <textarea name="invoice_header_ar" rows="2" placeholder="اكتب ترحيب أو شروط تظهر في الفاتورة الحركية..."><?php echo htmlspecialchars($branch['invoice_header_ar'] ?? ''); ?></textarea>
                    </div>

                    <button type="submit" name="action_save_branch_settings" class="btn-submit-action">
                        <i class="bi bi-cloud-arrow-up-fill"></i> حفظ وتثبيت بيانات وترويسة الفرع
                    </button>
                </form>

                <br><br>

                <div class="card-block-title" style="color:var(--sys-text); border-color:#CBD5E0;">
                    <i class="bi bi-bank" style="color:var(--sys-orange);"></i> 
                    الخزينة البنكية متعددة الحسابات المعتمدة لهيدر تقارير الفرع (باللغتين)
                </div>

                <form action="company_settings.php" method="POST" style="background:#FAF9F5; padding:15px; border-radius:10px; border:1px solid var(--sys-border); margin-bottom:15px;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="link_branch_id" value="<?php echo htmlspecialchars($branch['id']); ?>">
                    <div style="font-size:12px; font-weight:bold; margin-bottom:10px; color:var(--sys-red);">📥 ربط وحقن حساب بنكي جديد بملف الفرع:</div>
                    
                    <div class="fields-grid-layout" style="gap:10px; margin-bottom:10px;">
                        <div class="input-item-group">
                            <input type="text" name="bank_name_ar" placeholder="اسم البنك بالعربي (مثال: بنك مسقط)" required>
                        </div>
                        <div class="input-item-group">
                            <input type="text" name="bank_name_en" placeholder="Bank Name in English (e.g. Bank Muscat)" dir="ltr" required>
                        </div>
                        <div class="input-item-group">
                            <input type="text" name="account_title" placeholder="اسم صاحب الحساب الرسمي..." required>
                        </div>
                    </div>
                    <div class="fields-grid-layout" style="gap:10px; margin-bottom:12px;">
                        <div class="input-item-group">
                            <input type="text" name="account_number" placeholder="رقم الحساب الجاري (أرقام فقط)..." required>
                        </div>
                        <div class="input-item-group">
                            <input type="text" name="iban_number" placeholder="رقم الآيبان (IBAN) يبدأ بحرفين..." dir="ltr" required>
                        </div>
                        <div class="input-item-group">
                            <button type="submit" name="action_add_branch_bank" class="btn-submit-action btn-secondary-bank" style="padding:10px;">
                                <i class="bi bi-plus-circle-fill"></i> إلحاق الحساب البنكي للفرع
                            </button>
                        </div>
                    </div>
                </form>

                <div class="modal-table-container">
                    <table class="bank-records-table">
                        <thead>
                            <tr>
                                <th>اسم البنك (باللغتين)</th>
                                <th>اسم المستفيد الحالي</th>
                                <th>رقم الحساب الجاري للتحصيلات</th>
                                <th>رقم الآيبان (IBAN) الدولي</th>
                                <th style="text-align:center; width:70px;">الحساب الرئيسي</th>
                                <th style="text-align: center; width:80px;">إلغاء وحذف</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $branch_banks = [];
                            if (isset($pdo)) {
                                $stmtB = $pdo->prepare("SELECT * FROM branch_banks WHERE branch_id = ? AND is_deleted = 0 ORDER BY id ASC");
                                $stmtB->execute([$branch['id']]);
                                $branch_banks = $stmtB->fetchAll(PDO::FETCH_ASSOC);
                            }
                            if (empty($branch_banks)):
                            ?>
                                <tr><td colspan="6" style="text-align:center; color:#999; font-style:italic;">لا توجد حسابات بنكية مخصصة لهيدر تقارير هذا الفرع حالياً. يرجى التعبئة في الأعلى.</td></tr>
                            <?php else: ?>
                                <?php foreach ($branch_banks as $bank): ?>
                                    <tr>
                                        <td>
                                            <strong>AR:</strong> <?php echo htmlspecialchars($bank['bank_name_ar']); ?><br>
                                            <small style="color:#666;"><strong>EN:</strong> <?php echo htmlspecialchars($bank['bank_name_en']); ?></small>
                                        </td>
                                        <td><strong><?php echo htmlspecialchars($bank['account_title']); ?></strong></td>
                                        <td><code style="font-weight:bold; font-size:13px; color:var(--sys-red);"><?php echo htmlspecialchars($bank['account_number']); ?></code></td>
                                        <td><small dir="ltr" style="font-weight:bold; color:var(--sys-green);"><?php echo htmlspecialchars($bank['iban_number']); ?></small></td>
                                        <td style="text-align:center;">
                                            <?php if (intval($bank['is_default']) === 1): ?>
                                                <span style="color:var(--sys-green); font-weight:bold;">⭐ رئيسي</span>
                                            <?php else: ?>
                                                <span style="color:#999; font-size:11px;">—</span>
                                            <?php endif; ?>
                                            <div style="font-size:9px; color:#999; margin-top:2px;">(يُدار من شاشة المصاريف/الحسابات)</div>
                                        </td>
                                        <td style="text-align: center;">
                                            <!-- 🛡️ الحذف مؤمن عبر نموذج POST لحماية الـ CSRF -->
                                            <form action="company_settings.php" method="POST" style="display:inline;" onsubmit="return confirm('هل أنت متأكد تماماً من إقصاء وحذف هذا الحساب البنكي؟');">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                                <input type="hidden" name="action_delete_bank" value="1">
                                                <input type="hidden" name="delete_bank_id" value="<?php echo htmlspecialchars($bank['id']); ?>">
                                                <button type="submit" style="background:none; border:none; color:var(--sys-red); font-size:18px; cursor:pointer; transition: transform 0.2s;" title="حذف الحساب" onmouseover="this.style.transform='scale(1.1)';" onmouseout="this.style.transform='scale(1)';">
                                                    <i class="bi bi-trash3-fill"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

            </div>
        <?php endif; ?>

    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const settingsCupToggleBtn = document.getElementById("settingsCupToggleBtn");
    if (settingsCupToggleBtn) {
        settingsCupToggleBtn.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
});
</script>
</body>
</html>