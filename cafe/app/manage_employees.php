<?php
// manage_employees.php
// إدارة وتوثيق المصاريف التشغيلية وسندات الصرف والرواتب (الفروع والإدارة العامة) - محصن أمنياً - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 التحقق من صلاحيات الدخول (تنفيذي أو مدير فرع)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'])) {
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

// 📞 دالة تطبيع وتنظيف رقم الهاتف العُماني القياسي الشاملة
function normalize_omani_phone($rawPhone) {
    $clean = preg_replace('/[^0-9]/', '', (string)$rawPhone);
    if (str_starts_with($clean, '00968') && strlen($clean) === 13) {
        $clean = substr($clean, 5);
    } elseif (str_starts_with($clean, '968') && strlen($clean) === 11) {
        $clean = substr($clean, 3);
    }
    return $clean;
}

$user_role = $_SESSION['role'] ?? 'branch_manager';
$user_name = $_SESSION['user_name'] ?? 'مستخدم شاي سيّار'; 
$session_branch_id = $_SESSION['branch_id'] ?? 1;
$today_date = date('Y-m-d');

// 🏗️ تأسيس وتأمين جدول الموظفين الفخم الموحد لـ شاي سيار
if (isset($pdo)) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            phone VARCHAR(50) UNIQUE NOT NULL,
            national_id VARCHAR(50) NULL,
            role VARCHAR(50) NOT NULL DEFAULT 'cashier',
            basic_salary DECIMAL(10,3) NOT NULL DEFAULT 0.000,
            salary_type ENUM('monthly', 'daily') NOT NULL DEFAULT 'monthly',
            bank_name VARCHAR(100) NULL,
            bank_account VARCHAR(100) NULL,
            hire_date DATE NULL,
            branch_id INT NOT NULL DEFAULT 1,
            assigned_branch_id INT NOT NULL DEFAULT 1,
            status ENUM('active', 'resigned') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\PDOException $e) {
        error_log("Table Creation Error: " . $e->getMessage());
    }
    // 🏷️ أعمدة صلاحية خصم الموظف (النسبة/عدد الأشخاص/الفترة)
    if (is_file(__DIR__ . '/staff_discount_lib.php')) { require_once __DIR__ . '/staff_discount_lib.php'; sd_ensure($pdo); }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.']);
        exit;
    }

    // 🛠️ المحرك الأول: معالجة إضافة أو تعديل موظف عبر AJAX (حصرياً للمدير التنفيذي)
    if (isset($_POST['action_save_employee'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        if ($user_role !== 'executive') {
            echo json_encode(['status' => 'error', 'message' => 'عذراً، هذه الصلاحية صادرة حصرياً للمدير التنفيذي العام!']);
            exit;
        }

        // 🛡️ القوائم البيضاء والتحقق من صحة المدخلات
        $allowed_roles = ['executive', 'branch_manager', 'cashier', 'kitchen'];
        $emp_role = in_array($_POST['emp_role'] ?? '', $allowed_roles) ? $_POST['emp_role'] : 'cashier';
        
        $allowed_salary_types = ['monthly', 'daily'];
        $emp_salary_type = in_array($_POST['emp_salary_type'] ?? '', $allowed_salary_types) ? $_POST['emp_salary_type'] : 'monthly';
        
        $allowed_statuses = ['active', 'resigned'];
        $emp_status = in_array($_POST['emp_status'] ?? '', $allowed_statuses) ? $_POST['emp_status'] : 'active';

        $emp_id         = intval($_POST['emp_id'] ?? 0);
        $emp_name       = trim($_POST['emp_name'] ?? '');
        $emp_phone      = normalize_omani_phone($_POST['emp_phone'] ?? '');
        
        // إجبار الرقم المدني على الأرقام فقط
        $emp_nat_id     = preg_replace('/[^0-9]/', '', $_POST['emp_national_id'] ?? '');
        $emp_salary     = max(0, floatval($_POST['emp_basic_salary'] ?? 0)); // منع القيم السالبة
        $emp_bank_name  = trim($_POST['emp_bank_name'] ?? '');
        $emp_bank_acc   = trim($_POST['emp_bank_account'] ?? '');
        $emp_hire_date  = !empty($_POST['emp_hire_date']) ? $_POST['emp_hire_date'] : date('Y-m-d');
        $emp_branch     = intval($_POST['emp_branch_id'] ?? 1);
        $emp_assigned   = intval($_POST['emp_assigned_branch_id'] ?? $emp_branch);
        // 🏷️ صلاحية خصم الموظف: النسبة (0-100) وعدد الأشخاص لكل يوم/شهر (0 = لا يحق له الخصم)
        $emp_disc_pct    = round(max(0, min(100, floatval($_POST['emp_disc_pct'] ?? 0))), 2);
        $emp_disc_count  = max(0, min(10000, intval($_POST['emp_disc_count'] ?? 0)));
        $emp_disc_period = (($_POST['emp_disc_period'] ?? 'day') === 'month') ? 'month' : 'day';

        if (empty($emp_name)) {
            echo json_encode(['status' => 'error', 'message' => 'يرجى ملء الاسم الأساسي للموظف.']);
            exit;
        }

        // 🛡️ التحقق الصارم من طول رقم الهاتف العُماني
        if (strlen($emp_phone) !== 8) {
            echo json_encode(['status' => 'error', 'message' => 'يرجى التأكد من إدخال رقم هاتف عُماني صحيح مكون من 8 أرقام بعد المقدمة.']);
            exit;
        }

        try {
            if (isset($pdo)) {
                // 🛡️ التحقق من وجود الفروع المعطاة فعلياً في النظام
                $stmtCheckBr = $pdo->prepare("SELECT id FROM branches WHERE id IN (?, ?)");
                $stmtCheckBr->execute([$emp_branch, $emp_assigned]);
                $valid_branches = $stmtCheckBr->fetchAll(PDO::FETCH_COLUMN);
                
                // Fallback آمن ديناميكي يحمي تكامل البيانات
                if (!in_array($emp_branch, $valid_branches)) {
                    $emp_branch = !empty($valid_branches) ? $valid_branches[0] : 1; 
                }
                if (!in_array($emp_assigned, $valid_branches)) {
                    $emp_assigned = $emp_branch;
                }

                if ($emp_id > 0) {
                    $stmt = $pdo->prepare("UPDATE employees SET 
                        name = ?, phone = ?, national_id = ?, role = ?, basic_salary = ?, 
                        salary_type = ?, bank_name = ?, bank_account = ?, hire_date = ?, 
                        branch_id = ?, assigned_branch_id = ?, status = ? WHERE id = ?");
                    $stmt->execute([
                        $emp_name, $emp_phone, $emp_nat_id, $emp_role, $emp_salary,
                        $emp_salary_type, $emp_bank_name, $emp_bank_acc, $emp_hire_date,
                        $emp_branch, $emp_assigned, $emp_status, $emp_id
                    ]);
                    try { $pdo->prepare("UPDATE employees SET staff_disc_pct = ?, staff_disc_count = ?, staff_disc_period = ? WHERE id = ?")->execute([$emp_disc_pct, $emp_disc_count, $emp_disc_period, $emp_id]); } catch (\Throwable $e) { error_log('Employee disc save: ' . $e->getMessage()); }
                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تحديث بيانات الموظف بنجاح! يسري التحديث على السجلات المستقبلية.']);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO employees 
                        (name, phone, national_id, role, basic_salary, salary_type, bank_name, bank_account, hire_date, branch_id, assigned_branch_id, status) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $emp_name, $emp_phone, $emp_nat_id, $emp_role, $emp_salary,
                        $emp_salary_type, $emp_bank_name, $emp_bank_acc, $emp_hire_date,
                        $emp_branch, $emp_assigned, $emp_status
                    ]);
                    $new_emp_id = (int)$pdo->lastInsertId();
                    try { $pdo->prepare("UPDATE employees SET staff_disc_pct = ?, staff_disc_count = ?, staff_disc_period = ? WHERE id = ?")->execute([$emp_disc_pct, $emp_disc_count, $emp_disc_period, $new_emp_id]); } catch (\Throwable $e) { error_log('Employee disc save: ' . $e->getMessage()); }
                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تسجيل الموظف الجديد بنجاح! لإعطائه دخولاً للنظام: افتح «كلمة المرور» ← «إنشاء حساب دخول لموظف».']);
                }
                exit;
            }
        } catch (\Exception $e) {
            error_log("Employee Save Error: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'فشل حفظ البيانات. يرجى التأكد من عدم تكرار رقم الهاتف لموظف آخر.']);
            exit;
        }
    }

    // 🛠️ المحرك الثاني: شطب/تغيير حالة الموظف لـ مستقيل
    if (isset($_POST['action_toggle_employee_status'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        if ($user_role !== 'executive') {
            echo json_encode(['status' => 'error', 'message' => 'عذراً، الصلاحيات الإدارية المطلوبة غير متوفرة.']);
            exit;
        }

        $emp_id = intval($_POST['emp_id'] ?? 0);
        $allowed_statuses = ['active', 'resigned'];
        $new_status = in_array($_POST['target_status'] ?? '', $allowed_statuses) ? $_POST['target_status'] : 'resigned';

        if ($emp_id > 0 && isset($pdo)) {
            try {
                $stmt = $pdo->prepare("UPDATE employees SET status = ? WHERE id = ?");
                $stmt->execute([$new_status, $emp_id]);
                echo json_encode(['status' => 'success', 'message' => 'تم تحديث الحالة التشغيلية للموظف بنجاح!']);
            } catch (\Exception $e) {
                error_log("Toggle Employee Status Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ تقني أثناء تعديل حالة الموظف.']);
            }
        }
        exit;
    }
}

// 📊 جلب بيانات الموظفين والفروع المحدثة
$employees_list = [];
$branches_list = [];

if (isset($pdo)) {
    try {
        $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($branches_list)) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        // 🛡️ عزل البيانات الحساسة (Defense in Depth)
        if ($user_role === 'executive') {
            $stmt = $pdo->query("SELECT e.*, b1.branch_name AS original_branch_name, b2.branch_name AS assigned_branch_name 
                                 FROM employees e 
                                 LEFT JOIN branches b1 ON e.branch_id = b1.id 
                                 LEFT JOIN branches b2 ON e.assigned_branch_id = b2.id 
                                 ORDER BY e.status ASC, e.id DESC");
            $employees_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->prepare("SELECT e.id, e.name, e.phone, e.national_id, e.role, e.hire_date, e.branch_id, e.assigned_branch_id, e.status, 
                                   e.staff_disc_pct, e.staff_disc_count, e.staff_disc_period,
                                   b1.branch_name AS original_branch_name, b2.branch_name AS assigned_branch_name 
                                   FROM employees e 
                                   LEFT JOIN branches b1 ON e.branch_id = b1.id 
                                   LEFT JOIN branches b2 ON e.assigned_branch_id = b2.id 
                                   WHERE e.branch_id = ? OR e.assigned_branch_id = ? 
                                   ORDER BY e.status ASC, e.id DESC");
            $stmt->execute([$session_branch_id, $session_branch_id]);
            $employees_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (\Exception $e) {
        error_log("Fetch Employees Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>إدارة طاقم الموظفين - شاي سيّار</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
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
        
        .filter-grid-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .filter-grid-row input, .filter-grid-row select { width: 100%; padding: 10px 12px; border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; outline: none; background: #FFF; }
        .filter-grid-row input:focus, .filter-grid-row select:focus { border-color: var(--pos-red); }

        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        th { background-color: #f1ece4; color: var(--pos-text); font-weight: bold; border: 1px solid var(--pos-border); }
        th, td { padding: 12px; border: 1px solid var(--pos-border); text-align: right; }
        tr:hover { background-color: #fdfcf9; }
        
        .btn-action { padding: 6px 14px; border-radius: 6px; border: none; cursor: pointer; color: white; font-weight: bold; font-size: 12px; display: inline-flex; align-items: center; gap: 4px; margin-left: 3px; }
        .badge-role { padding: 4px 8px; border-radius: 6px; font-weight: bold; font-size: 11px; display: inline-block; }
        .role-executive { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }
        .role-branch_manager { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
        .role-cashier { background: #E0E7FF; color: #3730A3; border: 1px solid #A5B4FC; }
        .role-kitchen { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
        
        .badge-assigned { background: #EFF6FF; color: var(--pos-blue); padding: 3px 6px; border-radius: 4px; font-size: 10px; font-weight: bold; border: 1px dashed #93C5FD; margin-top: 2px; display: inline-block; }

        .modal-custom-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(14, 18, 26, 0.6); z-index: 1000000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .sayyar-modal-card { width: 95%; max-width: 680px; background: #FFFFFF; border-radius: 20px; padding: 25px; text-align: right; box-shadow: 0 15px 45px rgba(0,0,0,0.2); border-top: 6px solid var(--pos-red); max-height: 90vh; overflow-y: auto; }
        
        .form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        @media (max-width: 600px) { .form-grid-2 { grid-template-columns: 1fr; } }
        .sayyar-form-group { display: flex; flex-direction: column; gap: 4px; margin-bottom: 12px; }
        .sayyar-form-group label { font-size: 11px; font-weight: bold; color: #444; }
        .sayyar-form-group input, .sayyar-form-group select { width: 100%; padding: 10px; border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; outline: none; text-align: right; }
        .sayyar-form-group input:focus, .sayyar-form-group select:focus { border-color: var(--pos-green); }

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

<!-- 👑 نافذة التنبيهات المخصصة لشاي سيار -->
<div class="modal-custom-overlay" id="sayyarCustomAlertModal">
    <div class="sayyar-alert-card" id="sayyarAlertCardStructure">
        <div class="sayyar-alert-icon" id="sayyarAlertIconZone"><i class="bi bi-check-circle-fill" style="color:var(--pos-green);"></i></div>
        <div class="sayyar-alert-msg" id="sayyarAlertMessageTextZone">جاري معالجة العملية...</div>
        <button type="button" class="btn-action" id="sayyarAlertConfirmBtn" style="background:var(--pos-green); width:100%; justify-content:center; padding:10px;" onclick="closeSayyarAlertAndReloadIfTriggered()">حسناً</button>
    </div>
</div>

<!-- 👑 نافذة التأكيد الثنائية (استقالة / إرجاع) -->
<div class="modal-custom-overlay" id="sayyarConfirmModal">
    <div class="sayyar-alert-card" id="sayyarConfirmCardElement">
        <div class="sayyar-alert-icon"><i class="bi bi-exclamation-triangle-fill" style="color: var(--pos-orange);"></i></div>
        <div class="sayyar-alert-msg" id="confirmMessageText">هل أنت متأكد تماماً؟</div>
        <div class="modal-btn-group" id="modalBtnGroupZone">
            <button type="button" class="btn-modal-action btn-modal-confirm" id="modalConfirmBtn">نعم</button>
            <button type="button" class="btn-modal-action btn-modal-cancel" onclick="closeCustomModalView('sayyarConfirmModal')">إلغاء</button>
        </div>
    </div>
</div>

<!-- 👑 [نافذة منبثقة تفاعلية]: مودال إضافة / تعديل ملف الموظف بالكامل -->
<div class="modal-custom-overlay" id="sayyarEmployeeEditModal">
    <div class="sayyar-modal-card">
        <h3 style="font-size:17px; font-weight:700; color:var(--pos-red); margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;" id="lblModalEmployeeTitle"><i class="bi bi-person-plus-fill"></i> إضافة موظف جديد لـ شاي سيّار</h3>
        <input type="hidden" id="inpEmpId" value="0">
        
        <div class="form-grid-2">
            <div class="sayyar-form-group">
                <label>الاسم الكامل للموظف <span style="color:var(--pos-red);">*</span></label>
                <input type="text" id="inpEmpName" placeholder="أدخل اسم الموظف الثلاثي">
            </div>
            <div class="sayyar-form-group">
                <label>رقم الهاتف (اسم المستخدم لدخول النظام) <span style="color:var(--pos-red);">*</span></label>
                <input type="text" id="inpEmpPhone" placeholder="مثال: 96690333">
            </div>
        </div>

        <div class="form-grid-2">
            <div class="sayyar-form-group">
                <label>رقم الهوية / الإقامة</label>
                <input type="text" id="inpEmpNationalId" placeholder="أدخل الرقم المدني/الإقامة">
            </div>
            <div class="sayyar-form-group">
                <label>المسمى الوظيفي (الدور بالمنظومة)</label>
                <select id="inpEmpRole">
                    <option value="cashier">كاشير / نقاط البيع</option>
                    <option value="kitchen">مطبخ / تجهيز الطلبات</option>
                    <option value="branch_manager">مدير فرع</option>
                    <option value="executive">مدير تنفيذي عام</option>
                </select>
            </div>
        </div>

        <div style="background:#F8FAFC; padding:12px; border-radius:10px; margin:8px 0; border:1px solid var(--pos-border);">
            <div style="font-size:12px; font-weight:bold; color:var(--pos-green); margin-bottom:4px;"><i class="bi bi-cash-stack"></i> تفاصيل الراتب والحساب البنكي (محمية):</div>
            <p style="font-size:10px; color:#666; margin-bottom:8px;">* تنبيه محاسبي: تعديل بيانات الراتب ينطبق حصرياً على المسيرات المستقبليّة اللاحقة مع الحفاظ على القيد التاريخي السابق.</p>
            <div class="form-grid-2">
                <div class="sayyar-form-group">
                    <label>الراتب الأساسي (<?php echo omr_sym(); ?>)</label>
                    <input type="number" step="0.001" min="0" id="inpEmpBasicSalary" placeholder="0.000">
                </div>
                <div class="sayyar-form-group">
                    <label>نظام ونوع الراتب</label>
                    <select id="inpEmpSalaryType">
                        <option value="monthly">شهري ثابت</option>
                        <option value="daily">يومي (باليومية)</option>
                    </select>
                </div>
            </div>
            <div class="form-grid-2">
                <div class="sayyar-form-group">
                    <label>اسم البنك المحول إليه</label>
                    <input type="text" id="inpEmpBankName" placeholder="مثال: بنك مسقط / بنك ظفار">
                </div>
                <div class="sayyar-form-group">
                    <label>رقم الحساب البنكي / IBAN</label>
                    <input type="text" id="inpEmpBankAccount" placeholder="أدخل رقم الحساب">
                </div>
            </div>
        </div>

        <div class="form-grid-2">
            <div class="sayyar-form-group">
                <label>الفرع الأساسي (مكان التعيين)</label>
                <select id="inpEmpBranchId">
                    <?php foreach($branches_list as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['id']); ?>"><?php echo htmlspecialchars($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sayyar-form-group">
                <label>الفرع الملحق / المعار إليه حالياً</label>
                <select id="inpEmpAssignedBranchId">
                    <?php foreach($branches_list as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['id']); ?>"><?php echo htmlspecialchars($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-grid-2">
            <div class="sayyar-form-group">
                <label>تاريخ التعيين الرسمي</label>
                <input type="date" id="inpEmpHireDate" value="<?php echo date('Y-m-d'); ?>">
            </div>
            <div class="sayyar-form-group">
                <label>حالة الموظف التشغيلية</label>
                <select id="inpEmpStatus">
                    <option value="active">نشط بالخدمة</option>
                    <option value="resigned">مستقيل / مغادر</option>
                </select>
            </div>
        </div>

        <div style="background:#FFF7ED; border:1px solid #FDBA74; border-radius:10px; padding:10px 12px; margin-top:6px;">
            <div style="font-weight:bold; color:#9A3412; margin-bottom:8px;"><i class="bi bi-tag-fill"></i> صلاحية خصم الموظف للزبائن</div>
            <div class="form-grid-2">
                <div class="sayyar-form-group">
                    <label>نسبة الخصم المسموحة (%)</label>
                    <input type="number" id="inpEmpDiscPct" min="0" max="100" step="0.5" value="0" placeholder="مثال: 10">
                </div>
                <div class="sayyar-form-group">
                    <label>عدد الأشخاص (الفواتير)</label>
                    <div style="display:flex; gap:6px;">
                        <input type="number" id="inpEmpDiscCount" min="0" step="1" value="0" placeholder="مثال: 3" style="flex:1;">
                        <select id="inpEmpDiscPeriod" style="flex:1;">
                            <option value="day">في اليوم</option>
                            <option value="month">في الشهر</option>
                        </select>
                    </div>
                </div>
            </div>
            <div style="font-size:11px; color:#9A3412;">اتركها 0 إذا لا يحق للموظف الخصم. يظهر للموظف زر «خصم موظف» في شاشة الكاشير ويُوقف تلقائياً عند انتهاء العدد. (يجب أن يكون للموظف حساب دخول مرتبط به)</div>
        </div>

        <div style="display:flex; gap:8px; margin-top:15px;">
            <button type="button" class="btn-action" style="background:var(--pos-green); flex:1; justify-content:center; padding:11px;" onclick="submitEmployeeFormAjax()"><i class="bi bi-floppy-fill"></i> حفظ وتحديث الموظف</button>
            <button type="button" class="btn-action" style="background:#666; flex:1; justify-content:center; padding:11px;" onclick="closeCustomModalView('sayyarEmployeeEditModal')">إلغاء والتراجع</button>
        </div>
    </div>
</div>

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <div style="background:#1E293B; color:#FFF; padding:12px 20px; border-radius:10px; margin-bottom:20px; font-weight:bold; font-size:14px; display:flex; justify-content:space-between; align-items:center;">
            <div><i class="bi bi-people-fill" style="color:var(--pos-orange);"></i> لوحة الكادر العملي: <span style="color:var(--pos-green);"><?php echo htmlspecialchars($user_name); ?></span></div>
            <div style="font-size:11px; opacity:0.85;">صلاحيات إدارة طاقم فروع شاي سيار - فرع (#<?php echo htmlspecialchars($session_branch_id); ?>)</div>
        </div>

        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:15px;">
                <div>
                    <h2><i class="bi bi-person-vcard-fill"></i> سجل وسجلات طاقم العمل بـ شاي سيّار</h2>
                    <p style="margin:0;">متابعة تفاصيل الكادر، الإعارات بين الفروع، وسجلات الموظفين النشطة والسابقة</p>
                </div>
                <?php if ($user_role === 'executive'): ?>
                    <button type="button" class="btn-action" style="background:var(--pos-red); padding:10px 18px; font-size:13px;" onclick="openNewEmployeeModalInline()">
                        <i class="bi bi-person-plus-fill"></i> إضافة موظف جديد
                    </button>
                <?php endif; ?>
            </div>

            <!-- 🔍 الفلاتر السريعة والذكية لفرز الموظفين -->
            <div class="filter-grid-row">
                <input type="text" id="inpEmpSearchFilter" onkeyup="filterEmployeesLiveTable()" placeholder="ابحث بالاسم، رقم الهاتف، الهوية...">
                <select id="selFilterBranch" onchange="filterEmployeesLiveTable()">
                    <option value="all">⭐ كافة الفروع</option>
                    <?php foreach($branches_list as $b): ?>
                        <option value="<?php echo htmlspecialchars($b['branch_name']); ?>"><?php echo htmlspecialchars($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="selFilterRole" onchange="filterEmployeesLiveTable()">
                    <option value="all">⭐ كافة المسميات الوظيفية</option>
                    <option value="executive">المدير التنفيذي</option>
                    <option value="branch_manager">مدير فرع</option>
                    <option value="cashier">كاشير</option>
                    <option value="kitchen">طاقم المطبخ</option>
                </select>
                <select id="selFilterStatus" onchange="filterEmployeesLiveTable()">
                    <option value="all">⭐ جميع الحالات</option>
                    <option value="active" selected>نشط بالخدمة فقط</option>
                    <option value="resigned">مستقيل / مغادر</option>
                </select>
            </div>

            <div style="overflow-x: auto; width: 100%;">
                <table id="sayyarEmployeesMasterTable">
                    <thead>
                        <tr>
                            <th>المعرف</th>
                            <th>اسم الموظف</th>
                            <th>رقم الهاتف (اسم المستخدم)</th>
                            <th>الوظيفة / الدور</th>
                            <th>الفرع الأصلي / الحالي</th>
                            <?php if ($user_role === 'executive'): ?>
                                <th>الراتب والنظام</th>
                                <th>الحساب البنكي</th>
                            <?php endif; ?>
                            <th>تاريخ التعيين</th>
                            <th>الحالة</th>
                            <th style="text-align:center; min-width:130px;">الإجراء الإداري</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($employees_list)): ?>
                            <tr class="no-data-row"><td colspan="<?php echo ($user_role === 'executive') ? 10 : 8; ?>" style="text-align: center; color: var(--pos-text); padding: 30px 0; font-weight: bold;">لا يوجد موظفين مسجلين حالياً في هذا النطاق. ☕</td></tr>
                        <?php else: ?>
                            <?php foreach ($employees_list as $emp): 
                                $role_labels = [
                                    'executive' => 'مدير تنفيذي',
                                    'branch_manager' => 'مدير فرع',
                                    'cashier' => 'كاشير',
                                    'kitchen' => 'طاقم المطبخ'
                                ];
                                $role_str = $role_labels[$emp['role']] ?? $emp['role'];
                                $is_loaned = ($emp['branch_id'] != $emp['assigned_branch_id']);
                            ?>
                                <tr class="employee-data-row" data-role="<?php echo htmlspecialchars($emp['role']); ?>" data-status="<?php echo htmlspecialchars($emp['status']); ?>">
                                    <td>#<?php echo htmlspecialchars($emp['id']); ?></td>
                                    <td class="emp-name-td"><strong><?php echo htmlspecialchars($emp['name']); ?></strong></td>
                                    <td class="emp-phone-td"><span style="font-weight:bold; direction:ltr; display:inline-block;"><?php echo htmlspecialchars($emp['phone']); ?></span></td>
                                    <td class="emp-role-td"><span class="badge-role role-<?php echo htmlspecialchars($emp['role']); ?>"><?php echo htmlspecialchars($role_str); ?></span><?php if ((float)($emp['staff_disc_pct'] ?? 0) > 0 && (int)($emp['staff_disc_count'] ?? 0) > 0): ?><br><span class="badge-role" style="background:#FFF7ED; color:#9A3412; border:1px solid #FDBA74; margin-top:3px;">🏷️ خصم <?php echo rtrim(rtrim(number_format((float)$emp['staff_disc_pct'], 2, '.', ''), '0'), '.'); ?>% × <?php echo (int)$emp['staff_disc_count']; ?>/<?php echo (($emp['staff_disc_period'] ?? 'day') === 'month') ? 'شهر' : 'يوم'; ?></span><?php endif; ?></td>
                                    <td class="emp-branch-td">
                                        <strong><?php echo htmlspecialchars($emp['original_branch_name'] ?? 'الفرع الرئيسي'); ?></strong>
                                        <?php if ($is_loaned): ?>
                                            <br><span class="badge-assigned"><i class="bi bi-arrow-left-right"></i> مُعار لـ: <?php echo htmlspecialchars($emp['assigned_branch_name'] ?? 'فرع آخر'); ?></span>
                                        <?php endif; ?>
                                    </td>

                                    <?php if ($user_role === 'executive'): ?>
                                        <td>
                                            <strong style="color:var(--pos-green);"><?php echo number_format($emp['basic_salary'] ?? 0, 3); ?><?php echo omr_sym(); ?></strong>
                                            <br><small style="color:#666; font-size:10px;"><?php echo (($emp['salary_type'] ?? '') === 'daily') ? '🗓️ باليومية' : '📅 شهري ثابت'; ?></small>
                                        </td>
                                        <td style="font-size:11px;">
                                            <?php echo !empty($emp['bank_name']) ? htmlspecialchars($emp['bank_name']) . "<br><small dir='ltr' style='color:#555;'>" . htmlspecialchars($emp['bank_account']) . "</small>" : "<span style='color:#aaa;'>غير مدخل</span>"; ?>
                                        </td>
                                    <?php endif; ?>

                                    <td style="font-size:11px;"><?php echo htmlspecialchars($emp['hire_date'] ?? '---'); ?></td>
                                    <td class="emp-status-td">
                                        <?php if ($emp['status'] === 'active'): ?>
                                            <span style="color:var(--pos-green); font-weight:bold; font-size:11px;"><i class="bi bi-check-circle-fill"></i> نشط</span>
                                        <?php else: ?>
                                            <span style="color:var(--pos-red); font-weight:bold; font-size:11px;"><i class="bi bi-x-circle-fill"></i> مستقيل</span>
                                        <?php endif; ?>
                                    </td>

                                    <td style="text-align:center; white-space:nowrap;">
                                        <?php if ($user_role === 'executive'): ?>
                                            <!-- 🎯 تمرير كائن الموظف بأمان عبر data attribute لمنع XSS -->
                                            <button type="button" class="btn-action btn-edit-employee" style="background: var(--pos-green);" data-emp='<?php echo htmlspecialchars(json_encode($emp, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8'); ?>' onclick="openEditEmployeeModalFromDataAttr(this)">
                                                <i class="bi bi-pencil-square"></i> تعديل
                                            </button>

                                            <?php if ($emp['status'] === 'active'): ?>
                                                <button type="button" class="btn-action" style="background: var(--pos-red);" onclick="askSayyarEmployeeStatusConfirmation(<?php echo htmlspecialchars($emp['id']); ?>, 'resigned', '<?php echo htmlspecialchars(addslashes($emp['name'])); ?>')"><i class="bi bi-person-x-fill"></i> استقالة</button>
                                            <?php else: ?>
                                                <button type="button" class="btn-action" style="background: var(--pos-orange);" onclick="askSayyarEmployeeStatusConfirmation(<?php echo htmlspecialchars($emp['id']); ?>, 'active', '<?php echo htmlspecialchars(addslashes($emp['name'])); ?>')"><i class="bi bi-arrow-counterclockwise"></i> إرجاع</button>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="font-size:11px; color:#888; font-weight:bold;"><i class="bi bi-eye-fill"></i> عرض فقط</span>
                                        <?php endif; ?>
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

    function openCustomModalView(id) { document.getElementById(id).style.display = 'flex'; }
    function closeCustomModalView(id) { document.getElementById(id).style.display = 'none'; }

    function openNewEmployeeModalInline() {
        document.getElementById('inpEmpId').value = "0";
        document.getElementById('inpEmpName').value = "";
        document.getElementById('inpEmpPhone').value = "";
        document.getElementById('inpEmpNationalId').value = "";
        document.getElementById('inpEmpRole').value = "cashier";
        document.getElementById('inpEmpBasicSalary').value = "0.000";
        document.getElementById('inpEmpSalaryType').value = "monthly";
        document.getElementById('inpEmpBankName').value = "";
        document.getElementById('inpEmpBankAccount').value = "";
        document.getElementById('inpEmpHireDate').value = new Date().toISOString().split('T')[0];
        document.getElementById('inpEmpStatus').value = "active";
        document.getElementById('inpEmpDiscPct').value = "0";
        document.getElementById('inpEmpDiscCount').value = "0";
        document.getElementById('inpEmpDiscPeriod').value = "day";
        document.getElementById('lblModalEmployeeTitle').innerHTML = '<i class="bi bi-person-plus-fill"></i> إضافة موظف جديد لـ شاي سيّار';
        openCustomModalView('sayyarEmployeeEditModal');
    }

    // 🎯 فتح وتجهيز مودال التعديل بكافة القيم للموظف المختار (محمي من XSS)
    function openEditEmployeeModalFromDataAttr(btnEl) {
        try {
            const rawJson = btnEl.getAttribute('data-emp');
            const empObj = JSON.parse(rawJson);

            document.getElementById('inpEmpId').value = empObj.id;
            document.getElementById('inpEmpName').value = empObj.name;
            document.getElementById('inpEmpPhone').value = empObj.phone;
            document.getElementById('inpEmpNationalId').value = empObj.national_id || "";
            document.getElementById('inpEmpRole').value = empObj.role;
            document.getElementById('inpEmpBasicSalary').value = parseFloat(empObj.basic_salary || 0).toFixed(3);
            document.getElementById('inpEmpSalaryType').value = empObj.salary_type || "monthly";
            document.getElementById('inpEmpBankName').value = empObj.bank_name || "";
            document.getElementById('inpEmpBankAccount').value = empObj.bank_account || "";
            document.getElementById('inpEmpHireDate').value = empObj.hire_date || new Date().toISOString().split('T')[0];
            document.getElementById('inpEmpBranchId').value = empObj.branch_id;
            document.getElementById('inpEmpAssignedBranchId').value = empObj.assigned_branch_id;
            document.getElementById('inpEmpStatus').value = empObj.status;
            document.getElementById('inpEmpDiscPct').value = parseFloat(empObj.staff_disc_pct || 0);
            document.getElementById('inpEmpDiscCount').value = parseInt(empObj.staff_disc_count || 0, 10);
            document.getElementById('inpEmpDiscPeriod').value = (empObj.staff_disc_period === 'month') ? 'month' : 'day';

            // تعقيم الاسم للعنوان (XSS Prevention)
            const safeName = document.createElement('div');
            safeName.innerText = empObj.name;
            document.getElementById('lblModalEmployeeTitle').innerHTML = '<i class="bi bi-pencil-square"></i> تعديل ملف الموظف: ' + safeName.innerHTML;

            openCustomModalView('sayyarEmployeeEditModal');
        } catch(e) {
            console.error("Failed to parse employee data", e);
        }
    }

    function submitEmployeeFormAjax() {
        const id = document.getElementById('inpEmpId').value;
        const name = document.getElementById('inpEmpName').value.trim();
        const phone = document.getElementById('inpEmpPhone').value.trim();
        const role = document.getElementById('inpEmpRole').value;
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (name === "" || phone === "") {
            fireSayyarCustomAlert("⚠️ يرجى تعبئة الحقول الأساسية (الاسم ورقم الهاتف).", "error");
            return;
        }

        // 🛡️ التنبيه الأمني عند محاولة منح صلاحيات مدير تنفيذي
        if (role === 'executive') {
            if (!confirm('تنبيه أمني: أنت تقوم بمنح صلاحيات "مدير تنفيذي" كاملة لهذا الحساب، مما يتيح له التحكم في كامل النظام والفروع. هل أنت متأكد من هذا الإجراء؟')) {
                return;
            }
        }

        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_save_employee', '1');
        param.append('emp_id', id);
        param.append('emp_name', name);
        param.append('emp_phone', phone);
        param.append('emp_national_id', document.getElementById('inpEmpNationalId').value.trim());
        param.append('emp_role', role);
        param.append('emp_basic_salary', document.getElementById('inpEmpBasicSalary').value);
        param.append('emp_salary_type', document.getElementById('inpEmpSalaryType').value);
        param.append('emp_bank_name', document.getElementById('inpEmpBankName').value.trim());
        param.append('emp_bank_account', document.getElementById('inpEmpBankAccount').value.trim());
        param.append('emp_hire_date', document.getElementById('inpEmpHireDate').value);
        param.append('emp_branch_id', document.getElementById('inpEmpBranchId').value);
        param.append('emp_assigned_branch_id', document.getElementById('inpEmpAssignedBranchId').value);
        param.append('emp_status', document.getElementById('inpEmpStatus').value);
        param.append('emp_disc_pct', document.getElementById('inpEmpDiscPct').value || '0');
        param.append('emp_disc_count', document.getElementById('inpEmpDiscCount').value || '0');
        param.append('emp_disc_period', document.getElementById('inpEmpDiscPeriod').value);

        fetch('manage_employees.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => {
            closeCustomModalView('sayyarEmployeeEditModal');
            isActionSuccessReloadTrigger = (data.status === 'success');
            fireSayyarCustomAlert(data.message, data.status);
        }).catch(err => { window.location.reload(); });
    }

    // نظام التنبيهات الموحد لشطب/إرجاع الموظف
    function askSayyarEmployeeStatusConfirmation(empId, targetStatus, empName) {
        const modal = document.getElementById('sayyarConfirmModal');
        const msgZone = document.getElementById('confirmMessageText');
        const card = document.getElementById('sayyarConfirmCardElement');
        const csrfToken = document.getElementById('globalCsrfToken').value;

        let msgAction = (targetStatus === 'resigned') ? 'تأكيد تسجيل استقالة الموظف' : 'تأكيد إرجاع الموظف للخدمة النشطة';

        // تعقيم الاسم لحقنه بأمان
        const safeName = document.createElement('div');
        safeName.innerText = empName;
        msgZone.innerHTML = `هل أنت متأكد من <strong>${msgAction}</strong>: <br><span style='color:var(--pos-red);'>(${safeName.innerHTML})</span>؟`;

        if (targetStatus === 'resigned') {
            card.style.borderTopColor = "var(--pos-red)";
            document.getElementById('modalConfirmBtn').style.background = "var(--pos-red)";
            document.getElementById('modalConfirmBtn').innerText = "نعم، استقالة";
        } else {
            card.style.borderTopColor = "var(--pos-green)";
            document.getElementById('modalConfirmBtn').style.background = "var(--pos-green)";
            document.getElementById('modalConfirmBtn').innerText = "نعم، إرجاع للعمل";
        }

        modal.style.display = 'flex';

        document.getElementById('modalConfirmBtn').onclick = function() {
            const param = new FormData();
            param.append('csrf_token', csrfToken);
            param.append('action_toggle_employee_status', '1');
            param.append('emp_id', empId);
            param.append('target_status', targetStatus);

            fetch('manage_employees.php', { method: 'POST', body: param })
            .then(res => res.json())
            .then(data => {
                closeCustomModalView('sayyarConfirmModal');
                isActionSuccessReloadTrigger = (data.status === 'success');
                fireSayyarCustomAlert(data.message, data.status);
            }).catch(err => { window.location.reload(); });
        };
    }

    function filterEmployeesLiveTable() {
        const query = document.getElementById('inpEmpSearchFilter').value.toLowerCase().trim();
        const branchVal = document.getElementById('selFilterBranch').value;
        const roleVal = document.getElementById('selFilterRole').value;
        const statusVal = document.getElementById('selFilterStatus').value;

        const table = document.getElementById('sayyarEmployeesMasterTable');
        const rows = table.getElementsByClassName('employee-data-row');

        for (let i = 0; i < rows.length; i++) {
            const row = rows[i];
            const nameText = row.getElementsByClassName('emp-name-td')[0]?.innerText.toLowerCase() || '';
            const phoneText = row.getElementsByClassName('emp-phone-td')[0]?.innerText.toLowerCase() || '';
            const branchText = row.getElementsByClassName('emp-branch-td')[0]?.innerText || '';
            const rowRole = row.getAttribute('data-role');
            const rowStatus = row.getAttribute('data-status');

            const matchesSearch = (nameText.includes(query) || phoneText.includes(query));
            const matchesBranch = (branchVal === 'all' || branchText.includes(branchVal));
            const matchesRole = (roleVal === 'all' || rowRole === roleVal);
            const matchesStatus = (statusVal === 'all' || rowStatus === statusVal);

            if (matchesSearch && matchesBranch && matchesRole && matchesStatus) {
                row.style.display = "";
            } else {
                row.style.display = "none";
            }
        }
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

    document.addEventListener("DOMContentLoaded", function() {
        document.body.classList.remove("sidebar-show");
        const cupBtn = document.getElementById("posCupBtn");
        if (cupBtn) { cupBtn.addEventListener("click", function(e) { e.stopPropagation(); document.body.classList.toggle("sidebar-show"); }); }
        filterEmployeesLiveTable();
    });
</script>
</body>
</html>