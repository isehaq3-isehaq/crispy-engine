<?php
// 📊 متابعة الإغلاق المالي — لوحة المدير اليومية: المبيعات، الصندوق، الإغلاق، سرعة الإنجاز، التأخير، ومؤشرات الخلل
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (empty($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('financial_closing'))) {
    if (isset($_GET['ajax'])) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['status' => 'auth']); exit; }
    header('Location: login.php'); exit;
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/financial_closing_lib.php';
if (is_file(__DIR__ . '/staff_discount_lib.php')) { require_once __DIR__ . '/staff_discount_lib.php'; }
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$money = fn($v) => number_format((float)$v, 3);
$isExec = ($_SESSION['role'] ?? '') === 'executive';
$myBranch = (int)($_SESSION['branch_id'] ?? 1);
$uid = (int)$_SESSION['user_id'];
$uname = mb_substr(trim((string)($_SESSION['user_name'] ?? ($_SESSION['username'] ?? ''))), 0, 150);

fc_ensure($pdo);
if (function_exists('sd_ensure')) sd_ensure($pdo);
$lim = fc_limits($pdo);

// نطاق الفرع: التنفيذي يختار (أو كل الفروع)، ومدير الفرع فرعه فقط
$branches = [];
try { foreach ($pdo->query("SELECT id, branch_name FROM branches ORDER BY id") as $b) $branches[(int)$b['id']] = $b['branch_name']; } catch (Throwable $e) {}
$bsel = $isExec ? (string)($_GET['b'] ?? 'all') : (string)$myBranch;
if ($bsel !== 'all' && !ctype_digit($bsel)) $bsel = 'all';
$bid = ($bsel === 'all') ? null : (int)$bsel;
$bw = $bid !== null ? " AND branch_id = " . $bid : "";

// 🔔 نقطة التنبيهات (تستدعيها هذه الصفحة والقائمة الجانبية كل دقيقة)
if (($_GET['ajax'] ?? '') === 'alerts') {
    header('Content-Type: application/json; charset=utf-8');
    $late = fc_late_open_orders($pdo, $isExec ? $bid : $myBranch);
    foreach ($late as &$l) { $l['age_label'] = fc_min_label($l['age']); $l['branch'] = $branches[$l['branch_id']] ?? ''; }
    unset($l);
    echo json_encode(['status' => 'ok', 'late' => array_slice($late, 0, 30), 'count' => count($late), 'limits' => $lim], JSON_UNESCAPED_UNICODE);
    exit;
}

