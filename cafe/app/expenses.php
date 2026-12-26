<?php
// expenses.php
// إدارة وتوثيق المصاريف التشغيلية وسندات الصرف والرواتب (الفروع والإدارة العامة) - محصن أمنياً - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حماية الصلاحيات: التحقق الصارم من صلاحية الدخول للمدير التنفيذي أو مدير الفرع
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('expenses'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// استدعاء ملف الاتصال الآمن بقاعدة البيانات
if (file_exists('db.php')) {
    include_once 'db.php';
}

$user_role = $_SESSION['role'];
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1); // الفرع الحقيقي للمستخدم

// 🎯 تحديد نطاق العرض بأسلوب دفاعي: التأكد من صيغة المدخل قبل الحفظ في الجلسة
if ($user_role === 'executive') {
    if (isset($_GET['switch_branch_id'])) {
        $sw_val = $_GET['switch_branch_id'];
        if ($sw_val === 'all' || ctype_digit((string)$sw_val)) {
            $_SESSION['selected_expenses_branch_id'] = $sw_val;
        }
    }
    $branch_id = $_SESSION['selected_expenses_branch_id'] ?? 'all';
} else {
    $branch_id = $actual_branch_id; // إغلاق قسري لمدير الفرع
}

$success_message = '';
$error_message = '';

// 👑 [دالة حقن رمز الريال العُماني]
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

// 🏗️ تأسيس جدول المصاريف
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            expense_category VARCHAR(50) NOT NULL,
            title VARCHAR(255) NOT NULL,
            amount DECIMAL(10,3) NOT NULL,
            payment_source VARCHAR(50) NOT NULL DEFAULT 'cash_drawer',
            bank_account_id INT NULL,
            expense_date DATE NOT NULL,
            receipt_ref VARCHAR(100) NULL,
            notes TEXT NULL,
            payroll_record_id INT NULL,
            loan_record_id INT NULL,
            created_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ [حسابات بنكية متعددة] إضافة العمود لقواعد البيانات القديمة الموجودة مسبقاً بدون هذا الحقل
        $checkBankCol = $pdo->query("SHOW COLUMNS FROM branch_expenses LIKE 'bank_account_id'")->fetch();
        if (!$checkBankCol) {
            $pdo->exec("ALTER TABLE branch_expenses ADD COLUMN bank_account_id INT NULL");
        }
    } catch (\PDOException $e) {
        error_log("Expense Table Init Error: " . $e->getMessage());
    }
}

