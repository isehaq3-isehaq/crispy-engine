<?php
// 🔐 صلاحيات الصفحات حسب المسمى الوظيفي (تُحدَّد من «إدارة المسميات الوظيفية» في لوحة القيادة)
// المسمى (job_titles.permissions) يحمل مفاتيح مثل "page:accounts"، والموظف مربوط بمسماه عبر users.job_title.
// المدير التنفيذي ومن يملك الصفحة بدوره الأصلي لا يتأثرون؛ هذه الصلاحيات تضيف وصولاً ولا تسحبه.

const CAFE_PAGE_PERMS = [
    // المفتاح => [الاسم، الرابط، الأيقونة، المجموعة]
    'accounts'                  => ['الدفاتر المالية والحسابات', 'accounts.php', 'bi-journal-bookmark-fill', 'مالية'],
    'expenses'                  => ['المصاريف وسندات الصرف', 'expenses.php', 'bi-receipt', 'مالية'],
    'financial_closing'         => ['متابعة الإغلاق المالي (عرض)', 'financial_closing.php', 'bi-clipboard-data', 'مالية'],
    'invoices'                  => ['الفواتير وإلغاؤها', 'invoices.php', 'bi-receipt', 'مالية'],
    'general_ledger'            => ['حساب الأستاذ العام (الأرصدة، الكشوف، القيود، دليل الحسابات)', 'general_ledger.php', 'bi-journal-check', 'مالية'],
    'payroll'                   => ['الرواتب والسلفيات', 'payroll.php', 'bi-calculator-fill', 'مالية'],
    'executive_reports'         => ['التقارير الشاملة', 'executive_reports.php', 'bi-graph-up-arrow', 'مالية'],
    'financial_audit_dashboard' => ['لوحة التدقيق المالي', 'financial_audit_dashboard.php', 'bi-shield-check', 'مالية'],
    'purchases'                 => ['المشتريات والتوريد', 'purchases.php', 'bi-receipt-cutoff', 'مخازن'],
    'inventory_items'           => ['بطاقات الأصناف', 'inventory_items.php', 'bi-card-list', 'مخازن'],
    'main_inventory'            => ['أرصدة المخازن', 'main_inventory.php', 'bi-box-seam', 'مخازن'],
    'stock_count'               => ['الجرد (عدّ الأصناف)', 'stock_count.php', 'bi-clipboard-check', 'مخازن'],
    'stock_issue'               => ['أذونات الصرف والجرد وحركات المخزون', 'stock_issue.php', 'bi-arrow-left-right', 'مخازن'],
    'recipe_management'         => ['وصفات المنتجات (ما يُخصم عند البيع)', 'menu_recipes.php', 'bi-journal-plus', 'مخازن'],
    'kitchen_production'        => ['الإنتاج والتحضير (المطبخ)', 'production.php', 'bi-egg-fried', 'مخازن'],
    'inventory_reports'         => ['تقارير المخزون (الحركة، تكلفة المبيعات، الهالك، الإنتاج، المشتريات، القيمة)', 'inventory_reports.php', 'bi-graph-up', 'مخازن'],
    'product_management'        => ['إدارة وتهيئة المنتجات', 'product_management.php', 'bi-bag-plus-fill', 'تشغيل'],
    'customers'                 => ['إدارة العملاء والولاء', 'customers.php', 'bi-people-fill', 'تشغيل'],
    'offers'                    => ['إدارة العروض والمكافآت', 'offers.php', 'bi-gift-fill', 'تشغيل'],
    'staff_schedule'            => ['تنسيق دوام الموظفين', 'staff_schedule.php', 'bi-calendar3', 'تشغيل'],
];

