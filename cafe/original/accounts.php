<?php
// accounts.php
// الدفاتر المالية والحسابات الخاصة بالفرع - شاي سيّار

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 🔒 حماية الصلاحيات الإدارية: السماح للمدير التنفيذي ومدير الفرع
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'])) {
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
}

// 🛡️ [دالة موحّدة] حساب الرصيد النقدي المتوقع بالصندوق فعلياً من السيرفر - لا يُوثق بأي قيمة يرسلها العميل لهذا الغرض إطلاقاً
if (!function_exists('calculate_expected_system_cash')) {
    function calculate_expected_system_cash($pdo, $branch_id) {
        $stmtLastClose = $pdo->prepare("SELECT created_at FROM daily_closings WHERE branch_id = ? ORDER BY id DESC LIMIT 1");
        $stmtLastClose->execute([$branch_id]);
        $last_close_timestamp = $stmtLastClose->fetchColumn() ?: '2000-01-01 00:00:00';

        $stmtIncActive = $pdo->prepare("SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND payment_method = 'cash' AND created_at > ?");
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
            $stmtPosCard = $pdo->prepare("SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND payment_method != 'cash' AND created_at > ?");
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

    // 🔒 معالجة الإغلاق الفوري وحفظ الوقت وتصفير الصندوق
    if (isset($_POST['action_submit_daily_close'])) {
        $closing_date = date('Y-m-d');
        $closing_time = date('H:i:s');

        try {
            if (isset($pdo)) {
                // 🛡️ [إصلاح حرج] إعادة حساب الرصيد المتوقع بالسيرفر مباشرة، بدل الثقة بحقل مخفي يُرسله المتصفح
                // كان يمكن التلاعب بهذه القيمة لإخفاء عجز حقيقي بالصندوق
                $sys_cash = calculate_expected_system_cash($pdo, $branch_id);
                $act_cash = floatval($_POST['actual_cash_input'] ?? 0);
                $variance = $act_cash - $sys_cash;
                $status   = 'balanced';
                if ($variance < 0) { $status = 'deficit'; }
                elseif ($variance > 0) { $status = 'surplus'; }

                // 🆕 [رصيد افتتاحي] توثيق المبلغ المشمول بهذا الإغلاق تحديداً بالتقرير المطبوع
                $stmtLastCloseForPrint = $pdo->prepare("SELECT created_at FROM daily_closings WHERE branch_id = ? ORDER BY id DESC LIMIT 1");
                $stmtLastCloseForPrint->execute([$branch_id]);
                $last_close_ts_for_print = $stmtLastCloseForPrint->fetchColumn() ?: '2000-01-01 00:00:00';
                $stmtInjForPrint = $pdo->prepare("SELECT SUM(amount) FROM cash_injections WHERE branch_id = ? AND created_at > ?");
                $stmtInjForPrint->execute([$branch_id, $last_close_ts_for_print]);
                $injections_this_close = floatval($stmtInjForPrint->fetchColumn() ?? 0.000);

                $stmtIns = $pdo->prepare("INSERT INTO daily_closings (branch_id, closing_date, closing_time, system_cash, actual_cash, variance, status, closed_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$branch_id, $closing_date, $closing_time, $sys_cash, $act_cash, $variance, $status, $_SESSION['user_id']]);
                
                $success_message = "🔒 تم إصدار الإغلاق اليومي بنجاح، وتصفير الصندوق وبدء وردية جديدة! جاري الطباعة الفورية... 🖨️";
                
                $trigger_print_js = true;
                $printed_closing_data = [
                    'date' => $closing_date,
                    'time' => $closing_time,
                    'sys' => number_format($sys_cash, 3),
                    'act' => number_format($act_cash, 3),
                    'var' => number_format($variance, 3),
                    'status' => $status,
                    'injections' => number_format($injections_this_close, 3)
                ];
            }
        } catch (\Exception $e) {
            error_log("Daily Close Error: " . $e->getMessage());
            $error_message = "خطأ أثناء قيد الإغلاق.";
        }
    }

    }
}

// 🗓️ معايير الفرز
$current_year_month = date('Y-m');
$start_date     = $_GET['start_date'] ?? $current_year_month . '-01';
$end_date       = $_GET['end_date'] ?? date('Y-m-t');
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
        
        $stmtHistoryClosings = $pdo->prepare("SELECT c.*, u.username FROM daily_closings c JOIN users u ON c.closed_by = u.id WHERE c.branch_id = ? ORDER BY c.id DESC");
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

        $stmtPosCash = $pdo->prepare("SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND payment_method = 'cash' AND DATE(created_at) BETWEEN ? AND ?");
        $stmtPosCash->execute([$branch_id, $start_date, $end_date]); $pos_cash_income = floatval($stmtPosCash->fetchColumn() ?? 0.000);

        // حساب المصاريف النقدية المخصومة من صندوق الكاشير للفرع
        $stmtCashExp = $pdo->prepare("SELECT SUM(amount) FROM branch_expenses WHERE branch_id = ? AND payment_source = 'cash_drawer' AND expense_date BETWEEN ? AND ?");
        $stmtCashExp->execute([$branch_id, $start_date, $end_date]); $cash_expenses = floatval($stmtCashExp->fetchColumn() ?? 0.000);

        $stmtSalesPool = $pdo->prepare("SELECT id, customer_name, total_amount, payment_method, created_at FROM orders_payments WHERE branch_id = ? AND DATE(created_at) BETWEEN ? AND ? ORDER BY id ASC");
        $stmtSalesPool->execute([$branch_id, $start_date, $end_date]);
        foreach ($stmtSalesPool->fetchAll(PDO::FETCH_ASSOC) as $sale) {
            $row = [ 'id' => 'POS-' . $sale['id'], 'detail' => 'إيراد مبيعات الكاشير: ' . $sale['customer_name'], 'date' => date('Y-m-d', strtotime($sale['created_at'])), 'amount' => floatval($sale['total_amount']), 'type' => 'deposit' ];
            $purchases_ledger_pool[] = $row;
            if ($sale['payment_method'] === 'cash') { $cash_ledger_pool[] = $row; } else { $bank_ledger_pool[] = $row; }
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

            <div class="section-card grid-side-column" style="background:white; padding:20px; border-radius:16px; border:2px solid var(--acc-red);">
                <h3 style="color:var(--acc-red); margin-bottom:15px;"><i class="bi bi-lock-fill"></i> محطة إصدار التقفيل والإغلاق اليومي للفرع</h3>

                <!-- 🆕 [رصيد افتتاحي] تسجيل مبلغ نقدي سلّمه المدير للكاشير عند استلام الوردية -->
                <div style="background:#EFF6FF; border:1px dashed var(--acc-red); border-radius:12px; padding:12px; margin-bottom:15px;">
                    <div style="font-weight:bold; font-size:12px; margin-bottom:8px; color:var(--acc-text);"><i class="bi bi-cash-coin"></i> تسليم رصيد افتتاحي نقدي للكاشير (اختياري)</div>
                    <form method="POST" style="display:flex; gap:6px;">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                        <input type="number" step="0.001" min="0.001" name="injection_amount" placeholder="0.000" style="flex:1; padding:8px; border:1px solid #CBD5E0; border-radius:6px; font-size:13px;" required>
                        <input type="text" name="injection_notes" placeholder="ملاحظة (اختياري)" style="flex:1.3; padding:8px; border:1px solid #CBD5E0; border-radius:6px; font-size:13px;">
                        <button type="submit" name="action_add_cash_injection" style="background:var(--acc-green); color:white; border:none; padding:8px 14px; border-radius:6px; font-weight:bold; font-size:12px; cursor:pointer; white-space:nowrap;">تسجيل</button>
                    </form>
                    <?php if ($pending_injections_total > 0): ?>
                        <div style="margin-top:8px; font-size:11px; color:#555;">
                            💰 إجمالي المُسلَّم منذ آخر إغلاق: <strong style="color:var(--acc-green);"><?php echo get_omr_symbol() . ' ' . number_format($pending_injections_total, 3); ?></strong>
                            <?php if (!empty($pending_injections_log)): ?>
                                <ul style="margin:6px 0 0; padding-right:16px;">
                                    <?php foreach ($pending_injections_log as $inj): ?>
                                        <li><?php echo number_format($inj['amount'], 3); ?> - <?php echo htmlspecialchars($inj['username'] ?? ''); ?><?php echo !empty($inj['notes']) ? ' (' . htmlspecialchars($inj['notes']) . ')' : ''; ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div style="background:#FAF8F4; padding:15px; border-radius:12px; border:1px dashed var(--acc-red); margin-bottom:15px;">
                    <div style="display:flex; justify-content:space-between; font-weight:bold;">
                        <span>💰 رصيد الدرج النشط المتوقع (سيستم):</span>
                        <span style="color:var(--acc-red);"><?php echo get_omr_symbol() . ' ' . number_format($today_target_cash, 3); ?></span>
                    </div>
                    <?php if ($pending_injections_total > 0): ?>
                        <div style="font-size:10px; color:#888; margin-top:4px; text-align:left;">(شامل رصيد افتتاحي مُسلَّم بقيمة <?php echo number_format($pending_injections_total, 3); ?>)</div>
                    <?php endif; ?>
                </div>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <div style="margin-bottom:15px;">
                        <label style="font-weight:bold; display:block; margin-bottom:5px;">أدخل مبلغ الجرد الفعلي الموجود بالدرج باليد:</label>
                        <input type="number" step="0.001" name="actual_cash_input" placeholder="0.000" style="padding:12px; width:100%; border:2px solid var(--acc-red); border-radius:10px; font-size:16px; font-weight:bold;" required>
                    </div>
                    <button type="submit" name="action_submit_daily_close" class="btn-filter-submit" style="width:100%; padding:14px; font-size:15px;">
                        <i class="bi bi-shield-lock-fill"></i> إصدار الإغلاق الفوري وتصفير الخزينة
                    </button>
                </form>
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
                            <th>الفارق (عجز/زيادة)</th>
                            <th>المسؤول</th>
                            <th>التقرير</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($closings_history)): ?>
                            <tr><td colspan="7" style="text-align:center; color:var(--acc-muted);">لا توجد إغلاقات سابقة مسجلة لهذا الفرع.</td></tr>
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
                                    <td><?php echo htmlspecialchars($close['username']); ?></td>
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
    const tableHtml = `
        <table>
            <tr><th>رقم قفل الوردية</th><td>#${escapeHtml(data.id)}</td></tr>
            <tr><th>تاريخ الإغلاق</th><td>${escapeHtml(data.closing_date)}</td></tr>
            <tr><th>وقت الإغلاق الفعلي</th><td>${escapeHtml(data.closing_time)}</td></tr>
            <tr><th>الرصيد المتوقع (سيستم)</th><td>${omrSymbol} ${parseFloat(data.system_cash).toFixed(3)}</td></tr>
            <tr><th>الرصيد الفعلي (الدرج)</th><td>${omrSymbol} ${parseFloat(data.actual_cash).toFixed(3)}</td></tr>
            <tr><th>الفارق المحتسب</th><td>${omrSymbol} ${parseFloat(data.variance).toFixed(3)} (${escapeHtml(data.status)})</td></tr>
            <tr><th>الموظف المسؤول</th><td>${escapeHtml(data.username)}</td></tr>
        </table>`;
    executeReportPrinting('ملخص قفل وإغلاق الخزينة اليومي للمناوبة', tableHtml);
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
    const closingData = <?php echo json_encode($printed_closing_data); ?>;
    const injectionsLine = (parseFloat(closingData.injections) > 0) 
        ? `<tr><th>رصيد افتتاحي مُسلَّم للكاشير (مشمول أعلاه)</th><td>${omrSymbol} ${closingData.injections}</td></tr>` 
        : '';
    const tableHtml = `
        <table>
            <tr><th>تاريخ الإغلاق اليومي</th><td>${closingData.date}</td></tr>
            <tr><th>وقت التقفيل والتصفير</th><td>${closingData.time}</td></tr>
            ${injectionsLine}
            <tr><th>الرصيد المتوقع بالسيستم</th><td>${omrSymbol} ${closingData.sys}</td></tr>
            <tr><th>المبلغ الفعلي المستلم بالدرج</th><td>${omrSymbol} ${closingData.act}</td></tr>
            <tr><th>الفارق المالي المحتسب</th><td>${omrSymbol} ${closingData.var} (${closingData.status})</td></tr>
            <tr><th>حالة تصفير الصندوق</th><td><strong>تم التصفير وبدء مناوبة جديدة بنجاح ✅</strong></td></tr>
        </table>`;
    executeReportPrinting('تقرير إغلاق وتصفير الخزينة الفوري والتلقائي', tableHtml);
    <?php endif; ?>
});
</script>
</body>
</html>