$cols = [];
$hasCol = function (string $t, string $c) use ($pdo, &$cols): bool {
    $k = "$t.$c";
    if (!isset($cols[$k])) { try { $cols[$k] = (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetch(); } catch (Throwable $e) { $cols[$k] = false; } }
    return $cols[$k];
};
$hasTable = function (string $t) use ($pdo): bool { try { return (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetch(); } catch (Throwable $e) { return false; } };

$dbToday = (string)$pdo->query("SELECT CURDATE()")->fetchColumn();
$day = (string)($_GET['d'] ?? $dbToday);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !strtotime($day)) $day = $dbToday;
$isToday = ($day === $dbToday);

// النقد المتوقع في الصندوق لليوم = مبيعات النقد (بعد الإلغاءات) − المصروفات المدفوعة من درج الكاشير
$dayCash = function (string $d, ?int $branch) use ($pdo, $hasTable): array {
    $w = $branch !== null ? " AND branch_id = " . (int)$branch : "";
    require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
    $st = $pdo->prepare("SELECT COALESCE(SUM(" . ps_cash_sql() . "),0) AS cash, COALESCE(SUM(" . ps_noncash_sql() . "),0) AS card, COALESCE(SUM(total_amount),0) AS net FROM orders_payments WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY) $w");
    $st->execute([$d, $d]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $exp = 0.0;
    if ($hasTable('branch_expenses')) {
        $se = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM branch_expenses WHERE expense_date = ? AND payment_source = 'cash_drawer' $w");
        $se->execute([$d]);
        $exp = (float)$se->fetchColumn();
    }
    return ['cash_sales' => round((float)$r['cash'], 3), 'card_sales' => round((float)$r['card'], 3), 'net' => round((float)$r['net'], 3), 'cash_exp' => round($exp, 3), 'expected' => round((float)$r['cash'] - $exp, 3)];
};

// ⚙️ حفظ الإغلاق اليومي / إعدادات التأخير
$flash = $_SESSION['fc_flash'] ?? null; unset($_SESSION['fc_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $back = 'financial_closing.php?d=' . urlencode($day) . ($isExec ? '&b=' . urlencode($bsel) : '');
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['fc_flash'] = ['err', 'انتهت الجلسة، حدّث الصفحة وأعد المحاولة.'];
    } elseif (isset($_POST['save_closing']) && !in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true)) {
        $_SESSION['fc_flash'] = ['err', '🔐 الإغلاق حصري لمدير الفرع أو المدير التنفيذي.'];
    } elseif (isset($_POST['save_closing'])) {
        $cb = $isExec ? (int)($_POST['close_branch'] ?? 0) : $myBranch;
        if ($cb <= 0 || ($isExec && $branches && !isset($branches[$cb]))) {
            $_SESSION['fc_flash'] = ['err', 'اختر الفرع الذي تُغلق صندوقه.'];
        } elseif (!is_numeric($_POST['counted_cash'] ?? '')) {
            $_SESSION['fc_flash'] = ['err', 'أدخل مبلغ النقد المعدود فعلياً في الصندوق.'];
        } else {
            $c = $dayCash($day, $cb);
            $counted = round(max(0, (float)$_POST['counted_cash']), 3);
            $cardCounted = (isset($_POST['card_counted']) && $_POST['card_counted'] !== '' && is_numeric($_POST['card_counted'])) ? round(max(0, (float)$_POST['card_counted']), 3) : null;
            $diff = round($counted - $c['expected'], 3);
            $notes = mb_substr(trim(strip_tags((string)($_POST['notes'] ?? ''))), 0, 500);
            $pdo->prepare("INSERT INTO cash_closings (branch_id, close_date, expected_cash, counted_cash, diff_amount, card_expected, card_counted, net_sales, notes, closed_by, closed_by_name) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$cb, $day, $c['expected'], $counted, $diff, $c['card_sales'], $cardCounted, $c['net'], $notes, $uid, $uname]);
            $msg = '✅ تم تسجيل الإغلاق: المتوقع ' . $money($c['expected']) . ' والمعدود ' . $money($counted);
            if ($diff < -0.0005) $msg .= ' — ⚠️ عجز ' . $money(-$diff) . ' ر.ع';
            elseif ($diff > 0.0005) $msg .= ' — زيادة ' . $money($diff) . ' ر.ع';
            else $msg .= ' — مطابق ✔';
            $_SESSION['fc_flash'] = [$diff < -0.0005 ? 'err' : 'ok', $msg];
        }
    } elseif (isset($_POST['delete_open']) && $isExec) {
        // 🗑️ حذف طلب مفتوح (معلّق أو أونلاين) — للمدير التنفيذي فقط، مع توثيق نسخة منه في سجل الموظفين
        $kind = (string)($_POST['kind'] ?? ''); $oid = (int)($_POST['oid'] ?? 0);
        $reason = mb_substr(trim(strip_tags((string)($_POST['reason'] ?? ''))), 0, 200);
        $logIt = function (int $br, string $type, int $id, string $det) use ($pdo, $uid, $uname, $hasTable) {
            if (!$hasTable('order_staff_log')) return;
            try { $pdo->prepare("INSERT INTO order_staff_log (branch_id, ref_type, ref_id, user_id, user_name, action, details) VALUES (?,?,?,?,?,?,?)")->execute([$br, $type, $id, $uid, $uname, 'deleted_by_manager', mb_substr($det, 0, 1000)]); } catch (Throwable $e) {}
        };
        try {
            if ($kind === 'hold' && $oid > 0) {
                $st = $pdo->prepare("SELECT * FROM reservations WHERE id = ?"); $st->execute([$oid]);
                $r = $st->fetch(PDO::FETCH_ASSOC);
                if (!$r) throw new RuntimeException('الطلب غير موجود (ربما حُصّل أو حُذف).');
                $m = json_decode((string)($r['cart_meta_data'] ?? ''), true) ?: [];
                $itemsTxt = implode('، ', array_map(fn($it) => ($it['product_name'] ?? '') . ' ×' . (int)($it['quantity'] ?? 1), (array)($m['cart_items'] ?? [])));
                $logIt((int)$r['branch_id'], 'hold', $oid, 'حذف الطلب المعلّق ' . fc_hold_title($r) . ' بقيمة ' . $money(fc_cart_total($r['cart_meta_data'])) . ' — أدخله: ' . (fc_hold_taker($pdo, $r) ?: '-') . ' — الأصناف: ' . ($itemsTxt ?: '-') . ' — السبب: ' . ($reason ?: '-'));
                $pdo->prepare("DELETE FROM reservations WHERE id = ?")->execute([$oid]);
                $lo = (int)($m['online_order_id'] ?? 0);
                if ($lo <= 0 && preg_match('/"online_order_id":"?(\d+)/', (string)$r['notes'], $mm)) $lo = (int)$mm[1];
                if ($lo > 0) $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ? AND status NOT IN ('completed','cancelled')")->execute([$lo]);
                $_SESSION['fc_flash'] = ['ok', '🗑️ تم حذف الطلب المعلّق #' . $oid . ' وتوثيقه في سجل الموظفين.'];
            } elseif ($kind === 'online' && $oid > 0) {
                $st = $pdo->prepare("SELECT id, branch_id, customer_name, total_amount, status FROM online_orders WHERE id = ?"); $st->execute([$oid]);
                $o = $st->fetch(PDO::FETCH_ASSOC);
                if (!$o || in_array($o['status'], ['completed', 'cancelled'], true)) throw new RuntimeException('الطلب غير موجود أو مكتمل/ملغى مسبقاً.');
                $pdo->prepare("UPDATE online_orders SET status = 'cancelled' WHERE id = ?")->execute([$oid]);
                // حذف الحجز المؤقت المرتبط به (إن وُجد ولم يُقبل)
                try { $pdo->prepare("DELETE FROM reservations WHERE (cart_meta_data IS NULL OR cart_meta_data = '') AND notes LIKE ?")->execute(['%"online_order_id":"' . $oid . '"%']); } catch (Throwable $e) {}
                $logIt((int)$o['branch_id'], 'online', $oid, 'إلغاء الطلب الأونلاين #' . $oid . ' — ' . $o['customer_name'] . ' بقيمة ' . $money($o['total_amount']) . ' — السبب: ' . ($reason ?: '-'));
                $_SESSION['fc_flash'] = ['ok', '🗑️ تم إلغاء الطلب الأونلاين #' . $oid . ' وتوثيقه في سجل الموظفين.'];
            }
        } catch (Throwable $e) { $_SESSION['fc_flash'] = ['err', 'تعذر الحذف: ' . $e->getMessage()]; }
    } elseif (isset($_POST['save_limits']) && $isExec) {
        $on = max(1, min(600, (int)($_POST['online_late'] ?? 10)));
        $ho = max(1, min(1440, (int)($_POST['hold_late'] ?? 60)));
        fc_set_setting($pdo, 'fc_online_late_min', (string)$on);
        fc_set_setting($pdo, 'fc_hold_late_min', (string)$ho);
        $_SESSION['fc_flash'] = ['ok', '✅ تم حفظ حدود التأخير.'];
    }
    header('Location: ' . $back); exit;
}

// ===================== جمع بيانات اليوم =====================
$sel = "id, branch_id, total_amount, payment_method, COALESCE(wallet_deduction,0) AS wallet_deduction, order_details, created_at, HOUR(created_at) AS hh";
require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
foreach (['pay_cash', 'pay_visa', 'pay_bank', 'gift_deduction', 'staff_disc_amount', 'staff_disc_name', 'void_status', 'void_reason', 'void_by', 'cashier_name', 'order_staff', 'order_started_at', 'order_source', 'customer_name'] as $c) {
    $sel .= $hasCol('orders_payments', $c) ? ", $c" : ", NULL AS $c";
}
$st = $pdo->prepare("SELECT $sel FROM orders_payments WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY) $bw ORDER BY id ASC");
$st->execute([$day, $day]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$net = 0.0; $validCnt = 0; $grossItems = 0.0; $discWallet = 0.0; $discGift = 0.0; $discStaff = 0.0;
$voided = []; $byMethod = []; $hourly = array_fill(0, 24, 0.0); $items = []; $byEmp = []; $byCashier = []; $staffDiscBy = []; $zeroInv = 0;
$holdTimes = []; $needDerive = [];
$methodLbl = ['cash' => 'نقدي', 'visa' => 'بطاقة / فيزا', 'bank' => 'تحويل بنكي'];
foreach ($rows as $r) {
    $amt = (float)$r['total_amount'];
    $net += $amt;
    $m = (string)$r['payment_method'];
    $pp = ps_parts($r); // 🔀 الدفع المقسّم يتوزع على طرقه
    if ($m === 'split') { foreach (['cash', 'visa', 'bank'] as $pk) if (abs($pp[$pk]) > 0.0005) $byMethod[$pk] = ($byMethod[$pk] ?? 0) + $pp[$pk]; }
    else $byMethod[$m] = ($byMethod[$m] ?? 0) + $amt;
    $vs = (string)($r['void_status'] ?? '');
    if ($vs === 'voided') { $voided[] = $r; }
    if ($vs === 'voided' || $vs === 'reversal') continue;
    $validCnt++;
    if ($amt <= 0.0005) $zeroInv++;
    $discWallet += (float)$r['wallet_deduction']; $discGift += (float)($r['gift_deduction'] ?? 0); $discStaff += (float)($r['staff_disc_amount'] ?? 0);
    if ((float)($r['staff_disc_amount'] ?? 0) > 0) { $k = (string)($r['staff_disc_name'] ?: 'غير محدد'); $staffDiscBy[$k]['cnt'] = ($staffDiscBy[$k]['cnt'] ?? 0) + 1; $staffDiscBy[$k]['amt'] = ($staffDiscBy[$k]['amt'] ?? 0) + (float)$r['staff_disc_amount']; }
    $hourly[(int)$r['hh']] += $amt;
    $cn = trim((string)($r['cashier_name'] ?? '')) ?: 'غير محدد';
    $byCashier[$cn]['cnt'] = ($byCashier[$cn]['cnt'] ?? 0) + 1;
    $byCashier[$cn]['amt'] = ($byCashier[$cn]['amt'] ?? 0) + $amt;
    $byCashier[$cn]['cash'] = ($byCashier[$cn]['cash'] ?? 0) + $pp['cash'];
    foreach ((array)json_decode((string)$r['order_details'], true) as $it) {
        if (!is_array($it)) continue;
        $q = max(1, (int)($it['quantity'] ?? $it['qty'] ?? 1)); $line = (float)($it['price'] ?? 0) * $q;
        $nm = trim((string)($it['product_name'] ?? '')) ?: 'صنف';
        $items[$nm]['qty'] = ($items[$nm]['qty'] ?? 0) + $q;
        $items[$nm]['amt'] = ($items[$nm]['amt'] ?? 0) + $line;
        $grossItems += $line;
        $by = trim((string)($it['by'] ?? '')) ?: $cn;
        $byEmp[$by]['amt'] = ($byEmp[$by]['amt'] ?? 0) + $line;
        $byEmp[$by]['qty'] = ($byEmp[$by]['qty'] ?? 0) + $q;
    }
    // ⏱️ مدة الطلب المعلّق/الطاولة حتى التحصيل
    $src = (string)($r['order_source'] ?? '');
    if (!empty($r['order_started_at']) && in_array($src, ['hold', 'table', 'online'], true)) {
        $mins = (int)round((strtotime($r['created_at']) - strtotime($r['order_started_at'])) / 60);
        if ($src !== 'online') $holdTimes[] = ['id' => (int)$r['id'], 'mins' => max(0, $mins), 'src' => $src, 'name' => $r['customer_name'], 'amt' => $amt];
    } elseif ($src === '') { $needDerive[(int)$r['id']] = $r; }
}
// فواتير قديمة بلا توقيت: نستنتج بداية الطلب المعلّق من سجل الموظفين (حفظ الطلب ← تحصيله)
if ($needDerive && $hasTable('order_staff_log')) {
    try {
        $ids = implode(',', array_map('intval', array_keys($needDerive)));
        $holdOf = [];
        foreach ($pdo->query("SELECT ref_id, details FROM order_staff_log WHERE ref_type = 'invoice' AND action = 'paid' AND ref_id IN ($ids)") as $lg) {
            if (preg_match('/المعلّق #(\d+)/u', (string)$lg['details'], $mm)) $holdOf[(int)$lg['ref_id']] = (int)$mm[1];
        }
        if ($holdOf) {
            $hids = implode(',', array_unique(array_values($holdOf)));
            $start = [];
            foreach ($pdo->query("SELECT ref_id, MIN(created_at) AS s FROM order_staff_log WHERE ref_type = 'hold' AND action IN ('new_hold','accept_table_online') AND ref_id IN ($hids) GROUP BY ref_id") as $lg) $start[(int)$lg['ref_id']] = $lg['s'];
            foreach ($holdOf as $inv => $hid) {
                if (empty($start[$hid])) continue;
                $r = $needDerive[$inv];
                $holdTimes[] = ['id' => $inv, 'mins' => max(0, (int)round((strtotime($r['created_at']) - strtotime($start[$hid])) / 60)), 'src' => 'hold', 'name' => $r['customer_name'], 'amt' => (float)$r['total_amount']];
            }
        }
    } catch (Throwable $e) {}
}
$directCnt = max(0, $validCnt - count($holdTimes));

// الطلبات الأونلاين لليوم: سرعة القبول/التجهيز، والملغاة
$onl = ['total' => 0, 'measured' => 0, 'ontime' => 0, 'sum' => 0, 'cancel_cnt' => 0, 'cancel_amt' => 0.0, 'late' => [], 'ready_sum' => 0, 'ready_n' => 0];
if ($hasTable('online_orders')) {
    $acc = $hasCol('online_orders', 'accepted_at') ? 'accepted_at' : 'NULL';
    $rdy = $hasCol('online_orders', 'ready_at') ? 'ready_at' : 'NULL';
    $so = $pdo->prepare("SELECT id, customer_name, total_amount, status, created_at, TIMESTAMPDIFF(MINUTE, created_at, COALESCE($acc, $rdy)) AS acc_min, TIMESTAMPDIFF(MINUTE, created_at, $rdy) AS rdy_min FROM online_orders WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY) $bw");
    $so->execute([$day, $day]);
    foreach ($so->fetchAll(PDO::FETCH_ASSOC) as $o) {
        $onl['total']++;
        if ($o['status'] === 'cancelled') { $onl['cancel_cnt']++; $onl['cancel_amt'] += (float)$o['total_amount']; continue; }
        if ($o['acc_min'] !== null) {
            $am = max(0, (int)$o['acc_min']);
            $onl['measured']++; $onl['sum'] += $am;
            if ($am <= $lim['online']) $onl['ontime']++; else $onl['late'][] = ['id' => (int)$o['id'], 'name' => $o['customer_name'], 'mins' => $am, 'amt' => (float)$o['total_amount']];
        }
        if ($o['rdy_min'] !== null) { $onl['ready_sum'] += max(0, (int)$o['rdy_min']); $onl['ready_n']++; }
    }
}
$holdOnTime = count(array_filter($holdTimes, fn($x) => $x['mins'] <= $lim['hold']));
$holdLate = array_values(array_filter($holdTimes, fn($x) => $x['mins'] > $lim['hold']));
usort($holdLate, fn($a, $b) => $b['mins'] <=> $a['mins']);
$measured = count($holdTimes) + $onl['measured'];
$speedPct = $measured > 0 ? round(100 * ($holdOnTime + $onl['ontime']) / $measured) : null;

// الطلبات المفتوحة الآن (غير المنجزة)
$openHolds = []; $openOnline = [];
try {
    foreach ($pdo->query("SELECT id, branch_id, customer_name, notes, cart_meta_data, created_by_name, created_at, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age FROM reservations WHERE 1=1 $bw ORDER BY created_at ASC LIMIT 300") as $r) {
        if (empty($r['cart_meta_data']) && strpos((string)$r['notes'], 'online_order_id') !== false) continue;
        $r['title'] = fc_hold_title($r); $r['amount'] = fc_cart_total($r['cart_meta_data']); $r['taker'] = fc_hold_taker($pdo, $r);
        $openHolds[] = $r;
    }
} catch (Throwable $e) {}
if ($hasTable('online_orders')) {
    try {
        $stf = $hasCol('online_orders', 'staff_user_id') ? "(SELECT COALESCE(NULLIF(u.full_name,''), u.username) FROM users u WHERE u.id = online_orders.staff_user_id)" : "NULL";
        foreach ($pdo->query("SELECT id, branch_id, customer_name, total_amount, status, created_at, $stf AS staff_name, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age FROM online_orders WHERE status IN ('grace_period','pending','in_prep','ready','outside','awaiting_customer_approval') AND created_at >= (NOW() - INTERVAL 2 DAY) $bw ORDER BY created_at ASC LIMIT 300") as $r) $openOnline[] = $r;
    } catch (Throwable $e) {}
}
$openHoldAmt = array_sum(array_column($openHolds, 'amount'));
$openOnlineAmt = array_sum(array_map(fn($r) => (float)$r['total_amount'], $openOnline));
$lateNow = fc_late_open_orders($pdo, $bid);
$lateIds = []; foreach ($lateNow as $l) $lateIds[$l['kind'] . $l['id']] = true;
$onlineStatusLbl = ['grace_period' => 'مهلة التعديل', 'pending' => 'بانتظار القبول', 'in_prep' => 'قيد التحضير', 'ready' => 'جاهز', 'outside' => 'الزبون بالخارج', 'awaiting_customer_approval' => 'بانتظار موافقة الزبون'];

// الصندوق والإغلاق
$cash = $dayCash($day, $bid);
$expenses = [];
if ($hasTable('branch_expenses')) {
    $se = $pdo->prepare("SELECT title, amount, payment_source, expense_category FROM branch_expenses WHERE expense_date = ? $bw ORDER BY id DESC LIMIT 100");
    $se->execute([$day]);
    $expenses = $se->fetchAll(PDO::FETCH_ASSOC);
}
$sc = $pdo->prepare("SELECT * FROM cash_closings WHERE close_date = ? $bw ORDER BY id DESC");
$sc->execute([$day]);
$closingsToday = $sc->fetchAll(PDO::FETCH_ASSOC);
// آخر إغلاق لكل فرع (هو مبلغ الإغلاق المعتمد لليوم)
$lastClose = [];
foreach ($closingsToday as $c) if (!isset($lastClose[(int)$c['branch_id']])) $lastClose[(int)$c['branch_id']] = $c;
$closeCounted = array_sum(array_map(fn($c) => (float)$c['counted_cash'], $lastClose));
$closeDiff = array_sum(array_map(fn($c) => (float)$c['diff_amount'], $lastClose));
$sh = $pdo->prepare("SELECT c.* FROM cash_closings c JOIN (SELECT branch_id, close_date, MAX(id) AS mid FROM cash_closings WHERE close_date >= DATE_SUB(?, INTERVAL 13 DAY) AND close_date <= ? $bw GROUP BY branch_id, close_date) x ON x.mid = c.id ORDER BY c.close_date DESC, c.branch_id");
$sh->execute([$day, $day]);
$closeHist = $sh->fetchAll(PDO::FETCH_ASSOC);
$histDeficit = array_sum(array_map(fn($c) => min(0, (float)$c['diff_amount']), $closeHist));

// مقارنة الأسبوع (يبدأ الأسبوع يوم الأحد)
$dow = (int)date('w', strtotime($day));
$wStart = date('Y-m-d', strtotime("$day -$dow days"));
$pwStart = date('Y-m-d', strtotime("$wStart -7 days"));
$sw = $pdo->prepare("SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount),0) AS s, SUM(CASE WHEN " . ($hasCol('orders_payments', 'void_status') ? "COALESCE(void_status,'') = ''" : "1=1") . " THEN 1 ELSE 0 END) AS n FROM orders_payments WHERE created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 7 DAY) $bw GROUP BY DATE(created_at)");
$sw->execute([$pwStart, $wStart]);
$daily = []; foreach ($sw->fetchAll(PDO::FETCH_ASSOC) as $r) $daily[$r['d']] = ['s' => (float)$r['s'], 'n' => (int)$r['n']];
$dayNames = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
$week = []; $thisWTD = 0.0; $lastWTD = 0.0; $lastFull = 0.0;
for ($i = 0; $i < 7; $i++) {
    $d1 = date('Y-m-d', strtotime("$wStart +$i days")); $d0 = date('Y-m-d', strtotime("$pwStart +$i days"));
    $a = $daily[$d1]['s'] ?? 0.0; $p = $daily[$d0]['s'] ?? 0.0;
    $lastFull += $p;
    if ($i <= $dow) { $thisWTD += $a; $lastWTD += $p; }
    $week[] = ['name' => $dayNames[$i], 'd1' => $d1, 'd0' => $d0, 'a' => $a, 'p' => $p, 'future' => $i > $dow, 'n1' => $daily[$d1]['n'] ?? 0, 'n0' => $daily[$d0]['n'] ?? 0];
}
$sameDayLast = $week[$dow]['p'];
$pct = fn($a, $b) => $b > 0.0005 ? round(100 * ($a - $b) / $b) : null;
$weekChange = $pct($thisWTD, $lastWTD);
$weekMax = max(0.001, max(array_map(fn($w) => max($w['a'], $w['p']), $week)));

// ترتيب الجداول
uasort($items, fn($a, $b) => $b['amt'] <=> $a['amt']);
uasort($byEmp, fn($a, $b) => $b['amt'] <=> $a['amt']);
uasort($byCashier, fn($a, $b) => $b['amt'] <=> $a['amt']);
$voidAmt = array_sum(array_map(fn($r) => (float)$r['total_amount'], $voided));
$voidNames = [];
if ($voided) { try { $vb = array_unique(array_filter(array_map(fn($r) => (int)$r['void_by'], $voided))); if ($vb) foreach ($pdo->query("SELECT id, COALESCE(NULLIF(full_name,''), username) AS n FROM users WHERE id IN (" . implode(',', $vb) . ")") as $u) $voidNames[(int)$u['id']] = $u['n']; } catch (Throwable $e) {} }
$grossAll = $grossItems > 0 ? $grossItems : ($net + $discWallet + $discGift + $discStaff);
$cashExpTotal = array_sum(array_map(fn($e) => $e['payment_source'] === 'cash_drawer' ? (float)$e['amount'] : 0, $expenses));
$oldHolds = array_filter($openHolds, fn($r) => (int)$r['age'] >= 1440);

// 🚨 مؤشرات الخلل في سير العمل
$issues = [];
$add = function (string $lvl, string $title, string $exp, $amt = null) use (&$issues) { $issues[] = compact('lvl', 'title', 'exp', 'amt'); };
if ($lastClose && $closeDiff < -0.0005) $add('bad', 'عجز في الصندوق', 'المبلغ المعدود أقل من النقد المتوقع حسب الفواتير والمصروفات. راجع الفواتير الملغاة والمصروفات النقدية وفتح الدرج.', -$closeDiff);
elseif ($lastClose && $closeDiff > 0.0005) $add('warn', 'زيادة في الصندوق', 'المعدود أكثر من المتوقع: غالباً بيع لم يُسجَّل في الكاشير أو باقي لم يُعَد للزبون.', $closeDiff);
if ($isToday && !$lastClose && $validCnt > 0) $add('info', 'لم يُسجَّل إغلاق الصندوق اليوم بعد', 'عُدّ النقد في نهاية اليوم وسجّله في «الإغلاق اليومي» لاكتشاف أي عجز.', $cash['expected']);
if (!$isToday && !$lastClose && $validCnt > 0) $add('warn', 'يوم بلا إغلاق صندوق', 'كان في هذا اليوم مبيعات ولم يُسجَّل إغلاق للصندوق.', $cash['expected']);
if ($histDeficit < -0.0005) $add('bad', 'مجموع العجز خلال آخر 14 يوماً', 'مجموع فروقات العجز في الإغلاقات اليومية المسجلة.', -$histDeficit);
if ($lateNow) $add('bad', count($lateNow) . ' طلب متأخر الآن', 'طلبات مفتوحة تجاوزت حد التأخير (أونلاين ' . $lim['online'] . ' د، معلّق/طاولة ' . $lim['hold'] . ' د).', array_sum(array_column($lateNow, 'amount')));
if ($oldHolds) $add('bad', count($oldHolds) . ' طلب معلّق منذ أكثر من يوم', 'طلبات في قائمة الحجز لم تُحصّل ولم تُلغَ — قد تكون مبيعات لم تُسجَّل أو طلبات منسية.', array_sum(array_column($oldHolds, 'amount')));
if ($voided) $add('warn', count($voided) . ' فاتورة ملغاة', 'كل إلغاء يُرجع مبلغاً للزبون. راجع الأسباب ومن ألغاها في الجدول أدناه.', $voidAmt);
if ($discStaff > 0) $add(($grossAll > 0 && $discStaff / $grossAll > 0.05) ? 'warn' : 'info', 'خصومات الموظفين', 'مجموع خصومات «خصم موظف» اليوم' . ($grossAll > 0 ? ' (' . round(100 * $discStaff / $grossAll, 1) . '% من الإجمالي)' : '') . '.', $discStaff);
if ($discWallet + $discGift > 0) $add('info', 'خصم المحفظة وبطاقات الهدايا', 'مبالغ دُفعت من رصيد محافظ العملاء أو بطاقات الهدايا وليست نقداً في الصندوق.', $discWallet + $discGift);
if ($cashExpTotal > 0) $add('info', 'مصروفات صُرفت من درج الكاشير', 'تُطرح من النقد المتوقع في الصندوق.', $cashExpTotal);
if ($onl['cancel_cnt']) $add('warn', $onl['cancel_cnt'] . ' طلب أونلاين ملغى', 'طلبات أونلاين أُلغيت اليوم (من الزبون أو الكاشير).', $onl['cancel_amt']);
if ($holdLate || $onl['late']) $add('warn', (count($holdLate) + count($onl['late'])) . ' طلب أُنجز متأخراً اليوم', 'طلبات اكتملت بعد تجاوز حد التأخير — راجع قائمة «أوقات التأخير».', null);
if ($zeroInv) $add('warn', $zeroInv . ' فاتورة بمبلغ صفر', 'فواتير صافيها صفر (خصم كامل/محفظة/هدية) — تأكد أنها مقصودة.', null);
$sdl = $pct($week[$dow]['a'], $sameDayLast);
if ($sdl !== null && $sdl <= -30 && !$isToday) $add('warn', 'انخفاض المبيعات ' . abs($sdl) . '%', 'مقارنة بنفس اليوم من الأسبوع الماضي (' . $money($sameDayLast) . ').', $week[$dow]['a']);
$lvlOrder = ['bad' => 0, 'warn' => 1, 'info' => 2];
usort($issues, fn($a, $b) => $lvlOrder[$a['lvl']] <=> $lvlOrder[$b['lvl']]);

require_once __DIR__ . '/loyalty_layout.php';
$css = '<style>
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:10px;margin-bottom:18px}
.kpi{background:#fff;border:1px solid var(--pos-border);border-radius:14px;padding:12px 14px}
.kpi small{display:block;color:var(--pos-muted);font-size:12px;font-weight:700}.kpi b{display:block;font-size:22px;color:#111;margin:3px 0}
.kpi i.n{font-style:normal;font-size:11px;color:var(--pos-muted);line-height:1.6;display:block}
.kpi.red b{color:#B91C1C}.kpi.green b{color:var(--pos-green)}.kpi.orange b{color:#C2410C}
.up{color:var(--pos-green);font-weight:800}.down{color:#B91C1C;font-weight:800}
.bar{height:10px;border-radius:6px;background:#E5E7EB;overflow:hidden;min-width:60px}.bar>span{display:block;height:100%;background:var(--pos-green)}
.bar.prev>span{background:#9CA3AF}.bar.red>span{background:#DC2626}.bar.org>span{background:#F59E0B}
.iss{display:flex;gap:10px;align-items:flex-start;border-radius:12px;padding:10px 12px;margin-bottom:8px;border:1px solid}
.iss.bad{background:#FEF2F2;border-color:#FCA5A5}.iss.warn{background:#FFFBEB;border-color:#FCD34D}.iss.info{background:#EFF6FF;border-color:#BFDBFE}
.iss .t{font-weight:800}.iss .a{margin-inline-start:auto;font-weight:800;white-space:nowrap}
.hint{font-size:11px;color:var(--pos-muted);margin-top:8px;line-height:1.7}
.cols2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(340px,100%),1fr));gap:20px}
.late td{background:#FEF2F2}
.opn .ag{white-space:nowrap}
@media(max-width:600px){.opn td,.opn th{padding:7px 5px;font-size:12px}.opn .st{display:none}.opn .btn span{display:none}.opn .btn{padding:6px 8px}.pos-content-container{padding:12px}.card{padding:14px}}
.hours{display:flex;align-items:flex-end;gap:3px;height:120px;padding-top:6px}.hours div{flex:1;background:var(--pos-green);border-radius:4px 4px 0 0;position:relative;min-height:1px}
.hours div span{position:absolute;bottom:-18px;left:0;right:0;text-align:center;font-size:9px;color:#666}
#fcToast{position:fixed;left:16px;bottom:16px;max-width:420px;z-index:100001;display:none;background:#7F1D1D;color:#fff;border-radius:14px;padding:14px;box-shadow:0 8px 30px rgba(0,0,0,.35);direction:rtl}
#fcToast a{color:#FDE68A}
@media print{.sys-sidebar,.pos-header-zone .btn,form.nop,#fcToast{display:none!important}}
</style>';
lp_head('متابعة الاغلاق المالي', $css);
lp_head_end('<button type="button" class="btn ghost" onclick="fcNotifyPerm()"><i class="bi bi-bell"></i> تفعيل إشعارات المتصفح</button><button type="button" class="btn ghost" onclick="window.print()"><i class="bi bi-printer"></i> طباعة</button><a class="btn ghost" href="invoices.php"><i class="bi bi-receipt"></i> الفواتير</a>');
if ($flash) echo '<div class="alert ' . ($flash[0] === 'ok' ? 'ok' : 'err') . '">' . $h($flash[1]) . '</div>';
$scopeName = $bid === null ? 'كل الفروع' : ('فرع ' . ($branches[$bid] ?? $bid));
?>
<div class="card" style="padding:14px 20px">
  <form method="get" class="row nop" style="flex-wrap:wrap;align-items:flex-end">
    <div class="fg"><label>اليوم</label><input type="date" name="d" value="<?= $h($day) ?>" max="<?= $h($dbToday) ?>"></div>
    <?php if ($isExec && count($branches) > 1): ?>
    <div class="fg"><label>الفرع</label><select name="b"><option value="all">كل الفروع</option><?php foreach ($branches as $k => $bn): ?><option value="<?= $k ?>" <?= (string)$k === $bsel ? 'selected' : '' ?>><?= $h($bn) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <div class="fg" style="flex:0"><button class="btn"><i class="bi bi-search"></i> عرض</button></div>
    <?php if (!$isToday): ?><div class="fg" style="flex:0"><a class="btn ghost" href="financial_closing.php<?= $isExec ? '?b=' . $h($bsel) : '' ?>">اليوم</a></div><?php endif; ?>
  </form>
  <div class="muted"><?= $h($scopeName) ?> — <?= $h($dayNames[$dow]) ?> <?= $h($day) ?><?= $isToday ? ' (اليوم — تتحدث التنبيهات تلقائياً كل 30 ثانية)' : '' ?></div>
</div>

<div id="fcLateBanner"></div>

<div class="kpis">
  <div class="kpi green"><small>💰 إجمالي مبيعات اليوم (الصافي)</small><b><?= $money($net) ?></b><i class="n">ما دخل فعلياً بعد الخصومات والإلغاءات — <?= $validCnt ?> فاتورة</i></div>
  <div class="kpi"><small>🧾 الإجمالي قبل الخصومات</small><b><?= $money($grossAll) ?></b><i class="n">قيمة الأصناف المباعة بسعر القائمة</i></div>
  <div class="kpi green"><small>💵 الكاش لدى الكاشير (المتوقع)</small><b><?= $money($cash['expected']) ?></b><i class="n">نقدي <?= $money($cash['cash_sales']) ?> − مصروفات من الدرج <?= $money($cash['cash_exp']) ?></i></div>
  <div class="kpi <?= $lastClose ? ($closeDiff < -0.0005 ? 'red' : 'green') : 'orange' ?>"><small>🔒 مبلغ الإغلاق اليومي</small><b><?= $lastClose ? $money($closeCounted) : '—' ?></b><i class="n"><?= $lastClose ? ('الفرق: ' . ($closeDiff < -0.0005 ? 'عجز ' . $money(-$closeDiff) : ($closeDiff > 0.0005 ? 'زيادة ' . $money($closeDiff) : 'مطابق ✔'))) : 'لم يُسجَّل الإغلاق بعد' ?></i></div>
  <div class="kpi"><small>💳 مبيعات غير نقدية</small><b><?= $money($cash['card_sales']) ?></b><i class="n">بطاقة/فيزا وتحويل بنكي (لا تدخل الصندوق)</i></div>
  <div class="kpi <?= ($openHolds || $openOnline) ? 'orange' : 'green' ?>"><small>⏳ طلبات غير منجزة الآن</small><b><?= count($openHolds) + count($openOnline) ?></b><i class="n">بقيمة <?= $money($openHoldAmt + $openOnlineAmt) ?> لم تُحصّل بعد</i></div>
  <div class="kpi <?= $speedPct === null ? '' : ($speedPct >= 80 ? 'green' : ($speedPct >= 60 ? 'orange' : 'red')) ?>"><small>⚡ نسبة سرعة إنجاز الطلبات</small><b><?= $speedPct === null ? '—' : $speedPct . '%' ?></b><i class="n">طلبات أُنجزت ضمن الحد من <?= $measured ?> طلب مقاس (+<?= $directCnt ?> بيع فوري)</i></div>
  <div class="kpi <?= $weekChange === null ? '' : ($weekChange >= 0 ? 'green' : 'red') ?>"><small>📅 هذا الأسبوع مقابل الماضي</small><b><?= $weekChange === null ? '—' : (($weekChange >= 0 ? '+' : '') . $weekChange . '%') ?></b><i class="n"><?= $money($thisWTD) ?> مقابل <?= $money($lastWTD) ?> (نفس الأيام)</i></div>
</div>

<?php if ($issues): ?>
<div class="card">
  <h2><i class="bi bi-exclamation-triangle-fill"></i> مؤشرات تحتاج انتباهك (عجز / مشاكل في سير العمل)</h2>
  <?php foreach ($issues as $is): ?>
    <div class="iss <?= $is['lvl'] ?>"><div><?= $is['lvl'] === 'bad' ? '🔴' : ($is['lvl'] === 'warn' ? '🟠' : '🔵') ?></div><div><div class="t"><?= $h($is['title']) ?></div><div class="muted" style="line-height:1.6"><?= $h($is['exp']) ?></div></div><?php if ($is['amt'] !== null): ?><div class="a"><?= $money($is['amt']) ?> ر.ع</div><?php endif; ?></div>
  <?php endforeach; ?>
</div>
<?php else: ?>
<div class="alert ok">✅ لا توجد مؤشرات خلل لهذا اليوم.</div>
<?php endif; ?>

<div class="cols2">
  <div class="card">
    <h2><i class="bi bi-cash-stack"></i> الصندوق والإغلاق اليومي</h2>
    <table>
      <tr><td>مبيعات نقدية (بعد الإلغاءات)</td><td style="text-align:left"><b><?= $money($cash['cash_sales']) ?></b></td></tr>
      <tr><td>− مصروفات مدفوعة من درج الكاشير</td><td style="text-align:left">−<?= $money($cash['cash_exp']) ?></td></tr>
      <tr style="background:#F0FDF4"><td><b>= النقد المتوقع في الصندوق</b></td><td style="text-align:left"><b><?= $money($cash['expected']) ?></b></td></tr>
      <?php foreach ($byMethod as $m => $v): if ($m === 'cash') continue; ?>
      <tr><td><?= $h($methodLbl[$m] ?? $m) ?> (خارج الصندوق)</td><td style="text-align:left"><?= $money($v) ?></td></tr>
      <?php endforeach; ?>
      <?php if ($discWallet > 0): ?><tr><td>مدفوع من محافظ العملاء</td><td style="text-align:left"><?= $money($discWallet) ?></td></tr><?php endif; ?>
      <?php if ($discGift > 0): ?><tr><td>مدفوع ببطاقات الهدايا</td><td style="text-align:left"><?= $money($discGift) ?></td></tr><?php endif; ?>
      <?php if ($discStaff > 0): ?><tr><td>خصومات الموظفين</td><td style="text-align:left"><?= $money($discStaff) ?></td></tr><?php endif; ?>
    </table>
    <?php if ($lastClose): ?>
      <div style="margin-top:12px"><b>الإغلاقات المسجلة لهذا اليوم:</b></div>
      <div class="tbl" style="margin-top:6px"><table><tr><th>الوقت</th><?php if ($bid === null): ?><th>الفرع</th><?php endif; ?><th>المتوقع</th><th>المعدود</th><th>الفرق</th><th>بواسطة</th></tr>
      <?php foreach ($closingsToday as $c): $df = (float)$c['diff_amount']; ?>
        <tr><td><?= $h(date('H:i', strtotime($c['created_at']))) ?></td><?php if ($bid === null): ?><td><?= $h($branches[(int)$c['branch_id']] ?? $c['branch_id']) ?></td><?php endif; ?><td><?= $money($c['expected_cash']) ?></td><td><b><?= $money($c['counted_cash']) ?></b></td>
        <td class="<?= $df < -0.0005 ? 'down' : ($df > 0.0005 ? 'up' : '') ?>"><?= $df < -0.0005 ? 'عجز ' . $money(-$df) : ($df > 0.0005 ? 'زيادة ' . $money($df) : 'مطابق') ?></td><td><?= $h($c['closed_by_name']) ?><?= $c['notes'] ? '<br><small class="muted">' . $h($c['notes']) . '</small>' : '' ?></td></tr>
      <?php endforeach; ?></table></div>
    <?php endif; ?>
    <form method="post" class="nop" style="margin-top:14px;background:#FAF8F4;border:1px solid var(--pos-border);border-radius:12px;padding:12px" onsubmit="return confirm('تسجيل إغلاق الصندوق بالمبلغ المعدود؟')">
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="save_closing" value="1">
      <div style="font-weight:800;margin-bottom:8px">🔒 تسجيل إغلاق الصندوق لـ <?= $h($day) ?></div>
      <div class="row" style="flex-wrap:wrap">
        <?php if ($isExec): ?><div class="fg"><label>الفرع</label><select name="close_branch" required><?php if ($bid === null): ?><option value="">— اختر —</option><?php endif; ?><?php foreach ($branches as $k => $bn): if ($bid !== null && $k !== $bid) continue; ?><option value="<?= $k ?>"><?= $h($bn) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="fg"><label>النقد المعدود فعلياً</label><input type="number" name="counted_cash" step="0.001" min="0" required placeholder="0.000"></div>
        <div class="fg"><label>إجمالي البطاقات (اختياري)</label><input type="number" name="card_counted" step="0.001" min="0" placeholder="من جهاز البطاقات"></div>
      </div>
      <div class="fg"><label>ملاحظات</label><input type="text" name="notes" maxlength="500" placeholder="مثال: إغلاق الفترة المسائية / سبب الفرق"></div>
      <button class="btn green"><i class="bi bi-lock-fill"></i> تسجيل الإغلاق</button>
      <div class="hint">يحسب النظام الفرق تلقائياً: المعدود − المتوقع. السالب = عجز، والموجب = زيادة. يمكن تسجيل أكثر من إغلاق باليوم (مثل فترتين)، ويُعتمد آخر إغلاق.</div>
    </form>
  </div>

  <div class="card">
    <h2><i class="bi bi-calendar-week"></i> مبيعات هذا الأسبوع مقابل الأسبوع الماضي</h2>
    <div class="tbl"><table>
      <tr><th>اليوم</th><th>هذا الأسبوع</th><th>الأسبوع الماضي</th><th>التغير</th></tr>
      <?php foreach ($week as $w): $c = $w['future'] ? null : $pct($w['a'], $w['p']); ?>
      <tr style="<?= $w['d1'] === $day ? 'background:#FFF7ED' : '' ?>">
        <td><b><?= $h($w['name']) ?></b><br><small class="muted"><?= $h(substr($w['d1'], 5)) ?></small></td>
        <td><?= $w['future'] ? '<span class="muted">—</span>' : $money($w['a']) ?><div class="bar"><span style="width:<?= $w['future'] ? 0 : round(100 * $w['a'] / $weekMax) ?>%"></span></div></td>
        <td><?= $money($w['p']) ?><div class="bar prev"><span style="width:<?= round(100 * $w['p'] / $weekMax) ?>%"></span></div></td>
        <td><?= $c === null ? '—' : '<span class="' . ($c >= 0 ? 'up' : 'down') . '">' . ($c >= 0 ? '▲ +' : '▼ ') . $c . '%</span>' ?></td>
      </tr>
      <?php endforeach; ?>
      <tr style="background:#F1ECE4"><td><b>حتى اليوم</b></td><td><b><?= $money($thisWTD) ?></b></td><td><b><?= $money($lastWTD) ?></b></td><td><?= $weekChange === null ? '—' : '<span class="' . ($weekChange >= 0 ? 'up' : 'down') . '">' . ($weekChange >= 0 ? '+' : '') . $weekChange . '%</span>' ?></td></tr>
    </table></div>
    <div class="hint">يبدأ الأسبوع يوم الأحد. «حتى اليوم» يقارن الأيام نفسها من الأسبوعين. إجمالي الأسبوع الماضي كاملاً: <b><?= $money($lastFull) ?></b> ر.ع. المبالغ صافية بعد الإلغاءات.</div>
  </div>
</div>

<div class="cols2">
  <div class="card">
    <h2><i class="bi bi-people-fill"></i> نسبة المبيعات حسب الموظف</h2>
    <?php if (!$byEmp): ?><p class="muted">لا مبيعات.</p><?php else: ?>
    <div class="tbl"><table><tr><th>الموظف (أخذ الطلب)</th><th>الأصناف</th><th>المبلغ</th><th>النسبة</th></tr>
    <?php foreach ($byEmp as $n => $e): $p = $grossItems > 0 ? round(100 * $e['amt'] / $grossItems, 1) : 0; ?>
      <tr><td><b><?= $h($n) ?></b></td><td><?= (int)$e['qty'] ?></td><td><?= $money($e['amt']) ?></td><td style="min-width:120px"><?= $p ?>%<div class="bar"><span style="width:<?= $p ?>%"></span></div></td></tr>
    <?php endforeach; ?></table></div>
    <div class="hint">تُنسب قيمة كل صنف للموظف الذي سجّله (بسعر القائمة قبل الخصم).</div>
    <div style="margin-top:12px;font-weight:800">التحصيل حسب الكاشير</div>
    <div class="tbl" style="margin-top:6px"><table><tr><th>الكاشير</th><th>الفواتير</th><th>المحصَّل</th><th>منه نقداً</th></tr>
    <?php foreach ($byCashier as $n => $e): ?><tr><td><?= $h($n) ?></td><td><?= (int)$e['cnt'] ?></td><td><?= $money($e['amt']) ?></td><td><?= $money($e['cash']) ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <?php if ($staffDiscBy): ?>
      <div style="margin-top:12px;font-weight:800">🏷️ خصومات الموظفين</div>
      <div class="tbl" style="margin-top:6px"><table><tr><th>الموظف</th><th>عدد الفواتير</th><th>مبلغ الخصم</th></tr>
      <?php foreach ($staffDiscBy as $n => $e): ?><tr><td><?= $h($n) ?></td><td><?= (int)$e['cnt'] ?></td><td><?= $money($e['amt']) ?></td></tr><?php endforeach; ?></table></div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2><i class="bi bi-cup-hot-fill"></i> المبيعات حسب الصنف</h2>
    <?php if (!$items): ?><p class="muted">لا مبيعات.</p><?php else: ?>
    <div class="tbl" style="max-height:470px;overflow-y:auto"><table><tr><th>#</th><th>الصنف</th><th>الكمية</th><th>المبلغ</th><th>النسبة</th></tr>
    <?php $i = 0; foreach ($items as $n => $e): $i++; $p = $grossItems > 0 ? round(100 * $e['amt'] / $grossItems, 1) : 0; ?>
      <tr><td><?= $i ?></td><td><b><?= $h($n) ?></b></td><td><?= (int)$e['qty'] ?></td><td><?= $money($e['amt']) ?></td><td style="min-width:110px"><?= $p ?>%<div class="bar org"><span style="width:<?= $p ?>%"></span></div></td></tr>
    <?php endforeach; ?></table></div>
    <div class="hint">المجموع بسعر القائمة: <?= $money($grossItems) ?> ر.ع (قبل خصومات المحفظة/الهدايا/الموظفين).</div>
    <?php endif; ?>
  </div>
</div>

<div class="cols2">
  <div class="card">
    <h2><i class="bi bi-hourglass-split"></i> الطلبات غير المنجزة الآن</h2>
    <?php if (!$openHolds && !$openOnline): ?><p class="muted">✅ لا توجد طلبات مفتوحة.</p><?php else: ?>
    <div class="tbl"><table class="opn"><tr><th>الطلب</th><th>أدخله</th><th class="st">الحالة</th><th>منذ</th><th>المبلغ</th><?php if ($isExec): ?><th class="nop"></th><?php endif; ?></tr>
    <?php foreach ($openOnline as $o): $late = isset($lateIds['online' . $o['id']]); $lbl = 'أونلاين #' . (int)$o['id'] . ' — ' . $o['customer_name']; ?>
      <tr class="<?= $late ? 'late' : '' ?>"><td>🌐 <?= $h($lbl) ?></td><td><?= $h($o['staff_name'] ?: 'الزبون (أونلاين)') ?></td><td class="st"><?= $h($onlineStatusLbl[$o['status']] ?? $o['status']) ?></td><td class="ag"><?= $late ? '⏰ ' : '' ?><?= $h(fc_min_label((int)$o['age'])) ?></td><td><?= $money($o['total_amount']) ?></td>
      <?php if ($isExec): ?><td class="nop"><button type="button" class="btn sm" title="حذف" onclick="fcDel('online', <?= (int)$o['id'] ?>, <?= $h(json_encode($lbl, JSON_UNESCAPED_UNICODE)) ?>)">🗑️<span> حذف</span></button></td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php foreach ($openHolds as $o): $late = isset($lateIds['hold' . $o['id']]); ?>
      <tr class="<?= $late ? 'late' : '' ?>"><td>⏸️ <?= $h($o['title']) ?></td><td><?= $o['taker'] !== '' ? '<b>' . $h($o['taker']) . '</b>' : '<span class="muted">غير مسجّل</span>' ?></td><td class="st">معلّق (قائمة الحجز)</td><td class="ag"><?= $late ? '⏰ ' : '' ?><?= $h(fc_min_label((int)$o['age'])) ?></td><td><?= $money($o['amount']) ?></td>
      <?php if ($isExec): ?><td class="nop"><button type="button" class="btn sm" title="حذف" onclick="fcDel('hold', <?= (int)$o['id'] ?>, <?= $h(json_encode($o['title'], JSON_UNESCAPED_UNICODE)) ?>)">🗑️<span> حذف</span></button></td><?php endif; ?></tr>
    <?php endforeach; ?>
      <tr style="background:#F1ECE4"><td colspan="4"><b>قيمة الطلبات غير المحصّلة</b></td><td><b><?= $money($openHoldAmt + $openOnlineAmt) ?></b></td><?php if ($isExec): ?><td class="nop"></td><?php endif; ?></tr>
    </table></div>
    <?php endif; ?>
    <div class="hint">المنجز اليوم: <b><?= $validCnt ?></b> فاتورة محصّلة بصافي <?= $money($net) ?> ر.ع. الصفوف الحمراء تجاوزت حد التأخير.</div>
  </div>

  <div class="card">
    <h2><i class="bi bi-speedometer2"></i> سرعة الإنجاز وأوقات التأخير</h2>
    <table>
      <tr><td>🌐 طلبات أونلاين — متوسط وقت القبول</td><td style="text-align:left"><b><?= $onl['measured'] ? round($onl['sum'] / $onl['measured'], 1) . ' د' : '—' ?></b> <small class="muted">(<?= $onl['ontime'] ?>/<?= $onl['measured'] ?> ضمن <?= $lim['online'] ?> د)</small></td></tr>
      <tr><td>🌐 أونلاين — متوسط الوقت حتى «جاهز»</td><td style="text-align:left"><b><?= $onl['ready_n'] ? round($onl['ready_sum'] / $onl['ready_n'], 1) . ' د' : '—' ?></b></td></tr>
      <tr><td>⏸️ طاولات/معلّق — متوسط المدة حتى التحصيل</td><td style="text-align:left"><b><?= $holdTimes ? round(array_sum(array_column($holdTimes, 'mins')) / count($holdTimes), 1) . ' د' : '—' ?></b> <small class="muted">(<?= $holdOnTime ?>/<?= count($holdTimes) ?> ضمن <?= $lim['hold'] ?> د)</small></td></tr>
      <tr><td>⚡ بيع مباشر من الكاشير (فوري)</td><td style="text-align:left"><b><?= $directCnt ?></b> فاتورة</td></tr>
    </table>
    <?php if ($holdLate || $onl['late']): ?>
      <div style="margin-top:12px;font-weight:800">⏰ طلبات أُنجزت متأخرة اليوم</div>
      <div class="tbl" style="margin-top:6px;max-height:260px;overflow-y:auto"><table><tr><th>الطلب</th><th>المدة</th><th>التأخير</th><th>المبلغ</th></tr>
      <?php foreach ($onl['late'] as $l): ?><tr class="late"><td>🌐 أونلاين #<?= $l['id'] ?> — <?= $h($l['name']) ?></td><td><?= $h(fc_min_label($l['mins'])) ?> للقبول</td><td>+<?= $h(fc_min_label($l['mins'] - $lim['online'])) ?></td><td><?= $money($l['amt']) ?></td></tr><?php endforeach; ?>
      <?php foreach ($holdLate as $l): ?><tr class="late"><td>⏸️ فاتورة #<?= $l['id'] ?> — <?= $h($l['name']) ?> <small class="muted">(<?= $l['src'] === 'table' ? 'طاولة' : 'معلّق' ?>)</small></td><td><?= $h(fc_min_label($l['mins'])) ?></td><td>+<?= $h(fc_min_label($l['mins'] - $lim['hold'])) ?></td><td><?= $money($l['amt']) ?></td></tr><?php endforeach; ?>
      </table></div>
    <?php endif; ?>
    <div class="hint">نسبة السرعة = الطلبات المنجزة ضمن الحد ÷ الطلبات المقاسة. حد التأخير: الأونلاين <?= $lim['online'] ?> دقيقة حتى القبول، والطاولة/المعلّق <?= $lim['hold'] ?> دقيقة حتى التحصيل. يبدأ قياس الأونلاين الدقيق من بعد هذا التحديث.</div>
    <?php if ($isExec): ?>
    <form method="post" class="row nop" style="margin-top:10px;flex-wrap:wrap;align-items:flex-end">
      <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="save_limits" value="1">
      <div class="fg"><label>حد تأخير الأونلاين (دقيقة)</label><input type="number" name="online_late" min="1" max="600" value="<?= (int)$lim['online'] ?>"></div>
      <div class="fg"><label>حد تأخير الطاولة/المعلّق (دقيقة)</label><input type="number" name="hold_late" min="1" max="1440" value="<?= (int)$lim['hold'] ?>"></div>
      <div class="fg" style="flex:0"><button class="btn ghost">حفظ</button></div>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="cols2">
  <div class="card">
    <h2><i class="bi bi-clock"></i> المبيعات حسب الساعة</h2>
    <?php $hm = max(0.001, max($hourly)); $hs = 24; $he = -1; foreach ($hourly as $k => $v) if ($v > 0) { $hs = min($hs, $k); $he = max($he, $k); } ?>
    <?php if ($he < 0): ?><p class="muted">لا مبيعات.</p><?php else: ?>
    <div class="hours" style="margin-bottom:22px"><?php for ($k = $hs; $k <= $he; $k++): ?><div title="<?= $k ?>:00 — <?= $money($hourly[$k]) ?>" style="height:<?= max(1, round(100 * $hourly[$k] / $hm)) ?>%"><span><?= $k ?></span></div><?php endfor; ?></div>
    <?php $peak = array_search(max($hourly), $hourly); ?>
    <div class="hint">ساعة الذروة: <b><?= $peak ?>:00</b> بمبيعات <?= $money($hourly[$peak]) ?> ر.ع — مفيد لتوزيع الموظفين على الورديات.</div>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2><i class="bi bi-x-octagon"></i> الإلغاءات والمصروفات</h2>
    <?php if ($voided): ?>
    <div class="tbl"><table><tr><th>الفاتورة</th><th>المبلغ</th><th>السبب</th><th>ألغاها</th></tr>
    <?php foreach ($voided as $v): ?><tr><td>#<?= (int)$v['id'] ?></td><td><?= $money($v['total_amount']) ?></td><td><?= $h($v['void_reason']) ?></td><td><?= $h($voidNames[(int)$v['void_by']] ?? '') ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="muted">✅ لا فواتير ملغاة.</p><?php endif; ?>
    <div style="margin-top:12px;font-weight:800">المصروفات المسجلة لليوم</div>
    <?php if ($expenses): ?>
    <div class="tbl" style="margin-top:6px"><table><tr><th>البيان</th><th>المصدر</th><th>المبلغ</th></tr>
    <?php foreach ($expenses as $e): ?><tr><td><?= $h($e['title']) ?></td><td><?= $e['payment_source'] === 'cash_drawer' ? '💵 درج الكاشير' : '🏦 حساب الشركة' ?></td><td><?= $money($e['amount']) ?></td></tr><?php endforeach; ?>
    </table></div>
    <?php else: ?><p class="muted">لا مصروفات.</p><?php endif; ?>
  </div>
</div>

<?php if ($closeHist): ?>
<div class="card">
  <h2><i class="bi bi-journal-check"></i> سجل الإغلاقات — آخر 14 يوماً</h2>
  <div class="tbl"><table><tr><th>اليوم</th><?php if ($bid === null): ?><th>الفرع</th><?php endif; ?><th>صافي المبيعات</th><th>النقد المتوقع</th><th>المعدود</th><th>الفرق</th><th>بواسطة</th></tr>
  <?php foreach ($closeHist as $c): $df = (float)$c['diff_amount']; ?>
    <tr><td><?= $h($c['close_date']) ?></td><?php if ($bid === null): ?><td><?= $h($branches[(int)$c['branch_id']] ?? $c['branch_id']) ?></td><?php endif; ?><td><?= $money($c['net_sales']) ?></td><td><?= $money($c['expected_cash']) ?></td><td><?= $money($c['counted_cash']) ?></td>
    <td class="<?= $df < -0.0005 ? 'down' : ($df > 0.0005 ? 'up' : '') ?>"><?= $df < -0.0005 ? 'عجز ' . $money(-$df) : ($df > 0.0005 ? 'زيادة ' . $money($df) : 'مطابق ✔') ?></td><td><?= $h($c['closed_by_name']) ?></td></tr>
  <?php endforeach; ?>
  <tr style="background:#F1ECE4"><td colspan="<?= $bid === null ? 5 : 4 ?>"><b>مجموع العجز</b></td><td class="down"><b><?= $money(-$histDeficit) ?></b></td><td></td></tr>
  </table></div>
</div>
<?php endif; ?>

<div id="fcToast"></div>
<?php if ($isExec): ?>
<form method="post" id="fcDelForm" class="nop" style="display:none"><input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="delete_open" value="1"><input type="hidden" name="kind" id="fcDelKind"><input type="hidden" name="oid" id="fcDelId"><input type="hidden" name="reason" id="fcDelReason"></form>
<?php endif; ?>
<?php
$ajaxUrl = 'financial_closing.php?ajax=alerts' . ($isExec ? '&b=' . urlencode($bsel) : '');
lp_foot('<script>
const FC_AJAX = ' . json_encode($ajaxUrl) . ', FC_LIVE = ' . ($isToday ? 'true' : 'false') . ';
function fcEsc(s){const d=document.createElement("div");d.innerText=String(s==null?"":s);return d.innerHTML;}
function fcDel(kind, id, label){
  const reason = prompt("🗑️ حذف الطلب: " + label + "\n\nسيُحذف نهائياً من الطلبات المفتوحة ويُوثّق في سجل الموظفين.\nاكتب سبب الحذف (اختياري):", "");
  if (reason === null) return;
  document.getElementById("fcDelKind").value = kind; document.getElementById("fcDelId").value = id; document.getElementById("fcDelReason").value = reason;
  document.getElementById("fcDelForm").submit();
}
function fcNotifyPerm(){ if(!("Notification" in window)){alert("المتصفح لا يدعم الإشعارات");return;} Notification.requestPermission().then(p=>alert(p==="granted"?"✅ تم تفعيل إشعارات المتصفح للطلبات المتأخرة":"لم يتم السماح بالإشعارات")); }
function fcBeep(){ try{const c=new (window.AudioContext||window.webkitAudioContext)();[0,0.25].forEach(t=>{const o=c.createOscillator(),g=c.createGain();o.frequency.value=880;o.connect(g);g.connect(c.destination);g.gain.value=0.15;o.start(c.currentTime+t);o.stop(c.currentTime+t+0.18);});}catch(e){} }
function fcPoll(){
  fetch(FC_AJAX,{credentials:"same-origin"}).then(r=>r.json()).then(d=>{
    if(!d||d.status!=="ok")return;
    const ban=document.getElementById("fcLateBanner");
    if(!d.late.length){ban.innerHTML="";return;}
    let html="<div class=\"iss bad\" style=\"align-items:center\"><div style=\"font-size:22px\">⏰</div><div style=\"flex:1\"><div class=\"t\">"+d.count+" طلب متأخر الآن — يحتاج متابعة</div>";
    d.late.slice(0,6).forEach(l=>{html+="<div class=\"muted\">• "+fcEsc(l.title)+" — منذ <b>"+fcEsc(l.age_label)+"</b> — "+Number(l.amount).toFixed(3)+" ر.ع"+(l.by?" — "+fcEsc(l.by):"")+(l.branch?" — "+fcEsc(l.branch):"")+"</div>";});
    html+="</div></div>"; ban.innerHTML=html;
    let seen={}; try{seen=JSON.parse(sessionStorage.getItem("fcSeenLate")||"{}");}catch(e){}
    const fresh=d.late.filter(l=>!seen[l.kind+l.id]);
    if(fresh.length){
      fresh.forEach(l=>seen[l.kind+l.id]=1); sessionStorage.setItem("fcSeenLate",JSON.stringify(seen));
      fcBeep();
      const t=document.getElementById("fcToast");
      t.innerHTML="<div style=\"font-weight:800;margin-bottom:6px\">⏰ تنبيه: طلبات متأخرة</div>"+fresh.slice(0,4).map(l=>"<div style=\"font-size:13px\">• "+fcEsc(l.title)+" — "+fcEsc(l.age_label)+"</div>").join("")+"<div style=\"margin-top:8px;text-align:left\"><a href=\"#\" onclick=\"this.closest(\'#fcToast\').style.display=\'none\';return false\">إخفاء</a></div>";
      t.style.display="block"; setTimeout(()=>{t.style.display="none";},20000);
      if("Notification" in window && Notification.permission==="granted"){ try{ new Notification("⏰ طلبات متأخرة ("+fresh.length+")",{body:fresh.slice(0,3).map(l=>l.title+" — "+l.age_label).join("\\n")}); }catch(e){} }
    }
  }).catch(()=>{});
}
if (FC_LIVE) { fcPoll(); setInterval(fcPoll, 30000); setInterval(()=>{ const busy=[...document.querySelectorAll("form.nop input[type=number], form.nop input[type=text]")].some(i=>i.value!=="" && i.name!=="online_late" && i.name!=="hold_late"); if(!busy && document.activeElement===document.body) location.reload(); }, 300000); }
</script>');
