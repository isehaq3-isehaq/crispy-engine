<?php
// accounts.php
// الدفاتر المالية والحسابات الخاصة بالفرع - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حماية الصلاحيات الإدارية: السماح للمدير التنفيذي ومدير الفرع
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager']) && !cafe_page_allowed('accounts'))) {
    header("Location: login.php");
    exit;
}

if (file_exists('db.php')) {
    include_once 'db.php';
}

// 🛡️ إنشاء رمز حماية CSRF لمنع الهجمات وتزوير الطلبات
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

$user_role = $_SESSION['role'] ?? 'branch_manager';
$actual_branch_id = intval($_SESSION['branch_id'] ?? 1);

// 🎯 [تحديد الفرع ديناميكياً]: المدير التنفيذي يستطيع التبديل، بينما مدير الفرع مقيد بفرعه
// 🛡️ [إصلاح] التحقق أن الفرع المطلوب موجود فعلاً بقاعدة البيانات قبل قبول التبديل
if ($user_role === 'executive' && isset($_GET['switch_branch_id']) && isset($pdo)) {
    $requested_switch_id = intval($_GET['switch_branch_id']);
    try {
        $stmtSwitchChk = $pdo->prepare("SELECT id FROM branches WHERE id = ? LIMIT 1");
        $stmtSwitchChk->execute([$requested_switch_id]);
        if ($stmtSwitchChk->fetchColumn()) {
            $_SESSION['selected_acc_branch_id'] = $requested_switch_id;
        }
    } catch (\Exception $e) {}
}

$branch_id = ($user_role === 'executive' && isset($_SESSION['selected_acc_branch_id'])) 
    ? $_SESSION['selected_acc_branch_id'] 
    : $actual_branch_id;

$success_message = '';
$error_message = '';
$trigger_print_js = false;
$printed_closing_data = [];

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

// 🏗️ تأسيس الجداول
if (isset($pdo)) {
    try {
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;");

        $pdo->exec("CREATE TABLE IF NOT EXISTS daily_closings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            closing_date DATE NOT NULL,
            closing_time TIME NOT NULL,
            system_cash DECIMAL(10,3) NOT NULL,
            actual_cash DECIMAL(10,3) NOT NULL,
            variance DECIMAL(10,3) NOT NULL,
            status VARCHAR(30) NOT NULL,
            closed_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ [إصلاح حرج] الجدول كان موجوداً مسبقاً بنسخة أقدم ناقصة الأعمدة على هذه القاعدة تحديداً
        // CREATE TABLE IF NOT EXISTS لا يُصلح جدولاً موجوداً فعلاً مهما اختلف تعريفه بالكود - لذا نتحقق من كل عمود ونضيف الناقص صراحة
        $dc_columns_needed = [
            'branch_id'    => "ALTER TABLE daily_closings ADD COLUMN branch_id INT NOT NULL DEFAULT 1",
            'closing_date' => "ALTER TABLE daily_closings ADD COLUMN closing_date DATE NOT NULL",
            'closing_time' => "ALTER TABLE daily_closings ADD COLUMN closing_time TIME NOT NULL DEFAULT '00:00:00'",
            'system_cash'  => "ALTER TABLE daily_closings ADD COLUMN system_cash DECIMAL(10,3) NOT NULL DEFAULT 0.000",
            'actual_cash'  => "ALTER TABLE daily_closings ADD COLUMN actual_cash DECIMAL(10,3) NOT NULL DEFAULT 0.000",
            'variance'     => "ALTER TABLE daily_closings ADD COLUMN variance DECIMAL(10,3) NOT NULL DEFAULT 0.000",
            'status'       => "ALTER TABLE daily_closings ADD COLUMN status VARCHAR(30) NOT NULL DEFAULT 'balanced'",
            'closed_by'    => "ALTER TABLE daily_closings ADD COLUMN closed_by INT NOT NULL DEFAULT 0",
        ];
        foreach ($dc_columns_needed as $col_name => $alter_sql) {
            $checkCol = $pdo->query("SHOW COLUMNS FROM daily_closings LIKE '$col_name'")->fetch();
            if (!$checkCol) {
                try { $pdo->exec($alter_sql); } catch (\Exception $e) { error_log("daily_closings ALTER ($col_name) Error: " . $e->getMessage()); }
            }
        }

    } catch (\Exception $e) {
        $error_message = 'تنبيه في تحديث الهيكلية: ' . $e->getMessage();
    }

    // 🛡️ [معزول] الجداول التي يعتمد عليها هذا الملف لكن تخص صفحات أخرى (purchases.php / expenses.php)
    // قد لا تكون موجودة بعد إن لم تُفتح تلك الصفحات من قبل على هذه البيئة - ننشئها دفاعياً هنا بنفس الهيكلية بالضبط
    // حتى لا تعتمد صفحة accounts.php على ترتيب زيارة الصفحات الأخرى
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            supplier_name VARCHAR(150) NOT NULL,
            invoice_date DATE NOT NULL,
            total_amount DECIMAL(10,3) NOT NULL,
            remaining_amount DECIMAL(10,3) NOT NULL DEFAULT 0.000,
            payment_method VARCHAR(50) NOT NULL,
            invoice_image VARCHAR(255) DEFAULT '',
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\Exception $e) {
        error_log("Accounts purchases Init Error: " . $e->getMessage());
    }

    try {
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

        // 🛡️ [إصلاح حرج] نفس مشكلة الأعمدة الناقصة: الجدول قد يكون موجوداً مسبقاً بنسخة أقدم بدون bank_account_id
        $checkExpBankCol = $pdo->query("SHOW COLUMNS FROM branch_expenses LIKE 'bank_account_id'")->fetch();
        if (!$checkExpBankCol) {
            try { $pdo->exec("ALTER TABLE branch_expenses ADD COLUMN bank_account_id INT NULL"); }
            catch (\Exception $e) { error_log("branch_expenses ALTER (bank_account_id) Error: " . $e->getMessage()); }
        }
    } catch (\Exception $e) {
        error_log("Accounts branch_expenses Init Error: " . $e->getMessage());
    }

    // 🛡️ [معزول] هذا الجدول يعتمد على وجود جدول purchases (تم إنشاؤه دفاعياً أعلاه الآن على أي حال)
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            purchase_id INT NOT NULL,
            amount_paid DECIMAL(10,3) NOT NULL,
            paid_by INT NULL,
            payment_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🛡️ [إصلاح حرج] نفس المشكلة: الجدول كان موجوداً مسبقاً بنسخة أقدم بدون عمود paid_by
        $checkPaidByCol = $pdo->query("SHOW COLUMNS FROM purchase_payments LIKE 'paid_by'")->fetch();
        if (!$checkPaidByCol) {
            try { $pdo->exec("ALTER TABLE purchase_payments ADD COLUMN paid_by INT NULL"); } 
            catch (\Exception $e) { error_log("purchase_payments ALTER (paid_by) Error: " . $e->getMessage()); }
        }

        // 🆕 [ترصيد بنكي] لمعرفة أي حساب بنكي محدد سدد دين المورد
        $checkBankAccCol = $pdo->query("SHOW COLUMNS FROM purchase_payments LIKE 'bank_account_id'")->fetch();
        if (!$checkBankAccCol) {
            try { $pdo->exec("ALTER TABLE purchase_payments ADD COLUMN bank_account_id INT NULL"); }
            catch (\Exception $e) { error_log("purchase_payments ALTER (bank_account_id) Error: " . $e->getMessage()); }
        }
        $checkPaySourceCol = $pdo->query("SHOW COLUMNS FROM purchase_payments LIKE 'payment_source'")->fetch();
        if (!$checkPaySourceCol) {
            try { $pdo->exec("ALTER TABLE purchase_payments ADD COLUMN payment_source VARCHAR(20) NOT NULL DEFAULT 'cash_drawer'"); }
            catch (\Exception $e) { error_log("purchase_payments ALTER (payment_source) Error: " . $e->getMessage()); }
        }
    } catch (\Exception $e) {
        error_log("Accounts purchase_payments Init Error: " . $e->getMessage());
    }

    // 🆕 [ترصيد بنكي] السحب النقدي (بنك ← درج) والإيداع النقدي (درج ← بنك)، لكل حساب بنكي محدد
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS bank_cash_transfers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            bank_account_id INT NOT NULL,
            transfer_type ENUM('withdrawal', 'deposit') NOT NULL,
            amount DECIMAL(10,3) NOT NULL,
            notes VARCHAR(255) NULL,
            done_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\Exception $e) {
        error_log("Accounts bank_cash_transfers Init Error: " . $e->getMessage());
    }

    // 🆕 [ترصيد بنكي] سجل مطابقات الرصيد البنكي الفعلي مقابل المحتسب بالسيستم، لكل حساب بنكي على حدة
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS bank_reconciliations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            bank_account_id INT NOT NULL,
            reconciliation_date DATE NOT NULL,
            system_balance DECIMAL(10,3) NOT NULL,
            actual_balance DECIMAL(10,3) NOT NULL,
            variance DECIMAL(10,3) NOT NULL,
            notes VARCHAR(255) NULL,
            reconciled_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\Exception $e) {
        error_log("Accounts bank_reconciliations Init Error: " . $e->getMessage());
    }

    // 🛡️ [معزول] جدول الحسابات البنكية يخص company_settings.php - ننشئه دفاعياً هنا أيضاً إن لم تُفتح تلك الصفحة بعد
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS branch_banks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            bank_name_ar VARCHAR(150) NOT NULL,
            bank_name_en VARCHAR(150) NOT NULL,
            account_title VARCHAR(150) NOT NULL,
            account_number VARCHAR(100) NOT NULL,
            iban_number VARCHAR(100) NOT NULL,
            is_default TINYINT(1) DEFAULT 0,
            is_deleted TINYINT(1) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // 🆕 [حذف منطقي] إضافة العمود لقواعد البيانات القديمة الموجودة مسبقاً بدون هذا الحقل
        $checkBankDeletedCol = $pdo->query("SHOW COLUMNS FROM branch_banks LIKE 'is_deleted'")->fetch();
        if (!$checkBankDeletedCol) {
            try { $pdo->exec("ALTER TABLE branch_banks ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0"); }
            catch (\Exception $e) { error_log("branch_banks ALTER (is_deleted) Error: " . $e->getMessage()); }
        }
    } catch (\Exception $e) {
        error_log("Accounts branch_banks Init Error: " . $e->getMessage());
    }

    // 🆕 [رصيد افتتاحي] تسجيل أي مبلغ نقدي يُسلَّمه المدير للكاشير عند استلام الوردية
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cash_injections (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL DEFAULT 1,
            amount DECIMAL(10,3) NOT NULL,
            notes VARCHAR(255) NULL,
            injected_by INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    } catch (\Exception $e) {
        error_log("Accounts cash_injections Init Error: " . $e->getMessage());
    }
    // 🔒 أعمدة الإغلاق الشامل (نقدي + فيزا + تحويل + اسم من أغلق)
    if (is_file(__DIR__ . '/cash_close_lib.php')) { require_once __DIR__ . '/cash_close_lib.php'; cc_ensure($pdo); }
}
// 👤 اسم المستخدم الحالي الذي سيُحفظ عليه الإغلاق
$cc_closer_name = trim((string)($_SESSION['user_name'] ?? ''));
if (isset($pdo)) { try { $stU = $pdo->prepare("SELECT COALESCE(NULLIF(full_name,''), username) FROM users WHERE id = ?"); $stU->execute([(int)($_SESSION['user_id'] ?? 0)]); $cc_closer_name = (string)($stU->fetchColumn() ?: $cc_closer_name); } catch (\Exception $e) {} }
if ($cc_closer_name === '') $cc_closer_name = 'مستخدم #' . (int)($_SESSION['user_id'] ?? 0);

// 🛡️ [دالة موحّدة] حساب الرصيد النقدي المتوقع بالصندوق فعلياً من السيرفر - لا يُوثق بأي قيمة يرسلها العميل لهذا الغرض إطلاقاً
if (!function_exists('calculate_expected_system_cash')) {
    function calculate_expected_system_cash($pdo, $branch_id) {
        $stmtLastClose = $pdo->prepare("SELECT created_at FROM daily_closings WHERE branch_id = ? ORDER BY id DESC LIMIT 1");
        $stmtLastClose->execute([$branch_id]);
        $last_close_timestamp = $stmtLastClose->fetchColumn() ?: '2000-01-01 00:00:00';

        require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
        $stmtIncActive = $pdo->prepare("SELECT SUM(" . ps_cash_sql() . ") FROM orders_payments WHERE branch_id = ? AND created_at > ?");
        $stmtIncActive->execute([$branch_id, $last_close_timestamp]);
        $inc_active = floatval($stmtIncActive->fetchColumn() ?? 0.000);

        $stmtExpActive = $pdo->prepare("SELECT SUM(total_amount) FROM purchases WHERE payment_method IN ('نقدي', 'نقدي/مسدد') AND created_at > ?");
        $stmtExpActive->execute([$last_close_timestamp]);
        $exp_active = floatval($stmtExpActive->fetchColumn() ?? 0.000);

        $stmtCashExpActive = $pdo->prepare("SELECT SUM(amount) FROM branch_expenses WHERE branch_id = ? AND payment_source = 'cash_drawer' AND created_at > ?");
        $stmtCashExpActive->execute([$branch_id, $last_close_timestamp]);
        $exp_cash_active = floatval($stmtCashExpActive->fetchColumn() ?? 0.000);

        // 🆕 [رصيد افتتاحي] أي مبلغ نقدي سلّمه المدير للكاشير منذ آخر إغلاق يُضاف للرصيد المتوقع (لأنه دخل الدرج فعلياً بدون أن يكون مبيعة)
        $stmtInjActive = $pdo->prepare("SELECT SUM(amount) FROM cash_injections WHERE branch_id = ? AND created_at > ?");
        $stmtInjActive->execute([$branch_id, $last_close_timestamp]);
        $inj_active = floatval($stmtInjActive->fetchColumn() ?? 0.000);

        // 🆕 [ترصيد بنكي] السحب من البنك يزيد الدرج، والإيداع بالبنك ينقص الدرج
        $stmtWithdrawActive = $pdo->prepare("SELECT SUM(amount) FROM bank_cash_transfers WHERE branch_id = ? AND transfer_type = 'withdrawal' AND created_at > ?");
        $stmtWithdrawActive->execute([$branch_id, $last_close_timestamp]);
        $withdraw_active = floatval($stmtWithdrawActive->fetchColumn() ?? 0.000);

        $stmtDepositActive = $pdo->prepare("SELECT SUM(amount) FROM bank_cash_transfers WHERE branch_id = ? AND transfer_type = 'deposit' AND created_at > ?");
        $stmtDepositActive->execute([$branch_id, $last_close_timestamp]);
        $deposit_active = floatval($stmtDepositActive->fetchColumn() ?? 0.000);

        // 🆕 [ترصيد بنكي] سداد ديون الموردين نقداً من الدرج يُنقص الرصيد المتوقع
        $stmtDebtCashActive = $pdo->prepare("SELECT SUM(amount_paid) FROM purchase_payments WHERE payment_source = 'cash_drawer' AND payment_date > ?");
        $stmtDebtCashActive->execute([$last_close_timestamp]);
        $debt_cash_active = floatval($stmtDebtCashActive->fetchColumn() ?? 0.000);

        $expected = $inc_active + $inj_active + $withdraw_active - $deposit_active - $exp_active - $exp_cash_active - $debt_cash_active;
        return ($expected < 0) ? 0.000 : $expected;
    }
}

