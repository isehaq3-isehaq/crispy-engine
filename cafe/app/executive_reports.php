<?php
// executive_reports.php
// التقارير الشاملة والمؤشرات الماليّة والتشغيلية الموحدة - خاص بالمدير التنفيذي - شاي سيّار

session_start();

// 🔒 التحقق الصارم من صلاحية المدير التنفيذي حصرياً
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'executive' && !cafe_page_allowed('executive_reports'))) {
    header("Location: login.php");
    exit;
}

// استدعاء الاتصال الآمن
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

// 🗓️ تحديد الفلاتر الزمنية والفرع
$current_month = date('Y-m');
$start_date     = $_GET['start_date'] ?? $current_month . '-01';
$end_date       = $_GET['end_date'] ?? date('Y-m-t');
$target_branch  = $_GET['target_branch'] ?? 'all'; // all, 0 (HQ), or branch_id

$branches_list = [];
$current_scope_title = "كافة الفروع والمركز الرئيسي";

$report_data = [
    'total_sales' => 0.000,
    'total_purchases' => 0.000,
    'total_expenses' => 0.000, // إيجارات، كهرباء، ماء، صيانة، رواتب
    'total_loyalty' => 0.000,
    'net_profit' => 0.000
];

$expenses_by_category = [
    'rent' => 0.000,
    'electricity' => 0.000,
    'water' => 0.000,
    'internet' => 0.000,
    'maintenance' => 0.000,
    'salary' => 0.000,
    'other' => 0.000
];

