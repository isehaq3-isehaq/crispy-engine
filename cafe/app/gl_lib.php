<?php
/**
 * الملف: gl_lib.php
 * الوظيفة: محرك حساب الأستاذ العام بالقيد المزدوج.
 *  - دليل الحسابات: حسابات النظام (خزائن الفروع، خزينة الإدارة، البنوك، الموردون، بطاقات الهدايا، المبيعات، المشتريات، المصروفات…)
 *    + حسابات يضيفها المدير (رأس المال، مسحوبات المالك، قروض، أصول…).
 *  - القيود تُولَّد تلقائياً من مصادرها (المبيعات، المصروفات، المشتريات وسدادها، العهدة، الإيداع والسحب البنكي، الإغلاق اليومي)
 *    فلا تتكرر البيانات ولا تختلف عن الصفحات الأخرى، ويضاف إليها القيود اليدوية من جدول gl_entries.
 */
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'gl_lib.php') { http_response_code(404); exit; }

const GL_SCHEMA = '1';
/** النوع => [الاسم، الرمز، الطبيعة: 1 مدين / -1 دائن] */
const GL_TYPES = [
    'asset'     => ['الأصول (النقد والبنوك وغيرها)', '🏦', 1],
    'liability' => ['الالتزامات', '📄', -1],
    'equity'    => ['حقوق الملكية', '👑', -1],
    'revenue'   => ['الإيرادات', '💵', -1],
    'expense'   => ['المصروفات', '🧾', 1],
];
const GL_EXP_CATS = ['rent' => 'إيجار', 'electricity' => 'كهرباء', 'water' => 'ماء', 'internet' => 'إنترنت', 'maintenance' => 'صيانة', 'salary' => 'رواتب', 'other' => 'مصروفات أخرى'];
const GL_PAY_LABELS = ['cash' => 'نقدية', 'visa' => 'شبكة / فيزا', 'bank' => 'تحويل بنكي', 'online' => 'أونلاين'];
const GL_FLOAT_NOTE = 'فكّة مُرحّلة من الإغلاق #';

function gl_table(PDO $pdo, string $t): bool {
    static $c = [];
    if (!isset($c[$t])) { try { $c[$t] = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetchColumn(); } catch (\Throwable $e) { $c[$t] = false; } }
    return $c[$t];
}
function gl_col(PDO $pdo, string $t, string $col): bool {
    static $c = [];
    $k = "$t.$col";
    if (!isset($c[$k])) { try { $c[$k] = gl_table($pdo, $t) && (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($col))->fetch(); } catch (\Throwable $e) { $c[$k] = false; } }
    return $c[$k];
}