// 🛜 [نقطة نهاية AJAX] جلب الحسابات البنكية لفرع محدد ديناميكياً (لدعم تعدد الحسابات البنكية لكل فرع)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action_fetch_branch_banks'])) {
    header('Content-Type: application/json; charset=utf-8');
    $req_branch_id = intval($_GET['branch_id'] ?? 0);
    $result = [];

    if ($user_role !== 'executive') {
        $req_branch_id = $actual_branch_id;
    }

    if ($req_branch_id > 0 && isset($pdo)) {
        try {
            $stmt = $pdo->prepare("SELECT id, bank_name_ar, account_title, account_number, is_default FROM branch_banks WHERE branch_id = ? AND is_deleted = 0 ORDER BY is_default DESC, id ASC");
            $stmt->execute([$req_branch_id]);
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            // 🛡️ لو جدول branch_banks غير موجود بعد (لم تُفتح company_settings.php)، نرجع قائمة فارغة بأمان بدل كسر الطلب
            error_log("Expenses Fetch Branch Banks Error: " . $e->getMessage());
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}

// 🛡️ معالجة عمليات POST مع فحص أمني لـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_message = 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.';
    } else {

        // 🛠️ المحرك الأول: قيد وإصدار سند صرف جديد لمصروف تشغيلي
        if (isset($_POST['action_create_expense'])) {
            // تقييد صلاحيات الفروع: الإجبار على فرع المستخدم إذا لم يكن تنفيذياً
            $target_branch_post = ($user_role === 'executive') ? intval($_POST['target_branch_id'] ?? 0) : $actual_branch_id;

            // 🛡️ [تحقق إضافي] التأكد أن الفرع المستهدف حقيقي وموجود فعلاً (أو 0 = الإدارة العامة)، لمنع تسجيل مصروف بفرع وهمي
            if ($user_role === 'executive' && $target_branch_post !== 0 && isset($pdo)) {
                $stmtBranchChk = $pdo->prepare("SELECT id FROM branches WHERE id = ? LIMIT 1");
                $stmtBranchChk->execute([$target_branch_post]);
                if (!$stmtBranchChk->fetchColumn()) {
                    $target_branch_post = 0; // احتياط آمن: يتحول تلقائياً للإدارة العامة بدل فرع غير موجود
                }
            }
            
            // القوائم البيضاء المحاسبية (استثناء salary و loan لحماية التكامل المحاسبي)
            $allowed_cats = ['rent', 'electricity', 'water', 'internet', 'maintenance', 'other'];
            $expense_category = in_array($_POST['expense_category'] ?? '', $allowed_cats) ? $_POST['expense_category'] : 'other';
            
            $allowed_sources = ['company_bank', 'cash_drawer'];
            $payment_source = in_array($_POST['payment_source'] ?? '', $allowed_sources) ? $_POST['payment_source'] : 'cash_drawer';

            // 🏦 [حسابات بنكية متعددة] التحقق من أن الحساب البنكي المختار ينتمي فعلاً لنفس الفرع المستهدف
            $bank_account_id = null;
            if ($payment_source === 'company_bank') {
                $requested_bank_id = intval($_POST['bank_account_id'] ?? 0);
                if ($requested_bank_id > 0 && isset($pdo)) {
                    try {
                        $stmtBankChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                        $stmtBankChk->execute([$requested_bank_id, $target_branch_post]);
                        if ($stmtBankChk->fetchColumn()) {
                            $bank_account_id = $requested_bank_id;
                        }
                    } catch (\Exception $e) {}
                }
            }

            $title = trim($_POST['title'] ?? '');
            $amount = floatval($_POST['amount'] ?? 0);
            $expense_date = $_POST['expense_date'] ?? date('Y-m-d');
            $receipt_ref = trim($_POST['receipt_ref'] ?? '');
            $notes = trim($_POST['notes'] ?? '');

            if (!empty($title) && $amount > 0) {
                try {
                    if (isset($pdo)) {
                        $stmt = $pdo->prepare("INSERT INTO branch_expenses (branch_id, expense_category, title, amount, payment_source, bank_account_id, expense_date, receipt_ref, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$target_branch_post, $expense_category, $title, $amount, $payment_source, $bank_account_id, $expense_date, $receipt_ref, $notes, $_SESSION['user_id']]);
                        
                        $entity_name = ($target_branch_post === 0) ? "الإدارة العامة" : "الفرع";
                        $success_message = "💳 تم قيد وتأكيد سند الصرف التشغيلي للمبلغ (" . number_format($amount, 3) . ") بنجاح لـ ($entity_name)!";
                    }
                } catch (\Exception $e) {
                    error_log("Expense Insert Error: " . $e->getMessage());
                    $error_message = "حدث خطأ في النظام أثناء قيد المصروف.";
                }
            } else {
                $error_message = "يرجى كتابة عنوان البيان وتحديد مبلغ المصروف بدقة.";
            }
        }

        // 🛠️ المحرك الثاني: تأكيد سداد مسير راتب (محصن ضد الـ Race Conditions والوصول العشوائي)
        if (isset($_POST['action_pay_pending_payroll'])) {
            $payroll_id = intval($_POST['payroll_id'] ?? 0);
            
            $allowed_sources = ['company_bank', 'cash_drawer'];
            $payment_source = in_array($_POST['payment_source'] ?? '', $allowed_sources) ? $_POST['payment_source'] : 'company_bank';

            if ($payroll_id > 0 && isset($pdo)) {
                try {
                    $pdo->beginTransaction();

                    // القفل لمنع الدفع المزدوج والتأكد أن الراتب معلق
                    $stmtP = $pdo->prepare("SELECT p.*, e.name as emp_name, e.branch_id 
                                            FROM payroll_records p 
                                            JOIN employees e ON p.employee_id = e.id 
                                            WHERE p.id = ? AND p.status = 'pending' FOR UPDATE");
                    $stmtP->execute([$payroll_id]);
                    $pData = $stmtP->fetch(PDO::FETCH_ASSOC);

                    if ($pData) {
                        // أمان إضافي: التأكد أن مدير الفرع يدفع فقط رواتب موظفي فرعه
                        if ($user_role !== 'executive' && $pData['branch_id'] != $actual_branch_id) {
                            $pdo->rollBack();
                            $error_message = "خطأ أمني: غير مصرح لك بسداد راتب يتبع لفرع آخر.";
                        } else {
                            $net_amount = floatval($pData['net_paid']);
                            $emp_name   = $pData['emp_name'];
                            $pay_month  = $pData['payroll_month'];
                            $target_b   = intval($pData['branch_id']);

                            // 🏦 [حسابات بنكية متعددة] التحقق من ملكية الحساب البنكي المختار لنفس فرع الموظف
                            $bank_account_id = null;
                            if ($payment_source === 'company_bank') {
                                $requested_bank_id = intval($_POST['bank_account_id'] ?? 0);
                                if ($requested_bank_id > 0) {
                                    $stmtBankChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                                    $stmtBankChk->execute([$requested_bank_id, $target_b]);
                                    if ($stmtBankChk->fetchColumn()) {
                                        $bank_account_id = $requested_bank_id;
                                    }
                                }
                            }

                            $stmtUpd = $pdo->prepare("UPDATE payroll_records SET status = 'paid', payment_date = NOW() WHERE id = ? AND status = 'pending'");
                            $stmtUpd->execute([$payroll_id]);

                            $expense_title = "صرف صافي راتب الموظف: " . $emp_name . " - شهر (" . $pay_month . ")";
                            $stmtExp = $pdo->prepare("INSERT INTO branch_expenses (branch_id, expense_category, title, amount, payment_source, bank_account_id, expense_date, notes, payroll_record_id, created_by) VALUES (?, 'salary', ?, ?, ?, ?, NOW(), ?, ?, ?)");
                            $stmtExp->execute([$target_b, $expense_title, $net_amount, $payment_source, $bank_account_id, "تسديد آلي عبر شاشة المصاريف", $payroll_id, $_SESSION['user_id']]);

                            $pdo->commit();
                            $success_message = "💰 تم تأكيد سداد صافي راتب الموظف ($emp_name) وتسجيل سند الصرف فورياً!";
                        }
                    } else {
                        $pdo->rollBack();
                        $error_message = "الراتب مسدد بالفعل أو غير متوفر.";
                    }
                } catch (\Exception $e) {
                    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                    error_log("Payroll Payment Error: " . $e->getMessage());
                    $error_message = "حدث خطأ في النظام أثناء معالجة سداد الراتب.";
                }
            }
        }
    }
}

// 🗓️ الفلاتر الزمنية للتقارير
$current_month = date('Y-m');
$start_date    = $_GET['start_date'] ?? $current_month . '-01';
$end_date      = $_GET['end_date'] ?? date('Y-m-t');

$allowed_filters = ['all', 'rent', 'electricity', 'water', 'internet', 'salary', 'other'];
$cat_filter = in_array($_GET['cat_filter'] ?? '', $allowed_filters) ? $_GET['cat_filter'] : 'all';

// 📊 جلب كشوفات البيانات والمصاريف
$branches_list = [];
$current_branch_name = "الفرع الرئيسي";
$expenses_log = [];
$pending_payrolls = [];
$bank_accounts_list = [];

$totals_kpi = [
    'total_expenses' => 0.000,
    'total_rent' => 0.000,
    'total_utilities' => 0.000,
    'total_salaries' => 0.000
];

if (isset($pdo)) {
    try {
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        if ($branch_id === 'all') {
            $current_branch_name = "🌐 كافة الفروع والمركز الرئيسي";
        } elseif ($branch_id == 0) {
            $current_branch_name = "🏛️ الإدارة العامة / المكتب الرئيسي";
        } else {
            foreach ($branches_list as $b) {
                if ($b['id'] == $branch_id) { $current_branch_name = $b['branch_name']; break; }
            }
        }

        // 🏦 [حسابات بنكية متعددة] جلب قائمة الحسابات البنكية للفرع الافتراضي بالنموذج (يُحدَّث ديناميكياً لاحقاً عبر AJAX)
        $initial_bank_branch = ($user_role === 'executive')
            ? (($branch_id === 'all') ? 0 : intval($branch_id))
            : $actual_branch_id;
        try {
            $stmtBanks = $pdo->prepare("SELECT id, bank_name_ar, account_title, account_number, is_default FROM branch_banks WHERE branch_id = ? AND is_deleted = 0 ORDER BY is_default DESC, id ASC");
            $stmtBanks->execute([$initial_bank_branch]);
            $bank_accounts_list = $stmtBanks->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            $bank_accounts_list = [];
        }

        // جلب الرواتب المعلقة الخاصة بالفرع المحدد (أو الكل للإدارة)
        $sqlPending = "SELECT p.*, e.name as emp_name, e.phone, e.branch_id 
                       FROM payroll_records p 
                       JOIN employees e ON p.employee_id = e.id 
                       WHERE p.status = 'pending'";
        $paramsPending = [];
        
        if ($user_role !== 'executive') {
            $sqlPending .= " AND e.branch_id = ?";
            $paramsPending[] = $actual_branch_id;
        } elseif ($branch_id !== 'all') {
            $sqlPending .= " AND e.branch_id = ?";
            $paramsPending[] = intval($branch_id);
        }
        $sqlPending .= " ORDER BY p.id DESC";

        $stmtPending = $pdo->prepare($sqlPending);
        $stmtPending->execute($paramsPending);
        $pending_payrolls = $stmtPending->fetchAll(PDO::FETCH_ASSOC);

        // 🏦 [حسابات بنكية متعددة] بناء خريطة حسابات بنكية لكل فرع ظاهر بقائمة الرواتب المعلقة
        $bank_accounts_by_branch = [];
        if (!empty($pending_payrolls)) {
            $distinct_branch_ids = array_unique(array_map(function($p) { return intval($p['branch_id']); }, $pending_payrolls));
            try {
                $placeholders = implode(',', array_fill(0, count($distinct_branch_ids), '?'));
                $stmtBanksMap = $pdo->prepare("SELECT id, branch_id, bank_name_ar, account_title, account_number, is_default FROM branch_banks WHERE branch_id IN ($placeholders) AND is_deleted = 0 ORDER BY is_default DESC, id ASC");
                $stmtBanksMap->execute(array_values($distinct_branch_ids));
                foreach ($stmtBanksMap->fetchAll(PDO::FETCH_ASSOC) as $bankRow) {
                    $bank_accounts_by_branch[$bankRow['branch_id']][] = $bankRow;
                }
            } catch (\Exception $e) {
                // 🛡️ لو الجدول غير موجود بعد، تبقى الخريطة فارغة بأمان
            }
        }

        // جلب سجل المصاريف
        $whereClauses = ["e.expense_date BETWEEN ? AND ?"];
        $queryParams   = [$start_date, $end_date];

        if ($user_role !== 'executive') {
            $whereClauses[] = "e.branch_id = ?";
            $queryParams[]  = $actual_branch_id;
        } elseif ($branch_id !== 'all') {
            $whereClauses[] = "e.branch_id = ?";
            $queryParams[]  = intval($branch_id);
        }

        if ($cat_filter !== 'all') {
            $whereClauses[] = "e.expense_category = ?";
            $queryParams[]  = $cat_filter;
        }

        $whereStr = implode(" AND ", $whereClauses);
        try {
            $stmtLog = $pdo->prepare("SELECT e.*, u.username, 
                                      CASE WHEN e.branch_id = 0 THEN '🏛️ الإدارة العامة' ELSE COALESCE(b.branch_name, 'فرع') END as entity_name,
                                      bb.bank_name_ar, bb.account_title AS bank_account_title, bb.account_number AS bank_account_number
                                      FROM branch_expenses e 
                                      LEFT JOIN users u ON e.created_by = u.id 
                                      LEFT JOIN branches b ON e.branch_id = b.id
                                      LEFT JOIN branch_banks bb ON e.bank_account_id = bb.id
                                      WHERE $whereStr 
                                      ORDER BY e.expense_date DESC, e.id DESC");
            $stmtLog->execute($queryParams);
            $expenses_log = $stmtLog->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            // 🛡️ [احتياط] لو جدول branch_banks غير موجود بعد، نرجع للاستعلام العادي بدل تعطيل سجل المصاريف بالكامل
            $stmtLogFallback = $pdo->prepare("SELECT e.*, u.username, 
                                      CASE WHEN e.branch_id = 0 THEN '🏛️ الإدارة العامة' ELSE COALESCE(b.branch_name, 'فرع') END as entity_name
                                      FROM branch_expenses e 
                                      LEFT JOIN users u ON e.created_by = u.id 
                                      LEFT JOIN branches b ON e.branch_id = b.id
                                      WHERE $whereStr 
                                      ORDER BY e.expense_date DESC, e.id DESC");
            $stmtLogFallback->execute($queryParams);
            $expenses_log = $stmtLogFallback->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($expenses_log as $exp) {
            $amt = floatval($exp['amount']);
            $cat = $exp['expense_category'];

            $totals_kpi['total_expenses'] += $amt;
            if ($cat === 'rent') $totals_kpi['total_rent'] += $amt;
            if (in_array($cat, ['electricity', 'water', 'internet'])) $totals_kpi['total_utilities'] += $amt;
            if ($cat === 'salary') $totals_kpi['total_salaries'] += $amt;
        }

    } catch (\Exception $e) {
        error_log("Expenses Dashboard Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - سندات الصرف والمصاريف (<?php echo htmlspecialchars($current_branch_name); ?>)</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --bg-outer: #0E121A; --bg-main: #EFEBE3; --bg-card: #FFFFFF;
            --primary-red: #B82929; --success-green: #0F754C; --warning-orange: #D97706; --primary-blue: #1D4ED8;
            --text-dark: #222222; --text-muted: #666666; --border-color: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--bg-outer); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .main-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .dashboard-container { background-color: var(--bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        @media (min-width: 992px) { body.sidebar-show .dashboard-container { right: 240px; width: calc(100% - 240px); } }
        
        .header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 12px; margin-bottom: 20px; flex-wrap: wrap; gap: 12px; }
        .header-title-wrapper { display: inline-flex; align-items: center; gap: 10px; }
        .logo-text { color: var(--primary-red); font-size: 20px; font-weight: 700; margin: 0; }
        
        .cup-toggle-btn { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); border: 1px solid rgba(184, 41, 41, 0.15); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 20px; }
        .kpi-card { background: white; padding: 18px; border-radius: 14px; border: 1px solid var(--border-color); border-right: 5px solid var(--primary-red); }
        .kpi-card h4 { font-size: 11px; color: var(--text-muted); margin-bottom: 5px; }
        .kpi-card .val { font-size: 18px; font-weight: bold; color: var(--text-dark); }

        .forms-grid { display: grid; grid-template-columns: 1fr; gap: 20px; margin-bottom: 25px; }
        @media (min-width: 992px) { .forms-grid { grid-template-columns: 1.2fr 1fr; } }

        .section-card { background-color: var(--bg-card); border-radius: 16px; padding: 22px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); border: 1px solid var(--border-color); }
        .section-title { font-size: 14px; font-weight: 700; color: var(--primary-red); margin-bottom: 18px; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed #E2E8F0; padding-bottom: 8px; }

        .form-group-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .form-group { display: flex; flex-direction: column; gap: 5px; margin-bottom: 12px; }
        .form-group label { font-size: 11px; font-weight: bold; color: var(--text-dark); }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; outline: none; background-color: white; }

        .btn-submit { background-color: var(--primary-red); color: white; border: none; padding: 11px 22px; border-radius: 8px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 6px; width: 100%; }
        .btn-pay-action { background-color: var(--success-green); color: white; border: none; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }

        .table-responsive { background: white; border-radius: 10px; border: 1px solid var(--border-color); overflow-x: auto; width: 100%; }
        table { width: 100%; border-collapse: collapse; text-align: right; font-size: 12px; }
        th { background-color: #F1ECE4; color: var(--text-dark); padding: 12px; font-weight: 700; border-bottom: 2px solid var(--border-color); }
        td { padding: 10px 12px; border-bottom: 1px solid #EDF2F7; vertical-align: middle; }

        .btn-print-voucher { background: var(--text-dark); color: white; border: none; padding: 5px 10px; border-radius: 6px; font-size: 11px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
        .btn-print-voucher:hover { background: var(--primary-red); }

        .exec-branch-switcher-select { padding: 6px 12px; border-radius: 8px; border: 1px solid var(--primary-red); font-size: 12px; font-weight: bold; color: var(--primary-red); background: #FFF; outline: none; cursor: pointer; }
        .alert-box { padding: 10px 14px; border-radius: 8px; margin-bottom: 15px; font-size: 12px; text-align: center; font-weight: bold; }
        .alert-success { background-color: #DEF7EC; color: var(--success-green); border: 1px solid #BCF0DA; }
        .alert-error { background-color: #FEE2E2; color: var(--primary-red); border: 1px solid #FCA5A5; }

        .badge-cat { padding: 3px 8px; border-radius: 6px; font-weight: bold; font-size: 10px; display: inline-block; }
        .cat-rent { background: #FEF3C7; color: #92400E; }
        .cat-electricity { background: #E0F2FE; color: #0369A1; }
        .cat-water { background: #E0E7FF; color: #3730A3; }
        .cat-internet { background: #F3E8FF; color: #6B21A8; }
        .cat-salary { background: #DCFCE7; color: #166534; }
        .cat-other { background: #F1F5F9; color: #475569; }

        .omr-official-svg-icon {
            height: 1.25em !important; width: auto !important; vertical-align: middle !important; margin-left: 3px !important; display: inline-block !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }
    </style>
</head>
<body>
<script>window.OMR_SYM_HTML = <?php echo json_encode(omr_sym(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>

<div class="main-wrapper" id="appWrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="dashboard-container">
        <div class="header-zone">
            <div class="header-title-wrapper">
                <div class="cup-toggle-btn" id="cupToggle" title="القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color:var(--primary-red); font-size:20px;"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 class="logo-text">سندات الصرف والمصاريف التشغيلية</h1>
                    <span style="font-size:12px; color:#666; font-weight:bold;"><?php echo htmlspecialchars($current_branch_name); ?></span>
                </div>
            </div>

            <?php if ($user_role === 'executive'): ?>
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:12px; font-weight:bold;">اختر النطاق:</span>
                    <select class="exec-branch-switcher-select" onchange="window.location.href='expenses.php?switch_branch_id=' + this.value">
                        <option value="all" <?php echo ($branch_id === 'all') ? 'selected' : ''; ?>>🌐 كافة الفروع والمركز الرئيسي</option>
                        <option value="0" <?php echo ($branch_id === '0' || $branch_id === 0) ? 'selected' : ''; ?>>🏛️ الإدارة العامة / المكتب الرئيسي</option>
                        <hr>
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo $b['id']; ?>" <?php echo ($branch_id == $b['id'] && $branch_id !== 'all') ? 'selected' : ''; ?>>
                                📍 <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع #' . $b['id']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="alert-box alert-success"><i class="bi bi-check-circle-fill"></i> <?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div class="alert-box alert-error"><i class="bi bi-exclamation-circle-fill"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <!-- 📊 كروت مؤشرات المصاريف -->
        <div class="kpi-grid">
            <div class="kpi-card" style="border-right-color: var(--primary-red);">
                <h4>إجمالي المصاريف للفترة</h4>
                <div class="val" style="color:var(--primary-red);"><?php echo get_omr_symbol() . ' ' . number_format($totals_kpi['total_expenses'], 3); ?></div>
            </div>
            <div class="kpi-card" style="border-right-color: var(--warning-orange);">
                <h4>مصروف الإيجارات</h4>
                <div class="val" style="color:var(--warning-orange);"><?php echo get_omr_symbol() . ' ' . number_format($totals_kpi['total_rent'], 3); ?></div>
            </div>
            <div class="kpi-card" style="border-right-color: var(--primary-blue);">
                <h4>الفواتير (كهرباء + ماء + إنترنت)</h4>
                <div class="val" style="color:var(--primary-blue);"><?php echo get_omr_symbol() . ' ' . number_format($totals_kpi['total_utilities'], 3); ?></div>
            </div>
            <div class="kpi-card" style="border-right-color: var(--success-green);">
                <h4>مسيرات الرواتب المسددة</h4>
                <div class="val" style="color:var(--success-green);"><?php echo get_omr_symbol() . ' ' . number_format($totals_kpi['total_salaries'], 3); ?></div>
            </div>
        </div>

        <div class="forms-grid">
            <!-- 🏢 نموذج قيد مصروف تشغيلي عادي -->
            <div class="section-card">
                <h2 class="section-title"><i class="bi bi-receipt"></i> إصدار سند صرف وقيد مصروف تشغيلي</h2>
                <form method="POST" action="expenses.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="action_create_expense" value="1">
                    
                    <?php if ($user_role === 'executive'): ?>
                    <div class="form-group">
                        <label>الجهة المستفيدة / صاحب المصروف <span style="color:var(--primary-red);">*</span></label>
                        <select name="target_branch_id" id="form_expense_target_branch_id" required onchange="refreshBankAccountsDropdown(this.value)">
                            <option value="0" <?php echo ($branch_id == 0 || $branch_id === '0') ? 'selected' : ''; ?>>🏛️ الإدارة العامة / المكتب الرئيسي</option>
                            <?php foreach ($branches_list as $b): ?>
                                <option value="<?php echo $b['id']; ?>" <?php echo ($branch_id == $b['id'] && $branch_id !== 'all') ? 'selected' : ''; ?>>
                                    📍 <?php echo htmlspecialchars($b['branch_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php else: ?>
                        <!-- إجبار مدير الفرع على الصرف لفرعه فقط -->
                        <input type="hidden" name="target_branch_id" value="<?php echo $actual_branch_id; ?>">
                    <?php endif; ?>

                    <div class="form-group-2">
                        <div class="form-group">
                            <label>تصنيف المصروف <span style="color:var(--primary-red);">*</span></label>
                            <select name="expense_category" required>
                                <option value="rent">🏢 إيجار العقار / المكتب / الفرع</option>
                                <option value="electricity">⚡ فاتورة الكهرباء</option>
                                <option value="water">💧 فاتورة الماء</option>
                                <option value="internet">🌐 الإنترنت والاتصالات</option>
                                <option value="maintenance">🛠️ صيانة تشغيلية ومعدات</option>
                                <option value="other">🧹 مصاريف عمومية ونثرية</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>مصدر الدفع والخصم <span style="color:var(--primary-red);">*</span></label>
                            <select name="payment_source" id="form_expense_payment_source" required onchange="toggleBankAccountFieldVisibility(this.value, 'bankAccountFieldWrapper')">
                                <option value="company_bank">🏦 تحويل من حساب بنكي</option>
                                <option value="cash_drawer">💵 نقداً من درج الكاشير للفرع</option>
                            </select>
                        </div>
                    </div>

                    <!-- 🏦 [حسابات بنكية متعددة] يظهر فقط عند اختيار "تحويل من حساب بنكي" -->
                    <div class="form-group" id="bankAccountFieldWrapper">
                        <label>اختر الحساب البنكي المحدد <span style="color:var(--primary-red);">*</span></label>
                        <select name="bank_account_id" id="bankAccountSelectDropdown">
                            <?php if (empty($bank_accounts_list)): ?>
                                <option value="">-- لا توجد حسابات بنكية مسجلة لهذا الفرع --</option>
                            <?php else: ?>
                                <?php foreach ($bank_accounts_list as $bank): ?>
                                    <option value="<?php echo htmlspecialchars($bank['id']); ?>">
                                        🏦 <?php echo htmlspecialchars($bank['bank_name_ar']); ?> - <?php echo htmlspecialchars($bank['account_title']); ?> (<?php echo htmlspecialchars($bank['account_number']); ?>)<?php echo intval($bank['is_default']) === 1 ? ' ⭐ افتراضي' : ''; ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                        <small style="color:var(--text-muted); font-size:10px;">لإضافة/تعديل الحسابات البنكية للفرع، راجع شاشة "إعدادات الشركة".</small>
                    </div>

                    <div class="form-group">
                        <label>بيان / عنوان المصروف <span style="color:var(--primary-red);">*</span></label>
                        <input type="text" name="title" placeholder="مثال: سداد إيجار مكتب الإدارة الرئيسي، فاتورة كهرباء الفرع" required>
                    </div>

                    <div class="form-group-2">
                        <div class="form-group">
                            <label>المبلغ المصروف (<?php echo get_omr_symbol(); ?>) <span style="color:var(--primary-red);">*</span></label>
                            <input type="number" step="0.001" name="amount" placeholder="0.000" required style="font-weight:bold; color:var(--primary-red);">
                        </div>
                        <div class="form-group">
                            <label>تاريخ الصرف <span style="color:var(--primary-red);">*</span></label>
                            <input type="date" name="expense_date" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>رقم الفاتورة / الإيصال المرجعي (إن وجد)</label>
                        <input type="text" name="receipt_ref" placeholder="مثال: REC-90823">
                    </div>

                    <div class="form-group">
                        <label>ملاحظات إضافية</label>
                        <textarea name="notes" rows="2" placeholder="أدخل أي ملاحظات حول عملية الصرف..."></textarea>
                    </div>

                    <button type="submit" class="btn-submit"><i class="bi bi-shield-check"></i> حفظ وقيد سند الصرف</button>
                </form>
            </div>

            <!-- 💰 قسم مسيرات الرواتب المعلقة -->
            <div class="section-card">
                <h2 class="section-title"><i class="bi bi-cash-stack"></i> مسيرات الرواتب المعلقة (بانتظار تأكيد الصرف)</h2>
                <div class="table-responsive" style="max-height: 420px; overflow-y:auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>الموظف</th>
                                <th>الشهر</th>
                                <th>الصافي المستحق</th>
                                <th>تأكيد السداد</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pending_payrolls)): ?>
                                <tr><td colspan="4" style="text-align:center; color:var(--text-muted); padding:20px;">لا توجد مسيرات رواتب معلقة بانتظار السداد حالياً. ✨</td></tr>
                            <?php else: ?>
                                <?php foreach ($pending_payrolls as $p): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo htmlspecialchars($p['emp_name']); ?></strong><br>
                                            <small style="color:#666;"><?php echo htmlspecialchars($p['phone']); ?></small>
                                        </td>
                                        <td><span style="background:#F1F5F9; padding:2px 6px; border-radius:4px; font-weight:bold;"><?php echo htmlspecialchars($p['payroll_month']); ?></span></td>
                                        <td style="color:var(--success-green); font-weight:bold; font-size:13px;"><?php echo get_omr_symbol() . ' ' . number_format($p['net_paid'], 3); ?></td>
                                        <td>
                                            <form method="POST" action="expenses.php" style="display:flex; flex-direction:column; gap:4px; align-items:stretch; min-width:150px;">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                                <input type="hidden" name="action_pay_pending_payroll" value="1">
                                                <input type="hidden" name="payroll_id" value="<?php echo $p['id']; ?>">
                                                <?php $rowBankAccounts = $bank_accounts_by_branch[intval($p['branch_id'])] ?? []; ?>
                                                <select name="payment_source" style="padding:4px; font-size:10px; border-radius:4px;" title="جهة الدفع" onchange="toggleBankAccountFieldVisibility(this.value, 'payrollBankWrapper_<?php echo $p['id']; ?>')">
                                                    <option value="company_bank">🏦 البنك</option>
                                                    <option value="cash_drawer">💵 الكاشير</option>
                                                </select>
                                                <div id="payrollBankWrapper_<?php echo $p['id']; ?>">
                                                    <select name="bank_account_id" style="padding:4px; font-size:10px; border-radius:4px; width:100%;">
                                                        <?php if (empty($rowBankAccounts)): ?>
                                                            <option value="">-- لا حسابات بنكية لهذا الفرع --</option>
                                                        <?php else: ?>
                                                            <?php foreach ($rowBankAccounts as $bank): ?>
                                                                <option value="<?php echo htmlspecialchars($bank['id']); ?>"><?php echo htmlspecialchars($bank['bank_name_ar']); ?> (<?php echo htmlspecialchars($bank['account_number']); ?>)<?php echo intval($bank['is_default']) === 1 ? ' ⭐' : ''; ?></option>
                                                            <?php endforeach; ?>
                                                        <?php endif; ?>
                                                    </select>
                                                </div>
                                                <button type="submit" class="btn-pay-action"><i class="bi bi-check-lg"></i> صرف</button>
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

        <!-- 📜 جدول سجل المصاريف وسندات الصرف المعتمدة -->
        <div class="section-card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:15px;">
                <h2 class="section-title" style="margin:0; border:none; padding:0;"><i class="bi bi-journal-text"></i> سجل سندات الصرف والمصاريف المعتمدة</h2>
                
                <form method="GET" action="expenses.php" style="display:flex; gap:8px; align-items:center;">
                    <input type="date" name="start_date" value="<?php echo htmlspecialchars($start_date); ?>" style="padding:6px; border-radius:6px; border:1px solid #CBD5E0; font-size:11px;">
                    <input type="date" name="end_date" value="<?php echo htmlspecialchars($end_date); ?>" style="padding:6px; border-radius:6px; border:1px solid #CBD5E0; font-size:11px;">
                    <select name="cat_filter" style="padding:6px; border-radius:6px; border:1px solid #CBD5E0; font-size:11px;">
                        <option value="all" <?php echo $cat_filter === 'all' ? 'selected' : ''; ?>>كافة التصنيفات</option>
                        <option value="rent" <?php echo $cat_filter === 'rent' ? 'selected' : ''; ?>>الإيجارات</option>
                        <option value="electricity" <?php echo $cat_filter === 'electricity' ? 'selected' : ''; ?>>الكهرباء</option>
                        <option value="water" <?php echo $cat_filter === 'water' ? 'selected' : ''; ?>>الماء</option>
                        <option value="internet" <?php echo $cat_filter === 'internet' ? 'selected' : ''; ?>>الإنترنت</option>
                        <option value="salary" <?php echo $cat_filter === 'salary' ? 'selected' : ''; ?>>الرواتب</option>
                    </select>
                    <button type="submit" style="background:var(--primary-red); color:white; border:none; padding:6px 12px; border-radius:6px; font-size:11px; font-weight:bold; cursor:pointer;">تصفية</button>
                </form>
            </div>

            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th># السند</th>
                            <th>تاريخ الصرف</th>
                            <th>الفرع / الجهة</th>
                            <th>التصنيف</th>
                            <th>البيان والتفاصيل</th>
                            <th>المبلغ المصروف</th>
                            <th>مصدر الدفع</th>
                            <th>رقم الإيصال</th>
                            <th>المسؤول</th>
                            <th style="text-align:center;">طباعة السند</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($expenses_log)): ?>
                            <tr><td colspan="10" style="text-align:center; color:var(--text-muted); padding:20px;">لا توجد مصاريف أو سندات صرف مسجلة لهذه الفترة.</td></tr>
                        <?php else: ?>
                            <?php foreach ($expenses_log as $log): 
                                $cat_map = [
                                    'rent' => ['label' => '🏢 إيجار', 'cls' => 'cat-rent'],
                                    'electricity' => ['label' => '⚡ كهرباء', 'cls' => 'cat-electricity'],
                                    'water' => ['label' => '💧 ماء', 'cls' => 'cat-water'],
                                    'internet' => ['label' => '🌐 إنترنت', 'cls' => 'cat-internet'],
                                    'maintenance' => ['label' => '🛠️ صيانة', 'cls' => 'cat-other'],
                                    'salary' => ['label' => '💰 راتب', 'cls' => 'cat-salary'],
                                    'other' => ['label' => '🧹 أخرى', 'cls' => 'cat-other']
                                ];
                                $cMeta = $cat_map[$log['expense_category']] ?? ['label' => $log['expense_category'], 'cls' => 'cat-other'];
                            ?>
                                <tr>
                                    <td><strong>#<?php echo $log['id']; ?></strong></td>
                                    <td><small style="color:#555;"><?php echo htmlspecialchars($log['expense_date']); ?></small></td>
                                    <td><span style="font-weight:bold; color:var(--primary-blue);"><?php echo htmlspecialchars($log['entity_name']); ?></span></td>
                                    <td><span class="badge-cat <?php echo $cMeta['cls']; ?>"><?php echo $cMeta['label']; ?></span></td>
                                    <td><strong><?php echo htmlspecialchars($log['title']); ?></strong></td>
                                    <td style="color:var(--primary-red); font-weight:bold; font-size:13px;"><?php echo get_omr_symbol() . ' ' . number_format($log['amount'], 3); ?></td>
                                    <td>
                                        <?php if ($log['payment_source'] === 'cash_drawer'): ?>
                                            <span style="color:var(--success-green); font-weight:bold; font-size:11px;">💵 درج الكاشير</span>
                                        <?php elseif (!empty($log['bank_name_ar'])): ?>
                                            <span style="color:var(--primary-blue); font-weight:bold; font-size:11px;">🏦 <?php echo htmlspecialchars($log['bank_name_ar']); ?><br><small style="color:#888; font-weight:normal;"><?php echo htmlspecialchars($log['bank_account_number'] ?? ''); ?></small></span>
                                        <?php else: ?>
                                            <span style="color:var(--primary-blue); font-weight:bold; font-size:11px;">🏦 بنك الشركة</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><small style="color:#777;"><?php echo htmlspecialchars($log['receipt_ref'] ?: '-'); ?></small></td>
                                    <td><?php echo htmlspecialchars($log['username'] ?? 'المدير'); ?></td>
                                    <td style="text-align:center;">
                                        <!-- 🖨️ زر طباعة سند الصرف المنفرد (محصن بـ JSON_UNESCAPED_UNICODE) -->
                                        <button type="button" class="btn-print-voucher" onclick='printSingleExpenseVoucher(<?php echo htmlspecialchars(json_encode($log, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, "UTF-8"); ?>)'>
                                            <i class="bi bi-printer-fill"></i> طباعة
                                        </button>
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
// 🏦 [حسابات بنكية متعددة] إظهار/إخفاء حقل اختيار الحساب البنكي حسب مصدر الدفع المختار
function toggleBankAccountFieldVisibility(paymentSource, wrapperId) {
    const wrapper = document.getElementById(wrapperId);
    if (!wrapper) return;
    wrapper.style.display = (paymentSource === 'company_bank') ? 'block' : 'none';
}

// 🏦 [حسابات بنكية متعددة] تحديث قائمة الحسابات البنكية ديناميكياً عند تغيير الفرع المستهدف (المدير التنفيذي)
async function refreshBankAccountsDropdown(branchId) {
    const select = document.getElementById('bankAccountSelectDropdown');
    if (!select) return;
    try {
        const res = await fetch('expenses.php?action_fetch_branch_banks=1&branch_id=' + encodeURIComponent(branchId));
        const banks = await res.json();

        let optionsHtml = '';
        if (!Array.isArray(banks) || banks.length === 0) {
            optionsHtml = '<option value="">-- لا توجد حسابات بنكية مسجلة لهذا الفرع --</option>';
        } else {
            banks.forEach(function(b) {
                const safeName = escapeHtml(b.bank_name_ar);
                const safeTitle = escapeHtml(b.account_title);
                const safeNum = escapeHtml(b.account_number);
                const defBadge = (parseInt(b.is_default) === 1) ? ' ⭐ افتراضي' : '';
                optionsHtml += `<option value="${b.id}">🏦 ${safeName} - ${safeTitle} (${safeNum})${defBadge}</option>`;
            });
        }
        select.innerHTML = optionsHtml;
    } catch (e) {
        console.error('Failed to refresh bank accounts', e);
    }
}

// 🛡️ دالة مساعدة لتعقيم البيانات في الجافاسكربت لمنع هجمات XSS عند الطباعة
function escapeHtml(text) {
    if (!text) return "";
    return String(text)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

function printSingleExpenseVoucher(exp) {
    const cleanLogoPath = window.CAFE_OWN_LOGO === false ? '' : new URL('logo_cup.png', window.location.href).href;
    const printWindow = window.open('', '_blank', 'width=850,height=750');
    
    // استخدام البيانات بعد تعقيمها بالكامل (XSS Prevention)
    const safeTitle = escapeHtml(exp.title);
    const safeEntity = escapeHtml(exp.entity_name);
    const safeDate = escapeHtml(exp.expense_date);
    const safeRef = escapeHtml(exp.receipt_ref) || 'غير مدون';
    const safeUser = escapeHtml(exp.username) || 'إدارة النظام';
    const safeNotes = escapeHtml(exp.notes);
    
    const paySourceText = (exp.payment_source === 'cash_drawer') 
        ? 'نقداً من درج الكاشير للفرع' 
        : (exp.bank_name_ar ? ('تحويل بنكي - ' + escapeHtml(exp.bank_name_ar) + (exp.bank_account_number ? ' (' + escapeHtml(exp.bank_account_number) + ')' : '')) : 'تحويل من حساب الشركة الرئيسي (البنك)');
    
    let docContent = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <title>سند صرف مالي #${exp.id} - شاي سيار</title>
            <style>
                * { box-sizing: border-box; font-family: 'Tajawal', sans-serif; }
                body { padding: 40px; color: #222; background: #fff; direction: rtl; text-align: right; }
                .voucher-border { border: 3px double #B82929; padding: 25px; border-radius: 12px; position: relative; }
                .header-table { width: 100%; border-bottom: 2px solid #B82929; padding-bottom: 15px; margin-bottom: 20px; }
                .brand-title { font-size: 26px; font-weight: bold; color: #B82929; }
                .voucher-title-box { text-align: center; margin: 15px 0 25px 0; }
                .voucher-title { display: inline-block; font-size: 18px; font-weight: bold; background: #FAF8F4; border: 1px solid #B82929; color: #B82929; padding: 8px 25px; border-radius: 8px; }
                .info-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; font-size: 13px; }
                .info-table td { padding: 10px; border: 1px solid #E2E8F0; vertical-align: middle; }
                .info-table td.label { font-weight: bold; background: #FAF9F6; width: 22%; color: #444; }
                .amount-highlight { font-size: 18px; font-weight: bold; color: #B82929; background: #FEF2F2; padding: 10px; border-radius: 6px; display: inline-block; }
                .signatures-grid { display: table; width: 100%; margin-top: 50px; font-size: 12px; font-weight: bold; }
                .sig-col { display: table-cell; width: 33.33%; text-align: center; vertical-align: top; }
            </style>
        </head>
        <body>
            <div class="voucher-border">
                <table class="header-table">
                    <tr>
                        <td style="text-align: right; font-size: 11px; line-height: 1.6;">
                            <div><strong>شاي سيّار - SAYYAR TEA</strong></div>
                            <div>الجهة: ${safeEntity}</div>
                            <div>تاريخ الإصدار: ${safeDate}</div>
                        </td>
                        <td style="text-align: center;">
                            <img src="${cleanLogoPath}" style="width: 60px; height: 60px; object-fit: contain;" onerror="this.style.display='none';">
                            <div class="brand-title">شاي سيّار</div>
                        </td>
                        <td style="text-align: left; font-size: 11px; line-height: 1.6; direction: ltr;">
                            <div><strong>Payment Voucher</strong></div>
                            <div>Voucher No: #EXP-${exp.id}</div>
                            <div>CR: 1490234 | VAT: 80923412</div>
                        </td>
                    </tr>
                </table>

                <div class="voucher-title-box">
                    <div class="voucher-title">📄 ســـــند صــرف مــــالي (Payment Voucher)</div>
                </div>

                <table class="info-table">
                    <tr>
                        <td class="label">رقم السند:</td>
                        <td><strong>#EXP-${exp.id}</strong></td>
                        <td class="label">تاريخ الصرف:</td>
                        <td><strong>${safeDate}</strong></td>
                    </tr>
                    <tr>
                        <td class="label">اصرفوا إلى / البيان:</td>
                        <td colspan="3"><strong style="font-size:14px; color:#1D4ED8;">${safeTitle}</strong></td>
                    </tr>
                    <tr>
                        <td class="label">المبلغ المصروف:</td>
                        <td colspan="3">
                            <div class="amount-highlight">
                                ${parseFloat(exp.amount).toFixed(3)}${OMR_SYM_HTML}
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td class="label">طريقة ومصدر الصرف:</td>
                        <td>${paySourceText}</td>
                        <td class="label">رقم الإيصال / المرجع:</td>
                        <td>${safeRef}</td>
                    </tr>
                    <tr>
                        <td class="label">الجهة / الفرع المستفيد:</td>
                        <td><strong>${safeEntity}</strong></td>
                        <td class="label">المسؤول عن الصرف:</td>
                        <td>${safeUser}</td>
                    </tr>
                    ${safeNotes ? `
                    <tr>
                        <td class="label">ملاحظات وشروط:</td>
                        <td colspan="3" style="color:#555;">${safeNotes}</td>
                    </tr>` : ''}
                </table>

                <div class="signatures-grid">
                    <div class="sig-col">
                        توقيع المستلم:<br><br>
                        ..........................................
                    </div>
                    <div class="sig-col">
                        توقيع المحاسب / إعداد:<br><br>
                        ..........................................
                    </div>
                    <div class="sig-col">
                        اعتماد المدير التنفيذي:<br><br>
                        ..........................................
                    </div>
                </div>
            </div>
        </body>
        </html>
    `;

    printWindow.document.write(docContent);
    let scriptInject = printWindow.document.createElement('script');
    scriptInject.text = "window.onload = function() { setTimeout(function() { window.print(); }, 300); };";
    printWindow.document.head.appendChild(scriptInject);
    printWindow.document.close();
}

document.addEventListener("DOMContentLoaded", function() {
    const cupToggle = document.getElementById("cupToggle");

    if (cupToggle) {
        cupToggle.addEventListener("click", function(e) {
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }

    // 🏦 ضبط حالة إظهار/إخفاء حقل الحساب البنكي عند تحميل الصفحة أول مرة لتطابق القيمة المختارة افتراضياً
    const mainPaySource = document.getElementById('form_expense_payment_source');
    if (mainPaySource) {
        toggleBankAccountFieldVisibility(mainPaySource.value, 'bankAccountFieldWrapper');
    }
    document.querySelectorAll('[id^="payrollBankWrapper_"]').forEach(function(wrapper) {
        const row = wrapper.closest('form');
        const sel = row ? row.querySelector('select[name="payment_source"]') : null;
        if (sel) { toggleBankAccountFieldVisibility(sel.value, wrapper.id); }
    });
});
</script>
</body>
</html>