// 🛡️ [دالة موحّدة] حساب الرصيد البنكي المتوقع لحساب بنكي محدد منذ آخر مطابقة له - لا يُوثق بأي قيمة من العميل
if (!function_exists('calculate_bank_system_balance')) {
    function calculate_bank_system_balance($pdo, $branch_id, $bank_account_id, $is_default_account) {
        $stmtLastRecon = $pdo->prepare("SELECT created_at FROM bank_reconciliations WHERE bank_account_id = ? ORDER BY id DESC LIMIT 1");
        $stmtLastRecon->execute([$bank_account_id]);
        $last_recon_timestamp = $stmtLastRecon->fetchColumn() ?: '2000-01-01 00:00:00';

        $balance = 0.000;

        // + الإيداعات النقدية لهذا الحساب تحديداً
        $stmtDep = $pdo->prepare("SELECT SUM(amount) FROM bank_cash_transfers WHERE bank_account_id = ? AND transfer_type = 'deposit' AND created_at > ?");
        $stmtDep->execute([$bank_account_id, $last_recon_timestamp]);
        $balance += floatval($stmtDep->fetchColumn() ?? 0.000);

        // - السحوبات النقدية من هذا الحساب تحديداً
        $stmtWit = $pdo->prepare("SELECT SUM(amount) FROM bank_cash_transfers WHERE bank_account_id = ? AND transfer_type = 'withdrawal' AND created_at > ?");
        $stmtWit->execute([$bank_account_id, $last_recon_timestamp]);
        $balance -= floatval($stmtWit->fetchColumn() ?? 0.000);

        // - المصاريف المدفوعة من هذا الحساب تحديداً
        $stmtExp = $pdo->prepare("SELECT SUM(amount) FROM branch_expenses WHERE bank_account_id = ? AND created_at > ?");
        $stmtExp->execute([$bank_account_id, $last_recon_timestamp]);
        $balance -= floatval($stmtExp->fetchColumn() ?? 0.000);

        // - سداد ديون الموردين من هذا الحساب تحديداً
        $stmtDebt = $pdo->prepare("SELECT SUM(amount_paid) FROM purchase_payments WHERE bank_account_id = ? AND payment_date > ?");
        $stmtDebt->execute([$bank_account_id, $last_recon_timestamp]);
        $balance -= floatval($stmtDebt->fetchColumn() ?? 0.000);

        // 🎯 الحساب الافتراضي فقط: يستقبل تلقائياً مبيعات الشبكة/الفيزا من الكاشير، ويُخصم منه شراء المشتريات المدفوعة بنكياً
        // (لأن نقاط البيع والمشتريات الحالية لا تُحدد حساباً بنكياً بعينه، فنفترض أنها تذهب للحساب الافتراضي المُعلَّم)
        if ($is_default_account) {
            require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
            $stmtPosCard = $pdo->prepare("SELECT SUM(" . ps_noncash_sql() . ") FROM orders_payments WHERE branch_id = ? AND created_at > ?");
            $stmtPosCard->execute([$branch_id, $last_recon_timestamp]);
            $balance += floatval($stmtPosCard->fetchColumn() ?? 0.000);

            $stmtPurBank = $pdo->prepare("SELECT SUM(total_amount) FROM purchases WHERE payment_method IN ('فيزا', 'بنكي') AND created_at > ?");
            $stmtPurBank->execute([$last_recon_timestamp]);
            $balance -= floatval($stmtPurBank->fetchColumn() ?? 0.000);
        }

        return $balance;
    }
}

