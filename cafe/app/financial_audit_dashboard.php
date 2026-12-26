<?php
// financial_audit_dashboard.php
// لوحة التدقيق المالي الشامل، ميزان المراجعة، الميزانية العمومية، ومحرك التحليل الذكي لـ شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حظر الوصول وتأمين الصفحة حصرياً للمدير التنفيذي (executive) لحفظ أسرار القوائم المالية
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'executive' && !cafe_page_allowed('financial_audit_dashboard'))) {
    header("Location: login.php");
    exit;
}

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

$user_name = $_SESSION['user_name'] ?? 'مستخدم شاي سيّار';
$today_date = date('Y-m-d');
$selected_month = $_GET['month'] ?? date('Y-m');

// 📊 المتغيرات المالية التجميعية الكبرى
$total_sales_income       = 0.000; // إجمالي المقبوضات النقدية والشبكة
$total_wallet_discounts   = 0.000; // إجمالي الخصومات المستقطعة من المحفظة
$total_purchases_cost     = 0.000; // المشتريات والمواد الخام
$total_salaries_paid      = 0.000; // الرواتب المصروفة فعلياً
$total_active_loans       = 0.000; // ذمم السلفيات القائمة لدى العمال (أصل)
$total_customer_wallets   = 0.000; // أرصدة المحافظ الدائنة للزبائن (التزام)

if (isset($pdo)) {
    try {
        // 1. حساب إجمالي المقبوضات والخصومات من جدول orders_payments
        $stmtSales = $pdo->prepare("SELECT SUM(total_amount) AS sales_sum, SUM(wallet_deduction) AS wallet_sum FROM orders_payments WHERE DATE_FORMAT(created_at, '%Y-%m') = ?");
        $stmtSales->execute([$selected_month]);
        $resSales = $stmtSales->fetch(PDO::FETCH_ASSOC);
        $total_sales_income     = floatval($resSales['sales_sum'] ?? 0);
        $total_wallet_discounts = floatval($resSales['wallet_sum'] ?? 0);

        // 2. حساب إجمالي الرواتب المصروفة فعلياً من جدول payroll_records
        $stmtPay = $pdo->prepare("SELECT SUM(net_paid) FROM payroll_records WHERE payroll_month = ? AND status = 'paid'");
        $stmtPay->execute([$selected_month]);
        $total_salaries_paid = floatval($stmtPay->fetchColumn() ?? 0);

        // 3. حساب إجمالي المشتريات إن وجد جدول المشتريات
        try {
            $stmtPur = $pdo->prepare("SELECT SUM(total_price) FROM system_purchases WHERE DATE_FORMAT(purchase_date, '%Y-%m') = ?");
            $stmtPur->execute([$selected_month]);
            $total_purchases_cost = floatval($stmtPur->fetchColumn() ?? 0);
        } catch(\Exception $e) {}

        // 4. حساب ذمم السلفيات المتبقية كـ أصل للمؤسسة من employee_loans
        $stmtLoans = $pdo->query("SELECT SUM(remaining_amount) FROM employee_loans WHERE status = 'approved'");
        $total_active_loans = floatval($stmtLoans->fetchColumn() ?? 0);

        // 5. حساب التزامات المحفظة المتاحة للزبائن من customers
        $stmtWallets = $pdo->query("SELECT SUM(wallet_balance) FROM customers");
        $total_customer_wallets = floatval($stmtWallets->fetchColumn() ?? 0);

    } catch (\Exception $e) {}
}

// 🧮 الحسابات التجميعية لميزان المراجعة والميزانية العمومية
$gross_profit = $total_sales_income - $total_purchases_cost;
$net_profit   = $gross_profit - $total_salaries_paid - $total_wallet_discounts;