// إجراءات خاصة داخل الصفحات (تُحفظ في المسمى بالمفتاح "act:..."). منح الإجراء يفتح صفحته تلقائياً.
const CAFE_ACTION_PERMS = [
    'purchases_edit'   => ['تعديل فواتير المشتريات المحفوظة', 'purchases'],
    'purchases_delete' => ['حذف فواتير المشتريات المحفوظة', 'purchases'],
    'stock_count_post' => ['اعتماد الجرد وتسوية أرصدة المخزون', 'stock_count'],
    'production_formulas' => ['إدارة تركيبات الإنتاج (الشاي والدفعات)', 'kitchen_production'],
    'secret_blends'    => ['الخلطات السرية: تحضيرها ورؤية مكوناتها', 'kitchen_production'],
    'prep_request'     => ['إرسال طلبات التحضير للمطبخ (مثل 3 لتر كرك)', 'kitchen_production'],
    'gl_post'          => ['حساب الأستاذ: إضافة القيود اليدوية والحسابات (رأس المال وغيره) وإلغاؤها', 'general_ledger'],
    'invoice_reprint'  => ['إعادة طباعة الفاتورة المدفوعة من شاشة الكاشير', 'invoices'],
];

// الأدوار التي تملك كل صفحة أصلاً (لإخفاء الرابط المكرر في القائمة الجانبية)
const CAFE_PAGE_NATIVE_ROLES = [
    'accounts' => ['branch_manager'], 'expenses' => ['branch_manager'], 'financial_closing' => ['branch_manager'],
    'invoices' => ['branch_manager'], 'main_inventory' => ['branch_manager'], 'stock_issue' => ['branch_manager'],
    'inventory_items' => ['branch_manager'], 'stock_count' => ['branch_manager'],
    'recipe_management' => ['branch_manager'], 'kitchen_production' => ['branch_manager', 'kitchen_staff'], 'inventory_reports' => ['branch_manager'],
    'product_management' => ['branch_manager'], 'customers' => ['branch_manager'], 'offers' => ['branch_manager'],
    'staff_schedule' => ['branch_manager'],
];

function cafe_user_raw_perms(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0 || !defined('CAFE_DB')) return $cache;
    try {
        $db = $GLOBALS['pdo'] ?? null;
        if (!($db instanceof PDO)) {
            $c = CAFE_DB;
            $db = new PDO('mysql:host=' . ($c['host'] ?? '127.0.0.1') . ';dbname=' . $c['name'] . ';charset=utf8mb4;port=3306', $c['user'], $c['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        }
        // يُقرأ المسمى من قاعدة البيانات مباشرة حتى يسري التعديل فوراً دون إعادة تسجيل الدخول
        $st = $db->prepare("SELECT j.permissions FROM users u JOIN job_titles j ON j.title = u.job_title WHERE u.id = ? AND (u.active = 1 OR u.active IS NULL) LIMIT 1");
        $st->execute([$uid]);
        $perms = json_decode((string)$st->fetchColumn(), true);
        if (is_array($perms)) $cache = array_values(array_filter($perms, 'is_string'));
    } catch (\Throwable $e) { $cache = []; }
    return $cache;
}

function cafe_user_action_perms(): array {
    $out = [];
    foreach (cafe_user_raw_perms() as $p) if (strncmp($p, 'act:', 4) === 0 && isset(CAFE_ACTION_PERMS[substr($p, 4)])) $out[] = substr($p, 4);
    return $out;
}

function cafe_user_page_perms(): array {
    $out = [];
    foreach (cafe_user_raw_perms() as $p) if (strncmp($p, 'page:', 5) === 0 && isset(CAFE_PAGE_PERMS[substr($p, 5)])) $out[] = substr($p, 5);
    foreach (cafe_user_action_perms() as $a) $out[] = CAFE_ACTION_PERMS[$a][1];
    return array_values(array_unique($out));
}

function cafe_action_allowed(string $key): bool {
    if (empty($_SESSION['user_id'])) return false;
    if (($_SESSION['role'] ?? '') === 'executive') return true;
    return in_array($key, cafe_user_action_perms(), true);
}

function cafe_page_allowed(string $key): bool {
    if (empty($_SESSION['user_id'])) return false;
    if (($_SESSION['role'] ?? '') === 'executive') return true;
    return in_array($key, cafe_user_page_perms(), true);
}
