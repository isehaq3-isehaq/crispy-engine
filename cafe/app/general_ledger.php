<?php
// general_ledger.php
// نظام حساب الأستاذ العام المركزي والتحويلات المالية للشركة - خاص بالمدير التنفيذي حصرياً - شاي سيّار

session_start();

// 🔒 حظر الوصول الصارم والتأكد من صلاحية المدير التنفيذي حصرياً
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'executive' && !cafe_page_allowed('general_ledger'))) {
    header("Location: login.php");
    exit;
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات المالية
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

$success_message = '';
$error_message = '';

// 🏗️ تأسيس جدول تحويلات السيولة والأرباح
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_transfers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            from_branch_id INT NOT NULL,
            amount DECIMAL(10,3) NOT NULL,
            transfer_date DATE NOT NULL,
            notes VARCHAR(255) NULL,
            transferred_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    } catch (\Exception $e) {
        error_log("Ledger Init Error: " . $e->getMessage());
    }
}

// 🛠️ معالجة إدراج عملية تحويل أرباح جديدة (محصنة مالياً وأمنياً)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_transfer_to_hq'])) {
    // 🛡️ التحقق من رمز الـ CSRF
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_message = "خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.";
    } else {
        $from_branch_id = intval($_POST['from_branch_id'] ?? 0);
        $amount         = floatval($_POST['transfer_amount'] ?? 0);
        $transfer_date  = $_POST['transfer_date'] ?? date('Y-m-d');
        $notes          = trim($_POST['notes'] ?? '');

        if ($from_branch_id > 0 && $amount > 0) {
            try {
                if (isset($pdo)) {
                    // 1. التحقق من وجود الفرع فعلياً في النظام
                    $stmtCheckBr = $pdo->prepare("SELECT COUNT(*) FROM branches WHERE id = ?");
                    $stmtCheckBr->execute([$from_branch_id]);
                    if ($stmtCheckBr->fetchColumn() == 0) {
                        throw new \Exception("INVALID_BRANCH");
                    }

                    // 2. التحقق المالي من رصيد الفرع قبل التحويل لمنع الرصيد السالب
                    $stmtSales = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM orders_payments WHERE branch_id = ?");
                    $stmtSales->execute([$from_branch_id]);
                    $branch_total_sales = floatval($stmtSales->fetchColumn());

                    $stmtTrans = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM branch_transfers WHERE from_branch_id = ?");
                    $stmtTrans->execute([$from_branch_id]);
                    $transfers_already_sent = floatval($stmtTrans->fetchColumn());

                    $stmtOpExp = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM branch_expenses WHERE branch_id = ?");
                    $stmtOpExp->execute([$from_branch_id]);
                    $branch_expenses_total = floatval($stmtOpExp->fetchColumn());

                    // احتساب الرصيد المتاح للفرع
                    $current_available_balance = $branch_total_sales - $branch_expenses_total - $transfers_already_sent;

                    if ($amount > $current_available_balance) {
                        $error_message = "عذراً، المبلغ المطلوب تحويله (" . number_format($amount, 3) . ") يتجاوز الرصيد الفعلي المتاح بالفرع المختار (" . number_format($current_available_balance, 3) . ")!";
                    } else {
                        // إتمام التحويل بسلام
                        $stmt = $pdo->prepare("INSERT INTO branch_transfers (from_branch_id, amount, transfer_date, notes, transferred_by) VALUES (?, ?, ?, ?, ?)");
                        $stmt->execute([$from_branch_id, $amount, $transfer_date, $notes, $_SESSION['user_id']]);
                        $success_message = "🏛️ تم تسجيل ونقل المبالغ والأرباح إلى حساب الشركة الرئيسي بنجاح تام!";
                    }
                }
            } catch (\Exception $e) {
                error_log("Transfer Error: " . $e->getMessage());
                if ($e->getMessage() === "INVALID_BRANCH") {
                    $error_message = "الفرع المحدد غير موجود أو مسجل بنظام الشركة.";
                } else {
                    $error_message = "حدث خطأ في النظام أثناء تسجيل تحويل الأرباح.";
                }
            }
        } else {
            $error_message = "الرجاء اختيار الفرع وإدخال المبلغ المراد تحويله بشكل صحيح (أكبر من صفر).";
        }
    }
}

