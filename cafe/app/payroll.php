<?php
// payroll.php
// نظام إدارة الرواتب والسلفيات ومسيرات الصرف - محصن أمنياً ومحاسبياً - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حظر الوصول وتأمين الصفحة حصرياً للمدير التنفيذي (executive) لحفظ سرية الرواتب
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (($_SESSION['role'] ?? '') !== 'executive' && !cafe_page_allowed('payroll'))) {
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

$user_role = $_SESSION['role'] ?? 'executive';
$user_name = $_SESSION['user_name'] ?? 'مستخدم شاي سيّار';
$today_date = date('Y-m-d');
$current_month = date('Y-m');

// 🏗️ تأسيس وتأمين جدول السلفيات وكشوف الرواتب المستقلة بـ شاي سيار
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_loans (
            id INT AUTO_INCREMENT PRIMARY KEY,
            employee_id INT NOT NULL,
            loan_amount DECIMAL(10,3) NOT NULL,
            monthly_installment DECIMAL(10,3) NOT NULL,
            total_deducted DECIMAL(10,3) DEFAULT 0.000,
            remaining_amount DECIMAL(10,3) NOT NULL,
            reason TEXT NULL,
            status ENUM('pending', 'approved', 'rejected', 'paid_off') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS payroll_records (
            id INT AUTO_INCREMENT PRIMARY KEY,
            employee_id INT NOT NULL,
            payroll_month VARCHAR(7) NOT NULL,
            basic_salary DECIMAL(10,3) NOT NULL,
            absence_deduction DECIMAL(10,3) DEFAULT 0.000,
            loan_deduction DECIMAL(10,3) DEFAULT 0.000,
            net_paid DECIMAL(10,3) NOT NULL,
            status ENUM('pending', 'paid', 'hold') NOT NULL DEFAULT 'pending',
            payment_date DATE NULL,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        
        // 🛡️ [إغلاق ثغرة التزامن - Race Condition]: إضافة قيد فريد يمنع تكرار مسير نفس الموظف لنفس الشهر نهائياً
        try { 
            $pdo->exec("ALTER TABLE payroll_records ADD UNIQUE INDEX uniq_emp_month (employee_id, payroll_month);"); 
        } catch(\PDOException $e) {
            // يتم تجاهل الخطأ بصمت إذا كان القيد (Index) موجوداً مسبقاً
        }

    } catch (\PDOException $e) {
        error_log("Payroll DB Init Error: " . $e->getMessage());
    }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.']);
        exit;
    }

    // 🛠️ المحرك الأول: إدراج طلب سلفة جديدة
    if (isset($_POST['action_create_loan'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        $emp_id       = intval($_POST['employee_id'] ?? 0);
        $loan_amt     = floatval($_POST['loan_amount'] ?? 0);
        $installment  = floatval($_POST['monthly_installment'] ?? 0);
        $reason       = trim($_POST['reason'] ?? '');
        $auto_approve = isset($_POST['auto_approve']) ? true : false;

        // 🛡️ التحقق المحاسبي من منطقية السلفة
        if ($emp_id <= 0 || $loan_amt <= 0 || $installment <= 0) {
            echo json_encode(['status' => 'error', 'message' => '⚠️ يرجى إدخال مبلغ السلفة والقسط الشهري المعتمد بدقة.']);
            exit;
        }
        if ($installment > $loan_amt) {
            echo json_encode(['status' => 'error', 'message' => '⚠️ لا يمكن أن يكون القسط الشهري أكبر من إجمالي مبلغ السلفة.']);
            exit;
        }

        try {
            if (isset($pdo)) {
                // التأكد من وجود الموظف وحالته
                $stmtEmp = $pdo->prepare("SELECT basic_salary, status FROM employees WHERE id = ? LIMIT 1");
                $stmtEmp->execute([$emp_id]);
                $empData = $stmtEmp->fetch(PDO::FETCH_ASSOC);

                if (!$empData) {
                    echo json_encode(['status' => 'error', 'message' => 'الموظف المحدد غير موجود في سجلات النظام.']);
                    exit;
                }
                if ($empData['status'] !== 'active') {
                    echo json_encode(['status' => 'error', 'message' => 'لا يمكن إدراج سلفة لموظف غير نشط أو مستقيل.']);
                    exit;
                }
                if ($installment > floatval($empData['basic_salary'])) {
                    echo json_encode(['status' => 'error', 'message' => '⚠️ القسط الشهري يتجاوز الراتب الأساسي للموظف.']);
                    exit;
                }

                $status = $auto_approve ? 'approved' : 'pending';
                $stmt = $pdo->prepare("INSERT INTO employee_loans (employee_id, loan_amount, monthly_installment, total_deducted, remaining_amount, reason, status) VALUES (?, ?, ?, 0.000, ?, ?, ?)");
                $stmt->execute([$emp_id, $loan_amt, $installment, $loan_amt, $reason, $status]);
                
                $msg = $auto_approve ? '🎉 تم إدراج واعتماد السلفة بنجاح وتفعيل القسط الشهري!' : '📥 تم رفع طلب السلفة بنجاح وهو بانتظار الاعتماد النهائي.';
                echo json_encode(['status' => 'success', 'message' => $msg]);
                exit;
            }
        } catch (\Exception $e) {
            error_log("Create Loan Error: " . $e->getMessage());
            echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء معالجة السلفة.']);
            exit;
        }
    }

    // 🛠️ المحرك الثاني: معالجة حالات واعتمادات السلفيات
    if (isset($_POST['action_update_loan_status'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        
        $loan_id       = intval($_POST['loan_id'] ?? 0);
        $allowed_stat  = ['approved', 'rejected'];
        $target_status = in_array($_POST['target_status'] ?? '', $allowed_stat) ? $_POST['target_status'] : '';

        if ($loan_id > 0 && !empty($target_status)) {
            try {
                if (isset($pdo)) {
                    // التحقق من صلاحية الموظف (لا تقبل سلفة لمستقيل)
                    $stmtLoan = $pdo->prepare("SELECT l.employee_id, e.status as emp_status FROM employee_loans l JOIN employees e ON l.employee_id = e.id WHERE l.id = ? LIMIT 1");
                    $stmtLoan->execute([$loan_id]);
                    $loanData = $stmtLoan->fetch(PDO::FETCH_ASSOC);

                    if (!$loanData) {
                        echo json_encode(['status' => 'error', 'message' => 'السلفة غير موجودة.']);
                        exit;
                    }
                    if ($target_status === 'approved' && $loanData['emp_status'] !== 'active') {
                        echo json_encode(['status' => 'error', 'message' => 'لا يمكن اعتماد سلفة لموظف مستقيل. يمكنك رفضها فقط.']);
                        exit;
                    }

                    $stmt = $pdo->prepare("UPDATE employee_loans SET status = ? WHERE id = ?");
                    $stmt->execute([$target_status, $loan_id]);
                    echo json_encode(['status' => 'success', 'message' => '🎉 تم تغيير حالة طلب السلفة بنجاح!']);
                    exit;
                }
            } catch (\Exception $e) {
                error_log("Update Loan Error: " . $e->getMessage());
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء اعتماد السلفة.']);
                exit;
            }
        }
        exit;
    }

    // 🛠️ المحرك الثالث والأخطر: اعتماد وصرف راتب شهر محدد للموظف (محصن بالكامل)
    if (isset($_POST['action_process_salary'])) {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json; charset=utf-8');

        $emp_id        = intval($_POST['employee_id'] ?? 0);
        $pay_month     = trim($_POST['payroll_month'] ?? $current_month);
        $basic_sal     = max(0, floatval($_POST['basic_salary'] ?? 0));
        $absence_ded   = max(0, floatval($_POST['absence_deduction'] ?? 0));
        $loan_ded      = max(0, floatval($_POST['loan_deduction'] ?? 0));
        $status_target = 'paid'; // إجبار الحالة أمنياً

        $net_paid = $basic_sal - $absence_ded - $loan_ded;
        
        // 🛡️ فحص منطقية الاستقطاعات
        if ($net_paid < 0) {
            echo json_encode(['status' => 'error', 'message' => '⚠️ الاستقطاعات (الغياب + السلفيات) تتجاوز إجمالي الراتب الأساسي.']);
            exit;
        }

        try {
            if (isset($pdo)) {
                // التحقق من وجود الموظف
                $stmtEmp = $pdo->prepare("SELECT id FROM employees WHERE id = ? LIMIT 1");
                $stmtEmp->execute([$emp_id]);
                if (!$stmtEmp->fetchColumn()) {
                    echo json_encode(['status' => 'error', 'message' => 'الموظف غير موجود.']);
                    exit;
                }

                $pdo->beginTransaction();

                // 🛡️ فحص حصري للراتب بقفل (FOR UPDATE) لمنع التضارب في التحديث
                $stmtChk = $pdo->prepare("SELECT id, status FROM payroll_records WHERE employee_id = ? AND payroll_month = ? LIMIT 1 FOR UPDATE");
                $stmtChk->execute([$emp_id, $pay_month]);
                $existing_pay = $stmtChk->fetch(PDO::FETCH_ASSOC);

                // 🔴 الحماية من الاستقطاع المزدوج للسلفة
                if ($existing_pay && $existing_pay['status'] === 'paid') {
                    $pdo->rollBack();
                    echo json_encode(['status' => 'error', 'message' => '⚠️ تم صرف واعتماد مسير هذا الراتب مسبقاً! لا يمكن صرفه أو استقطاع سلفته مرة أخرى.']);
                    exit;
                }

                if ($existing_pay) {
                    $stmtUpd = $pdo->prepare("UPDATE payroll_records SET basic_salary = ?, absence_deduction = ?, loan_deduction = ?, net_paid = ?, status = ?, payment_date = ? WHERE id = ?");
                    $stmtUpd->execute([$basic_sal, $absence_ded, $loan_ded, $net_paid, $status_target, $today_date, $existing_pay['id']]);
                } else {
                    $stmtIns = $pdo->prepare("INSERT INTO payroll_records (employee_id, payroll_month, basic_salary, absence_deduction, loan_deduction, net_paid, status, payment_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$emp_id, $pay_month, $basic_sal, $absence_ded, $loan_ded, $net_paid, $status_target, $today_date]);
                }

                // خصم السلفيات النشطة (لأننا تأكدنا أنه لم يُدفع من قبل)
                if ($loan_ded > 0) {
                    // قفل السلفيات لتحديثها (FOR UPDATE)
                    $stmtActiveLoans = $pdo->prepare("SELECT id, remaining_amount, total_deducted FROM employee_loans WHERE employee_id = ? AND status = 'approved' AND remaining_amount > 0 ORDER BY id ASC FOR UPDATE");
                    $stmtActiveLoans->execute([$emp_id]);
                    $active_loans = $stmtActiveLoans->fetchAll(PDO::FETCH_ASSOC);

                    $remaining_deduction_pool = $loan_ded;
                    foreach ($active_loans as $loan) {
                        if ($remaining_deduction_pool <= 0) break;

                        $deduct_amount = min($remaining_deduction_pool, floatval($loan['remaining_amount']));
                        $new_total_ded = floatval($loan['total_deducted']) + $deduct_amount;
                        $new_remaining = floatval($loan['remaining_amount']) - $deduct_amount;
                        $new_loan_status = ($new_remaining <= 0) ? 'paid_off' : 'approved';

                        $stmtUpdLoan = $pdo->prepare("UPDATE employee_loans SET total_deducted = ?, remaining_amount = ?, status = ? WHERE id = ?");
                        $stmtUpdLoan->execute([$new_total_ded, $new_remaining, $new_loan_status, $loan['id']]);

                        $remaining_deduction_pool -= $deduct_amount;
                    }
                }

                $pdo->commit();
                echo json_encode(['status' => 'success', 'message' => '🎉 تم اعتماد وصرف مسير الراتب وتحديث سجلات السلفيات تلقائياً!']);
                exit;
            }
        } catch (\Exception $e) {
            if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
            error_log("Process Salary Error: " . $e->getMessage());
            
            // 🛡️ معالجة التزامن في الإدراج الأولي (Duplicate Entry Exception 23000)
            if ($e->getCode() == 23000 || $e->getCode() == 1062) {
                echo json_encode(['status' => 'error', 'message' => '⚠️ تم إنشاء مسير هذا الراتب مسبقاً (تضارب تزامن)! يرجى تحديث الصفحة.']);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'حدث خطأ في النظام أثناء معالجة وصرف الراتب.']);
            }
            exit;
        }
    }
}

// 📊 جلب البيانات والعملاء والسلفيات
$employees_list = [];
$loans_list = [];
$payroll_history = [];

if (isset($pdo)) {
    try {
        $employees_list = $pdo->query("SELECT id, name, phone, basic_salary, salary_type, bank_name, bank_account FROM employees WHERE status = 'active' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

        $loans_list = $pdo->query("SELECT l.*, e.name AS employee_name, e.phone AS employee_phone 
                                   FROM employee_loans l 
                                   LEFT JOIN employees e ON l.employee_id = e.id 
                                   ORDER BY l.id DESC")->fetchAll(PDO::FETCH_ASSOC);

        $stmtPay = $pdo->prepare("SELECT p.*, e.name AS employee_name, e.phone AS employee_phone, e.bank_name, e.bank_account 
                                  FROM payroll_records p 
                                  LEFT JOIN employees e ON p.employee_id = e.id 
                                  WHERE p.payroll_month = ? 
                                  ORDER BY p.id DESC");
        $stmtPay->execute([$current_month]);
        $payroll_history = $stmtPay->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        error_log("Payroll Dashboard Fetch Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>إدارة الرواتب والسلفيات - شاي سيّار</title>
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

        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        th { background-color: #f1ece4; color: var(--pos-text); font-weight: bold; border: 1px solid var(--pos-border); }
        th, td { padding: 12px; border: 1px solid var(--pos-border); text-align: right; }
        tr:hover { background-color: #fdfcf9; }
        
        .btn-action { padding: 6px 14px; border-radius: 6px; border: none; cursor: pointer; color: white; font-weight: bold; font-size: 12px; display: inline-flex; align-items: center; gap: 4px; margin-left: 3px; }
        
        .badge-status { padding: 4px 8px; border-radius: 6px; font-weight: bold; font-size: 11px; display: inline-block; }
        .status-pending { background: #FEF3C7; color: #92400E; border: 1px solid #FCD34D; }
        .status-approved { background: #DCFCE7; color: #166534; border: 1px solid #86EFAC; }
        .status-rejected { background: #FEE2E2; color: #991B1B; border: 1px solid #FCA5A5; }
        .status-paid_off { background: #E0E7FF; color: #3730A3; border: 1px solid #A5B4FC; }

        .modal-custom-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(14, 18, 26, 0.6); z-index: 1000000; display: none; justify-content: center; align-items: center; padding: 15px; backdrop-filter: blur(4px); }
        .sayyar-modal-card { width: 95%; max-width: 600px; background: #FFFFFF; border-radius: 20px; padding: 25px; text-align: right; box-shadow: 0 15px 45px rgba(0,0,0,0.2); border-top: 6px solid var(--pos-red); max-height: 90vh; overflow-y: auto; }
        
        .form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        @media (max-width: 600px) { .form-grid-2 { grid-template-columns: 1fr; } }
        .sayyar-form-group { display: flex; flex-direction: column; gap: 4px; margin-bottom: 12px; }
        .sayyar-form-group label { font-size: 11px; font-weight: bold; color: #444; }
        .sayyar-form-group input, .sayyar-form-group select, .sayyar-form-group textarea { width: 100%; padding: 10px; border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; outline: none; text-align: right; }
        
        .table-input-edit { padding: 6px; border: 1px solid #CBD5E0; border-radius: 6px; outline: none; text-align: center; }

        .omr-official-svg-icon {
            height: 1.25em !important; width: auto !important; vertical-align: middle !important; margin-left: 3px !important; display: inline-block !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }

        .sayyar-alert-card { width: 90%; max-width: 380px; background: #FFFFFF; border-radius: 20px; padding: 25px 20px; text-align: center; box-shadow: 0 15px 45px rgba(0,0,0,0.15); border-top: 5px solid var(--pos-red); }
        .sayyar-alert-icon { font-size: 48px; margin-bottom: 12px; }
        .sayyar-alert-msg { font-size: 14px; font-weight: 700; color: var(--pos-text); line-height: 1.6; margin-bottom: 20px; }
        .modal-btn-group { display: flex; gap: 10px; width: 100%; justify-content: center; }
        .btn-modal-action { flex: 1; padding: 10px; border-radius: 10px; font-size: 13px; font-weight: bold; cursor: pointer; border: none; }
        .btn-modal-confirm { background: var(--pos-green); color: white; }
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

<!-- 👑 نافذة التأكيد (Confirmation Modal) -->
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

<!-- 👑 [مودال طلب سلفة جديدة]: إنشاء وتوثيق قيد سلفة لموظف -->
<div class="modal-custom-overlay" id="sayyarNewLoanModal">
    <div class="sayyar-modal-card">
        <h3 style="font-size:16px; font-weight:700; color:var(--pos-red); margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;"><i class="bi bi-cash-coin"></i> إدراج طلب سلفة مالية جديدة</h3>
        
        <div class="sayyar-form-group">
            <label>الموظف المستفيد <span style="color:var(--pos-red);">*</span></label>
            <select id="inpLoanEmployeeId">
                <option value="0">-- اختر الموظف --</option>
                <?php foreach ($employees_list as $emp): ?>
                    <option value="<?php echo htmlspecialchars($emp['id']); ?>"><?php echo htmlspecialchars($emp['name']); ?> (<?php echo htmlspecialchars($emp['phone']); ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-grid-2">
            <div class="sayyar-form-group">
                <label>إجمالي مبلغ السلفة (<?php echo get_omr_symbol(); ?>) <span style="color:var(--pos-red);">*</span></label>
                <input type="number" step="0.001" min="0" id="inpLoanAmount" placeholder="0.000">
            </div>
            <div class="sayyar-form-group">
                <label>قيمة القسط الشهري (<?php echo get_omr_symbol(); ?>) <span style="color:var(--pos-red);">*</span></label>
                <input type="number" step="0.001" min="0" id="inpLoanInstallment" placeholder="0.000">
            </div>
        </div>

        <div class="sayyar-form-group">
            <label>سبب / ملاحظات السلفة</label>
            <textarea id="inpLoanReason" rows="2" placeholder="اكتب سبب طلب السلفة إن وجد..."></textarea>
        </div>

        <div class="sayyar-form-group" style="flex-direction:row; align-items:center; gap:8px;">
            <input type="checkbox" id="chkLoanAutoApprove" checked style="width:auto;">
            <label for="chkLoanAutoApprove" style="margin:0; cursor:pointer;">اعتماد السلفة فورياً وقابليتها للصرف الآن 👑</label>
        </div>

        <div style="display:flex; gap:8px; margin-top:15px;">
            <button type="button" class="btn-action" style="background:var(--pos-green); flex:1; justify-content:center; padding:11px;" onclick="submitLoanFormAjax()"><i class="bi bi-floppy-fill"></i> حفظ وتوثيق السلفة</button>
            <button type="button" class="btn-action" style="background:#666; flex:1; justify-content:center; padding:11px;" onclick="closeCustomModalView('sayyarNewLoanModal')">إلغاء</button>
        </div>
    </div>
</div>

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <div style="background:#1E293B; color:#FFF; padding:12px 20px; border-radius:10px; margin-bottom:20px; font-weight:bold; font-size:14px; display:flex; justify-content:space-between; align-items:center;">
            <div><i class="bi bi-calculator-fill" style="color:var(--pos-orange);"></i> الإدارة المالية المغلقة (الرواتب والسلفيات): <span style="color:var(--pos-green);"><?php echo htmlspecialchars($user_name); ?></span></div>
            <div style="font-size:11px; opacity:0.85;">خاص بالمدير التنفيذي العام - شهر (<?php echo htmlspecialchars($current_month); ?>)</div>
        </div>

        <!-- 👑 القسم الأول: لوحة إدارة واستعلام سلفيات طاقم العمل -->
        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:15px;">
                <div>
                    <h2><i class="bi bi-bank"></i> جدول استعلام واعتمادات السلفيات</h2>
                    <p style="margin:0;">عرض ومتابعة مديونيات العمال، الأقساط، والمبالغ المستقطعة والمتبقية حياً</p>
                </div>
                <button type="button" class="btn-action" style="background:var(--pos-red); padding:10px 18px; font-size:13px;" onclick="openCustomModalView('sayyarNewLoanModal')">
                    <i class="bi bi-plus-circle-fill"></i> إدراج طلب سلفة جديدة
                </button>
            </div>

            <div style="overflow-x: auto; width: 100%;">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>اسم الموظف</th>
                            <th>مبلغ السلفة الأصلي</th>
                            <th>القسط الشهري</th>
                            <th>المستقطع فعلياً</th>
                            <th>المبلغ المتبقي</th>
                            <th>حالة السلفة</th>
                            <th>تاريخ الطلب</th>
                            <th style="text-align:center;">الإجراء الإداري</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($loans_list)): ?>
                            <tr><td colspan="9" style="text-align:center; padding:25px; color:#888; font-weight:bold;">لا توجد سلفيات أو قروض مسجلة حالياً. ☕</td></tr>
                        <?php else: ?>
                            <?php foreach ($loans_list as $loan): 
                                $status_labels = [
                                    'pending' => 'قيد الانتظار',
                                    'approved' => 'معتمدة ونشطة',
                                    'rejected' => 'مرفوضة',
                                    'paid_off' => 'مكتملة السداد'
                                ];
                                $st_str = $status_labels[$loan['status']] ?? $loan['status'];
                            ?>
                                <tr>
                                    <td><strong>#<?php echo htmlspecialchars($loan['id']); ?></strong></td>
                                    <td><strong><?php echo htmlspecialchars($loan['employee_name'] ?? 'موظف محذوف'); ?></strong><br><small style="color:#666;"><?php echo htmlspecialchars($loan['employee_phone'] ?? ''); ?></small></td>
                                    <td><strong style="color:var(--pos-blue);"><?php echo get_omr_symbol(); ?><?php echo number_format($loan['loan_amount'], 3); ?></strong></td>
                                    <td><?php echo get_omr_symbol(); ?><?php echo number_format($loan['monthly_installment'], 3); ?></td>
                                    <td style="color:var(--pos-green); font-weight:bold;"><?php echo get_omr_symbol(); ?><?php echo number_format($loan['total_deducted'], 3); ?></td>
                                    <td style="color:var(--pos-red); font-weight:bold;"><?php echo get_omr_symbol(); ?><?php echo number_format($loan['remaining_amount'], 3); ?></td>
                                    <td><span class="badge-status status-<?php echo htmlspecialchars($loan['status']); ?>"><?php echo htmlspecialchars($st_str); ?></span></td>
                                    <td style="font-size:11px; color:#555;"><?php echo htmlspecialchars(date('Y-m-d', strtotime($loan['created_at']))); ?></td>
                                    <td style="text-align:center; white-space:nowrap;">
                                        <?php if ($loan['status'] === 'pending'): ?>
                                            <button class="btn-action" style="background:var(--pos-green);" onclick="askSayyarLoanStatus(<?php echo htmlspecialchars($loan['id']); ?>, 'approved')"><i class="bi bi-check-lg"></i> اعتماد</button>
                                            <button class="btn-action" style="background:var(--pos-red);" onclick="askSayyarLoanStatus(<?php echo htmlspecialchars($loan['id']); ?>, 'rejected')"><i class="bi bi-x-lg"></i> رفض</button>
                                        <?php else: ?>
                                            <span style="font-size:11px; color:#888; font-weight:bold;">محسومة</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- 👑 القسم الثاني: مسير رواتب الشهر الحالي والمحرك المالي لصرف الرواتب -->
        <div class="card">
            <h2><i class="bi bi-journal-check"></i> مسير رواتب الشهر الحالي (<?php echo htmlspecialchars($current_month); ?>)</h2>
            <p>احتساب صافي مستحقات الموظفين بعد خصم الغياب واستقطاع أقساط السلفيات المعتمدة تلقائياً</p>

            <div style="overflow-x: auto; width: 100%;">
                <table>
                    <thead>
                        <tr>
                            <th>الموظف</th>
                            <th>الراتب الأساسي (<?php echo get_omr_symbol(); ?>)</th>
                            <th>خصم الغياب (<?php echo get_omr_symbol(); ?>)</th>
                            <th>استقطاع السلفة (<?php echo get_omr_symbol(); ?>)</th>
                            <th>صافي الراتب المستحق</th>
                            <th>الحساب البنكي</th>
                            <th>حالة الصرف</th>
                            <th style="text-align:center; min-width:140px;">الإجراء</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees_list as $emp): 
                            // جلب قيد رواتب الشهر إن وجد
                            $stmtEmpPay = $pdo->prepare("SELECT * FROM payroll_records WHERE employee_id = ? AND payroll_month = ? LIMIT 1");
                            $stmtEmpPay->execute([$emp['id'], $current_month]);
                            $pay_record = $stmtEmpPay->fetch(PDO::FETCH_ASSOC);

                            // جلب أقساط السلفيات المستحقة للخصم
                            $stmtActiveLoan = $pdo->prepare("SELECT SUM(monthly_installment) FROM employee_loans WHERE employee_id = ? AND status = 'approved' AND remaining_amount > 0");
                            $stmtActiveLoan->execute([$emp['id']]);
                            $suggested_loan_ded = floatval($stmtActiveLoan->fetchColumn() ?? 0);

                            $basic = floatval($pay_record['basic_salary'] ?? $emp['basic_salary']);
                            $absence = floatval($pay_record['absence_deduction'] ?? 0.000);
                            $loan_ded = floatval($pay_record['loan_deduction'] ?? $suggested_loan_ded);
                            $net = $basic - $absence - $loan_ded; if($net < 0) $net = 0;
                            $p_status = $pay_record['status'] ?? 'pending';
                        ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($emp['name']); ?></strong><br><small style="color:#666;"><?php echo ($emp['salary_type'] === 'daily') ? '🗓️ باليومية' : '📅 شهري ثابت'; ?></small></td>
                                <td><input type="number" step="0.001" min="0" class="table-input-edit" id="sal_basic_<?php echo htmlspecialchars($emp['id']); ?>" value="<?php echo number_format($basic, 3, '.', ''); ?>" style="width:100px; font-weight:bold;" <?php echo ($p_status === 'paid') ? 'disabled' : ''; ?>></td>
                                <td><input type="number" step="0.001" min="0" class="table-input-edit" id="sal_absence_<?php echo htmlspecialchars($emp['id']); ?>" value="<?php echo number_format($absence, 3, '.', ''); ?>" style="width:90px; color:var(--pos-red);" <?php echo ($p_status === 'paid') ? 'disabled' : ''; ?>></td>
                                <td><input type="number" step="0.001" min="0" class="table-input-edit" id="sal_loan_<?php echo htmlspecialchars($emp['id']); ?>" value="<?php echo number_format($loan_ded, 3, '.', ''); ?>" style="width:90px; color:var(--pos-orange);" <?php echo ($p_status === 'paid') ? 'disabled' : ''; ?>></td>
                                <td><strong style="color:var(--pos-green); font-size:14px;" id="lbl_net_<?php echo htmlspecialchars($emp['id']); ?>"><?php echo get_omr_symbol(); ?><?php echo number_format($net, 3); ?></strong></td>
                                <td style="font-size:11px;"><?php echo !empty($emp['bank_name']) ? htmlspecialchars($emp['bank_name']) . "<br><small dir='ltr'>" . htmlspecialchars($emp['bank_account']) . "</small>" : "<span style='color:#aaa;'>غير مدخل</span>"; ?></td>
                                <td>
                                    <?php if ($p_status === 'paid'): ?>
                                        <span class="badge-status status-approved"><i class="bi bi-check-all"></i> تم الصرف</span>
                                    <?php else: ?>
                                        <span class="badge-status status-pending"><i class="bi bi-clock-history"></i> قيد الصرف</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:center;">
                                    <?php if ($p_status !== 'paid'): ?>
                                        <button type="button" class="btn-action" style="background:var(--pos-green);" onclick="askSayyarSalaryConfirm(<?php echo htmlspecialchars($emp['id']); ?>)">
                                            <i class="bi bi-cash-stack"></i> اعتماد وصرف
                                        </button>
                                    <?php else: ?>
                                        <span style="font-size:11px; color:#888; font-weight:bold;">تمت المعالجة</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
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

    function submitLoanFormAjax() {
        const empId = document.getElementById('inpLoanEmployeeId').value;
        const amount = document.getElementById('inpLoanAmount').value;
        const installment = document.getElementById('inpLoanInstallment').value;
        const reason = document.getElementById('inpLoanReason').value.trim();
        const autoApprove = document.getElementById('chkLoanAutoApprove').checked;
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (empId == "0" || parseFloat(amount) <= 0 || parseFloat(installment) <= 0) {
            fireSayyarCustomAlert("⚠️ يرجى اختيار الموظف وإدخال مبلغ السلفة والقسط بشكل صحيح.", "error");
            return;
        }

        const param = new FormData();
        param.append('csrf_token', csrfToken);
        param.append('action_create_loan', '1');
        param.append('employee_id', empId);
        param.append('loan_amount', amount);
        param.append('monthly_installment', installment);
        param.append('reason', reason);
        if (autoApprove) param.append('auto_approve', '1');

        fetch('payroll.php', { method: 'POST', body: param })
        .then(res => res.json())
        .then(data => {
            closeCustomModalView('sayyarNewLoanModal');
            isActionSuccessReloadTrigger = (data.status === 'success');
            fireSayyarCustomAlert(data.message, data.status);
        }).catch(err => { window.location.reload(); });
    }

    function askSayyarLoanStatus(loanId, targetStatus) {
        const modal = document.getElementById('sayyarConfirmModal');
        const msgZone = document.getElementById('confirmMessageText');
        const card = document.getElementById('sayyarConfirmCardElement');
        const csrfToken = document.getElementById('globalCsrfToken').value;

        if (targetStatus === 'approved') {
            card.style.borderTopColor = "var(--pos-green)";
            document.getElementById('modalConfirmBtn').style.background = "var(--pos-green)";
            document.getElementById('modalConfirmBtn').innerText = "نعم، اعتماد";
            msgZone.innerHTML = `هل أنت متأكد من <strong>اعتماد السلفة</strong> والبدء في خصم الأقساط من الراتب؟`;
        } else {
            card.style.borderTopColor = "var(--pos-red)";
            document.getElementById('modalConfirmBtn').style.background = "var(--pos-red)";
            document.getElementById('modalConfirmBtn').innerText = "نعم، رفض";
            msgZone.innerHTML = `هل أنت متأكد من <strong>رفض السلفة</strong>؟`;
        }

        modal.style.display = 'flex';
        
        document.getElementById('modalConfirmBtn').onclick = function() {
            const param = new FormData();
            param.append('csrf_token', csrfToken);
            param.append('action_update_loan_status', '1');
            param.append('loan_id', loanId);
            param.append('target_status', targetStatus);

            fetch('payroll.php', { method: 'POST', body: param })
            .then(res => res.json())
            .then(data => {
                closeCustomModalView('sayyarConfirmModal');
                isActionSuccessReloadTrigger = (data.status === 'success');
                fireSayyarCustomAlert(data.message, data.status);
            }).catch(err => { window.location.reload(); });
        };
    }

    function askSayyarSalaryConfirm(empId) {
        const basic = document.getElementById('sal_basic_' + empId).value;
        const absence = document.getElementById('sal_absence_' + empId).value;
        const loan = document.getElementById('sal_loan_' + empId).value;
        const csrfToken = document.getElementById('globalCsrfToken').value;

        const modal = document.getElementById('sayyarConfirmModal');
        const msgZone = document.getElementById('confirmMessageText');
        const card = document.getElementById('sayyarConfirmCardElement');
        
        card.style.borderTopColor = "var(--pos-green)";
        document.getElementById('modalConfirmBtn').style.background = "var(--pos-green)";
        document.getElementById('modalConfirmBtn').innerText = "نعم، اعتماد وصرف";
        msgZone.innerHTML = `هل أنت متأكد من <strong>اعتماد وصرف صافي الراتب</strong> لهذا الموظف وتحديث سجلات السلفيات الحية؟<br><small style="color:var(--pos-red);">تنبيه: لا يمكن التراجع عن هذه الخطوة.</small>`;

        modal.style.display = 'flex';
        
        document.getElementById('modalConfirmBtn').onclick = function() {
            const param = new FormData();
            param.append('csrf_token', csrfToken);
            param.append('action_process_salary', '1');
            param.append('employee_id', empId);
            param.append('payroll_month', '<?php echo htmlspecialchars($current_month); ?>');
            param.append('basic_salary', basic);
            param.append('absence_deduction', absence);
            param.append('loan_deduction', loan);

            fetch('payroll.php', { method: 'POST', body: param })
            .then(res => res.json())
            .then(data => {
                closeCustomModalView('sayyarConfirmModal');
                isActionSuccessReloadTrigger = (data.status === 'success');
                fireSayyarCustomAlert(data.message, data.status);
            }).catch(err => { window.location.reload(); });
        };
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
    });
</script>
</body>
</html>