// 🛡️ معالجة عمليات POST مع التحقق الصارم من الـ CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $error_message = 'خطأ أمني: طلب غير صالح (CSRF). يرجى تحديث الصفحة والمحاولة مجدداً.';
    } else {

    // 🆕 [رصيد افتتاحي] تسجيل مبلغ نقدي سلّمه المدير للكاشير عند استلام الوردية
    if (isset($_POST['action_add_cash_injection'])) {
        $inj_amount = floatval($_POST['injection_amount'] ?? 0);
        $inj_notes  = trim($_POST['injection_notes'] ?? '');

        if ($inj_amount > 0 && isset($pdo)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO cash_injections (branch_id, amount, notes, injected_by) VALUES (?, ?, ?, ?)");
                $stmt->execute([$branch_id, $inj_amount, $inj_notes, $_SESSION['user_id']]);
                $success_message = '💵 تم تسجيل الرصيد الافتتاحي المُسلَّم للكاشير بنجاح (' . number_format($inj_amount, 3) . '). سيُحتسب ضمن الرصيد المتوقع بالصندوق تلقائياً.';
            } catch (\Exception $e) {
                error_log("Cash Injection Error: " . $e->getMessage());
                $error_message = 'خطأ أثناء تسجيل الرصيد الافتتاحي.';
            }
        } else {
            $error_message = 'يرجى إدخال مبلغ صحيح أكبر من صفر.';
        }
    }

    // 🆕 [حساب رئيسي] تعيين حساب بنكي كـ"الحساب الافتراضي" للفرع - تدخل معاملات الفيزا/التحويل البنكي من الكاشير عليه تلقائياً
    if (isset($_POST['action_set_default_bank_account'])) {
        $default_bank_id = intval($_POST['default_bank_account_id'] ?? 0);

        if ($default_bank_id > 0 && isset($pdo)) {
            try {
                // 🛡️ التحقق أن الحساب يخص فعلاً الفرع الحالي، وغير محذوف منطقياً، قبل أي تعديل
                $stmtChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                $stmtChk->execute([$default_bank_id, $branch_id]);
                if (!$stmtChk->fetchColumn()) {
                    $error_message = 'الحساب البنكي المحدد لا يخص هذا الفرع أو محذوف.';
                } else {
                    $pdo->beginTransaction();
                    // إلغاء الافتراضي عن كل حسابات نفس الفرع أولاً، ثم تعيينه للحساب المختار فقط - يضمن حساباً افتراضياً واحداً حصراً بكل فرع
                    $pdo->prepare("UPDATE branch_banks SET is_default = 0 WHERE branch_id = ?")->execute([$branch_id]);
                    $pdo->prepare("UPDATE branch_banks SET is_default = 1 WHERE id = ?")->execute([$default_bank_id]);
                    $pdo->commit();
                    $success_message = '⭐ تم تعيين الحساب البنكي كحساب رئيسي للفرع بنجاح. ستدخل معاملات الفيزا/التحويل البنكي من الكاشير عليه تلقائياً.';
                }
            } catch (\Exception $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                error_log("Set Default Bank Account Error: " . $e->getMessage());
                $error_message = 'خطأ أثناء تعيين الحساب الرئيسي.';
            }
        }
    }

    // 🆕 [حذف منطقي] إخفاء حساب بنكي من قوائم الاختيار المستقبلية، مع الحفاظ الكامل على كل سجلاته المالية السابقة (سحب/إيداع/مطابقة/مصاريف/سداد ديون)
    if (isset($_POST['action_delete_bank_account'])) {
        $delete_bank_id = intval($_POST['delete_bank_account_id'] ?? 0);

        if ($delete_bank_id > 0 && isset($pdo)) {
            try {
                // 🛡️ التحقق أن الحساب يخص فعلاً الفرع الحالي قبل أي تعديل
                $stmtChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                $stmtChk->execute([$delete_bank_id, $branch_id]);
                if (!$stmtChk->fetchColumn()) {
                    $error_message = 'الحساب البنكي المحدد لا يخص هذا الفرع أو محذوف مسبقاً.';
                } else {
                    // 🆕 لا يُحذف الصف فعلياً - فقط يُخفى عن قوائم الاختيار، وتبقى كل السجلات المالية السابقة تعرض اسم البنك ورقم الحساب الصحيحين تاريخياً بلا أي فقدان بيانات
                    $stmt = $pdo->prepare("UPDATE branch_banks SET is_deleted = 1, is_default = 0 WHERE id = ?");
                    $stmt->execute([$delete_bank_id]);
                    $success_message = '✅ تم إخفاء الحساب البنكي من قوائم الاختيار المستقبلية، مع الحفاظ الكامل على كل سجلاته المالية السابقة.';
                }
            } catch (\Exception $e) {
                error_log("Delete Bank Account Error: " . $e->getMessage());
                $error_message = 'خطأ أثناء حذف الحساب البنكي.';
            }
        }
    }

    // 🆕 [ترصيد بنكي] السحب النقدي (بنك → درج) والإيداع النقدي (درج → بنك) لحساب بنكي محدد
    if (isset($_POST['action_bank_cash_transfer'])) {
        $transfer_bank_id = intval($_POST['transfer_bank_account_id'] ?? 0);
        $transfer_type    = in_array($_POST['transfer_type'] ?? '', ['withdrawal', 'deposit'], true) ? $_POST['transfer_type'] : '';
        $transfer_amount  = floatval($_POST['transfer_amount'] ?? 0);
        $transfer_notes   = trim($_POST['transfer_notes'] ?? '');

        if ($transfer_bank_id > 0 && $transfer_amount > 0 && !empty($transfer_type) && isset($pdo)) {
            try {
                // 🛡️ التحقق أن الحساب البنكي المختار يخص فعلاً الفرع الحالي، وغير محذوف منطقياً
                $stmtBankChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                $stmtBankChk->execute([$transfer_bank_id, $branch_id]);
                if (!$stmtBankChk->fetchColumn()) {
                    $error_message = 'الحساب البنكي المحدد لا يخص هذا الفرع أو محذوف.';
                } else {
                    $stmt = $pdo->prepare("INSERT INTO bank_cash_transfers (branch_id, bank_account_id, transfer_type, amount, notes, done_by) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$branch_id, $transfer_bank_id, $transfer_type, $transfer_amount, $transfer_notes, $_SESSION['user_id']]);

                    $type_label = ($transfer_type === 'withdrawal') ? 'سحب من البنك للدرج' : 'إيداع من الدرج للبنك';
                    $success_message = "🏦 تم تسجيل عملية ($type_label) بمبلغ " . number_format($transfer_amount, 3) . ' بنجاح.';
                }
            } catch (\Exception $e) {
                error_log("Bank Cash Transfer Error: " . $e->getMessage());
                $error_message = 'خطأ أثناء تسجيل عملية السحب/الإيداع.';
            }
        } else {
            $error_message = 'يرجى اختيار الحساب البنكي، نوع العملية، وإدخال مبلغ صحيح.';
        }
    }

    // 🆕 [ترصيد بنكي] تأكيد مطابقة الرصيد البنكي الفعلي مع رصيد السيستم لحساب بنكي محدد
    if (isset($_POST['action_submit_bank_reconciliation'])) {
        $recon_bank_id = intval($_POST['recon_bank_account_id'] ?? 0);
        $recon_actual  = floatval($_POST['recon_actual_balance'] ?? 0);
        $recon_notes   = trim($_POST['recon_notes'] ?? '');

        if ($recon_bank_id > 0 && isset($pdo)) {
            try {
                $stmtBankChk = $pdo->prepare("SELECT id, is_default FROM branch_banks WHERE id = ? AND branch_id = ? LIMIT 1");
                $stmtBankChk->execute([$recon_bank_id, $branch_id]);
                $bankRow = $stmtBankChk->fetch(PDO::FETCH_ASSOC);

                if (!$bankRow) {
                    $error_message = 'الحساب البنكي المحدد لا يخص هذا الفرع.';
                } else {
                    // 🛡️ إعادة حساب رصيد السيستم بالسيرفر مباشرة، لا يُوثق بأي قيمة من العميل
                    $recon_system = calculate_bank_system_balance($pdo, $branch_id, $recon_bank_id, intval($bankRow['is_default']) === 1);
                    $recon_variance = $recon_actual - $recon_system;

                    $stmt = $pdo->prepare("INSERT INTO bank_reconciliations (branch_id, bank_account_id, reconciliation_date, system_balance, actual_balance, variance, notes, reconciled_by) VALUES (?, ?, CURDATE(), ?, ?, ?, ?, ?)");
                    $stmt->execute([$branch_id, $recon_bank_id, $recon_system, $recon_actual, $recon_variance, $recon_notes, $_SESSION['user_id']]);

                    $success_message = '🏦 تم تأكيد مطابقة الحساب البنكي بنجاح! الفارق المسجَّل: ' . number_format($recon_variance, 3) . '.';
                }
            } catch (\Exception $e) {
                error_log("Bank Reconciliation Error: " . $e->getMessage());
                $error_message = 'خطأ أثناء تأكيد المطابقة البنكية.';
            }
        } else {
            $error_message = 'يرجى اختيار الحساب البنكي المطلوب مطابقته.';
        }
    }

    // معالجة سداد جزء أو كامل الدين للموردين
    if (isset($_POST['pay_supplier_debt'])) {
        $purchase_id = intval($_POST['purchase_id'] ?? 0);
        $pay_amount  = floatval($_POST['pay_amount'] ?? 0);
        $debt_payment_source = in_array($_POST['debt_payment_source'] ?? '', ['cash_drawer', 'bank_account'], true) ? $_POST['debt_payment_source'] : 'cash_drawer';
        $debt_bank_account_id = null;

        if ($purchase_id > 0 && $pay_amount > 0 && isset($pdo)) {
            try {
                $pdo->beginTransaction();

                // 🛡️ [إصلاح حرج] قفل الفاتورة والتحقق من ملكيتها للفرع الحالي + كونها فعلاً دين آجل، قبل أي تعديل
                $stmtLock = $pdo->prepare("SELECT id, total_amount, branch_id, payment_method FROM purchases WHERE id = ? FOR UPDATE");
                $stmtLock->execute([$purchase_id]);
                $invoiceData = $stmtLock->fetch(PDO::FETCH_ASSOC);

                // 🛡️ التحقق من الحساب البنكي المختار (إن وُجد) ينتمي فعلاً لنفس الفرع وغير محذوف
                if ($debt_payment_source === 'bank_account') {
                    $requested_bank_id = intval($_POST['debt_bank_account_id'] ?? 0);
                    if ($requested_bank_id > 0) {
                        $stmtBankChk = $pdo->prepare("SELECT id FROM branch_banks WHERE id = ? AND branch_id = ? AND is_deleted = 0 LIMIT 1");
                        $stmtBankChk->execute([$requested_bank_id, $branch_id]);
                        if ($stmtBankChk->fetchColumn()) { $debt_bank_account_id = $requested_bank_id; }
                    }
                }

                if (!$invoiceData) {
                    $pdo->rollBack();
                    $error_message = 'الفاتورة المحددة غير موجودة.';
                } elseif ($invoiceData['payment_method'] !== 'دائن') {
                    $pdo->rollBack();
                    $error_message = 'هذه الفاتورة ليست ديناً آجلاً قابلاً للسداد.';
                } elseif ($user_role !== 'executive' && intval($invoiceData['branch_id']) !== $actual_branch_id) {
                    $pdo->rollBack();
                    $error_message = 'خطأ أمني: غير مصرح لك بسداد دين يخص فرعاً آخر.';
                } else {
                    $current_remaining = floatval($invoiceData['total_amount']);

                    // 🛡️ [إصلاح حرج] منع سداد مبلغ أكبر من المتبقي فعلياً (كان يمكن أن يجعل الدين رقماً سالباً)
                    if ($pay_amount > $current_remaining) {
                        $pdo->rollBack();
                        $error_message = '⚠️ مبلغ السداد المُدخل (' . number_format($pay_amount, 3) . ') أكبر من المبلغ المتبقي فعلياً (' . number_format($current_remaining, 3) . ').';
                    } else {
                        $stmt = $pdo->prepare("UPDATE purchases SET total_amount = total_amount - ? WHERE id = ?");
                        $stmt->execute([$pay_amount, $purchase_id]);
                        
                        $stmtLog = $pdo->prepare("INSERT INTO purchase_payments (purchase_id, amount_paid, paid_by, payment_source, bank_account_id, payment_date) VALUES (?, ?, ?, ?, ?, NOW())");
                        $stmtLog->execute([$purchase_id, $pay_amount, $_SESSION['user_id'], $debt_payment_source, $debt_bank_account_id]);

                        $remaining = $current_remaining - $pay_amount;
                        if ($remaining <= 0) {
                            $pdo->prepare("UPDATE purchases SET payment_method = 'نقدي/مسدد', total_amount = 0.000 WHERE id = ?")->execute([$purchase_id]);
                        }
                        $pdo->commit();
                        $success_message = 'تم تسجيل الدفعة المالية وتحديث الدين بنجاح مالي تام! 💳✅';
                    }
                }
            } catch (\PDOException $e) {
                if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
                error_log("Debt Payment Error: " . $e->getMessage());
                $error_message = 'خطأ مالي أثناء تحديث دفعة الدين.';
            }
        }
    }

    // 🔒 الإغلاق الشامل للوردية: نقدي + فيزا + تحويل، يُحسب كل المتوقع بالسيرفر ويُحفظ باسم من أغلق الصندوق
    if (isset($_POST['action_submit_daily_close'])) {
        // 🔐 الإغلاق حصري لمدير الفرع أو المدير التنفيذي
        if (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true)) {
            $error_message = '🔐 إصدار الإغلاق وتصفير الصندوق حصري لمدير الفرع أو المدير التنفيذي.';
        } else {
        $closing_date = date('Y-m-d');
        $closing_time = date('H:i:s');
        try {
            if (isset($pdo) && function_exists('cc_shift_summary')) {
                $sum = cc_shift_summary($pdo, (int)$branch_id);
                $posted_since = (string)($_POST['shift_since'] ?? '');
                if ($posted_since !== '' && $posted_since !== (string)$sum['since']) {
                    $error_message = '⚠️ هذه الوردية أُغلقت بالفعل (ربما من جهاز آخر أو بضغطة مكررة). تم تحديث الأرقام — راجعها قبل إغلاق جديد.';
                } else {
                    $num = fn($k) => (isset($_POST[$k]) && $_POST[$k] !== '' && is_numeric($_POST[$k])) ? round(max(0, (float)$_POST[$k]), 3) : null;
                    $sys_cash = (float)$sum['expected_cash'];
                    $act_cash = $num('actual_cash_input') ?? 0.0;
                    $variance = round($act_cash - $sys_cash, 3);
                    $status = $variance < -0.0005 ? 'deficit' : ($variance > 0.0005 ? 'surplus' : 'balanced');
                    $card_actual = $num('card_actual'); $bank_actual = $num('bank_actual');
                    $card_var = $card_actual === null ? 0.0 : round($card_actual - $sum['card_system'], 3);
                    $bank_var = $bank_actual === null ? 0.0 : round($bank_actual - $sum['bank_system'], 3);
                    $float_left = min($act_cash, $num('float_left') ?? 0.0);
                    $den = [];
                    foreach ((array)json_decode((string)($_POST['denominations_json'] ?? ''), true) as $dv => $dq) { $dq = (int)$dq; if ($dq > 0 && is_numeric($dv)) $den[(string)(float)$dv] = $dq; }
                    $cashier = mb_substr(trim(strip_tags((string)($_POST['cashier_name'] ?? ''))), 0, 255);
                    $notes = mb_substr(trim(strip_tags((string)($_POST['close_notes'] ?? ''))), 0, 500);

                    $pdo->prepare("INSERT INTO daily_closings (branch_id, closing_date, closing_time, system_cash, actual_cash, variance, status, closed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$branch_id, $closing_date, $closing_time, $sys_cash, $act_cash, $variance, $status, $_SESSION['user_id']]);
                    $close_id = (int)$pdo->lastInsertId();
                    $sumStore = $sum; unset($sumStore['cashiers']);
                    $sumStore['cashiers'] = $sum['cashiers'];
                    try {
                        $pdo->prepare("UPDATE daily_closings SET closed_by_name = ?, cashier_names = ?, shift_start = ?, opening_float = ?, cash_sales = ?, cash_refunds = ?, cash_out = ?, card_system = ?, card_actual = ?, card_variance = ?, bank_system = ?, bank_actual = ?, bank_variance = ?, net_sales = ?, invoices_count = ?, discounts_total = ?, voids_count = ?, voids_amount = ?, float_left = ?, denominations = ?, summary_json = ?, notes = ? WHERE id = ?")
                            ->execute([$cc_closer_name, $cashier, $sum['first_shift'] ? null : $sum['since'], $sum['opening_float'], $sum['cash_sales'], $sum['cash_refunds'], $sum['cash_out'], $sum['card_system'], $card_actual, $card_var, $sum['bank_system'], $bank_actual, $bank_var, $sum['net_sales'], $sum['invoices_count'], $sum['discounts_total'], $sum['voids_count'], $sum['voids_amount'], $float_left, $den ? json_encode($den) : null, json_encode($sumStore, JSON_UNESCAPED_UNICODE), $notes, $close_id]);
                    } catch (\Exception $e) { error_log('Daily close details: ' . $e->getMessage()); }
                    // 🔁 ترحيل الفكّة كرصيد افتتاحي للوردية التالية (بعد لحظة الإغلاق)
                    if ($float_left > 0.0005) {
                        try {
                            $pdo->prepare("INSERT INTO cash_injections (branch_id, amount, notes, injected_by, created_at) SELECT ?, ?, ?, ?, DATE_ADD(created_at, INTERVAL 1 SECOND) FROM daily_closings WHERE id = ?")
                                ->execute([$branch_id, $float_left, 'فكّة مُرحّلة من الإغلاق #' . $close_id, $_SESSION['user_id'], $close_id]);
                        } catch (\Exception $e) { error_log('Float carry: ' . $e->getMessage()); }
                    }
                    $success_message = "🔒 تم إصدار الإغلاق #$close_id باسم " . htmlspecialchars($cc_closer_name) . " وتصفير الصندوق وبدء وردية جديدة. النقد: " . ($status === 'balanced' ? 'مطابق ✔' : ($status === 'deficit' ? 'عجز ' . number_format(-$variance, 3) : 'زيادة ' . number_format($variance, 3))) . ($card_actual !== null ? ' — الفيزا: ' . (abs($card_var) < 0.0005 ? 'مطابقة ✔' : ($card_var < 0 ? 'عجز ' . number_format(-$card_var, 3) : 'زيادة ' . number_format($card_var, 3))) : '') . ' 🖨️';
                    $trigger_print_js = true;
                    $stPr = $pdo->prepare("SELECT c.*, u.username FROM daily_closings c LEFT JOIN users u ON c.closed_by = u.id WHERE c.id = ?");
                    $stPr->execute([$close_id]);
                    $printed_closing_data = $stPr->fetch(PDO::FETCH_ASSOC) ?: [];
                }
            }
        } catch (\Exception $e) {
            error_log("Daily Close Error: " . $e->getMessage());
            $error_message = "خطأ أثناء قيد الإغلاق.";
        }
        }
    }

    }
}

// 🗓️ معايير الفرز
$current_year_month = date('Y-m');
$start_date     = $_GET['start_date'] ?? date('Y-m-d'); // 📅 الافتراضي: اليوم
$end_date       = $_GET['end_date'] ?? date('Y-m-d');
$search_company = trim($_GET['search_company'] ?? '');
$is_credit_only = trim($_GET['is_credit_only'] ?? 'all'); 

$branches_list = [];
$current_branch_name = "الفرع الحالي";
$suppliers_suggestions = [];
$closings_history = [];
$branch_bank_accounts = [];
$bank_recon_history = [];