// 🗓️ الفلاتر الزمنية واختيار الفرع
$current_month = date('Y-m');
$start_date     = $_GET['start_date'] ?? $current_month . '-01';
$end_date       = $_GET['end_date'] ?? date('Y-m-t');
$target_branch  = intval($_GET['target_branch'] ?? 0); // 0 تعني كافة الفروع

$branches_list = [];
$branch_summaries = [];
$company_hq_summary = [
    'total_pos_sales' => 0.000,
    'total_loyalty_covered' => 0.000,
    'total_purchases' => 0.000,
    'total_operating_expenses' => 0.000, 
    'total_transfers_received' => 0.000,
    'net_company_cash' => 0.000
];

$hq_direct_expenses = 0.000;

if (isset($pdo)) {
    try {
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
            error_log("Branches Fetch Error: " . $e->getMessage());
        }

        // 📊 تجميع الحسابات الملخصة لكل فرع
        foreach ($branches_list as $b) {
            $b_id = $b['id'];
            if ($target_branch > 0 && $target_branch != $b_id) {
                continue;
            }

            // 1. مبيعات واستبدالات الفرع
            $stmtSales = $pdo->prepare("SELECT 
                                            COALESCE(SUM(total_amount), 0.000) AS total_sales,
                                            COALESCE(SUM(wallet_deduction), 0.000) AS total_loyalty
                                        FROM orders_payments 
                                        WHERE branch_id = ? AND DATE(created_at) BETWEEN ? AND ?");
            $stmtSales->execute([$b_id, $start_date, $end_date]);
            $sData = $stmtSales->fetch(PDO::FETCH_ASSOC);

            // 2. التحويلات الصادرة من الفرع
            $stmtTrans = $pdo->prepare("SELECT COALESCE(SUM(amount), 0.000) FROM branch_transfers WHERE from_branch_id = ? AND transfer_date BETWEEN ? AND ?");
            $stmtTrans->execute([$b_id, $start_date, $end_date]);
            $transfers_sent = floatval($stmtTrans->fetchColumn());

            // 3. المصاريف التشغيلية والرواتب المسددة للفرع
            $stmtOpExp = $pdo->prepare("SELECT COALESCE(SUM(amount), 0.000) FROM branch_expenses WHERE branch_id = ? AND expense_date BETWEEN ? AND ?");
            $stmtOpExp->execute([$b_id, $start_date, $end_date]);
            $branch_op_exp = floatval($stmtOpExp->fetchColumn());

            $branch_sales = floatval($sData['total_sales']);
            $branch_loyalty = floatval($sData['total_loyalty']);

            $branch_summaries[$b_id] = [
                'branch_name' => $b['branch_name'],
                'total_sales' => $branch_sales,
                'loyalty_discount' => $branch_loyalty,
                'operating_expenses' => $branch_op_exp,
                'transfers_sent' => $transfers_sent,
                'net_branch_balance' => ($branch_sales - $branch_op_exp - $transfers_sent)
            ];

            // تراكمي الحسابات للمؤسسة المركزية (HQ)
            $company_hq_summary['total_pos_sales'] += $branch_sales;
            $company_hq_summary['total_loyalty_covered'] += $branch_loyalty;
            $company_hq_summary['total_transfers_received'] += $transfers_sent;
            $company_hq_summary['total_operating_expenses'] += $branch_op_exp;
        }

        // 🎯 ضبط الفلاتر: المشتريات ومصاريف الإدارة لا تظهر إلا عند استعراض "كافة الفروع" لعدم التداخل
        if ($target_branch == 0) {
            // 4. مصاريف الإدارة العامة المباشرة (branch_id = 0)
            $stmtHqExp = $pdo->prepare("SELECT COALESCE(SUM(amount), 0.000) FROM branch_expenses WHERE branch_id = 0 AND expense_date BETWEEN ? AND ?");
            $stmtHqExp->execute([$start_date, $end_date]);
            $hq_direct_expenses = floatval($stmtHqExp->fetchColumn());
            $company_hq_summary['total_operating_expenses'] += $hq_direct_expenses;

            // 5. المشتريات العامة المعتمدة للمؤسسة
            $stmtPur = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0.000) FROM purchases WHERE invoice_date BETWEEN ? AND ?");
            $stmtPur->execute([$start_date, $end_date]);
            $company_hq_summary['total_purchases'] = floatval($stmtPur->fetchColumn());
        }

        // الصافي النهائي للسيولة النقدية بحساب الشركة المركزي (الخزنة الفعلية)
        $company_hq_summary['net_company_cash'] = $company_hq_summary['total_transfers_received'] - $company_hq_summary['total_purchases'] - $hq_direct_expenses;

    } catch (\Exception $e) {
        error_log("Ledger Metrics Fetch Error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - حساب الأستاذ العام الملخص وحساب الشركة</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { 
            --gl-outer: #0E121A; --gl-main: #EFEBE3; --gl-card: #FFFFFF; 
            --gl-red: #B82929; --gl-green: #0F754C; --gl-blue: #1D4ED8; --gl-orange: #D97706; 
            --gl-text: #222222; --gl-border: #E2E8F0; 
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--gl-outer); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .content-area { background-color: var(--gl-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        @media (min-width: 992px) { body.sidebar-show .content-area { right: 240px; width: calc(100% - 240px); } }

        .header-title-row { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .brand-title { color: var(--gl-red); font-size: 24px; font-weight: 700; margin: 0; }

        .cup-toggle-btn { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); border: 1px solid rgba(184, 41, 41, 0.15); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }

        .filter-card { background: white; padding: 20px; border-radius: 16px; border: 1px solid var(--gl-border); margin-bottom: 25px; }
        .filter-grid { display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end; }
        .filter-item { display: flex; flex-direction: column; gap: 5px; flex: 1; min-width: 160px; }
        .filter-item label { font-size: 11px; font-weight: bold; color: #444; }
        .filter-item input, .filter-item select { padding: 10px; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 13px; font-weight: bold; outline: none; }
        .btn-submit-filter { background: var(--gl-red); color: white; border: none; padding: 11px 22px; border-radius: 8px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .kpi-box { background: white; padding: 18px; border-radius: 14px; border: 1px solid var(--gl-border); border-right: 5px solid var(--gl-blue); }
        .kpi-box h4 { font-size: 11px; color: #666; margin-bottom: 6px; }
        .kpi-box .val { font-size: 17px; font-weight: bold; color: var(--gl-text); }

        .section-card { background: white; padding: 20px; border-radius: 16px; border: 1px solid var(--gl-border); margin-bottom: 25px; }
        .table-responsive { width: 100%; overflow-x: auto; margin-top: 15px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 12px; border: 1px solid var(--gl-border); text-align: right; }
        th { background: #F1ECE4; color: var(--gl-text); font-weight: bold; }
        
        .btn-print { background: var(--gl-text); color: white; border: none; padding: 10px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        .btn-transfer { background: var(--gl-green); color: white; border: none; padding: 10px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000000; display: none; justify-content: center; align-items: center; backdrop-filter: blur(4px); }
        .modal-card { background: white; width: 90%; max-width: 500px; border-radius: 20px; padding: 25px; text-align: right; }

        .omr-official-svg-icon {
            height: 1.25em !important; width: auto !important; vertical-align: middle !important; margin-left: 3px !important; display: inline-block !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }
    </style>
</head>
<body>

<!-- 🏛️ [مودال تحويل الأرباح والسيولة من فرع لحساب الشركة الرئيسي المحصن] -->
<div class="modal-overlay" id="transferToHqModal">
    <div class="modal-card">
        <h3 style="color:var(--gl-red); margin-bottom:15px; border-bottom:1px dashed #DDD; padding-bottom:8px;">
            <i class="bi bi-bank2"></i> تحويل أرباح وسيولة من فرع إلى حساب الشركة الرئيسي
        </h3>
        <form method="POST" action="general_ledger.php">
            <input type="hidden" name="action_transfer_to_hq" value="1">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            
            <div style="margin-bottom:12px;">
                <label style="font-size:12px; font-weight:bold; display:block; margin-bottom:4px;">اختر الفرع المُحوّل منه:</label>
                <select name="from_branch_id" style="width:100%; padding:10px; border:1px solid #CBD5E1; border-radius:8px; font-weight:bold;" required>
                    <option value="">-- اختر الفرع --</option>
                    <?php foreach ($branches_list as $b): ?>
                        <option value="<?php echo $b['id']; ?>">📍 <?php echo htmlspecialchars($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="margin-bottom:12px;">
                <label style="font-size:12px; font-weight:bold; display:block; margin-bottom:4px;">المبلغ المحوّل لحساب الشركة (<?php echo get_omr_symbol(); ?>):</label>
                <input type="number" step="0.001" name="transfer_amount" placeholder="0.000" style="width:100%; padding:10px; border:1px solid #CBD5E1; border-radius:8px; font-weight:bold;" required>
            </div>

            <div style="margin-bottom:12px;">
                <label style="font-size:12px; font-weight:bold; display:block; margin-bottom:4px;">تاريخ التحويل:</label>
                <input type="date" name="transfer_date" value="<?php echo date('Y-m-d'); ?>" style="width:100%; padding:10px; border:1px solid #CBD5E1; border-radius:8px;" required>
            </div>

            <div style="margin-bottom:15px;">
                <label style="font-size:12px; font-weight:bold; display:block; margin-bottom:4px;">ملاحظات / أرقام الإيداع البنكي:</label>
                <input type="text" name="notes" placeholder="مثال: تحويل أرباح الوردية لحساب الشركة ببنك مسقط..." style="width:100%; padding:10px; border:1px solid #CBD5E1; border-radius:8px;">
            </div>

            <div style="display:flex; gap:10px;">
                <button type="submit" class="btn-transfer" style="flex:1; justify-content:center;">حفظ واعتماد التحويل 🏛️</button>
                <button type="button" class="btn-print" style="background:#666;" onclick="document.getElementById('transferToHqModal').style.display='none'">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<div class="page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <div class="header-title-row">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div class="cup-toggle-btn" id="cupToggle" title="القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color: var(--gl-red); font-size: 20px;"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 class="brand-title">حساب الأستاذ العام الملخص (General Ledger)</h1>
                    <p style="font-size:12px; color:#666; margin-top:2px;">الرصد المالي الموحد وحساب الشركة الرئيسي - خاص بالمدير التنفيذي</p>
                </div>
            </div>
            <div style="display:flex; gap:8px;">
                <button type="button" class="btn-transfer" onclick="document.getElementById('transferToHqModal').style.display='flex'"><i class="bi bi-bank2"></i> تحويل أرباح فرع للشركة 🏛️</button>
                <button type="button" class="btn-print" onclick="executeSummarizedLedgerPrint()"><i class="bi bi-printer-fill"></i> طباعة الكشف الملخص 🖨️</button>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div style="background:#D1FAE5; color:var(--gl-green); padding:12px; border-radius:8px; margin-bottom:20px; font-weight:bold; border:1px solid #A7F3D0;"><i class="bi bi-check-circle-fill"></i> <?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div style="background:#FEE2E2; color:var(--gl-red); padding:12px; border-radius:8px; margin-bottom:20px; font-weight:bold; border:1px solid #FCA5A5;"><i class="bi bi-exclamation-triangle-fill"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <!-- 🔍 كرت الفلترة المتقدمة -->
        <div class="filter-card">
            <form method="GET" action="general_ledger.php" class="filter-grid">
                <div class="filter-item">
                    <label>من تاريخ:</label>
                    <input type="date" name="start_date" id="glStartDate" value="<?php echo htmlspecialchars($start_date); ?>">
                </div>
                <div class="filter-item">
                    <label>إلى تاريخ:</label>
                    <input type="date" name="end_date" id="glEndDate" value="<?php echo htmlspecialchars($end_date); ?>">
                </div>
                <div class="filter-item">
                    <label>عرض فرع معين أو كافة الفروع:</label>
                    <select name="target_branch">
                        <option value="0" <?php echo $target_branch === 0 ? 'selected' : ''; ?>>🌐 كافة الفروع والحساب المركزي</option>
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo $b['id']; ?>" <?php echo $target_branch == $b['id'] ? 'selected' : ''; ?>>📍 <?php echo htmlspecialchars($b['branch_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn-submit-filter"><i class="bi bi-search"></i> استخلاص الميزانية الملخصة</button>
            </form>
        </div>

        <!-- 📊 كروت مؤشرات حساب الشركة الرئيسي والسيولة المركزية -->
        <div class="kpi-grid">
            <div class="kpi-box" style="border-right-color: var(--gl-green);">
                <h4>إجمالي مبيعات الفروع</h4>
                <div class="val" style="color:var(--gl-green);"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_pos_sales'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: var(--gl-blue);">
                <h4>السيولة المحولة للشركة</h4>
                <div class="val" style="color:var(--gl-blue);"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_transfers_received'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: var(--gl-orange);">
                <h4>المصاريف التشغيلية</h4>
                <div class="val" style="color:var(--gl-orange);"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_operating_expenses'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: var(--gl-red);">
                <h4>مصروف المشتريات</h4>
                <div class="val" style="color:var(--gl-red);"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_purchases'], 3); ?></div>
            </div>
            <!-- 💰 مؤشر صافي سيولة الشركة الفعلي -->
            <div class="kpi-box" style="border-right-color: #8B5CF6; background-color:#F5F3FF;">
                <h4 style="color:#5B21B6;"><i class="bi bi-safe2-fill"></i> صافي سيولة الشركة (الخزنة)</h4>
                <div class="val" style="color:#6D28D9; font-size:20px;"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['net_company_cash'], 3); ?></div>
            </div>
        </div>

        <!-- 📜 جدول كشف الأستاذ العام الملخص حسب الفروع -->
        <div class="section-card">
            <h3 style="font-size:15px; color:var(--gl-red); border-bottom:1px dashed #DDD; padding-bottom:8px; margin-bottom:15px;">
                <i class="bi bi-journal-check"></i> ملخص حركة الحسابات لكل فرع والتحويلات المباشرة لـ حساب الشركة
            </h3>
            <div class="table-responsive">
                <table id="printableGlSummarizedTable">
                    <thead>
                        <tr>
                            <th>الفرع / الحساب</th>
                            <th>إجمالي مبيعات الفرع</th>
                            <th>خصومات الولاء والمحفظة</th>
                            <th>المصاريف التشغيلية والرواتب</th>
                            <th>المبالغ المحولة لحساب الشركة</th>
                            <th>المتبقي بخزينة الفرع</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($branch_summaries)): ?>
                            <tr><td colspan="6" style="text-align:center; padding:20px; color:#888;">لا توجد بيانات مسجلة لهذه الفترة.</td></tr>
                        <?php else: ?>
                            <?php foreach ($branch_summaries as $b_id => $bs): ?>
                                <tr>
                                    <td><strong>📍 <?php echo htmlspecialchars($bs['branch_name']); ?></strong></td>
                                    <td style="color:var(--gl-green); font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($bs['total_sales'], 3); ?></td>
                                    <td style="color:var(--gl-orange); font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($bs['loyalty_discount'], 3); ?></td>
                                    <td style="color:var(--gl-red); font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($bs['operating_expenses'], 3); ?></td>
                                    <td style="color:var(--gl-blue); font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($bs['transfers_sent'], 3); ?></td>
                                    <td style="font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($bs['net_branch_balance'], 3); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot style="background:#FAF8F4; font-weight:bold;">
                        <tr>
                            <td>👑 إجمالي حساب الشركة الرئيسي (HQ):</td>
                            <td><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_pos_sales'], 3); ?></td>
                            <td><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_loyalty_covered'], 3); ?></td>
                            <td><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_operating_expenses'], 3); ?></td>
                            <td><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['total_transfers_received'], 3); ?></td>
                            <td style="color:#6D28D9;"><?php echo get_omr_symbol() . ' ' . number_format($company_hq_summary['net_company_cash'], 3); ?> (صافي السيولة)</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function executeSummarizedLedgerPrint() {
    const sDate = document.getElementById('glStartDate').value;
    const eDate = document.getElementById('glEndDate').value;
    const cleanLogoPath = window.CAFE_OWN_LOGO === false ? '' : new URL('logo_cup.png', window.location.href).href;
    const tableHtml = document.getElementById('printableGlSummarizedTable').outerHTML;

    const printWindow = window.open('', '_blank', 'width=1000,height=800');
    
    let docContent = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <title>كشف حساب الأستاذ العام الملخص - شاي سيار</title>
            <style>
                * { box-sizing: border-box; font-family: 'Tajawal', sans-serif; }
                body { padding: 30px; color: #222; background: #fff; direction: rtl; text-align: right; }
                .print-header-container { border-bottom: 4px double #B82929; padding-bottom: 15px; margin-bottom: 25px; width: 100%; }
                .top-meta-grid { display: table; width: 100%; text-align: center; }
                .meta-column { display: table-cell; width: 33.33%; vertical-align: middle; font-size: 11px; color: #333; line-height: 1.6; }
                .logo-column { display: table-cell; width: 33.33%; vertical-align: middle; text-align: center; }
                .logo-circle { width: 65px; height: 65px; display: inline-block; object-fit: contain; }
                .brand-main-title { font-size: 24px; font-weight: 700; color: #B82929; margin-top: 5px; }
                .report-badge-title { text-align: center; font-size: 15px; font-weight: bold; background: #F5F4F0; padding: 10px; border-radius: 6px; margin-bottom: 20px; color: #222; border: 1px solid #CBD5E0; }
                table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; }
                th { background-color: #ECEAE4; color: #222; padding: 10px; border: 1px solid #A0AEC0; font-weight: 700; text-align: right; }
                td { padding: 10px; border: 1px solid #CBD5E0; text-align: right; vertical-align: middle; }
                tfoot tr td { background-color: #F8FAFC; }
            </style>
        </head>
        <body>
            <div class="print-header-container">
                <div class="top-meta-grid">
                    <div class="meta-column" style="text-align: right;">
                        <div><strong>شاي سيّار - الإدارة العامة للشركة</strong></div>
                        <div>رقم السجل التجاري: CR 1490234</div>
                        <div>الرقم الضريبي: VAT 80923412</div>
                    </div>
                    <div class="logo-column">
                        <img src="${cleanLogoPath}" class="logo-circle" onerror="this.style.display='none';">
                        <div class="brand-main-title">شاي سيّار</div>
                    </div>
                    <div class="meta-column" style="text-align: left; direction: ltr;">
                        <div><strong>SAYYAR TEA - Head Office</strong></div>
                        <div>Commercial Reg: CR 1490234</div>
                        <div>VAT Number: VAT 80923412</div>
                    </div>
                </div>
            </div>
            
            <div class="report-badge-title">📋 ملخص حساب الأستاذ العام وتحويلات الفروع والمصاريف <br> <span style="font-size:11px; font-weight:normal;">الفترة المالية: من (${sDate}) إلى (${eDate})</span></div>
            
            ${tableHtml}
            
            <div style="margin-top: 60px; display: table; width: 100%; font-size: 12px; font-weight: bold;">
                <div style="display: table-cell; width: 50%; text-align: right;">توقيع المحاسب الرئيسي: ........................</div>
                <div style="display: table-cell; width: 50%; text-align: left;">اعتماد المدير التنفيذي لـ شاي سيّار: ........................</div>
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
    document.body.classList.remove("sidebar-show");
    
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