if (isset($pdo)) {
    try {
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        // تحديد اسم النطاق المستهدف
        if ($target_branch === '0') {
            $current_scope_title = "🏛️ الإدارة العامة / المكتب الرئيسي";
        } elseif ($target_branch !== 'all') {
            foreach ($branches_list as $b) {
                if ($b['id'] == $target_branch) { $current_scope_title = "📍 " . $b['branch_name']; break; }
            }
        }

        // 1. حساب إجمالي المبيعات وخصومات الولاء
        $salesWhere = ["DATE(created_at) BETWEEN ? AND ?"];
        $salesParams = [$start_date, $end_date];
        if ($target_branch !== 'all') {
            $salesWhere[] = "branch_id = ?";
            $salesParams[] = intval($target_branch);
        }
        $stmtS = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0.000) as sales, COALESCE(SUM(wallet_deduction), 0.000) as loyalty 
                                FROM orders_payments WHERE " . implode(" AND ", $salesWhere));
        $stmtS->execute($salesParams);
        $sRes = $stmtS->fetch(PDO::FETCH_ASSOC);
        $report_data['total_sales'] = floatval($sRes['sales']);
        $report_data['total_loyalty'] = floatval($sRes['loyalty']);

        // 2. حساب المشتريات
        $purWhere = ["invoice_date BETWEEN ? AND ?"];
        $purParams = [$start_date, $end_date];
        $stmtP = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0.000) FROM purchases WHERE " . implode(" AND ", $purWhere));
        $stmtP->execute($purParams);
        $report_data['total_purchases'] = floatval($stmtP->fetchColumn());

        // 3. حساب المصاريف التشغيلية والرواتب تفصيلياً
        $expWhere = ["expense_date BETWEEN ? AND ?"];
        $expParams = [$start_date, $end_date];
        if ($target_branch !== 'all') {
            $expWhere[] = "branch_id = ?";
            $expParams[] = intval($target_branch);
        }
        $stmtE = $pdo->prepare("SELECT expense_category, COALESCE(SUM(amount), 0.000) as cat_total 
                                FROM branch_expenses WHERE " . implode(" AND ", $expWhere) . " GROUP BY expense_category");
        $stmtE->execute($expParams);
        $eRows = $stmtE->fetchAll(PDO::FETCH_ASSOC);

        foreach ($eRows as $eR) {
            $cName = $eR['expense_category'];
            $cAmt  = floatval($eR['cat_total']);
            $report_data['total_expenses'] += $cAmt;

            if (isset($expenses_by_category[$cName])) {
                $expenses_by_category[$cName] += $cAmt;
            } else {
                $expenses_by_category['other'] += $cAmt;
            }
        }

        // 4. احتساب صافي الربح الفعلي
        $report_data['net_profit'] = $report_data['total_sales'] - ($report_data['total_purchases'] + $report_data['total_expenses'] + $report_data['total_loyalty']);

    } catch (\Exception $e) {}
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - التقارير الشاملة والمؤشرات التنفيذية</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --rep-outer: #0E121A; --rep-main: #EFEBE3; --rep-card: #FFFFFF;
            --rep-red: #B82929; --rep-green: #0F754C; --rep-blue: #1D4ED8; --rep-orange: #D97706;
            --rep-text: #222222; --rep-border: #E2E8F0;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--rep-outer); min-height: 100vh; overflow-x: hidden; position: relative; }
        
        .page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -240px !important; bottom: 0; width: 240px; z-index: 99999 !important; transition: right 0.4s ease; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }

        .content-area { background-color: var(--rep-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.4s ease; position: relative; right: 0; }
        @media (min-width: 992px) { body.sidebar-show .content-area { right: 240px; width: calc(100% - 240px); } }

        .header-title-row { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        .brand-title { color: var(--rep-red); font-size: 24px; font-weight: 700; margin: 0; }

        .cup-toggle-btn { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); border: 1px solid rgba(184, 41, 41, 0.15); }
        .cup-toggle-btn img { width: 24px; height: 24px; object-fit: contain; }

        .filter-card { background: white; padding: 20px; border-radius: 16px; border: 1px solid var(--rep-border); margin-bottom: 25px; }
        .filter-grid { display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-end; }
        .filter-item { display: flex; flex-direction: column; gap: 5px; flex: 1; min-width: 160px; }
        .filter-item label { font-size: 11px; font-weight: bold; color: #444; }
        .filter-item input, .filter-item select { padding: 10px; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 13px; font-weight: bold; outline: none; }
        .btn-submit-filter { background: var(--rep-red); color: white; border: none; padding: 11px 22px; border-radius: 8px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .kpi-box { background: white; padding: 18px; border-radius: 14px; border: 1px solid var(--rep-border); border-right: 5px solid var(--rep-blue); }
        .kpi-box h4 { font-size: 11px; color: #666; margin-bottom: 6px; }
        .kpi-box .val { font-size: 18px; font-weight: bold; color: var(--rep-text); }

        .section-card { background: white; padding: 22px; border-radius: 16px; border: 1px solid var(--rep-border); margin-bottom: 25px; }
        .table-responsive { width: 100%; overflow-x: auto; margin-top: 15px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 12px; border: 1px solid var(--rep-border); text-align: right; }
        th { background: #F1ECE4; color: var(--rep-text); font-weight: bold; }

        .btn-print { background: var(--rep-text); color: white; border: none; padding: 10px 18px; border-radius: 8px; font-weight: bold; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }

        .omr-official-svg-icon {
            height: 1.25em !important; width: auto !important; vertical-align: middle !important; margin-left: 3px !important; display: inline-block !important; filter: invert(21%) sepia(85%) saturate(3501%) hue-rotate(346deg) brightness(85%) contrast(85%) !important;
        }
    </style>
</head>
<body>

<div class="page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="content-area">
        <div class="header-title-row">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div class="cup-toggle-btn" id="cupToggle" title="القائمة الجانبية">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="الشعار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill" style="color: var(--rep-red); font-size: 20px;"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 class="brand-title">التقارير الشاملة والمؤشرات التنفيذية</h1>
                    <p style="font-size:12px; color:#666; margin-top:2px;">نطاق الاستخلاص: <?php echo htmlspecialchars($current_scope_title); ?></p>
                </div>
            </div>
            <button type="button" class="btn-print" onclick="executeExecutiveReportPrint()"><i class="bi bi-printer-fill"></i> طباعة التقرير الشامل 🖨️</button>
        </div>

        <!-- 🔍 تصفية التقارير -->
        <div class="filter-card">
            <form method="GET" action="executive_reports.php" class="filter-grid">
                <div class="filter-item">
                    <label>من تاريخ:</label>
                    <input type="date" name="start_date" id="repStartDate" value="<?php echo htmlspecialchars($start_date); ?>">
                </div>
                <div class="filter-item">
                    <label>إلى تاريخ:</label>
                    <input type="date" name="end_date" id="repEndDate" value="<?php echo htmlspecialchars($end_date); ?>">
                </div>
                <div class="filter-item">
                    <label>النطاق المستهدف:</label>
                    <select name="target_branch">
                        <option value="all" <?php echo $target_branch === 'all' ? 'selected' : ''; ?>>🌐 كافة الفروع والمركز الرئيسي</option>
                        <option value="0" <?php echo $target_branch === '0' ? 'selected' : ''; ?>>🏛️ الإدارة العامة / المكتب الرئيسي</option>
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo $b['id']; ?>" <?php echo $target_branch == $b['id'] ? 'selected' : ''; ?>>📍 <?php echo htmlspecialchars($b['branch_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn-submit-filter"><i class="bi bi-search"></i> استخلاص التقارير</button>
            </form>
        </div>

        <!-- 📊 مؤشرات الأداء الحيوية (KPIs) -->
        <div class="kpi-grid">
            <div class="kpi-box" style="border-right-color: var(--rep-green);">
                <h4>إجمالي المبيعات والإيرادات</h4>
                <div class="val" style="color:var(--rep-green);"><?php echo get_omr_symbol() . ' ' . number_format($report_data['total_sales'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: var(--rep-red);">
                <h4>إجمالي المشتريات والموردين</h4>
                <div class="val" style="color:var(--rep-red);"><?php echo get_omr_symbol() . ' ' . number_format($report_data['total_purchases'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: var(--rep-orange);">
                <h4>المصاريف التشغيلية والرواتب</h4>
                <div class="val" style="color:var(--rep-orange);"><?php echo get_omr_symbol() . ' ' . number_format($report_data['total_expenses'], 3); ?></div>
            </div>
            <div class="kpi-box" style="border-right-color: <?php echo $report_data['net_profit'] >= 0 ? 'var(--rep-green)' : 'var(--rep-red)'; ?>;">
                <h4>صافي الأرباح الحقيقية</h4>
                <div class="val" style="color:<?php echo $report_data['net_profit'] >= 0 ? 'var(--rep-green)' : 'var(--rep-red)'; ?>;"><?php echo get_omr_symbol() . ' ' . number_format($report_data['net_profit'], 3); ?></div>
            </div>
        </div>

        <!-- 🏢 جدول تفاصيل المصاريف التشغيلية -->
        <div class="section-card">
            <h3 style="font-size:15px; color:var(--rep-red); border-bottom:1px dashed #DDD; padding-bottom:8px; margin-bottom:15px;">
                <i class="bi bi-pie-chart-fill"></i> تحليل تفصيلي للمصاريف التشغيلية والإيجارات والرواتب
            </h3>
            <div class="table-responsive">
                <table id="printableExpensesBreakdownTable">
                    <thead>
                        <tr>
                            <th>بند المصروف التشغيلي</th>
                            <th>المبلغ المصروف</th>
                            <th>النسبة المئوية من الإجمالي</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $cat_labels = [
                            'rent' => '🏢 الإيجارات والعقارات',
                            'electricity' => '⚡ فواتير الكهرباء',
                            'water' => '💧 فواتير الماء',
                            'internet' => '🌐 الإنترنت والاتصالات',
                            'maintenance' => '🛠️ الصيانة التشغيلية والمعدات',
                            'salary' => '💰 مسيرات الرواتب والسلف',
                            'other' => '🧹 مصاريف عمومية ونثرية'
                        ];
                        foreach ($expenses_by_category as $cat_key => $cat_amt): 
                            $pct = ($report_data['total_expenses'] > 0) ? ($cat_amt / $report_data['total_expenses']) * 100 : 0;
                        ?>
                            <tr>
                                <td><strong><?php echo $cat_labels[$cat_key] ?? $cat_key; ?></strong></td>
                                <td style="font-weight:bold; color:var(--rep-red);"><?php echo get_omr_symbol() . ' ' . number_format($cat_amt, 3); ?></td>
                                <td><span style="background:#F1F5F9; padding:2px 8px; border-radius:4px; font-weight:bold;"><?php echo number_format($pct, 1); ?>%</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot style="background:#FAF8F4; font-weight:bold;">
                        <tr>
                            <td>المجموع الكلي للمصاريف والالتزامات:</td>
                            <td style="color:var(--rep-red);"><?php echo get_omr_symbol() . ' ' . number_format($report_data['total_expenses'], 3); ?></td>
                            <td>100%</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    </div>
</div>

<script>
function executeExecutiveReportPrint() {
    const sDate = document.getElementById('repStartDate').value;
    const eDate = document.getElementById('repEndDate').value;
    const cleanLogoPath = window.CAFE_OWN_LOGO === false ? '' : new URL('logo_cup.png', window.location.href).href;
    const tableHtml = document.getElementById('printableExpensesBreakdownTable').outerHTML;

    const printWindow = window.open('', '_blank', 'width=1000,height=800');
    
    let docContent = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <title>التقرير الشامل والمؤشرات المالية - شاي سيار</title>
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
            
            <div class="report-badge-title">📊 التقرير المالي والتشغيلي الشامل <br> <span style="font-size:11px; font-weight:normal;">النطاق: (<?php echo htmlspecialchars($current_scope_title); ?>) | الفترة: من (${sDate}) إلى (${eDate})</span></div>
            
            <table style="margin-bottom:20px;">
                <tr>
                    <th>إجمالي المبيعات</th>
                    <th>إجمالي المشتريات</th>
                    <th>إجمالي المصاريف والرواتب</th>
                    <th>صافي الربح الفعلي</th>
                </tr>
                <tr>
                    <td style="color:#0F754C; font-weight:bold;"><?php echo number_format($report_data['total_sales'], 3); ?></td>
                    <td style="color:#B82929; font-weight:bold;"><?php echo number_format($report_data['total_purchases'], 3); ?></td>
                    <td style="color:#D97706; font-weight:bold;"><?php echo number_format($report_data['total_expenses'], 3); ?></td>
                    <td style="color:<?php echo $report_data['net_profit'] >= 0 ? '#0F754C' : '#B82929'; ?>; font-weight:bold;"><?php echo number_format($report_data['net_profit'], 3); ?></td>
                </tr>
            </table>

            <h4 style="margin-bottom:10px; color:#B82929;">تفاصيل توزيع المصاريف التشغيلية:</h4>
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