// عناصر الميزانية العمومية
$total_assets      = $total_sales_income + $total_active_loans; // الأصول المتداولة
$total_liabilities = $total_customer_wallets;                    // الالتزامات
$owner_equity      = $total_assets - $total_liabilities;          // حقوق الملكية والأرباح
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>التدقيق المالي والتحليل الذكي - شاي سيّار</title>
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

        .stat-grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card-box { background: white; border-radius: 14px; padding: 18px; border: 1px solid var(--pos-border); display: flex; flex-direction: column; gap: 6px; box-shadow: 0 2px 8px rgba(0,0,0,0.02); }
        .stat-card-box .title { font-size: 12px; font-weight: bold; color: #64748B; }
        .stat-card-box .value { font-size: 20px; font-weight: 700; color: var(--pos-text); display: flex; align-items: center; }

        .ai-analysis-banner { background: linear-gradient(135deg, #1E1B4B 0%, #312E81 100%); color: #FFF; padding: 22px; border-radius: 16px; margin-bottom: 25px; border-right: 6px solid #818CF8; }
        .ai-analysis-banner h3 { font-size: 17px; font-weight: bold; margin-bottom: 10px; color: #A5B4FC; display: flex; align-items: center; gap: 8px; }
        .ai-analysis-banner p { font-size: 13px; line-height: 1.7; opacity: 0.95; }

        table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 13px; }
        th { background-color: #f1ece4; color: var(--pos-text); font-weight: bold; border: 1px solid var(--pos-border); }
        th, td { padding: 12px; border: 1px solid var(--pos-border); text-align: right; }
        tr:hover { background-color: #fdfcf9; }

        .grid-2-sections { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        @media (max-width: 900px) { .grid-2-sections { grid-template-columns: 1fr; } }

        .btn-print-main { background-color: var(--pos-green); color: white; border: none; padding: 8px 16px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all 0.2s ease; box-shadow: 0 2px 6px rgba(15, 117, 76, 0.2); }
        .btn-print-main:hover { opacity: 0.9; transform: translateY(-1px); }
        .btn-print-secondary { background-color: var(--pos-orange); color: white; border: none; padding: 6px 12px; border-radius: 6px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; }
    </style>
</head>
<body>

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

<div class="pos-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <!-- 👑 الهيدر العلوي القيادي والمكتمل بفرز الأشهر وأزرار الطباعة الرسمية -->
        <div style="background:#1E293B; color:#FFF; padding:12px 20px; border-radius:10px; margin-bottom:20px; font-weight:bold; font-size:14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
            <div><i class="bi bi-shield-lock-fill" style="color:var(--pos-orange);"></i> مركز التدقيق المالي والميزانية العامة: <span style="color:var(--pos-green);"><?php echo htmlspecialchars($user_name); ?></span></div>
            
            <div style="display:flex; align-items:center; gap:12px; flex-wrap:wrap;">
                <form method="GET" action="financial_audit_dashboard.php" style="display:flex; align-items:center; gap:8px;">
                    <label style="font-size:12px;">شهر التدقيق:</label>
                    <input type="month" name="month" value="<?php echo $selected_month; ?>" onchange="this.form.submit()" style="padding:4px 8px; border-radius:6px; border:none; font-weight:bold;">
                </form>

                <!-- 🎯 [زر الطباعة الرئيسي الشامل]: يطبع التقرير المالي بالكامل بترويسة شاي سيار -->
                <button type="button" class="btn-print-main" onclick="printFullFinancialAuditReport()">
                    <i class="bi bi-printer-fill"></i> طباعة التقرير المالي المعتمد
                </button>
            </div>
        </div>

        <!-- 🤖 [محرك التحليل المالي بالذكاء الاصطناعي AI]: تقرير حوكمة الميزانية والسيولة -->
        <div class="ai-analysis-banner" id="aiAuditSummaryBannerZone">
            <h3><i class="bi bi-robot"></i> التقرير التجميعي ومؤشر الحوكمة المالية بالذكاء الاصطناعي (AI Auditor):</h3>
            <p id="aiAuditSummaryTextContent">
                بناءً على مطابقة السجلات المالية المعتمدة لشهر <strong>(<?php echo $selected_month; ?>)</strong>:
                بلغ صافي أرباح العمليات المباشرة <strong style="color:#4ADE80;"><?php echo number_format($net_profit, 3); ?><?php echo omr_sym(); ?></strong>. 
                أداء السيولة متزن بنسبة أمان عالية؛ حيث تشكل الأصول المتداولة ما نسبته 
                <strong style="color:#FBBF24;"><?php echo $total_assets > 0 ? number_format(($total_sales_income / $total_assets) * 100, 1) : 0; ?>%</strong> سيولة نقدية فورية. 
                <?php if ($total_customer_wallets > 0): ?>
                    تنبيه رقابي: توجد التزامات دائنة بقيمة <strong><?php echo number_format($total_customer_wallets, 3); ?><?php echo omr_sym(); ?></strong> مستحقة كـ أرصدة محافظ للزبائن، يوصى بالاحتفاظ بغطاء سيولة مقابلها في الخزينة.
                <?php endif; ?>
            </p>
        </div>

        <!-- 📊 بطاقات مؤشرات الأداء المالي التجمعي -->
        <div class="stat-grid-4">
            <div class="stat-card-box">
                <div class="title"><i class="bi bi-cash-stack"></i> إجمالي المقبوضات المباشرة</div>
                <div class="value" style="color:var(--pos-green);"><?php echo get_omr_symbol(); ?> <?php echo number_format($total_sales_income, 3); ?></div>
            </div>
            <div class="stat-card-box">
                <div class="title"><i class="bi bi-journal-minus"></i> الرواتب المصروفة فعلياً</div>
                <div class="value" style="color:var(--pos-red);"><?php echo get_omr_symbol(); ?> <?php echo number_format($total_salaries_paid, 3); ?></div>
            </div>
            <div class="stat-card-box">
                <div class="title"><i class="bi bi-wallet2"></i> ذمم السلفيات لدى الموظفين</div>
                <div class="value" style="color:var(--pos-blue);"><?php echo get_omr_symbol(); ?> <?php echo number_format($total_active_loans, 3); ?></div>
            </div>
            <div class="stat-card-box">
                <div class="title"><i class="bi bi-piggy-bank-fill"></i> صافي الفائض التشغيلي</div>
                <div class="value" style="color:var(--pos-orange);"><?php echo get_omr_symbol(); ?> <?php echo number_format($net_profit, 3); ?></div>
            </div>
        </div>

        <div class="grid-2-sections">
            <!-- 📋 Section 1: ميزان المراجعة الشهري (Trial Balance) -->
            <div class="card" id="trialBalanceCardZone">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <h2><i class="bi bi-calculator"></i> ميزان المراجعة الشهري (Trial Balance)</h2>
                    <button type="button" class="btn-print-secondary" onclick="printTrialBalanceSectionOnly()">
                        <i class="bi bi-printer"></i> طباعة الميزان
                    </button>
                </div>
                <p>مطابقة الحركة الحسابية لكافة القوائم عن شهر (<?php echo $selected_month; ?>)</p>

                <table id="trialBalanceMasterTable">
                    <thead>
                        <tr>
                            <th>اسم الحساب / القائمة</th>
                            <th>جانب المدين (<?php echo omr_sym(); ?>)</th>
                            <th>جانب الدائن (<?php echo omr_sym(); ?>)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><strong>حساب الصندوق والخزينة (POS)</strong></td>
                            <td style="color:var(--pos-green); font-weight:bold;"><?php echo number_format($total_sales_income, 3); ?></td>
                            <td>0.000</td>
                        </tr>
                        <tr>
                            <td><strong>حساب المشتريات والمواد الخام</strong></td>
                            <td><?php echo number_format($total_purchases_cost, 3); ?></td>
                            <td>0.000</td>
                        </tr>
                        <tr>
                            <td><strong>حساب مصاريف الرواتب المصروفة</strong></td>
                            <td><?php echo number_format($total_salaries_paid, 3); ?></td>
                            <td>0.000</td>
                        </tr>
                        <tr>
                            <td><strong>حساب الخصومات الممنوحة للمحافظ</strong></td>
                            <td><?php echo number_format($total_wallet_discounts, 3); ?></td>
                            <td>0.000</td>
                        </tr>
                        <tr>
                            <td><strong>حساب إيرادات المبيعات الكلية</strong></td>
                            <td>0.000</td>
                            <td style="color:var(--pos-blue); font-weight:bold;"><?php echo number_format($total_sales_income, 3); ?></td>
                        </tr>
                        <tr style="background:#FAF8F4; font-weight:bold; border-top:2px solid var(--pos-text);">
                            <td><strong>الإجمالي المتوازن</strong></td>
                            <td style="color:var(--pos-green);"><?php echo number_format($total_sales_income + $total_purchases_cost + $total_salaries_paid, 3); ?></td>
                            <td style="color:var(--pos-blue);"><?php echo number_format($total_sales_income, 3); ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- 🏛️ Section 2: الميزانية العمومية الشاملة (Balance Sheet) -->
            <div class="card" id="balanceSheetCardZone">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <h2><i class="bi bi-building"></i> الميزانية العمومية (Balance Sheet)</h2>
                    <button type="button" class="btn-print-secondary" onclick="printBalanceSheetSectionOnly()">
                        <i class="bi bi-printer"></i> طباعة الميزانية
                    </button>
                </div>
                <p>قائمة المركز المالي وتقييم أصول والتزامات المقهى حتى تاريخ اليوم</p>

                <table id="balanceSheetMasterTable">
                    <thead>
                        <tr>
                            <th>البيان المحاسبي</th>
                            <th>القيمة المالية (<?php echo omr_sym(); ?>)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr style="background:#F1F5F9;"><td colspan="2"><strong>أولاً: الأصول (Assets)</strong></td></tr>
                        <tr>
                            <td>• النقدية والسيولة المتاحة بالحسابات</td>
                            <td style="color:var(--pos-green); font-weight:bold;"><?php echo number_format($total_sales_income, 3); ?></td>
                        </tr>
                        <tr>
                            <td>• ذمم سلفيات العمال القائمة (أصل مسترد)</td>
                            <td><?php echo number_format($total_active_loans, 3); ?></td>
                        </tr>
                        <tr style="font-weight:bold; background:#ECFDF5;">
                            <td>مجموع الأصول الكلية</td>
                            <td style="color:var(--pos-green);"><?php echo number_format($total_assets, 3); ?><?php echo omr_sym(); ?></td>
                        </tr>

                        <tr style="background:#F1F5F9;"><td colspan="2"><strong>ثانياً: الالتزامات وحقوق الملكية (Liabilities & Equity)</strong></td></tr>
                        <tr>
                            <td>• أرصدة المحافظ المستحقة للزبائن (التزام)</td>
                            <td style="color:var(--pos-red); font-weight:bold;"><?php echo number_format($total_customer_wallets, 3); ?></td>
                        </tr>
                        <tr>
                            <td>• صافي حقوق الملكية والأرباح المبقاة</td>
                            <td style="color:var(--pos-blue); font-weight:bold;"><?php echo number_format($owner_equity, 3); ?></td>
                        </tr>
                        <tr style="font-weight:bold; background:#EFF6FF;">
                            <td>مجموع الالتزامات وحقوق الملكية</td>
                            <td style="color:var(--pos-blue);"><?php echo number_format($total_assets, 3); ?><?php echo omr_sym(); ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    // 👑 [محرك الطباعة المالي الرسمي]: دالة توليد صفحة بيضاء ناصعة بالترويسة المعتمدة لـ شاي سيار
    function generateOfficialSayyarPrintDocument(reportTitle, bodyContentHtml) {
        const printWindow = window.open('', '_blank', 'width=850,height=900');
        let printDateStr = new Date().toLocaleString('ar-OM', { hour12: true });

        let fullHtml = `
            <!DOCTYPE html>
            <html lang="ar" dir="rtl">
            <head>
                <meta charset="UTF-8">
                <title>${reportTitle} - شاي سيار</title>
                <style>
                    @import url('https://fonts.googleapis.com/css2?family=Tajawal:wght@400;700&display=swap');
                    
                    @media print {
                        body, html { background-color: #FFFFFF !important; color: #000000 !important; width: 100%; margin: 0; padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                        @page { margin: 15mm; }
                    }

                    body { font-family: 'Tajawal', sans-serif; background-color: #FFFFFF; color: #000000; direction: rtl; padding: 20px; font-size: 13px; line-height: 1.6; }
                    
                    .official-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #000000; padding-bottom: 12px; margin-bottom: 20px; }
                    .brand-name { font-size: 26px; font-weight: bold; color: #000000; margin-bottom: 2px; }
                    .sub-brand { font-size: 12px; font-weight: bold; color: #333333; }
                    .company-meta-box { text-align: left; font-size: 11px; color: #222222; line-height: 1.4; }

                    .report-title-badge { text-align: center; font-size: 16px; font-weight: bold; border: 1px solid #000000; padding: 6px 15px; margin: 15px 0 20px 0; background: #FAF9F5; }

                    .summary-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 20px; text-align: center; }
                    .summary-box { border: 1px solid #000000; padding: 10px; background: #FFFFFF; }
                    .summary-box .lbl { font-size: 11px; font-weight: bold; color: #444; }
                    .summary-box .val { font-size: 15px; font-weight: bold; margin-top: 4px; color: #000; }

                    .ai-box-print { border: 1px solid #000000; padding: 12px; margin-bottom: 20px; background: #F8FAFC; border-right: 5px solid #000000; font-size: 12px; }

                    table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 12px; margin-bottom: 20px; }
                    th, td { border: 1px solid #000000; padding: 8px 10px; text-align: right; }
                    th { background-color: #F1ECE4; color: #000000; font-weight: bold; }

                    .footer-stamp { margin-top: 40px; border-top: 1px dashed #000000; padding-top: 15px; display: flex; justify-content: space-between; font-size: 11px; font-weight: bold; }
                </style>
            </head>
            <body>
                <!-- 👑 الترويسة المعتمدة لـ شاي سيّار -->
                <div class="official-header">
                    <div>
                        <div class="brand-name">شاي سيّار</div>
                        <div class="sub-brand">SAYYAR TEA - التقرير المالي المعتمد</div>
                    </div>
                    <div class="company-meta-box">
                        رقم السجل التجاري: CR-1498522<br>
                        الرقم الضريبي (VAT): OM102938475<br>
                        هاتف الادارة: +968 96690333<br>
                        تاريخ الطباعة: ${printDateStr}
                    </div>
                </div>

                <div class="report-title-badge">${reportTitle} - عن شهر (<?php echo $selected_month; ?>)</div>

                ${bodyContentHtml}

                <div class="footer-stamp">
                    <div>توقيع المستشار الإداري: ................................</div>
                    <div>اعتماد التدقيق التنفيذي: ................................</div>
                </div>

                <script>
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

        printWindow.document.write(fullHtml);
        printWindow.document.close();
    }

    // 1. دالة طباعة التقرير المالي الشامل كاملاً
    function printFullFinancialAuditReport() {
        let statsHtml = `
            <div class="summary-grid">
                <div class="summary-box"><div class="lbl">إجمالي المقبوضات</div><div class="val"><?php echo number_format($total_sales_income, 3); ?><?php echo omr_sym(); ?></div></div>
                <div class="summary-box"><div class="lbl">الرواتب المصروفة</div><div class="val"><?php echo number_format($total_salaries_paid, 3); ?><?php echo omr_sym(); ?></div></div>
                <div class="summary-box"><div class="lbl">ذمم السلفيات</div><div class="val"><?php echo number_format($total_active_loans, 3); ?><?php echo omr_sym(); ?></div></div>
                <div class="summary-box"><div class="lbl">صافي الفائض</div><div class="val"><?php echo number_format($net_profit, 3); ?><?php echo omr_sym(); ?></div></div>
            </div>
        `;

        let aiText = document.getElementById('aiAuditSummaryTextContent').innerText;
        let aiHtml = `<div class="ai-box-print"><strong>🤖 قراءة وتحليل الذكاء الاصطناعي (AI Auditor):</strong><br>${aiText}</div>`;

        let trialTable = document.getElementById('trialBalanceCardZone').getElementsByTagName('table')[0].outerHTML;
        let balanceTable = document.getElementById('balanceSheetCardZone').getElementsByTagName('table')[0].outerHTML;

        let content = statsHtml + aiHtml + `<h4 style="margin-top:15px; font-weight:bold;">1. ميزان المراجعة الشهري (Trial Balance):</h4>` + trialTable + `<h4 style="margin-top:15px; font-weight:bold;">2. الميزانية العمومية (Balance Sheet):</h4>` + balanceTable;

        generateOfficialSayyarPrintDocument("تقرير التدقيق المالي الشامل والميزانية العمومية", content);
    }

    // 2. دالة طباعة ميزان المراجعة فقط
    function printTrialBalanceSectionOnly() {
        let trialTable = document.getElementById('trialBalanceCardZone').getElementsByTagName('table')[0].outerHTML;
        let content = `<h4 style="margin-top:10px; font-weight:bold;">ميزان المراجعة الشهري التفصيلي:</h4>` + trialTable;
        generateOfficialSayyarPrintDocument("ميزان المراجعة الشهري (Trial Balance)", content);
    }

    // 3. دالة طباعة الميزانية العمومية فقط
    function printBalanceSheetSectionOnly() {
        let balanceTable = document.getElementById('balanceSheetCardZone').getElementsByTagName('table')[0].outerHTML;
        let content = `<h4 style="margin-top:10px; font-weight:bold;">الميزانية العمومية وقائمة المركز المالي:</h4>` + balanceTable;
        generateOfficialSayyarPrintDocument("الميزانية العمومية (Balance Sheet)", content);
    }

    document.addEventListener("DOMContentLoaded", function() {
        document.body.classList.remove("sidebar-show");
        const cupBtn = document.getElementById("posCupBtn");
        if (cupBtn) { 
            cupBtn.addEventListener("click", function(e) { 
                e.stopPropagation(); 
                document.body.classList.toggle("sidebar-show"); 
            }); 
        }
    });
</script>
</body>
</html>