function gl_ensure(PDO $pdo): void {
    try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'gl_schema'")->fetchColumn(); } catch (\Throwable $e) { $v = false; }
    if ($v === GL_SCHEMA) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS gl_accounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        acc_type VARCHAR(12) NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        note VARCHAR(255) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gl_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entry_date DATE NOT NULL,
        branch_id INT NOT NULL DEFAULT 0,
        voucher_no VARCHAR(30) NULL,
        debit_acc VARCHAR(40) NOT NULL,
        credit_acc VARCHAR(40) NOT NULL,
        amount DECIMAL(12,3) NOT NULL,
        note VARCHAR(255) NULL,
        created_by INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        void_status VARCHAR(10) NULL,
        void_reason VARCHAR(255) NULL,
        void_by INT NULL,
        void_at DATETIME NULL,
        KEY idx_gle_date (entry_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // حسابات افتراضية مرة واحدة: رأس المال ومسحوبات المالك
    if (!(int)$pdo->query("SELECT COUNT(*) FROM gl_accounts")->fetchColumn()) {
        $ins = $pdo->prepare("INSERT INTO gl_accounts (name, acc_type, note) VALUES (?, ?, ?)");
        $ins->execute(['رأس المال', 'equity', 'ما أدخله المالك أو الشركاء من أموال']);
        $ins->execute(['مسحوبات المالك', 'equity', 'ما يسحبه المالك من الأرباح أو النقد']);
    }
    $pdo->prepare("REPLACE INTO system_settings (setting_key, setting_value) VALUES ('gl_schema', ?)")->execute([GL_SCHEMA]);
}

/**
 * دليل الحسابات: key => [name, type, sys, branch, manual(يقبل القيد اليدوي), active, id?]
 * يعيد أيضاً خريطة البنك الافتراضي لكل فرع (لمبيعات الشبكة والمشتريات البنكية).
 */
function gl_accounts(PDO $pdo, array $branches): array {
    $A = []; $defBank = [];
    $bn = fn(int $b) => $b > 0 ? ($branches[$b] ?? ('فرع ' . $b)) : 'الإدارة';
    foreach ($branches as $b => $n) $A["cash:$b"] = ['name' => '💵 خزينة ' . $n . ' (الدرج)', 'type' => 'asset', 'sys' => true, 'branch' => (int)$b, 'manual' => true, 'active' => true];
    $A['hqcash'] = ['name' => '🏛️ خزينة الإدارة (نقد مستلم من الفروع)', 'type' => 'asset', 'sys' => true, 'branch' => 0, 'manual' => true, 'active' => true];
    if (gl_table($pdo, 'branch_banks')) {
        foreach ($pdo->query("SELECT * FROM branch_banks ORDER BY is_deleted, is_default DESC, id") as $r) {
            $b = (int)$r['branch_id'];
            $lbl = trim(($r['bank_name_ar'] ?: $r['bank_name_en']) . ' ' . ($r['account_number'] ? '…' . substr((string)$r['account_number'], -4) : ''));
            $A['bank:' . (int)$r['id']] = ['name' => '🏦 ' . $lbl . ' — ' . $bn($b) . ((int)$r['is_deleted'] ? ' (محذوف)' : ''), 'type' => 'asset', 'sys' => true, 'branch' => $b, 'manual' => !(int)$r['is_deleted'], 'active' => !(int)$r['is_deleted']];
            if (!(int)$r['is_deleted'] && !isset($defBank[$b])) $defBank[$b] = 'bank:' . (int)$r['id'];
        }
    }
    $A['ap']   = ['name' => '🤝 الموردون (مشتريات آجلة غير مسددة)', 'type' => 'liability', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    $A['gift'] = ['name' => '🎁 بطاقات هدايا مباعة لم تُستخدم', 'type' => 'liability', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    $A['open'] = ['name' => '📘 الأرصدة الافتتاحية', 'type' => 'equity', 'sys' => true, 'branch' => 0, 'manual' => true, 'active' => true];
    $A['sales'] = ['name' => '💵 المبيعات', 'type' => 'revenue', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    $A['purch'] = ['name' => '🛒 المشتريات', 'type' => 'expense', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    foreach (GL_EXP_CATS as $k => $n) $A["exp:$k"] = ['name' => '🧾 ' . $n, 'type' => 'expense', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    $A['cashvar'] = ['name' => '⚖️ عجز وزيادة الصندوق', 'type' => 'expense', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
    if (gl_table($pdo, 'gl_accounts')) {
        foreach ($pdo->query("SELECT * FROM gl_accounts ORDER BY id") as $r) {
            if (!isset(GL_TYPES[$r['acc_type']])) continue;
            $A['acc:' . (int)$r['id']] = ['name' => (string)$r['name'], 'type' => $r['acc_type'], 'sys' => false, 'branch' => (int)$r['branch_id'], 'manual' => (bool)$r['is_active'], 'active' => (bool)$r['is_active'], 'id' => (int)$r['id'], 'note' => (string)$r['note']];
        }
    }
    return [$A, $defBank];
}

/** بنك الفرع الافتراضي، وإلا بنك الإدارة، وإلا «بنك الشركة» عام يُنشأ في الدليل عند عدم تسجيل أي حساب بنكي */
function gl_bank_for(array &$A, array $defBank, int $b, array $branches): string {
    if (isset($defBank[$b])) return $defBank[$b];
    if (isset($defBank[0])) return $defBank[0];
    if (!isset($A['bankv:0'])) $A['bankv:0'] = ['name' => '🏦 بنك الشركة (عام)', 'type' => 'asset', 'sys' => true, 'branch' => 0, 'manual' => true, 'active' => true];
    return 'bankv:0';
}

/**
 * كل القيود حتى تاريخ $to (شامل): [d, b, ref, src, desc, dr, cr, amt, id]
 * القيد بقيمة سالبة يُقلب طرفاه ليبقى المبلغ موجباً.
 */
function gl_journal(PDO $pdo, string $to, array &$A, array $defBank, array $branches): array {
    $J = []; $end = $to . ' 23:59:59';
    $add = function (string $d, int $b, string $ref, string $src, string $desc, string $dr, string $cr, float $amt, ?int $id = null) use (&$J, &$A) {
        $amt = round($amt, 3);
        if (abs($amt) < 0.0005) return;
        if ($amt < 0) { [$dr, $cr] = [$cr, $dr]; $amt = -$amt; }
        foreach ([$dr, $cr] as $k) if (!isset($A[$k])) $A[$k] = ['name' => '❔ ' . $k, 'type' => 'asset', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => false];
        $J[] = ['d' => $d, 'b' => $b, 'ref' => $ref, 'src' => $src, 'desc' => $desc, 'dr' => $dr, 'cr' => $cr, 'amt' => $amt, 'id' => $id];
    };
    $bank = fn(int $b) => gl_bank_for($A, $defBank, $b, $branches);
    $cash = function (int $b) use (&$A, $branches) { $k = $b > 0 ? "cash:$b" : 'hqcash'; if (!isset($A[$k])) $A[$k] = ['name' => '💵 خزينة فرع ' . $b, 'type' => 'asset', 'sys' => true, 'branch' => $b, 'manual' => true, 'active' => true]; return $k; };

    // 1) المبيعات: مجمّعة يومياً لكل فرع وطريقة دفع. بيع بطاقة الهدية التزام لا إيراد، واستخدامها لاحقاً يحوّله إيراداً
    if (gl_table($pdo, 'orders_payments')) {
        $g = gl_col($pdo, 'orders_payments', 'gift_deduction') ? 'op.gift_deduction' : '0';
        $isGift = '0'; $join = '';
        if (gl_table($pdo, 'gift_cards')) {
            $join = ' LEFT JOIN gift_cards gc ON gc.order_id = op.id';
            $isGift = 'gc.id IS NOT NULL';
            if (gl_col($pdo, 'orders_payments', 'void_of')) { $join .= ' LEFT JOIN gift_cards gv ON gv.order_id = op.void_of AND op.void_of IS NOT NULL'; $isGift = '(gc.id IS NOT NULL OR gv.id IS NOT NULL)'; }
        }
        require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo); // 🔀 الدفع المقسّم: جزء النقد للخزينة والباقي للبنك
        $st = $pdo->prepare("SELECT op.branch_id b, DATE(op.created_at) d, op.payment_method pm, $isGift isg, SUM(op.total_amount) t, SUM(COALESCE($g, 0)) gd, COUNT(*) n, SUM(COALESCE(op.pay_cash, 0)) sc
                             FROM orders_payments op $join WHERE op.created_at <= ? GROUP BY 1, 2, 3, 4 ORDER BY 2");
        $st->execute([$end]);
        foreach ($st as $r) {
            $b = (int)$r['b']; $pm = (string)$r['pm']; $pl = $pm === 'split' ? 'مقسّمة' : (GL_PAY_LABELS[$pm] ?? $pm);
            $parts = $pm === 'split' ? [[$cash($b), (float)$r['sc'], ' (جزء نقدي)'], [$bank($b), (float)$r['t'] - (float)$r['sc'], ' (جزء فيزا/تحويل)']] : [[$pm === 'cash' ? $cash($b) : $bank($b), (float)$r['t'], '']];
            foreach ($parts as [$dr, $amt, $sfx]) {
                if ($pm === 'split' && abs($amt) < 0.0005) continue;
                if ((int)$r['isg']) $add($r['d'] . ' 00:00:01', $b, 'مبيعات ' . $r['d'], 'sales', 'بيع بطاقات هدايا (' . $pl . ')' . $sfx, $dr, 'gift', $amt);
                else $add($r['d'] . ' 00:00:01', $b, 'مبيعات ' . $r['d'], 'sales', 'مبيعات ' . $pl . ' — ' . (int)$r['n'] . ' فاتورة' . $sfx, $dr, 'sales', $amt);
            }
            $add($r['d'] . ' 00:00:02', $b, 'مبيعات ' . $r['d'], 'sales', 'استخدام بطاقات هدايا في المبيعات', 'gift', 'sales', (float)$r['gd']);
        }
    }

    // 2) المصروفات: من الدرج أو من البنك
    if (gl_table($pdo, 'branch_expenses')) {
        $bk = gl_col($pdo, 'branch_expenses', 'bank_account_id') ? 'bank_account_id' : 'NULL';
        $src = gl_col($pdo, 'branch_expenses', 'payment_source') ? 'payment_source' : "'cash_drawer'";
        $st = $pdo->prepare("SELECT id, branch_id, expense_category, title, amount, $src ps, $bk bk, expense_date FROM branch_expenses WHERE expense_date <= ? ORDER BY expense_date, id");
        $st->execute([$to]);
        foreach ($st as $r) {
            $b = (int)$r['branch_id']; $cat = (string)$r['expense_category'];
            if (!isset($A["exp:$cat"])) $A["exp:$cat"] = ['name' => '🧾 ' . $cat, 'type' => 'expense', 'sys' => true, 'branch' => 0, 'manual' => false, 'active' => true];
            $cr = $r['ps'] === 'cash_drawer' ? $cash($b) : ((int)$r['bk'] > 0 && isset($A['bank:' . (int)$r['bk']]) ? 'bank:' . (int)$r['bk'] : $bank($b));
            $add($r['expense_date'] . ' 12:00:00', $b, 'مصروف #' . (int)$r['id'], 'expense', (string)$r['title'], "exp:$cat", $cr, (float)$r['amount']);
        }
    }

    // 3) المشتريات وسداد الآجل (السداد يُنقص total_amount في الفاتورة، فالأصل = الباقي + المدفوع)
    if (gl_table($pdo, 'purchases')) {
        $paid = []; $pays = [];
        if (gl_table($pdo, 'purchase_payments')) {
            $ps = gl_col($pdo, 'purchase_payments', 'payment_source') ? 'pp.payment_source' : "'cash_drawer'";
            $pb = gl_col($pdo, 'purchase_payments', 'bank_account_id') ? 'pp.bank_account_id' : 'NULL';
            foreach ($pdo->query("SELECT pp.id, pp.purchase_id, pp.amount_paid, pp.payment_date, $ps ps, $pb bk, COALESCE(p.branch_id, 1) b, p.supplier_name FROM purchase_payments pp LEFT JOIN purchases p ON p.id = pp.purchase_id ORDER BY pp.payment_date, pp.id") as $r) {
                $paid[(int)$r['purchase_id']] = ($paid[(int)$r['purchase_id']] ?? 0) + (float)$r['amount_paid'];
                $pays[] = $r;
            }
        }
        $vn = gl_col($pdo, 'purchases', 'voucher_no') ? 'voucher_no' : 'NULL';
        $bc = gl_col($pdo, 'purchases', 'branch_id') ? 'COALESCE(branch_id, 1)' : '1';
        $st = $pdo->prepare("SELECT id, $bc b, supplier_name, invoice_date, total_amount, payment_method, $vn vn FROM purchases WHERE invoice_date <= ? ORDER BY invoice_date, id");
        $st->execute([$to]);
        foreach ($st as $r) {
            $id = (int)$r['id']; $b = (int)$r['b']; $pm = (string)$r['payment_method'];
            $orig = (float)$r['total_amount'] + ($paid[$id] ?? 0);
            $credit = $pm === 'دائن' || ($pm === 'نقدي/مسدد' && isset($paid[$id]));
            $cr = $credit ? 'ap' : (in_array($pm, ['نقدي', 'نقدي/مسدد'], true) ? $cash($b) : $bank($b));
            $add($r['invoice_date'] . ' 12:00:00', $b, $r['vn'] ?: ('شراء #' . $id), 'purchase', 'فاتورة شراء — ' . $r['supplier_name'] . ' (' . ($credit ? 'آجل' : $pm) . ')', 'purch', $cr, $orig);
        }
        foreach ($pays as $r) {
            if (substr((string)$r['payment_date'], 0, 10) > $to) continue;
            $b = (int)$r['b'];
            $cr = $r['ps'] === 'bank_account' ? ((int)$r['bk'] > 0 && isset($A['bank:' . (int)$r['bk']]) ? 'bank:' . (int)$r['bk'] : $bank($b)) : $cash($b);
            $add((string)$r['payment_date'], $b, 'سداد #' . (int)$r['id'], 'purchase', 'سداد دين المورد ' . $r['supplier_name'] . ' (فاتورة #' . (int)$r['purchase_id'] . ')', 'ap', $cr, (float)$r['amount_paid']);
        }
    }

    // 4) العهدة: نقد يضيفه المدير للدرج من الإدارة (الفكّة المرحّلة من الإغلاق ليست مالاً جديداً)
    $floatOf = [];
    if (gl_table($pdo, 'cash_injections')) {
        $st = $pdo->prepare("SELECT id, branch_id, amount, notes, created_at FROM cash_injections WHERE created_at <= ? ORDER BY created_at, id");
        $st->execute([$end]);
        foreach ($st as $r) {
            $note = (string)$r['notes'];
            if (strpos($note, GL_FLOAT_NOTE) === 0) { $cid = (int)substr($note, strlen(GL_FLOAT_NOTE)); $floatOf[$cid] = ($floatOf[$cid] ?? 0) + (float)$r['amount']; continue; }
            $b = (int)$r['branch_id'];
            $add((string)$r['created_at'], $b, 'عهدة #' . (int)$r['id'], 'cash', 'عهدة نقدية للدرج' . ($note !== '' ? ' — ' . $note : ''), $cash($b), 'hqcash', (float)$r['amount']);
        }
    }

    // 5) الإيداع في البنك والسحب منه للدرج
    if (gl_table($pdo, 'bank_cash_transfers')) {
        $st = $pdo->prepare("SELECT * FROM bank_cash_transfers WHERE created_at <= ? ORDER BY created_at, id");
        $st->execute([$end]);
        foreach ($st as $r) {
            $b = (int)$r['branch_id'];
            $bk = isset($A['bank:' . (int)$r['bank_account_id']]) ? 'bank:' . (int)$r['bank_account_id'] : $bank($b);
            if ($r['transfer_type'] === 'deposit') $add((string)$r['created_at'], $b, 'إيداع #' . (int)$r['id'], 'bank', 'إيداع نقد الدرج في البنك' . ($r['notes'] ? ' — ' . $r['notes'] : ''), $bk, $cash($b), (float)$r['amount']);
            else $add((string)$r['created_at'], $b, 'سحب #' . (int)$r['id'], 'bank', 'سحب من البنك للدرج' . ($r['notes'] ? ' — ' . $r['notes'] : ''), $cash($b), $bk, (float)$r['amount']);
        }
    }

    // 6) الإغلاق اليومي: العجز/الزيادة، ثم تسليم النقد المعدود للإدارة عدا الفكّة المرحّلة
    if (gl_table($pdo, 'daily_closings')) {
        $st = $pdo->prepare("SELECT id, branch_id, actual_cash, variance, created_at FROM daily_closings WHERE created_at <= ? ORDER BY created_at, id");
        $st->execute([$end]);
        foreach ($st as $r) {
            $b = (int)$r['branch_id']; $id = (int)$r['id']; $d = (string)$r['created_at'];
            $add($d, $b, 'إغلاق #' . $id, 'close', ((float)$r['variance'] < 0 ? 'عجز' : 'زيادة') . ' الصندوق عند الإغلاق', $cash($b), 'cashvar', (float)$r['variance']);
            $add($d, $b, 'إغلاق #' . $id, 'close', 'تسليم نقد الإغلاق للإدارة (بعد ترك الفكّة)', 'hqcash', $cash($b), (float)$r['actual_cash'] - ($floatOf[$id] ?? 0));
        }
    }

    // 7) تحويلات الأرباح المسجلة في الصفحة القديمة
    if (gl_table($pdo, 'branch_transfers')) {
        $st = $pdo->prepare("SELECT * FROM branch_transfers WHERE transfer_date <= ? ORDER BY transfer_date, id");
        $st->execute([$to]);
        foreach ($st as $r) $add($r['transfer_date'] . ' 12:00:00', (int)$r['from_branch_id'], 'تحويل #' . (int)$r['id'], 'manual', 'تحويل من الفرع للإدارة' . ($r['notes'] ? ' — ' . $r['notes'] : ''), 'hqcash', $cash((int)$r['from_branch_id']), (float)$r['amount']);
    }

    // 8) القيود اليدوية
    if (gl_table($pdo, 'gl_entries')) {
        $st = $pdo->prepare("SELECT * FROM gl_entries WHERE entry_date <= ? AND void_status IS NULL ORDER BY entry_date, id");
        $st->execute([$to]);
        foreach ($st as $r) $add($r['entry_date'] . ' 12:00:00', (int)$r['branch_id'], (string)($r['voucher_no'] ?: 'قيد #' . $r['id']), 'manual', (string)($r['note'] ?: 'قيد يدوي'), (string)$r['debit_acc'], (string)$r['credit_acc'], (float)$r['amount'], (int)$r['id']);
    }

    usort($J, fn($x, $y) => strcmp($x['d'], $y['d']));
    return $J;
}

/** أرصدة الحسابات: key => [open, dr, cr, close] بحسب طبيعة كل حساب */
function gl_balances(array $J, array $A, string $from, ?array $bIds): array {
    $S = [];
    foreach ($J as $e) {
        if ($bIds !== null && !in_array($e['b'], $bIds, true)) continue;
        $in = substr($e['d'], 0, 10) >= $from;
        foreach (['dr' => 1, 'cr' => -1] as $side => $sg) {
            $k = $e[$side];
            $S[$k] ??= ['open' => 0.0, 'dr' => 0.0, 'cr' => 0.0];
            if ($in) $S[$k][$side] += $e['amt'];
            else $S[$k]['open'] += $sg * $e['amt'] * GL_TYPES[$A[$k]['type']][2];
        }
    }
    foreach ($S as $k => &$s) $s['close'] = $s['open'] + ($s['dr'] - $s['cr']) * GL_TYPES[$A[$k]['type']][2];
    return $S;
}

function gl_next_voucher(PDO $pdo): string {
    $p = 'JV-' . date('ymd') . '-';
    $st = $pdo->prepare("SELECT COUNT(*) FROM gl_entries WHERE voucher_no LIKE ?");
    $st->execute([$p . '%']);
    return $p . str_pad((string)((int)$st->fetchColumn() + 1), 2, '0', STR_PAD_LEFT);
}