if (isset($pdo)) {
    try {
        try {
            $branches_list = $pdo->query("SELECT id, branch_name FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch(\Exception $e) {
            $branches_list = [['id' => 1, 'branch_name' => 'الفرع الرئيسي']];
        }

        foreach ($branches_list as $b) {
            if ($b['id'] == $branch_id) { $current_branch_name = $b['branch_name']; break; }
        }

        $suppliers_suggestions = $pdo->query("SELECT DISTINCT supplier_name FROM purchases WHERE supplier_name IS NOT NULL AND supplier_name != '' ORDER BY supplier_name ASC")->fetchAll(PDO::FETCH_COLUMN);
        
        $stmtHistoryClosings = $pdo->prepare("SELECT c.*, u.username FROM daily_closings c LEFT JOIN users u ON c.closed_by = u.id WHERE c.branch_id = ? ORDER BY c.id DESC LIMIT 200");
        $stmtHistoryClosings->execute([$branch_id]);
        $closings_history = $stmtHistoryClosings->fetchAll(PDO::FETCH_ASSOC);

        // 🆕 [ترصيد بنكي] جلب حسابات الفرع البنكية مع رصيد السيستم المحتسب لكل حساب على حدة
        $stmtBankAccs = $pdo->prepare("SELECT * FROM branch_banks WHERE branch_id = ? AND is_deleted = 0 ORDER BY is_default DESC, id ASC");
        $stmtBankAccs->execute([$branch_id]);
        $rawBankAccs = $stmtBankAccs->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rawBankAccs as $acc) {
            $acc['calculated_system_balance'] = calculate_bank_system_balance($pdo, $branch_id, $acc['id'], intval($acc['is_default']) === 1);
            $branch_bank_accounts[] = $acc;
        }

        // 🆕 [ترصيد بنكي] سجل المطابقات السابقة لكل حسابات هذا الفرع
        $stmtReconHist = $pdo->prepare("SELECT r.*, bb.bank_name_ar, bb.account_number, u.username 
                                        FROM bank_reconciliations r 
                                        LEFT JOIN branch_banks bb ON r.bank_account_id = bb.id 
                                        LEFT JOIN users u ON r.reconciled_by = u.id 
                                        WHERE r.branch_id = ? ORDER BY r.id DESC LIMIT 30");
        $stmtReconHist->execute([$branch_id]);
        $bank_recon_history = $stmtReconHist->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        error_log("Accounts Main Data Fetch Error: " . $e->getMessage());
    }
}
$where_clauses = ["invoice_date BETWEEN ? AND ?"];
$query_params  = [$start_date, $end_date];
if (!empty($search_company)) { $where_clauses[] = "supplier_name LIKE ?"; $query_params[] = "%" . $search_company . "%"; }
if ($is_credit_only === 'credit') { $where_clauses[] = "payment_method = 'دائن'"; }
$where_string = implode(" AND ", $where_clauses);

$all_invoices = [];
if (isset($pdo)) {
    try {
        $stmtInvoices = $pdo->prepare("SELECT * FROM purchases WHERE $where_string ORDER BY invoice_date DESC, id DESC");
        $stmtInvoices->execute($query_params);
        $all_invoices = $stmtInvoices->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {}
}

// 📊 الحسابات المالية الكلية للفرع
$total_purchases = 0.000; $pos_cash_income = 0.000; $total_pos_income = 0.000; $credit_debts = 0.000; $cash_expenses = 0.000;
$cash_ledger_pool = []; $bank_ledger_pool = []; $purchases_ledger_pool = []; $credit_ledger_pool = [];
$today_target_cash = 0.000; $pending_injections_total = 0.000; $pending_injections_log = [];

if (isset($pdo)) {
    try {
        $stmtStat = $pdo->prepare("SELECT SUM(total_amount) FROM purchases WHERE invoice_date BETWEEN ? AND ?");
        $stmtStat->execute([$start_date, $end_date]); $total_purchases = floatval($stmtStat->fetchColumn() ?? 0.000);

        $stmtCredit = $pdo->prepare("SELECT SUM(total_amount) FROM purchases WHERE payment_method = 'دائن' AND invoice_date BETWEEN ? AND ?");
        $stmtCredit->execute([$start_date, $end_date]); $credit_debts = floatval($stmtCredit->fetchColumn() ?? 0.000);

        $stmtPosAll = $pdo->prepare("SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND DATE(created_at) BETWEEN ? AND ?");
        $stmtPosAll->execute([$branch_id, $start_date, $end_date]); $total_pos_income = floatval($stmtPosAll->fetchColumn() ?? 0.000);

        require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
        $stmtPosCash = $pdo->prepare("SELECT SUM(" . ps_cash_sql() . ") FROM orders_payments WHERE branch_id = ? AND DATE(created_at) BETWEEN ? AND ?");
        $stmtPosCash->execute([$branch_id, $start_date, $end_date]); $pos_cash_income = floatval($stmtPosCash->fetchColumn() ?? 0.000);

        // حساب المصاريف النقدية المخصومة من صندوق الكاشير للفرع
        $stmtCashExp = $pdo->prepare("SELECT SUM(amount) FROM branch_expenses WHERE branch_id = ? AND payment_source = 'cash_drawer' AND expense_date BETWEEN ? AND ?");
        $stmtCashExp->execute([$branch_id, $start_date, $end_date]); $cash_expenses = floatval($stmtCashExp->fetchColumn() ?? 0.000);

        $stmtSalesPool = $pdo->prepare("SELECT id, customer_name, total_amount, payment_method, pay_cash, pay_visa, pay_bank, created_at FROM orders_payments WHERE branch_id = ? AND DATE(created_at) BETWEEN ? AND ? ORDER BY id ASC");
        $stmtSalesPool->execute([$branch_id, $start_date, $end_date]);
        foreach ($stmtSalesPool->fetchAll(PDO::FETCH_ASSOC) as $sale) {
            $row = [ 'id' => 'POS-' . $sale['id'], 'detail' => 'إيراد مبيعات الكاشير: ' . $sale['customer_name'], 'date' => date('Y-m-d', strtotime($sale['created_at'])), 'amount' => floatval($sale['total_amount']), 'type' => 'deposit' ];
            $purchases_ledger_pool[] = $row;
            if ($sale['payment_method'] === 'split') { // 🔀 الجزء النقدي للصندوق والباقي للبنك
                $sp = ps_parts($sale); $nc = round($sp['visa'] + $sp['bank'], 3);
                if (abs($sp['cash']) > 0.0005) $cash_ledger_pool[] = ['amount' => $sp['cash'], 'detail' => $row['detail'] . ' (جزء نقدي)'] + $row;
                if (abs($nc) > 0.0005) $bank_ledger_pool[] = ['amount' => $nc, 'detail' => $row['detail'] . ' (جزء فيزا/تحويل)'] + $row;
            } elseif ($sale['payment_method'] === 'cash') { $cash_ledger_pool[] = $row; } else { $bank_ledger_pool[] = $row; }
        }

        $stmtPurPool = $pdo->prepare("SELECT id, supplier_name, total_amount, payment_method, invoice_date FROM purchases WHERE invoice_date BETWEEN ? AND ? ORDER BY id ASC");
        $stmtPurPool->execute([$start_date, $end_date]);
        foreach ($stmtPurPool->fetchAll(PDO::FETCH_ASSOC) as $pur) {
            $row = [ 'id' => 'PUR-' . $pur['id'], 'detail' => 'مشتريات مورد: ' . $pur['supplier_name'], 'date' => date('Y-m-d', strtotime($pur['invoice_date'])), 'amount' => floatval($pur['total_amount']), 'type' => 'expense' ];
            if ($pur['payment_method'] === 'دائن') { $credit_ledger_pool[] = $row; }
            else {
                if ($pur['payment_method'] === 'نقدي' || $pur['payment_method'] === 'نقدي/مسدد') { $cash_ledger_pool[] = $row; }
                elseif ($pur['payment_method'] === 'فيزا' || $pur['payment_method'] === 'بنكي') { $bank_ledger_pool[] = $row; }
            }
        }

        // 🔄 [التصفير الحسابي للمناوبة الحية] يستخدم نفس الدالة الموحّدة المستخدمة أيضاً عند تأكيد الإغلاق الفعلي، لضمان عدم وجود أي تباين بين الرقم المعروض والرقم المُعتمد فعلياً
        $today_target_cash = calculate_expected_system_cash($pdo, $branch_id);
        $shift_summary = function_exists('cc_shift_summary') ? cc_shift_summary($pdo, (int)$branch_id) : null;

        // 🆕 [رصيد افتتاحي] لعرض إجمالي المبالغ المُسلَّمة للكاشير منذ آخر إغلاق بشفافية بمحطة الإغلاق
        $stmtLastCloseDisp = $pdo->prepare("SELECT created_at FROM daily_closings WHERE branch_id = ? ORDER BY id DESC LIMIT 1");
        $stmtLastCloseDisp->execute([$branch_id]);
        $last_close_ts_disp = $stmtLastCloseDisp->fetchColumn() ?: '2000-01-01 00:00:00';

        $stmtInjDisp = $pdo->prepare("SELECT SUM(amount) FROM cash_injections WHERE branch_id = ? AND created_at > ?");
        $stmtInjDisp->execute([$branch_id, $last_close_ts_disp]);
        $pending_injections_total = floatval($stmtInjDisp->fetchColumn() ?? 0.000);

        $stmtInjLog = $pdo->prepare("SELECT ci.*, u.username FROM cash_injections ci LEFT JOIN users u ON ci.injected_by = u.id WHERE ci.branch_id = ? AND ci.created_at > ? ORDER BY ci.id DESC");
        $stmtInjLog->execute([$branch_id, $last_close_ts_disp]);
        $pending_injections_log = $stmtInjLog->fetchAll(PDO::FETCH_ASSOC);

    } catch (\Exception $e) {}
}

// 🛡️ [إصلاح] جلب بيانات الفرع الحقيقية (السجل التجاري، الرقم الضريبي، الهاتف) من branch_settings لاستخدامها بترويسة التقارير المطبوعة
// بدل بيانات وهمية ثابتة بالكود لا تعكس الفرع الفعلي المعروض
$print_cr_number = '';
$print_tax_number = '';
$print_phone = '';
$print_company_name_en = 'SAYYAR TEA';
if (isset($pdo)) {
    try {
        $stmtBranchInfo = $pdo->prepare("SELECT cr_number, tax_number, phone_number, company_name_en FROM branch_settings WHERE id = ? LIMIT 1");
        $stmtBranchInfo->execute([$branch_id]);
        $branchInfoRow = $stmtBranchInfo->fetch(PDO::FETCH_ASSOC);
        if ($branchInfoRow) {
            $print_cr_number = $branchInfoRow['cr_number'] ?? '';
            $print_tax_number = $branchInfoRow['tax_number'] ?? '';
            $print_phone = $branchInfoRow['phone_number'] ?? '';
            $print_company_name_en = !empty($branchInfoRow['company_name_en']) ? $branchInfoRow['company_name_en'] : 'SAYYAR TEA';
        }
    } catch (\Exception $e) {}
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>شاي سيّار - دفاتر حسابات الفرع</title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root { 
            --acc-bg-outer: #0E121A; --acc-bg-main: #EFEBE3; --acc-bg-card: #FFFFFF; 
            --acc-red: #B82929; --acc-green: #0F754C; --acc-orange: #D97706; 
            --acc-text: #222222; --acc-muted: #666666; --acc-border: #E2E8F0; 
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: 'Tajawal', sans-serif; }
        body { background-color: var(--acc-bg-outer); min-height: 100vh; overflow-x: hidden; transition: all 0.4s ease; position: relative; }
        
        .acc-page-wrapper { display: flex; width: 100%; min-height: 100vh; position: relative; }
        .sys-sidebar { position: fixed !important; top: 0; right: -260px !important; bottom: 0; width: 260px; background: #121824; z-index: 9999 !important; transition: right 0.3s cubic-bezier(0.4, 0, 0.2, 1) !important; box-shadow: -5px 0 25px rgba(0,0,0,0.3); }
        body.sidebar-show .sys-sidebar { right: 0 !important; }
        
        .sidebar-overlay { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.4); z-index: 9998; display: none; backdrop-filter: blur(2px); }
        body.sidebar-show .sidebar-overlay { display: block; }

        .acc-content-container { background-color: var(--acc-bg-main); flex-grow: 1; width: 100%; padding: 25px; text-align: right; transition: all 0.3s ease; }
        .acc-header-zone { display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid rgba(184, 41, 41, 0.15); padding-bottom: 15px; margin-bottom: 25px; flex-wrap: wrap; gap: 15px; }
        
        .acc-cup-toggle { width: 44px; height: 44px; display: inline-flex; justify-content: center; align-items: center; cursor: pointer; border-radius: 50%; background: rgba(184, 41, 41, 0.08); border: 1px solid rgba(184, 41, 41, 0.15); padding: 0; margin: 0; }
        .acc-cup-toggle img { width: 24px; height: 24px; object-fit: contain; }
        
        .filter-date-card { background: var(--acc-bg-card); padding: 20px; border-radius: 12px; margin-bottom: 25px; border: 1px solid var(--acc-border); }
        .filter-form { display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap; }
        .filter-group { display: flex; flex-direction: column; gap: 6px; width: 100%; max-width: 200px; }
        .filter-group input, .filter-group select { width: 100%; padding: 10px; border: 1px solid #CBD5E0; border-radius: 8px; font-size: 13px; }
        .btn-filter-submit { background-color: var(--acc-red); color: white; border: none; padding: 11px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; }
        
        .finance-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .finance-card { background: var(--acc-bg-card); padding: 18px; border-radius: 16px; display: flex; align-items: center; justify-content: space-between; border: 1px solid var(--acc-border); border-right: 5px solid var(--acc-border); }
        .card-interactive-action-btn { width: 44px; height: 44px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; cursor: pointer; border: none; }
        
        .page-flex-grid { display: flex; gap: 20px; width: 100%; flex-wrap: wrap; }
        .grid-main-column { flex: 1.4; min-width: 320px; }
        .grid-side-column { flex: 1; min-width: 320px; }
        
        .table-responsive { width: 100%; overflow-x: auto !important; border: 1px solid var(--acc-border); border-radius: 10px; }
        table { width: 100%; border-collapse: collapse; text-align: right; font-size: 13px; background: white; }
        th { background-color: #F1ECE4; padding: 12px; font-weight: 700; }
        td { padding: 12px; border-bottom: 1px solid var(--acc-border); }
        
        .badge-payment { padding: 4px 8px; border-radius: 6px; font-weight: 700; font-size: 11px; display: inline-block; }
        .badge-cash { background-color: #D1FAE5; color: var(--acc-green); border: 1px solid #A7F3D0; }
        .badge-visa { background-color: #E0F2FE; color: #0284C7; border: 1px solid #BAE6FD; }
        .badge-credit { background-color: #FEE2E2; color: var(--acc-red); border: 1px solid #FCA5A5; }
        .debt-input { padding: 6px; border: 1px solid #CBD5E0; border-radius: 6px; width: 90px; text-align: center; }
        .btn-pay-debt { background-color: var(--acc-green); color: white; border: none; padding: 7px 14px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }

        .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000000; display: none; justify-content: center; align-items: center; backdrop-filter: blur(4px); }
        .modal-card { background: white; width: 90%; max-width: 850px; border-radius: 20px; padding: 25px; text-align: right; }
        .btn-print-master { background-color: var(--acc-text); color: white; border: none; padding: 11px 20px; border-radius: 8px; font-size: 13px; cursor: pointer; }
        
        .exec-branch-switcher-select { padding: 8px 14px; border-radius: 8px; border: 1px solid var(--acc-red); font-size: 13px; font-weight: bold; color: var(--acc-red); background: #FFF; outline: none; cursor: pointer; }
    </style>
</head>
<body>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<div class="acc-page-wrapper">
    <?php if (file_exists('sidebar.php')) { include 'sidebar.php'; } ?>

    <div class="acc-content-container">
        <div class="acc-header-zone">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div class="acc-cup-toggle" id="accCupBtn">
                    <?php if (file_exists('logo_cup.png')): ?>
                        <img src="logo_cup.png" alt="لوجو شاي سيار">
                    <?php else: ?>
                        <i class="bi bi-cup-hot-fill"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <h1 style="color:var(--acc-red); font-size:24px; font-weight:700;">الدفاتر المالية والحسابات الفرعية</h1>
                    <span style="font-size:12px; color:#555; font-weight:bold;">📍 <?php echo htmlspecialchars($current_branch_name); ?> <span style="color:var(--acc-red); background:#FEE2E2; padding:1px 6px; border-radius:4px;">معرّف #<?php echo htmlspecialchars($branch_id); ?></span></span>
                </div>
            </div>

            <!-- 🎯 [خيار التبديل بين الفروع خاص بالمدير التنفيذي حصراً] -->
            <?php if ($user_role === 'executive'): ?>
                <div style="display:flex; align-items:center; gap:8px;">
                    <span style="font-size:12px; font-weight:bold;">معاينة حسابات فرع:</span>
                    <select class="exec-branch-switcher-select" onchange="window.location.href='accounts.php?switch_branch_id=' + this.value">
                        <?php foreach ($branches_list as $b): ?>
                            <option value="<?php echo $b['id']; ?>" <?php echo ($b['id'] == $branch_id) ? 'selected' : ''; ?>>
                                📍 <?php echo htmlspecialchars($b['branch_name'] ?? 'فرع #' . $b['id']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($success_message)): ?>
            <div style="background:#D1FAE5; color:var(--acc-green); padding:12px; border-radius:8px; margin-bottom:20px; font-weight:bold; border:1px solid #A7F3D0;"><?php echo $success_message; ?></div>
        <?php endif; ?>
        <?php if (!empty($error_message)): ?>
            <div style="background:#FEE2E2; color:var(--acc-red); padding:12px; border-radius:8px; margin-bottom:20px; font-weight:bold; border:1px solid #FCA5A5;"><i class="bi bi-exclamation-octagon-fill"></i> <?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <div class="filter-date-card">
            <form method="GET" class="filter-form">
                <div class="filter-group"><label>من تاريخ</label><input type="date" name="start_date" id="globalStartDate" value="<?php echo htmlspecialchars($start_date); ?>"></div>
                <div class="filter-group"><label>إلى تاريخ</label><input type="date" name="end_date" id="globalEndDate" value="<?php echo htmlspecialchars($end_date); ?>"></div>
                <div class="filter-group">
                    <label>نوع المديونية</label>
                    <select name="is_credit_only">
                        <option value="all" <?php echo $is_credit_only === 'all' ? 'selected' : ''; ?>>📂 جميع الفواتير</option>
                        <option value="credit" <?php echo $is_credit_only === 'credit' ? 'selected' : ''; ?>>🚨 الحسابات الدائنة (آجل)</option>
                    </select>
                </div>
                <button type="submit" class="btn-filter-submit"><i class="bi bi-search"></i> تصفية الاستعلام</button>
            </form>
        </div>

        <div class="finance-grid">
            <div class="finance-card" style="border-right-color: #4B5563;">
                <div><h3>💵 إجمالي المبيعات (إيراد)</h3><p style="color:var(--acc-green); font-size:20px; font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($total_pos_income, 3); ?></p></div>
                <button class="card-interactive-action-btn" style="background:rgba(15, 117, 76, 0.08); color:var(--acc-green);" onclick="openAccountModal('total_pos_sales')"><i class="bi bi-arrow-down-left-square-fill"></i></button>
            </div>
            <div class="finance-card" style="border-right-color: var(--acc-red);">
                <div><h3>💸 إجمالي المشتريات (مصاريف)</h3><p style="color:var(--acc-red); font-size:20px; font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($total_purchases, 3); ?></p></div>
                <button class="card-interactive-action-btn" style="background:rgba(184, 41, 41, 0.08); color:var(--acc-red);" onclick="openAccountModal('bank')"><i class="bi bi-arrow-up-right-square-fill"></i></button>
            </div>
            <div class="finance-card" style="border-right-color: var(--acc-green);">
                <div><h3>صندوق المبيعات النقدي</h3><p style="font-size:20px; font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($pos_cash_income, 3); ?></p></div>
                <button class="card-interactive-action-btn" style="background:rgba(15, 117, 76, 0.05); color:var(--acc-green);" onclick="openAccountModal('cash')"><i class="bi bi-cash-coin"></i></button>
            </div>
            <div class="finance-card" style="border-right-color: var(--acc-orange);">
                <div><h3>مصاريف الدرج المسددة</h3><p style="color:var(--acc-orange); font-size:20px; font-weight:bold;"><?php echo get_omr_symbol() . ' ' . number_format($cash_expenses, 3); ?></p></div>
                <a href="expenses.php" class="card-interactive-action-btn" style="background:rgba(217, 119, 6, 0.08); color:var(--acc-orange); text-decoration:none;"><i class="bi bi-receipt"></i></a>
            </div>
        </div>

        <?php if (!empty($shift_summary)): ?>
        <?php
        // 🔒 محطة التقفيل والإغلاق اليومي (تصميم جديد): نقدي + فيزا + تحويل، عدّ الفئات، والحفظ باسم من أغلق الصندوق
        $cs = $shift_summary;
        $cc_closer = $cc_closer_name;
        $cc_dur_min = $cs['first_shift'] ? null : max(0, (int)round((time() - strtotime($cs['since'])) / 60));
        $cc_cashier_opts = array_values(array_unique(array_filter(array_merge(array_map(fn($c) => $c['name'], $cs['cashiers']), [$cc_closer]), fn($n) => $n !== '' && $n !== 'غير محدد')));
        $m3 = fn($v) => number_format((float)$v, 3);
        ?>
        <style>
            .ccs{background:#fff;border-radius:18px;border:1px solid var(--acc-border);overflow:hidden;margin-bottom:22px;box-shadow:0 6px 24px rgba(0,0,0,.05)}
            .ccs-head{background:linear-gradient(135deg,#1F2937,#7F1D1D);color:#fff;padding:18px 20px;display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between;align-items:center}
            .ccs-head h3{font-size:18px;margin:0;display:flex;gap:8px;align-items:center}
            .ccs-chips{display:flex;gap:8px;flex-wrap:wrap}.ccs-chip{background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.25);padding:5px 10px;border-radius:20px;font-size:12px;font-weight:700}
            .ccs-body{padding:18px 20px}
            .ccs-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-bottom:16px}
            .ccs-tile{border-radius:14px;padding:12px 14px;border:1px solid var(--acc-border);background:#FAFAF9}
            .ccs-tile small{display:block;font-size:12px;color:#555;font-weight:700}.ccs-tile b{display:block;font-size:22px;margin:2px 0}.ccs-tile i{font-style:normal;font-size:11px;color:#777}
            .ccs-tile.cash{background:#ECFDF5;border-color:#A7F3D0}.ccs-tile.cash b{color:#047857}
            .ccs-tile.card{background:#EFF6FF;border-color:#BFDBFE}.ccs-tile.card b{color:#1D4ED8}
            .ccs-tile.bank{background:#F5F3FF;border-color:#DDD6FE}.ccs-tile.bank b{color:#6D28D9}
            .ccs-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(330px,100%),1fr));gap:16px;margin-bottom:16px}
            .ccs-box{border:1px solid var(--acc-border);border-radius:14px;padding:14px}
            .ccs-box h4{font-size:14px;margin:0 0 10px;color:#111;display:flex;gap:6px;align-items:center}
            .ccs-ln{display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px dashed #E5E7EB;font-size:13px}
            .ccs-ln:last-child{border-bottom:0}.ccs-ln.tot{font-weight:800;font-size:15px;border-top:2px solid #111;border-bottom:0;margin-top:4px;padding-top:8px}
            .ccs-ln .p{color:#047857}.ccs-ln .m{color:#B91C1C}
            .ccs-den{display:grid;grid-template-columns:repeat(auto-fill,minmax(118px,1fr));gap:8px}
            .ccs-den label{display:flex;flex-direction:column;gap:4px;background:#F9FAFB;border:1px solid #E5E7EB;border-radius:10px;padding:8px;font-size:12px;font-weight:700}
            .ccs-den input{width:100%;padding:7px;border:1px solid #CBD5E0;border-radius:8px;text-align:center;font-weight:700;font-size:14px}
            .ccs-den span.sub{font-size:11px;color:#047857;text-align:center}
            .ccs-in{display:flex;flex-direction:column;gap:5px}.ccs-in label{font-weight:800;font-size:13px}
            .ccs-in input,.ccs-in select{padding:11px;border:2px solid #CBD5E0;border-radius:10px;font-size:15px;font-weight:700;width:100%;background:#fff}
            .ccs-in input.big{border-color:#047857;font-size:18px}.ccs-in input.blue{border-color:#1D4ED8}
            .ccs-res{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:10px;margin:14px 0}
            .ccs-res div{border-radius:12px;padding:12px;text-align:center;font-weight:800;border:2px solid #E5E7EB;background:#F9FAFB}
            .ccs-res div small{display:block;font-size:11px;color:#555;margin-bottom:3px}
            .ccs-res .ok{background:#ECFDF5;border-color:#34D399;color:#047857}.ccs-res .bad{background:#FEF2F2;border-color:#F87171;color:#B91C1C}.ccs-res .up{background:#FFFBEB;border-color:#FBBF24;color:#B45309}
            .ccs-btn{width:100%;padding:15px;border:0;border-radius:12px;background:linear-gradient(135deg,#B82929,#7F1D1D);color:#fff;font-size:16px;font-weight:800;cursor:pointer;font-family:inherit}
            .ccs-warn{background:#FFFBEB;border:1px solid #FCD34D;color:#92400E;border-radius:10px;padding:9px 12px;font-size:13px;font-weight:700;margin-bottom:12px}
            .ccs-tbl{width:100%;font-size:12px}.ccs-tbl th,.ccs-tbl td{padding:7px;border-bottom:1px solid #eee;text-align:right}
            .ccs-injchip{display:inline-block!important;white-space:normal!important;line-height:1.6;max-width:100%}
            @media (max-width:600px){
                .ccs-tiles{grid-template-columns:1fr 1fr;gap:8px}
                .ccs-tiles>div{padding:10px!important}
                .ccs-res{grid-template-columns:1fr 1fr}
                .ccs-den{grid-template-columns:repeat(3,1fr)}
            }
        </style>
        <div class="ccs" id="closingStation">
            <div class="ccs-head">
                <h3><i class="bi bi-shield-lock-fill"></i> محطة إصدار التقفيل والإغلاق اليومي للفرع</h3>
                <div class="ccs-chips">
                    <span class="ccs-chip">🕒 بداية الوردية: <?php echo $cs['first_shift'] ? 'أول إغلاق' : htmlspecialchars(date('Y-m-d H:i', strtotime($cs['since']))); ?></span>
                    <?php if ($cc_dur_min !== null): ?><span class="ccs-chip">⏱️ المدة: <?php echo intdiv($cc_dur_min, 60) . ' س ' . ($cc_dur_min % 60) . ' د'; ?></span><?php endif; ?>
                    <span class="ccs-chip">👤 يُغلقها: <?php echo htmlspecialchars($cc_closer); ?></span>
                </div>
            </div>
            <div class="ccs-body">
                <div class="ccs-tiles">
                    <div class="ccs-tile"><small>🧾 صافي مبيعات الوردية</small><b><?php echo $m3($cs['net_sales']); ?></b><i><?php echo (int)$cs['invoices_count']; ?> فاتورة<?php echo $cs['voids_count'] ? ' · ' . (int)$cs['voids_count'] . ' ملغاة' : ''; ?></i></div>
                    <div class="ccs-tile cash"><small>💵 النقد المتوقع بالدرج</small><b><?php echo $m3($cs['expected_cash']); ?></b><i>شامل الرصيد الافتتاحي والحركات</i></div>
                    <div class="ccs-tile card"><small>💳 مبيعات الفيزا (النظام)</small><b><?php echo $m3($cs['card_system']); ?></b><i>تُطابق مع تقرير جهاز البطاقات</i></div>
                    <div class="ccs-tile bank"><small>🏦 تحويلات بنكية (النظام)</small><b><?php echo $m3($cs['bank_system']); ?></b><i>تُطابق مع كشف الحساب</i></div>
                </div>

                <?php if ($cs['open_holds'] > 0): ?>
                    <div class="ccs-warn">⚠️ يوجد <?php echo (int)$cs['open_holds']; ?> طلب معلّق لم يُحصّل بقيمة <?php echo $m3($cs['open_holds_amount']); ?> — حصّلها أو ألغها قبل الإغلاق حتى لا تضيع من مبيعات الوردية.</div>
                <?php endif; ?>

                <div class="ccs-cols">
                    <div class="ccs-box">
                        <h4>💵 حركة الصندوق النقدي</h4>
                        <div class="ccs-ln"><span>رصيد افتتاحي مُسلَّم للكاشير</span><span class="p">+<?php echo $m3($cs['opening_float']); ?></span></div>
                        <div class="ccs-ln"><span>مبيعات نقدية</span><span class="p">+<?php echo $m3($cs['cash_gross']); ?></span></div>
                        <?php if ($cs['cash_refunds'] > 0): ?><div class="ccs-ln"><span>مبالغ أُعيدت للزبائن (فواتير ملغاة)</span><span class="m">−<?php echo $m3($cs['cash_refunds']); ?></span></div><?php endif; ?>
                        <?php if ($cs['withdrawals'] > 0): ?><div class="ccs-ln"><span>سحب نقدي من البنك للدرج</span><span class="p">+<?php echo $m3($cs['withdrawals']); ?></span></div><?php endif; ?>
                        <?php if ($cs['deposits'] > 0): ?><div class="ccs-ln"><span>إيداع من الدرج بالبنك</span><span class="m">−<?php echo $m3($cs['deposits']); ?></span></div><?php endif; ?>
                        <div class="ccs-ln"><span>مصروفات مدفوعة من الدرج</span><span class="m">−<?php echo $m3($cs['expenses_cash']); ?></span></div>
                        <?php if ($cs['purchases_cash'] > 0): ?><div class="ccs-ln"><span>مشتريات نقدية</span><span class="m">−<?php echo $m3($cs['purchases_cash']); ?></span></div><?php endif; ?>
                        <?php if ($cs['debt_cash'] > 0): ?><div class="ccs-ln"><span>سداد ديون موردين نقداً</span><span class="m">−<?php echo $m3($cs['debt_cash']); ?></span></div><?php endif; ?>
                        <div class="ccs-ln tot"><span>= النقد المتوقع بالدرج</span><span><?php echo get_omr_symbol() . ' ' . $m3($cs['expected_cash']); ?></span></div>
                    </div>
                    <div class="ccs-box">
                        <h4>💳 غير النقدي والخصومات</h4>
                        <div class="ccs-ln"><span>فيزا / بطاقات</span><span><?php echo $m3($cs['card_system']); ?></span></div>
                        <div class="ccs-ln"><span>تحويل بنكي</span><span><?php echo $m3($cs['bank_system']); ?></span></div>
                        <div class="ccs-ln"><span>مدفوع من محافظ العملاء</span><span><?php echo $m3($cs['wallet_used']); ?></span></div>
                        <div class="ccs-ln"><span>مدفوع ببطاقات الهدايا</span><span><?php echo $m3($cs['gift_used']); ?></span></div>
                        <div class="ccs-ln"><span>خصومات الموظفين</span><span><?php echo $m3($cs['staff_disc']); ?></span></div>
                        <div class="ccs-ln"><span>فواتير ملغاة</span><span><?php echo (int)$cs['voids_count']; ?> بقيمة <?php echo $m3($cs['voids_amount']); ?></span></div>
                        <?php if ($cs['cashiers']): ?>
                        <div style="margin-top:10px;font-weight:800;font-size:13px">👥 التحصيل حسب الكاشير</div>
                        <table class="ccs-tbl"><tr><th>الكاشير</th><th>فواتير</th><th>نقدي</th><th>فيزا</th><th>تحويل</th></tr>
                        <?php foreach ($cs['cashiers'] as $c): ?><tr><td><?php echo htmlspecialchars($c['name']); ?></td><td><?php echo (int)$c['cnt']; ?></td><td><?php echo $m3($c['cash']); ?></td><td><?php echo $m3($c['card']); ?></td><td><?php echo $m3($c['bank']); ?></td></tr><?php endforeach; ?>
                        </table>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- رصيد افتتاحي -->
                <div class="ccs-box" style="background:#EFF6FF;border-style:dashed;margin-bottom:16px">
                    <h4>💰 تسليم رصيد افتتاحي نقدي للكاشير (فكّة بداية الوردية)</h4>
                    <form method="POST" style="display:flex; gap:6px; flex-wrap:wrap;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                        <input type="number" step="0.001" min="0.001" name="injection_amount" placeholder="0.000" style="flex:1; min-width:110px; padding:9px; border:1px solid #CBD5E0; border-radius:8px;" required>
                        <input type="text" name="injection_notes" placeholder="ملاحظة (اختياري)" style="flex:1.5; min-width:140px; padding:9px; border:1px solid #CBD5E0; border-radius:8px;">
                        <button type="submit" name="action_add_cash_injection" style="background:var(--acc-green); color:white; border:none; padding:9px 16px; border-radius:8px; font-weight:bold; cursor:pointer;">تسجيل</button>
                    </form>
                    <?php if (!empty($pending_injections_log)): ?>
                        <div style="margin-top:8px; font-size:12px; color:#555;">المُسلَّم منذ آخر إغلاق:
                            <?php foreach ($pending_injections_log as $inj): ?><span class="ccs-chip ccs-injchip" style="background:#fff;color:#333;border-color:#BFDBFE;margin:2px"><?php echo number_format($inj['amount'], 3); ?> — <?php echo htmlspecialchars($inj['username'] ?? ''); ?><?php echo !empty($inj['notes']) ? ' (' . htmlspecialchars($inj['notes']) . ')' : ''; ?></span><?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <form method="POST" id="ccForm" onsubmit="return ccConfirm()">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="action_submit_daily_close" value="1">
                    <input type="hidden" name="shift_since" value="<?php echo htmlspecialchars($cs['since']); ?>">
                    <input type="hidden" name="denominations_json" id="ccDenJson" value="">
                    <div class="ccs-box" style="margin-bottom:14px">
                        <h4>🧮 عدّ النقد بالفئات <small style="font-weight:600;color:#777">(اختياري — يُحسب المجموع تلقائياً)</small></h4>
                        <div class="ccs-den">
                            <?php foreach (cc_denominations() as $d): ?>
                                <label><?php echo htmlspecialchars($d['l']); ?><input type="number" min="0" step="1" inputmode="numeric" data-v="<?php echo $d['v']; ?>" class="ccDen" placeholder="0"><span class="sub">0.000</span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="ccs-cols" style="margin-bottom:0">
                        <div class="ccs-in"><label>💵 النقد الفعلي الموجود بالدرج</label><input type="number" step="0.001" min="0" name="actual_cash_input" id="ccCash" class="big" placeholder="0.000" required></div>
                        <div class="ccs-in"><label>💳 إجمالي الفيزا من جهاز البطاقات</label><input type="number" step="0.001" min="0" name="card_actual" id="ccCard" class="blue" placeholder="النظام: <?php echo $m3($cs['card_system']); ?>"></div>
                        <div class="ccs-in"><label>🏦 التحويلات البنكية المستلمة (اختياري)</label><input type="number" step="0.001" min="0" name="bank_actual" id="ccBank" placeholder="النظام: <?php echo $m3($cs['bank_system']); ?>"></div>
                    </div>
                    <div class="ccs-cols" style="margin-top:12px;margin-bottom:0">
                        <div class="ccs-in"><label>👤 الكاشير المسؤول عن الصندوق</label>
                            <select name="cashier_name"><?php foreach ($cc_cashier_opts as $n): ?><option value="<?php echo htmlspecialchars($n); ?>" <?php echo $n === $cc_closer ? 'selected' : ''; ?>><?php echo htmlspecialchars($n); ?></option><?php endforeach; ?></select></div>
                        <div class="ccs-in"><label>🔁 مبلغ يبقى بالدرج للوردية التالية (فكّة)</label><input type="number" step="0.001" min="0" name="float_left" id="ccFloat" placeholder="0.000"></div>
                        <div class="ccs-in"><label>📝 ملاحظات الإغلاق</label><input type="text" name="close_notes" maxlength="500" placeholder="مثال: سبب الفرق / إغلاق الفترة المسائية"></div>
                    </div>
                    <div class="ccs-res">
                        <div id="ccResCash"><small>فرق النقد</small>—</div>
                        <div id="ccResCard"><small>فرق الفيزا</small>—</div>
                        <div id="ccResBank"><small>فرق التحويل</small>—</div>
                        <div><small>المبلغ المُسلَّم للإدارة</small><span id="ccHand">—</span></div>
                    </div>
                    <button type="submit" class="ccs-btn"><i class="bi bi-shield-lock-fill"></i> إصدار الإغلاق وتصفير الصندوق — باسم <?php echo htmlspecialchars($cc_closer); ?></button>
                    <div style="font-size:12px;color:#7F1D1D;font-weight:800;margin-top:10px">🔐 صلاحية إصدار الإغلاق: مدير الفرع أو المدير التنفيذي فقط.</div>
                    <div style="font-size:11px;color:#777;margin-top:4px;line-height:1.7">يُحفظ الإغلاق باسم المستخدم الحالي (<?php echo htmlspecialchars($cc_closer); ?>) مع الكاشير المسؤول ووقت الإغلاق، وتبدأ وردية جديدة. مبلغ «الفكّة» يُرحَّل تلقائياً كرصيد افتتاحي للوردية التالية.</div>
                </form>
            </div>
        </div>
        <script>
        (function(){
            const EXP = {cash: <?php echo json_encode((float)$cs['expected_cash']); ?>, card: <?php echo json_encode((float)$cs['card_system']); ?>, bank: <?php echo json_encode((float)$cs['bank_system']); ?>};
            const $ = id => document.getElementById(id);
            let denTouched = false;
            function res(el, label, actual, exp) {
                if (actual === null) { el.className = ''; el.innerHTML = '<small>' + label + '</small>—'; return null; }
                const d = Math.round((actual - exp) * 1000) / 1000;
                el.className = Math.abs(d) < 0.0005 ? 'ok' : (d < 0 ? 'bad' : 'up');
                el.innerHTML = '<small>' + label + '</small>' + (Math.abs(d) < 0.0005 ? 'مطابق ✔' : (d < 0 ? 'عجز ' + (-d).toFixed(3) : 'زيادة ' + d.toFixed(3)));
                return d;
            }
            function num(id) { const v = $(id).value; return v === '' ? null : (parseFloat(v) || 0); }
            window.ccRecalc = function() {
                const c = num('ccCash'), f = num('ccFloat') || 0;
                window.ccD = { cash: res($('ccResCash'), 'فرق النقد', c, EXP.cash), card: res($('ccResCard'), 'فرق الفيزا', num('ccCard'), EXP.card), bank: res($('ccResBank'), 'فرق التحويل', num('ccBank'), EXP.bank) };
                $('ccHand').innerText = c === null ? '—' : Math.max(0, c - f).toFixed(3) + ' نقداً';
            };
            document.querySelectorAll('.ccDen').forEach(i => i.addEventListener('input', () => {
                let t = 0; const map = {};
                document.querySelectorAll('.ccDen').forEach(x => { const q = parseInt(x.value || '0', 10) || 0; const v = parseFloat(x.dataset.v); x.nextElementSibling.innerText = (q * v).toFixed(3); t += q * v; if (q > 0) map[x.dataset.v] = q; });
                denTouched = Object.keys(map).length > 0;
                $('ccDenJson').value = denTouched ? JSON.stringify(map) : '';
                if (denTouched) $('ccCash').value = (Math.round(t * 1000) / 1000).toFixed(3);
                ccRecalc();
            }));
            ['ccCash','ccCard','ccBank','ccFloat'].forEach(id => $(id).addEventListener('input', ccRecalc));
            window.ccConfirm = function() {
                ccRecalc();
                const d = window.ccD || {}, f = num('ccFloat') || 0, c = num('ccCash') || 0;
                if (f > c + 0.0005) { alert('مبلغ الفكّة أكبر من النقد الموجود بالدرج.'); return false; }
                const t = v => v === null || v === undefined ? 'غير مُدخل' : (Math.abs(v) < 0.0005 ? 'مطابق' : (v < 0 ? 'عجز ' + (-v).toFixed(3) : 'زيادة ' + v.toFixed(3)));
                return confirm('تأكيد إصدار الإغلاق وتصفير الصندوق؟\n\nالنقد: ' + t(d.cash) + '\nالفيزا: ' + t(d.card) + '\nالتحويل: ' + t(d.bank) + (f > 0 ? '\nفكّة للوردية التالية: ' + f.toFixed(3) : ''));
            };
        })();
        </script>
        <?php endif; ?>
        <div class="page-flex-grid">
            <div class="section-card grid-main-column" style="background:white; padding:20px; border-radius:16px; border:1px solid var(--acc-border);">
                <div class="section-title"><span><i class="bi bi-journal-text"></i> دفتر قيود وسجلات المشتريات والموردين للفرع</span></div>
                <div class="table-responsive" style="max-height: 380px; overflow-y:auto;">
                    <table id="masterLedgerTable">
                        <thead>
                            <tr>
                                <th>رقم القيد</th>
                                <th>اسم المورد / الشركة</th>
                                <th>المبلغ السجلّي الحالي</th>
                                <th>طريقة السداد</th>
                                <th>تسوية ديون الآجل</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($all_invoices)): ?>
                                <tr><td colspan="5" style="text-align:center; color:var(--acc-muted);">لا توجد فواتير مشتريات مقيدة للفترة.</td></tr>
                            <?php else: ?>
                                <?php foreach ($all_invoices as $invoice): ?>
                                    <tr>
                                        <td>#<?php echo $invoice['id']; ?></td>
                                        <td><strong><?php echo htmlspecialchars($invoice['supplier_name']); ?></strong></td>
                                        <td><strong><?php echo number_format($invoice['total_amount'], 3); ?></strong></td>
                                        <td>
                                            <?php 
                                            if ($invoice['payment_method'] === 'نقدي' || $invoice['payment_method'] === 'نقدي/مسدد') echo '<span class="badge-payment badge-cash">نقدي</span>';
                                            elseif ($invoice['payment_method'] === 'فيزا' || $invoice['payment_method'] === 'بنكي') echo '<span class="badge-payment badge-visa">فيزا/بنكي</span>';
                                            else echo '<span class="badge-payment badge-credit">آجل / دائن</span>';
                                            ?>
                                        </td>
                                        <td>
                                            <?php if ($invoice['payment_method'] === 'دائن'): ?>
                                                <form method="POST" style="display:flex; flex-direction:column; gap:4px; min-width:150px;">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                                    <input type="hidden" name="purchase_id" value="<?php echo $invoice['id']; ?>">
                                                    <input type="number" step="0.001" name="pay_amount" class="debt-input" style="width:100%;" max="<?php echo $invoice['total_amount']; ?>" required>
                                                    <select name="debt_payment_source" style="padding:5px; font-size:11px; border-radius:6px;" onchange="toggleDebtBankWrapper(this, 'debtBankWrapper_<?php echo $invoice['id']; ?>')">
                                                        <option value="cash_drawer">💵 نقداً من الدرج</option>
                                                        <option value="bank_account">🏦 من حساب بنكي</option>
                                                    </select>
                                                    <div id="debtBankWrapper_<?php echo $invoice['id']; ?>" style="display:none;">
                                                        <select name="debt_bank_account_id" style="padding:5px; font-size:11px; border-radius:6px; width:100%;">
                                                            <?php if (empty($branch_bank_accounts)): ?>
                                                                <option value="">-- لا حسابات بنكية مسجلة --</option>
                                                            <?php else: ?>
                                                                <?php foreach ($branch_bank_accounts as $bankOpt): ?>
                                                                    <option value="<?php echo htmlspecialchars($bankOpt['id']); ?>"><?php echo htmlspecialchars($bankOpt['bank_name_ar']); ?> (<?php echo htmlspecialchars($bankOpt['account_number']); ?>)</option>
                                                                <?php endforeach; ?>
                                                            <?php endif; ?>
                                                        </select>
                                                    </div>
                                                    <button type="submit" name="pay_supplier_debt" class="btn-pay-debt">سداد</button>
                                                </form>
                                            <?php else: ?>
                                                <span style="color:var(--acc-green); font-weight:700;"><i class="bi bi-check-all"></i> مسدد</span>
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

        <!-- 🆕 [ترصيد بنكي] مقارنة الرصيد البنكي الفعلي بالرصيد المحتسب بالسيستم، لكل حساب بنكي على حدة -->
        <div class="section-card" style="background:white; padding:20px; border-radius:16px; border:2px solid var(--acc-red); margin-top:20px;">
            <h3 style="color:var(--acc-red); margin-bottom:5px;"><i class="bi bi-bank2"></i> مطابقة الأرصدة البنكية والسحب/الإيداع النقدي</h3>
            <p style="color:var(--acc-muted); font-size:12px; margin-bottom:15px;">قارن رصيد كل حساب بنكي فعلياً (من كشف الحساب) مع الرصيد المحتسب تلقائياً بالسيستم، وسجّل أي سحب أو إيداع نقدي بين الدرج والبنك.</p>

            <?php if (empty($branch_bank_accounts)): ?>
                <div style="text-align:center; padding:25px; color:var(--acc-muted); font-weight:bold;">
                    لا توجد حسابات بنكية مسجلة للفرع رقم <strong style="color:var(--acc-red);">#<?php echo htmlspecialchars($branch_id); ?></strong> تحديداً.<br>
                    <span style="font-size:11px; font-weight:normal;">⚠️ تأكد من "معرّف #<?php echo htmlspecialchars($branch_id); ?>" الظاهر بأعلى الصفحة، وقارنه بدقة مع رقم الفرع الذي أضفت له الحساب البنكي من شاشة "إعدادات الشركة" (وليس بالاسم، لأن الاسمين قد يختلفان لنفس الفرع).</span>
                </div>
            <?php else: ?>
                <?php foreach ($branch_bank_accounts as $bankAcc): ?>
                    <div style="background:#FAF8F4; border:1px dashed var(--acc-border); border-radius:12px; padding:15px; margin-bottom:15px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                            <div>
                                <strong style="color:var(--acc-text);">🏦 <?php echo htmlspecialchars($bankAcc['bank_name_ar']); ?></strong>
                                <span style="font-size:11px; color:#888;"> - <?php echo htmlspecialchars($bankAcc['account_number']); ?></span>
                                <?php if (intval($bankAcc['is_default']) === 1): ?>
                                    <span style="background:#DCFCE7; color:var(--acc-green); font-size:10px; padding:2px 6px; border-radius:4px; font-weight:bold;">⭐ الحساب الرئيسي (يستقبل مبيعات الفيزا/الشبكة من الكاشير تلقائياً)</span>
                                <?php else: ?>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                        <input type="hidden" name="action_set_default_bank_account" value="1">
                                        <input type="hidden" name="default_bank_account_id" value="<?php echo htmlspecialchars($bankAcc['id']); ?>">
                                        <button type="submit" onclick="return confirm('سيصبح هذا الحساب هو المستقبل التلقائي لكل معاملات الفيزا/التحويل البنكي من الكاشير بدل الحساب الحالي. متابعة؟');" style="background:#F1ECE4; color:var(--acc-text); border:1px solid var(--acc-border); font-size:10px; padding:3px 8px; border-radius:6px; cursor:pointer; font-weight:bold;">☆ تعيين كحساب رئيسي</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <div style="font-weight:bold; display:flex; align-items:center; gap:8px;">
                                <span>الرصيد المحتسب بالسيستم: <span style="color:var(--acc-red);"><?php echo get_omr_symbol() . ' ' . number_format($bankAcc['calculated_system_balance'], 3); ?></span></span>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                    <input type="hidden" name="action_delete_bank_account" value="1">
                                    <input type="hidden" name="delete_bank_account_id" value="<?php echo htmlspecialchars($bankAcc['id']); ?>">
                                    <button type="submit" onclick="return confirm('سيُخفى هذا الحساب من قوائم الاختيار المستقبلية فقط، وستبقى كل سجلاته المالية السابقة (سحب/إيداع/مطابقة/مصاريف/سداد ديون) محفوظة بلا أي فقدان. متابعة؟');" title="حذف (إخفاء) الحساب مع حفظ سجلاته المالية السابقة" style="background:#FEE2E2; color:var(--acc-red); border:1px solid #FCA5A5; font-size:11px; padding:5px 10px; border-radius:6px; cursor:pointer; font-weight:bold;"><i class="bi bi-trash3-fill"></i> حذف</button>
                                </form>
                            </div>
                        </div>

                        <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                            <!-- سحب/إيداع -->
                            <form method="POST" style="background:white; padding:12px; border-radius:10px; border:1px solid var(--acc-border);">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="transfer_bank_account_id" value="<?php echo htmlspecialchars($bankAcc['id']); ?>">
                                <div style="font-size:11px; font-weight:bold; margin-bottom:6px;">سحب / إيداع نقدي</div>
                                <div style="display:flex; gap:6px; margin-bottom:6px;">
                                    <select name="transfer_type" style="flex:1; padding:6px; font-size:11px; border-radius:6px;">
                                        <option value="withdrawal">🔽 سحب من البنك للدرج</option>
                                        <option value="deposit">🔼 إيداع من الدرج للبنك</option>
                                    </select>
                                    <input type="number" step="0.001" min="0.001" name="transfer_amount" placeholder="0.000" style="width:100px; padding:6px; font-size:11px; border-radius:6px;" required>
                                </div>
                                <input type="text" name="transfer_notes" placeholder="ملاحظة (اختياري)" style="width:100%; padding:6px; font-size:11px; border-radius:6px; margin-bottom:6px;">
                                <button type="submit" name="action_bank_cash_transfer" style="width:100%; background:var(--acc-orange); color:white; border:none; padding:8px; border-radius:6px; font-weight:bold; font-size:11px; cursor:pointer;">تسجيل العملية</button>
                            </form>

                            <!-- مطابقة الرصيد -->
                            <form method="POST" style="background:white; padding:12px; border-radius:10px; border:1px solid var(--acc-border);">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                                <input type="hidden" name="recon_bank_account_id" value="<?php echo htmlspecialchars($bankAcc['id']); ?>">
                                <div style="font-size:11px; font-weight:bold; margin-bottom:6px;">مطابقة الرصيد الفعلي (من كشف الحساب)</div>
                                <input type="number" step="0.001" name="recon_actual_balance" placeholder="الرصيد الفعلي 0.000" style="width:100%; padding:6px; font-size:11px; border-radius:6px; margin-bottom:6px;" required>
                                <input type="text" name="recon_notes" placeholder="ملاحظة (اختياري)" style="width:100%; padding:6px; font-size:11px; border-radius:6px; margin-bottom:6px;">
                                <button type="submit" name="action_submit_bank_reconciliation" style="width:100%; background:var(--acc-green); color:white; border:none; padding:8px; border-radius:6px; font-weight:bold; font-size:11px; cursor:pointer;">تأكيد المطابقة</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if (!empty($bank_recon_history)): ?>
                <div class="table-responsive" style="margin-top:10px;">
                    <table>
                        <thead>
                            <tr>
                                <th>التاريخ</th>
                                <th>الحساب البنكي</th>
                                <th>رصيد السيستم</th>
                                <th>الرصيد الفعلي</th>
                                <th>الفارق</th>
                                <th>بواسطة</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($bank_recon_history as $recon): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($recon['reconciliation_date']); ?></td>
                                    <td><?php echo htmlspecialchars($recon['bank_name_ar'] ?? '—'); ?> (<?php echo htmlspecialchars($recon['account_number'] ?? ''); ?>)</td>
                                    <td><?php echo number_format($recon['system_balance'], 3); ?></td>
                                    <td><?php echo number_format($recon['actual_balance'], 3); ?></td>
                                    <td style="font-weight:bold; color:<?php echo $recon['variance'] == 0 ? 'var(--acc-green)' : 'var(--acc-red)'; ?>"><?php echo ($recon['variance'] >= 0 ? '➕ ' : '') . number_format($recon['variance'], 3); ?></td>
                                    <td><?php echo htmlspecialchars($recon['username'] ?? ''); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="section-card" style="background:white; padding:20px; border-radius:16px; border:1px solid var(--acc-border); margin-top:20px;">
            <h3 style="color:var(--acc-text); margin-bottom:15px;"><i class="bi bi-folder-check"></i> سجل الإغلاقات وتقارير الخزينة السابقة للفرع</h3>
            <div class="table-responsive">
                <table id="closingsSummaryTable">
                    <thead>
                        <tr>
                            <th>رقم القفل</th>
                            <th>التاريخ والوقت</th>
                            <th>المتوقع (سيستم)</th>
                            <th>الفعلي (الدرج)</th>
                            <th>فارق النقد</th>
                            <th>فيزا (سيستم / فعلي)</th>
                            <th>صافي المبيعات</th>
                            <th>أغلق الصندوق</th>
                            <th>التقرير</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($closings_history)): ?>
                            <tr><td colspan="9" style="text-align:center; color:var(--acc-muted);">لا توجد إغلاقات سابقة مسجلة لهذا الفرع.</td></tr>
                        <?php else: ?>
                            <?php foreach($closings_history as $close): ?>
                                <tr>
                                    <td>#<?php echo $close['id']; ?></td>
                                    <td><strong><?php echo $close['closing_date'] . ' | ' . $close['closing_time']; ?></strong></td>
                                    <td><?php echo number_format($close['system_cash'], 3); ?></td>
                                    <td><?php echo number_format($close['actual_cash'], 3); ?></td>
                                    <td style="font-weight:bold; color:<?php echo $close['variance'] >= 0 ? 'var(--acc-green)' : 'var(--acc-red)'; ?>">
                                        <?php echo ($close['variance'] >= 0 ? '➕ ' : '') . number_format($close['variance'], 3); ?>
                                    </td>
                                    <td><?php if ($close['card_system'] !== null && $close['card_system'] !== ''): ?>
                                        <?php echo number_format((float)$close['card_system'], 3); ?> / <?php echo $close['card_actual'] === null ? '<span style="color:var(--acc-muted)">—</span>' : number_format((float)$close['card_actual'], 3); ?>
                                        <?php if ($close['card_actual'] !== null && abs((float)$close['card_variance']) >= 0.0005): ?><br><small style="font-weight:bold;color:<?php echo $close['card_variance'] > 0 ? 'var(--acc-green)' : 'var(--acc-red)'; ?>"><?php echo ($close['card_variance'] > 0 ? '➕ ' : '') . number_format((float)$close['card_variance'], 3); ?></small><?php endif; ?>
                                    <?php else: ?><span style="color:var(--acc-muted)">—</span><?php endif; ?></td>
                                    <td><?php echo ($close['net_sales'] !== null && $close['net_sales'] !== '') ? number_format((float)$close['net_sales'], 3) : '—'; ?></td>
                                    <td><strong><?php echo htmlspecialchars(($close['closed_by_name'] ?? '') !== '' ? $close['closed_by_name'] : ($close['username'] ?? '—')); ?></strong><?php if (!empty($close['cashier_names'])): ?><br><small style="color:var(--acc-muted)">الكاشير: <?php echo htmlspecialchars($close['cashier_names']); ?></small><?php endif; ?></td>
                                    <td>
                                        <!-- 🛡️ [إصلاح] تمرير البيانات عبر data attribute مُرمَّز بأمان بدل حقنها مباشرة داخل onclick (كان يكسر الخاصية عند أول علامة اقتباس بالـ JSON) -->
                                        <button type="button" class="btn-filter-submit" style="background:#555; padding: 5px 10px;" data-close='<?php echo htmlspecialchars(json_encode($close, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, "UTF-8"); ?>' onclick="printSpecificClosingFromAttr(this)">الملخص</button>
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

<div class="modal-overlay" id="accountQueryModal">
    <div class="modal-card">
        <h3 id="accountModalTitle" style="margin-bottom:10px;"></h3>

        <!-- 🆕 [تقرير مجمّع باليوم] خيار التفصيل الكامل أو الملخص اليومي عند الطباعة -->
        <div style="display:flex; gap:15px; align-items:center; margin-bottom:12px; background:#FAF8F4; padding:8px 12px; border-radius:8px; font-size:12px; font-weight:bold;">
            <span>نمط تقرير الطباعة:</span>
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; font-weight:normal;"><input type="radio" name="reportPrintMode" value="detail" checked> تفصيلي (كل حركة على حدة لكل يوم)</label>
            <label style="display:flex; align-items:center; gap:4px; cursor:pointer; font-weight:normal;"><input type="radio" name="reportPrintMode" value="summary"> ملخص (إجمالي كل يوم)</label>
        </div>

        <div class="table-responsive" style="max-height:350px;">
            <table id="modalLedgerTable">
                <thead><tr><th>رقم الحركة</th><th>البيان</th><th>التاريخ</th><th>القيمة المالية</th></tr></thead>
                <tbody id="modalAccountTableBody"></tbody>
            </table>
        </div>
        <div style="margin-top:15px; display:flex; gap:10px;">
            <button type="button" class="btn-print-master" onclick="printGroupedLedgerReport()" style="background:var(--acc-red); flex:1;">طباعة كشف الحساب الحالي بترويسة شاي سيّار الرسمية 📋</button>
            <button type="button" class="btn-print-master" onclick="closeAccountModal()" style="background:#666;">إغلاق</button>
        </div>
    </div>
</div>

<script>
const cashLedgerPool = <?php echo json_encode($cash_ledger_pool); ?>;
const bankLedgerPool = <?php echo json_encode($bank_ledger_pool); ?>;
const totalPosSalesLedgerPool = <?php echo json_encode($purchases_ledger_pool); ?>;
const creditDebtsLedgerPool = <?php echo json_encode($credit_ledger_pool); ?>;
let currentActiveAccountType = 'cash'; 
const omrSymbol = '<?php echo get_omr_symbol(); ?>';

function openAccountModal(type) {
    currentActiveAccountType = type;
    const title = document.getElementById('accountModalTitle');
    if (type === 'cash') title.innerHTML = '📂 كشف حساب الصندوق والدرج النقدي';
    else if (type === 'bank') title.innerHTML = '📂 كشف حساب الشبكات والفيزا (Visa)';
    else if (type === 'total_pos_sales') title.innerHTML = '📂 كشف إيرادات ومبيعات الكاشير الكلية';
    else if (type === 'credit_debts') title.innerHTML = '📂 كشف المديونيات الآجلة المستحقة للموردين';
    
    filterAndRenderLedgerRows();
    document.getElementById('accountQueryModal').style.display = 'flex';
}

function filterAndRenderLedgerRows() {
    const sDate = document.getElementById('globalStartDate').value;
    const eDate = document.getElementById('globalEndDate').value;
    
    let activePool = [];
    if (currentActiveAccountType === 'cash') activePool = cashLedgerPool;
    else if (currentActiveAccountType === 'bank') activePool = bankLedgerPool;
    else if (currentActiveAccountType === 'total_pos_sales') activePool = totalPosSalesLedgerPool;
    else if (currentActiveAccountType === 'credit_debts') activePool = creditDebtsLedgerPool;

    const filtered = activePool.filter(row => row.date >= sDate && row.date <= eDate);
    const tbody = document.getElementById('modalAccountTableBody');
    tbody.innerHTML = '';

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" style="text-align:center;">لا توجد حركات لهذه الفترة الزمنية المحددة.</td></tr>';
        return;
    }

    filtered.forEach(row => {
        const sign = row.type === 'deposit' ? '➕ ' : '➖ ';
        tbody.innerHTML += `<tr><td>#${row.id}</td><td><strong>${row.detail}</strong></td><td>${row.date}</td><td>${omrSymbol} ${sign} ${parseFloat(row.amount).toFixed(3)}</td></tr>`;
    });
}

function closeAccountModal() { document.getElementById('accountQueryModal').style.display = 'none'; }

// 🆕 [ترصيد بنكي] إظهار/إخفاء قائمة اختيار الحساب البنكي بنموذج سداد الدين حسب مصدر السداد المختار
function toggleDebtBankWrapper(selectEl, wrapperId) {
    const wrapper = document.getElementById(wrapperId);
    if (!wrapper) return;
    wrapper.style.display = (selectEl.value === 'bank_account') ? 'block' : 'none';
}

function executeReportPrinting(reportTitle, tableHtml) {
    const sDate = document.getElementById('globalStartDate').value;
    const eDate = document.getElementById('globalEndDate').value;
    const cleanLogoPath = window.CAFE_OWN_LOGO === false ? '' : new URL('logo_cup.png', window.location.href).href;
    
    const printWindow = window.open('', '_blank', 'width=950,height=800');
    
    let docContent = `
        <!DOCTYPE html>
        <html lang="ar" dir="rtl">
        <head>
            <meta charset="UTF-8">
            <title>` + reportTitle + `</title>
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
                td { padding: 12px; border: 1px solid #CBD5E0; text-align: right; vertical-align: middle; }
            </style>
        </head>
        <body>
            <div class="print-header-container">
                <div class="top-meta-grid">
                    <div class="meta-column" style="text-align: right;">
                        <div><strong>شاي سيّار (<?php echo htmlspecialchars($current_branch_name); ?>)</strong></div>
                        <div>رقم السجل التجاري: <?php echo htmlspecialchars($print_cr_number ?: 'غير محدد'); ?></div>
                        <div>الرقم الضريبي: <?php echo htmlspecialchars($print_tax_number ?: 'غير محدد'); ?></div>
                        <div>الهاتف: <?php echo htmlspecialchars($print_phone ?: 'غير محدد'); ?></div>
                    </div>
                    <div class="logo-column">
                        <img src="` + cleanLogoPath + `" class="logo-circle" onerror="this.style.display='none';">
                        <div class="brand-main-title">شاي سيّار</div>
                    </div>
                    <div class="meta-column" style="text-align: left; direction: ltr;">
                        <div><strong><?php echo htmlspecialchars($print_company_name_en); ?> (Oman)</strong></div>
                        <div>Commercial Reg: <?php echo htmlspecialchars($print_cr_number ?: 'N/A'); ?></div>
                        <div>VAT Number: <?php echo htmlspecialchars($print_tax_number ?: 'N/A'); ?></div>
                        <div>Phone: <?php echo htmlspecialchars($print_phone ?: 'N/A'); ?></div>
                    </div>
                </div>
            </div>
            
            <div class="report-badge-title">📋 ` + reportTitle + ` <br> <span style="font-size:11px; font-weight:normal;">الفترة المالية المستخلصة: من (` + sDate + `) إلى (` + eDate + `)</span></div>
            
            ` + tableHtml + `
            
            <div style="margin-top: 60px; display: table; width: 100%; font-size: 12px; font-weight: bold;">
                <div style="display: table-cell; width: 50%; text-align: right;">توقيع المراجع المالي للفرع: ........................</div>
                <div style="display: table-cell; width: 50%; text-align: left;">اعتماد الإدارة التنفيذية العليا لـ شاي سيّار: ........................</div>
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

// 🆕 [تقرير مجمّع باليوم] يبني تقريراً مقسَّماً بتاريخ كل يوم على حدة، إما بكل الحركات التفصيلية أو بملخص إجمالي لكل يوم
function printGroupedLedgerReport() {
    const sDate = document.getElementById('globalStartDate').value;
    const eDate = document.getElementById('globalEndDate').value;
    const mode = document.querySelector('input[name="reportPrintMode"]:checked').value;

    let activePool = [];
    if (currentActiveAccountType === 'cash') activePool = cashLedgerPool;
    else if (currentActiveAccountType === 'bank') activePool = bankLedgerPool;
    else if (currentActiveAccountType === 'total_pos_sales') activePool = totalPosSalesLedgerPool;
    else if (currentActiveAccountType === 'credit_debts') activePool = creditDebtsLedgerPool;

    const filtered = activePool.filter(row => row.date >= sDate && row.date <= eDate);
    const reportTitle = document.getElementById('accountModalTitle').innerText;

    if (filtered.length === 0) {
        executeReportPrinting(reportTitle, '<p style="text-align:center; padding:30px;">لا توجد حركات لهذه الفترة الزمنية المحددة.</p>');
        return;
    }

    // 🗓️ تجميع الحركات حسب تاريخ كل يوم على حدة
    const groupedByDay = {};
    filtered.forEach(row => {
        if (!groupedByDay[row.date]) groupedByDay[row.date] = [];
        groupedByDay[row.date].push(row);
    });
    const sortedDates = Object.keys(groupedByDay).sort();

    let bodyHtml = '';
    let grandTotal = 0;

    sortedDates.forEach(dateKey => {
        const dayRows = groupedByDay[dateKey];
        let dayTotal = 0;
        dayRows.forEach(r => { dayTotal += (r.type === 'deposit' ? 1 : -1) * parseFloat(r.amount); });
        grandTotal += dayTotal;

        bodyHtml += `<div style="background:#F1ECE4; padding:8px 12px; font-weight:bold; font-size:13px; margin-top:16px; border-radius:6px; border:1px solid #CBD5E0;">📅 يوم ${dateKey} — إجمالي اليوم: ${omrSymbol} ${dayTotal.toFixed(3)}</div>`;

        if (mode === 'detail') {
            bodyHtml += `<table style="margin-top:6px;"><thead><tr><th>رقم الحركة</th><th>البيان</th><th>القيمة المالية</th></tr></thead><tbody>`;
            dayRows.forEach(row => {
                const sign = row.type === 'deposit' ? '➕ ' : '➖ ';
                bodyHtml += `<tr><td>#${row.id}</td><td><strong>${row.detail}</strong></td><td>${omrSymbol} ${sign} ${parseFloat(row.amount).toFixed(3)}</td></tr>`;
            });
            bodyHtml += `</tbody></table>`;
        } else {
            bodyHtml += `<table style="margin-top:6px;"><tbody><tr><td>عدد الحركات: ${dayRows.length}</td><td style="font-weight:bold;">صافي اليوم: ${omrSymbol} ${dayTotal.toFixed(3)}</td></tr></tbody></table>`;
        }
    });

    bodyHtml += `<div style="background:#B82929; color:white; padding:10px 14px; font-weight:bold; font-size:14px; margin-top:16px; border-radius:6px; text-align:center;">💰 الإجمالي الكلي للفترة: ${omrSymbol} ${grandTotal.toFixed(3)}</div>`;

    const modeLabel = (mode === 'detail') ? 'تفصيلي' : 'ملخص يومي';
    executeReportPrinting(reportTitle + ' (' + modeLabel + ')', bodyHtml);
}

function printMasterLedgerReport() {
    executeReportPrinting('سجل المشتريات والموردين للفترة', document.getElementById('masterLedgerTable').innerHTML);
}

// 🛡️ [إصلاح] دالة وسيطة آمنة تقرأ البيانات من data attribute بدل استقبالها كوسيط JS مباشر غير آمن
function printSpecificClosingFromAttr(btnEl) {
    try {
        const rawJson = btnEl.getAttribute('data-close');
        const data = JSON.parse(rawJson);
        printSpecificClosing(data);
    } catch(e) {
        console.error("Failed to parse closing data", e);
    }
}

// 🛡️ دالة مساعدة لتعقيم البيانات النصية قبل حقنها بنافذة الطباعة (منع XSS)
function escapeHtml(text) {
    if (!text) return "";
    return String(text).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

function printSpecificClosing(data) {
    const n = v => (v === null || v === undefined || v === '' || isNaN(parseFloat(v))) ? null : parseFloat(v);
    const m = v => n(v) === null ? '—' : `${omrSymbol} ${n(v).toFixed(3)}`;
    const vr = v => { const x = n(v); if (x === null) return '—'; if (Math.abs(x) < 0.0005) return 'مطابق ✔'; return (x < 0 ? 'عجز ' : 'زيادة ') + `${omrSymbol} ${Math.abs(x).toFixed(3)}`; };
    let sum = {}; try { sum = data.summary_json ? JSON.parse(data.summary_json) : {}; } catch (e) {}
    const row = (k, v) => `<tr><th>${k}</th><td>${v}</td></tr>`;
    const head = t => `<tr><th colspan="2" style="background:#eef2ff;text-align:center">${t}</th></tr>`;
    const closer = escapeHtml(data.closed_by_name || data.username || '—');
    let html = '<table>' + head('بيانات الإغلاق')
        + row('رقم الإغلاق', '#' + escapeHtml(data.id))
        + row('التاريخ / الوقت', escapeHtml(data.closing_date) + ' — ' + escapeHtml(data.closing_time))
        + (data.shift_start ? row('بداية الوردية', escapeHtml(data.shift_start)) : '')
        + row('أغلق الصندوق', '<strong>' + closer + '</strong>')
        + (data.cashier_names ? row('الكاشير المسلِّم', escapeHtml(data.cashier_names)) : '');
    if (n(data.net_sales) !== null) {
        html += head('المبيعات')
            + row('صافي المبيعات', m(data.net_sales))
            + row('عدد الفواتير', escapeHtml(data.invoices_count ?? '0'))
            + row('الخصومات (محفظة/هدايا/موظفين)', m(data.discounts_total))
            + row('المرتجعات والإلغاءات', escapeHtml(data.voids_count ?? '0') + ' فاتورة — ' + m(data.voids_amount));
    }
    html += head('💵 النقد (الكاش)');
    if (n(data.cash_sales) !== null) {
        html += row('مبيعات نقدية (صافي)', m(data.cash_sales))
            + row('رصيد افتتاحي / فكّة', m(data.opening_float));
        if (sum.withdrawals) html += row('سحب من البنك للدرج', m(sum.withdrawals));
        html += row('مصروفات ومدفوعات من الدرج', m(data.cash_out));
    }
    html += row('المتوقع بالدرج (سيستم)', m(data.system_cash))
        + row('الفعلي المعدود', m(data.actual_cash))
        + row('فارق النقد', '<strong>' + vr(data.variance) + '</strong>');
    if (n(data.float_left) > 0) html += row('فكّة مُرحّلة للوردية التالية', m(data.float_left));
    if (n(data.card_system) !== null) {
        html += head('💳 الفيزا / الشبكة')
            + row('فيزا بالسيستم', m(data.card_system))
            + row('إجمالي جهاز الشبكة (فعلي)', data.card_actual === null ? 'لم يُدخل' : m(data.card_actual))
            + row('فارق الفيزا', data.card_actual === null ? '—' : '<strong>' + vr(data.card_variance) + '</strong>');
        if (n(data.bank_system) > 0 || data.bank_actual !== null) {
            html += head('🏦 تحويلات بنكية')
                + row('تحويل بالسيستم', m(data.bank_system))
                + row('تحويل فعلي', data.bank_actual === null ? 'لم يُدخل' : m(data.bank_actual))
                + row('فارق التحويل', data.bank_actual === null ? '—' : vr(data.bank_variance));
        }
    }
    if (Array.isArray(sum.cashiers) && sum.cashiers.length) {
        html += head('حسب الكاشير');
        sum.cashiers.forEach(c => { html += row(escapeHtml(c.name), `نقد ${n(c.cash).toFixed(3)} · فيزا ${n(c.card).toFixed(3)}${n(c.bank) ? ' · تحويل ' + n(c.bank).toFixed(3) : ''} · ${escapeHtml(c.cnt)} فاتورة`); });
    }
    let den = {}; try { den = data.denominations ? JSON.parse(data.denominations) : {}; } catch (e) {}
    const dk = Object.keys(den).sort((a, b) => parseFloat(b) - parseFloat(a));
    if (dk.length) {
        html += head('عدّ الفئات النقدية');
        dk.forEach(k => { html += row(escapeHtml(k) + ' × ' + escapeHtml(den[k]), m(parseFloat(k) * den[k])); });
    }
    if (data.notes) html += head('ملاحظات') + `<tr><td colspan="2">${escapeHtml(data.notes)}</td></tr>`;
    html += `<tr><td colspan="2" style="padding-top:28px">توقيع من أغلق الصندوق (${closer}): ____________ &nbsp;&nbsp; توقيع المستلم: ____________</td></tr></table>`;
    executeReportPrinting('تقرير الإغلاق اليومي للصندوق — نقدي وفيزا', html);
}

document.addEventListener("DOMContentLoaded", function() {
    const accCupBtn = document.getElementById("accCupBtn");
    const sidebarOverlay = document.getElementById("sidebarOverlay");
    
    document.body.classList.remove("sidebar-show");

    if (accCupBtn) {
        accCupBtn.addEventListener("click", function(e) {
            e.preventDefault();
            e.stopPropagation();
            document.body.classList.toggle("sidebar-show");
        });
    }
    
    if (sidebarOverlay) {
        sidebarOverlay.addEventListener("click", function() {
            document.body.classList.remove("sidebar-show");
        });
    }

    <?php if ($trigger_print_js): ?>
    const closingData = <?php echo json_encode($printed_closing_data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
    if (closingData && closingData.id) printSpecificClosing(closingData);
    <?php endif; ?>
});
</script>
</body>
</html>