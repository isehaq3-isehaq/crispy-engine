<?php
/**
 * الملف: general_ledger.php
 * الوظيفة: 📒 حساب الأستاذ العام بالقيد المزدوج.
 *  - الأرصدة: ميزان مراجعة لكل الحسابات (أول المدة، مدين، دائن، الرصيد) مجمّعة حسب النوع، وصافي ربح الفترة.
 *    ملخص أو تفصيلي (دفتر اليومية بكل القيود)، والضغط على أي حساب يفتح كشف حسابه برصيد متحرك.
 *  - القيود اليدوية: تحويل بين حسابين (إيداع رأس مال، مسحوبات المالك، إيداع نقد الإدارة في البنك…) مع الإلغاء بسبب.
 *  - دليل الحسابات: حسابات النظام التلقائية + حسابات يضيفها المدير (رأس المال، قروض، أصول…) برصيد افتتاحي.
 * الأرقام تُبنى من مصادرها (المبيعات، المصروفات، المشتريات، البنوك، الإغلاق) عبر gl_lib.php، والطباعة A4 والتصدير Excel.
 */

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || ($role !== 'executive' && !cafe_page_allowed('general_ledger'))) { header('Location: login.php'); exit; }
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_layout.php';
require_once __DIR__ . '/gl_lib.php';
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');
try { gl_ensure($pdo); } catch (\Throwable $e) { error_log('gl ensure: ' . $e->getMessage()); }

$uid = (int)$_SESSION['user_id'];
$canPost = $role === 'executive' || cafe_action_allowed('gl_post');
$branches = [];
try { foreach ($pdo->query("SELECT id, branch_name FROM branches ORDER BY id") as $b) $branches[(int)$b['id']] = (string)$b['branch_name']; } catch (\Throwable $e) {}
if (!$branches) $branches = [1 => 'الفرع الرئيسي'];
[$A, $defBank] = gl_accounts($pdo, $branches);
gl_bank_for($A, $defBank, 0, $branches); // يضمن وجود حساب بنكي للقيود اليدوية

// ---------------- العمليات ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $act = (string)($_POST['act'] ?? '');
    $back = 'general_ledger.php?tab=' . (in_array($act, ['add_account', 'edit_account'], true) ? 'coa' : 'jv');
    try {
        if (!$canPost) throw new RuntimeException('ليست لديك صلاحية إضافة القيود والحسابات.');
        $money = fn($v) => round((float)str_replace(',', '', (string)$v), 3);
        $date = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) && strtotime((string)$v) ? (string)$v : date('Y-m-d');

        if ($act === 'add_entry') {
            $dr = (string)($_POST['dr'] ?? ''); $cr = (string)($_POST['cr'] ?? '');
            $amt = $money($_POST['amount'] ?? 0); $d = $date($_POST['entry_date'] ?? '');
            $note = mb_substr(trim(strip_tags((string)($_POST['note'] ?? ''))), 0, 255);
            if (empty($A[$dr]['manual']) || empty($A[$cr]['manual'])) throw new RuntimeException('اختر الحسابين من القائمة.');
            if ($dr === $cr) throw new RuntimeException('لا يصح القيد على نفس الحساب في الطرفين.');
            if ($amt <= 0) throw new RuntimeException('أدخل مبلغاً أكبر من صفر.');
            if ($d > date('Y-m-d')) throw new RuntimeException('لا يصح تسجيل قيد بتاريخ مستقبلي.');
            if ($note === '') throw new RuntimeException('اكتب بيان القيد (سببه).');
            $b = max($A[$dr]['branch'], $A[$cr]['branch']);
            $vn = gl_next_voucher($pdo);
            $pdo->prepare("INSERT INTO gl_entries (entry_date, branch_id, voucher_no, debit_acc, credit_acc, amount, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$d, $b, $vn, $dr, $cr, $amt, $note, $uid]);
            invl_flash('ok', "✅ تم تسجيل القيد $vn بمبلغ " . number_format($amt, 3) . '.');
        } elseif ($act === 'void_entry') {
            $id = (int)($_POST['id'] ?? 0); $reason = mb_substr(trim(strip_tags((string)($_POST['reason'] ?? ''))), 0, 255);
            if ($reason === '') throw new RuntimeException('اكتب سبب إلغاء القيد.');
            $st = $pdo->prepare("UPDATE gl_entries SET void_status = 'voided', void_reason = ?, void_by = ?, void_at = NOW() WHERE id = ? AND void_status IS NULL");
            $st->execute([$reason, $uid, $id]);
            if (!$st->rowCount()) throw new RuntimeException('القيد غير موجود أو ملغى مسبقاً.');
            invl_flash('ok', '↩️ تم إلغاء القيد، ويبقى ظاهراً في السجل كملغى.');
        } elseif ($act === 'add_account') {
            $name = mb_substr(trim(strip_tags((string)($_POST['name'] ?? ''))), 0, 150);
            $type = (string)($_POST['acc_type'] ?? '');
            $note = mb_substr(trim(strip_tags((string)($_POST['note'] ?? ''))), 0, 255);
            $open = $money($_POST['opening'] ?? 0); $od = $date($_POST['opening_date'] ?? '');
            if ($name === '' || !isset(GL_TYPES[$type])) throw new RuntimeException('اكتب اسم الحساب واختر نوعه.');
            $st = $pdo->prepare("SELECT COUNT(*) FROM gl_accounts WHERE name = ?"); $st->execute([$name]);
            if ((int)$st->fetchColumn()) throw new RuntimeException('يوجد حساب بنفس الاسم.');
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO gl_accounts (name, acc_type, note, created_by) VALUES (?, ?, ?, ?)")->execute([$name, $type, $note, $uid]);
            $key = 'acc:' . (int)$pdo->lastInsertId();
            if (abs($open) >= 0.0005) {
                $debitNature = GL_TYPES[$type][2] === 1;
                [$dr, $cr] = ($debitNature xor $open < 0) ? [$key, 'open'] : ['open', $key];
                $pdo->prepare("INSERT INTO gl_entries (entry_date, branch_id, voucher_no, debit_acc, credit_acc, amount, note, created_by) VALUES (?, 0, ?, ?, ?, ?, ?, ?)")
                    ->execute([$od, gl_next_voucher($pdo), $dr, $cr, abs($open), 'رصيد افتتاحي — ' . $name, $uid]);
            }
            $pdo->commit();
            invl_flash('ok', '✅ تمت إضافة الحساب «' . $name . '».');
        } elseif ($act === 'edit_account') {
            $id = (int)($_POST['id'] ?? 0);
            $name = mb_substr(trim(strip_tags((string)($_POST['name'] ?? ''))), 0, 150);
            $note = mb_substr(trim(strip_tags((string)($_POST['note'] ?? ''))), 0, 255);
            if ($name === '') throw new RuntimeException('اسم الحساب مطلوب.');
            $st = $pdo->prepare("SELECT COUNT(*) FROM gl_accounts WHERE name = ? AND id <> ?"); $st->execute([$name, $id]);
            if ((int)$st->fetchColumn()) throw new RuntimeException('يوجد حساب آخر بنفس الاسم.');
            $pdo->prepare("UPDATE gl_accounts SET name = ?, note = ?, is_active = ? WHERE id = ?")->execute([$name, $note, empty($_POST['inactive']) ? 1 : 0, $id]);
            invl_flash('ok', '✅ تم حفظ الحساب.');
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$e instanceof RuntimeException) error_log('gl action: ' . $e->getMessage());
        invl_flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'تعذر حفظ العملية.');
    }
    header('Location: ' . $back); exit;
}

// ---------------- المدخلات ----------------
$tab  = in_array($_GET['tab'] ?? '', ['bal', 'jv', 'coa'], true) ? $_GET['tab'] : 'bal';
$mode = ($_GET['mode'] ?? 'summary') === 'detail' ? 'detail' : 'summary';
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01');
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$bSel = (string)($_GET['b'] ?? 'all');
$bIds = isset($branches[(int)$bSel]) && $bSel !== 'all' ? [(int)$bSel] : null;   // null = كل الفروع والإدارة
$accSel = (string)($_GET['acc'] ?? '');
$brLabel = $bIds ? $branches[$bIds[0]] : 'كل الفروع والإدارة';
$bName = fn(int $b) => $b > 0 ? ($branches[$b] ?? 'فرع ' . $b) : 'الإدارة';

$J = gl_journal($pdo, $to, $A, $defBank, $branches);
$S = gl_balances($J, $A, $from, $bIds);
if ($accSel !== '' && !isset($A[$accSel])) $accSel = '';
$inPeriod = fn($e) => substr($e['d'], 0, 10) >= $from && ($bIds === null || in_array($e['b'], $bIds, true));
$qs = fn(array $o) => 'general_ledger.php?' . http_build_query(array_merge(['tab' => $tab, 'mode' => $mode, 'from' => $from, 'to' => $to, 'b' => $bIds ? $bIds[0] : 'all', 'acc' => $accSel], $o));
$accLink = fn(string $k) => ['t' => $A[$k]['name'], 'u' => $qs(['tab' => 'bal', 'acc' => $k])];

// ---------------- بناء الجداول ----------------
$tables = []; $tiles = []; $title = ''; $balanced = true;
$sumType = function (string $t) use ($S, $A) { $x = 0.0; foreach ($S as $k => $s) if ($A[$k]['type'] === $t) $x += $s['close']; return $x; };
$sumPeriod = function (string $t) use ($S, $A) { $x = 0.0; foreach ($S as $k => $s) if ($A[$k]['type'] === $t) $x += ($s['dr'] - $s['cr']) * GL_TYPES[$t][2]; return $x; };

if ($tab === 'bal' && $accSel !== '') {
    // كشف حساب برصيد متحرك
    $a = $A[$accSel]; $sg = GL_TYPES[$a['type']][2];
    $title = 'كشف حساب: ' . $a['name'];
    $run = $S[$accSel]['open'] ?? 0.0;
    $cols = ['d' => ['التاريخ', 'date'], 'ref' => ['السند', 'txt'], 'desc' => ['البيان', 'wrap'], 'other' => ['الحساب المقابل', 'acc'], 'dr' => ['مدين', 'money'], 'cr' => ['دائن', 'money'], 'bal' => ['الرصيد', 'smoney']];
    if ($bIds === null) $cols = ['b' => ['الفرع', 'txt']] + $cols;
    $rows = [['d' => '', 'ref' => '', 'desc' => 'رصيد أول المدة', 'other' => '', 'dr' => null, 'cr' => null, 'bal' => $run, 'b' => '']];
    $tdr = $tcr = 0.0;
    foreach ($J as $e) {
        if (!$inPeriod($e) || ($e['dr'] !== $accSel && $e['cr'] !== $accSel)) continue;
        $isDr = $e['dr'] === $accSel;
        $run += ($isDr ? 1 : -1) * $sg * $e['amt'];
        $isDr ? $tdr += $e['amt'] : $tcr += $e['amt'];
        $rows[] = ['d' => $e['d'], 'ref' => $e['ref'], 'desc' => $e['desc'], 'other' => $accLink($isDr ? $e['cr'] : $e['dr']), 'dr' => $isDr ? $e['amt'] : null, 'cr' => $isDr ? null : $e['amt'], 'bal' => $run, 'b' => $bName($e['b'])];
    }
    $tables[] = ['title' => $title, 'cols' => $cols, 'rows' => $rows, 'tot' => ['dr' => $tdr, 'cr' => $tcr, 'bal' => $run]];
    $tiles = [['رصيد أول المدة', $S[$accSel]['open'] ?? 0], ['مدين في الفترة', $tdr], ['دائن في الفترة', $tcr], ['الرصيد الآن', $run]];
} elseif ($tab === 'bal' && $mode === 'detail') {
    $title = 'دفتر اليومية (كل القيود)';
    $cols = ['d' => ['التاريخ', 'date'], 'ref' => ['السند', 'txt'], 'desc' => ['البيان', 'wrap'], 'dr' => ['الحساب المدين', 'acc'], 'cr' => ['الحساب الدائن', 'acc'], 'amt' => ['المبلغ', 'money']];
    if ($bIds === null) $cols = ['b' => ['الفرع', 'txt']] + $cols;
    $rows = []; $tot = 0.0; $n = 0;
    foreach ($J as $e) {
        if (!$inPeriod($e)) continue;
        $tot += $e['amt'];
        if (++$n > 3000) continue;
        $rows[] = ['d' => $e['d'], 'ref' => $e['ref'], 'desc' => $e['desc'], 'dr' => $accLink($e['dr']), 'cr' => $accLink($e['cr']), 'amt' => $e['amt'], 'b' => $bName($e['b'])];
    }
    $tables[] = ['title' => $title, 'cols' => $cols, 'rows' => $rows, 'tot' => ['amt' => $tot], 'note' => $n > 3000 ? 'عُرض أول 3000 قيد من ' . $n . '، والإجمالي يشمل الكل. ضيّق الفترة لعرض الباقي.' : ''];
} elseif ($tab === 'bal') {
    // ميزان المراجعة حسب النوع
    $title = 'ميزان المراجعة والأرصدة';
    $cols = ['acc' => ['الحساب', 'acc'], 'open' => ['أول المدة', 'smoney'], 'dr' => ['مدين', 'money'], 'cr' => ['دائن', 'money'], 'close' => ['الرصيد', 'smoney']];
    $TD = $TC = 0.0;
    foreach (GL_TYPES as $t => [$tl, $te, $sg]) {
        $rows = []; $tot = ['open' => 0.0, 'dr' => 0.0, 'cr' => 0.0, 'close' => 0.0];
        foreach ($A as $k => $a) {
            if ($a['type'] !== $t || !isset($S[$k])) continue;
            $s = $S[$k];
            if (abs($s['open']) < 0.0005 && abs($s['dr']) < 0.0005 && abs($s['cr']) < 0.0005) continue;
            $rows[] = ['acc' => $accLink($k), 'open' => $s['open'], 'dr' => $s['dr'], 'cr' => $s['cr'], 'close' => $s['close']];
            foreach ($tot as $c => $_) $tot[$c] += $s[$c];
        }
        $TD += $tot['dr']; $TC += $tot['cr'];
        if ($rows) $tables[] = ['title' => $te . ' ' . $tl, 'cols' => $cols, 'rows' => $rows, 'tot' => $tot];
    }
    $balanced = abs($TD - $TC) < 0.005;
    $profit = $sumPeriod('revenue') - $sumPeriod('expense');
    $cashT = 0.0; $bankT = 0.0;
    foreach ($S as $k => $s) { if (str_starts_with($k, 'cash:') || $k === 'hqcash') $cashT += $s['close']; if (str_starts_with($k, 'bank')) $bankT += $s['close']; }
    $tiles = [['النقد (خزائن الفروع والإدارة)', $cashT], ['البنوك', $bankT], ['مستحقات الموردين', $S['ap']['close'] ?? 0], ['صافي ربح الفترة', $profit]];
}

// ---------------- تصدير Excel ----------------
$cellText = function ($v, string $fmt) {
    if ($v === null || $v === '') return '';
    return match ($fmt) { 'money', 'smoney' => number_format((float)$v, 3, '.', ''), 'date' => date('d/m/Y', strtotime((string)$v)), 'acc' => is_array($v) ? $v['t'] : (string)$v, default => (string)$v };
};
if ($tab === 'bal' && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="general_ledger_' . $from . '_' . $to . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, [$title, $brLabel, 'من ' . $from . ' إلى ' . $to]);
    foreach ($tables as $T) {
        fputcsv($o, []); fputcsv($o, [$T['title']]);
        fputcsv($o, array_map(fn($c) => $c[0], $T['cols']));
        foreach ($T['rows'] as $r) fputcsv($o, array_map(fn($k, $c) => $cellText($r[$k] ?? null, $c[1]), array_keys($T['cols']), $T['cols']));
        if (!empty($T['tot'])) { $f = true; fputcsv($o, array_map(function ($k, $c) use ($T, &$f, $cellText) { $x = $f ? 'الإجمالي' : (isset($T['tot'][$k]) ? $cellText($T['tot'][$k], $c[1]) : ''); $f = false; return $x; }, array_keys($T['cols']), $T['cols'])); }
    }
    exit;
}

// ---------------- العرض ----------------
$css = <<<CSS
.rtabs { display:flex; gap:8px; overflow-x:auto; scrollbar-width:none; margin:0 -14px 12px; padding:2px 14px 6px; }
.rtabs::-webkit-scrollbar { display:none; }
.rtab { flex:0 0 auto; padding:10px 14px; border-radius:14px; background:#fff; box-shadow:var(--shadow); font-size:13px; font-weight:700; color:var(--ink); text-decoration:none; white-space:nowrap; }
.rtab.on { background:var(--ink); color:#fff; }
.filters { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.filters .full { grid-column:1 / -1; }
@media (min-width:900px){ .filters { grid-template-columns:repeat(4, 1fr) auto; align-items:end; } .filters .full { grid-column:auto; } }
.seg { display:flex; background:#EBE5DB; border-radius:12px; padding:3px; }
.seg label { flex:1; text-align:center; padding:9px 6px; border-radius:10px; font-size:13px; font-weight:700; color:#5B606C; cursor:pointer; }
.seg input { display:none; }
.seg label:has(input:checked) { background:#fff; color:var(--red); box-shadow:0 1px 3px rgba(28,31,42,.12); }
.quick { display:flex; gap:6px; flex-wrap:wrap; margin-top:10px; }
.quick a { font-size:12px; font-weight:700; padding:6px 11px; border-radius:99px; background:var(--fill); color:var(--ink); text-decoration:none; }
.tiles { display:grid; grid-template-columns:repeat(2, 1fr); gap:10px; margin-bottom:14px; }
@media (min-width:900px){ .tiles { grid-template-columns:repeat(4, 1fr); } }
.tile { background:#fff; border-radius:16px; padding:13px 14px; box-shadow:var(--shadow); }
.tile small { display:block; font-size:11.5px; color:var(--muted); font-weight:700; }
.tile b { font-size:19px; font-weight:800; color:var(--ink); } .tile b.neg { color:#B42318; }
.rpt-tbl td, .rpt-tbl th { white-space:nowrap; }
.rpt-tbl td.wrap { white-space:normal; min-width:180px; }
.rpt-tbl td a { color:var(--ink); font-weight:700; text-decoration:none; border-bottom:1px dashed #C9C2B6; }
.rpt-tbl tfoot td { font-weight:800; border-top:2px solid var(--ink); background:var(--fill); }
.rpt-tbl td.neg { color:#B42318; font-weight:700; }
.okbar { display:flex; align-items:center; gap:8px; font-size:13px; font-weight:700; padding:10px 14px; border-radius:14px; margin-bottom:12px; }
.okbar.ok { background:#E7F5EE; color:#0B5E3D; } .okbar.bad { background:#FDECEC; color:#9B1C1C; }
.tpl { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:12px; }
.tpl button { border:0; font-size:12px; font-weight:700; padding:7px 12px; border-radius:99px; background:var(--fill); color:var(--ink); cursor:pointer; }
.jv-row { display:grid; grid-template-columns:1fr auto; gap:6px 10px; padding:12px 0; border-bottom:1px solid var(--border); font-size:13px; }
.jv-row:last-child { border-bottom:0; }
.jv-row .amt { font-weight:800; font-size:15px; }
.jv-row .ac { color:var(--muted); font-size:12px; }
.jv-row.void { opacity:.55; } .jv-row.void .amt { text-decoration:line-through; }
.coa-row { display:flex; align-items:center; gap:10px; padding:10px 0; border-bottom:1px solid var(--border); font-size:13.5px; }
.coa-row:last-child { border-bottom:0; } .coa-row .nm { flex:1; font-weight:700; } .coa-row .nm small { display:block; font-weight:500; color:var(--muted); }
.coa-row details { width:100%; }
.print-head { display:none; }
.acts { display:flex; gap:8px; flex-wrap:wrap; }
@media print {
  @page { size:A4; margin:12mm; }
  body, .dashboard-container { background:#fff !important; }
  .header-zone, .rtabs, .filters-card, .acts, .sys-sidebar, #ssNotifStack, #sysGlobalVideoLoaderZone, .no-print { display:none !important; }
  .dashboard-container { padding:0 !important; right:0 !important; width:100% !important; }
  .print-head { display:block; text-align:center; border-bottom:2px solid #C8202A; padding-bottom:8px; margin-bottom:12px; }
  .print-head h1 { font-size:18px; } .print-head p { font-size:12px; color:#333; }
  .card, .tile { box-shadow:none !important; border:1px solid #ddd; } .tile { break-inside:avoid; }
  .main-wrapper, .dashboard-container { box-shadow:none !important; }
  .tbl-wrap { overflow:visible !important; }
  .rpt-tbl { font-size:10.5px; } .rpt-tbl td, .rpt-tbl th { white-space:normal; padding:5px 6px; }
  .rpt-tbl td a { border:0; }
}
CSS;
$money = fn($v) => number_format((float)$v, 3);
invl_head('حساب الأستاذ العام', '📍 ' . invl_h($brLabel) . ($tab === 'bal' ? ' · من ' . date('d/m/Y', strtotime($from)) . ' إلى ' . date('d/m/Y', strtotime($to)) : ''), $css);
echo invl_flash_html();
?>
<?php if ($tab === 'bal'): ?>
<div class="print-head"><h1>📒 <?php echo invl_h($title); ?><?php echo $accSel === '' ? ' — ' . ($mode === 'detail' ? 'تفصيلي' : 'ملخص') : ''; ?></h1>
    <p>📍 <?php echo invl_h($brLabel); ?> · من <?php echo date('d/m/Y', strtotime($from)); ?> إلى <?php echo date('d/m/Y', strtotime($to)); ?> · طُبع <?php echo date('d/m/Y H:i'); ?></p></div>
<?php endif; ?>

<nav class="rtabs">
    <a class="rtab <?php echo $tab === 'bal' ? 'on' : ''; ?>" href="<?php echo invl_h($qs(['tab' => 'bal', 'acc' => ''])); ?>">⚖️ الأرصدة والكشوف</a>
    <a class="rtab <?php echo $tab === 'jv' ? 'on' : ''; ?>" href="<?php echo invl_h($qs(['tab' => 'jv', 'acc' => ''])); ?>">✍️ القيود اليدوية</a>
    <a class="rtab <?php echo $tab === 'coa' ? 'on' : ''; ?>" href="<?php echo invl_h($qs(['tab' => 'coa', 'acc' => ''])); ?>">📚 دليل الحسابات</a>
</nav>

<?php if ($tab === 'bal'): ?>
<form method="get" class="card filters-card">
    <input type="hidden" name="tab" value="bal">
    <div class="filters">
        <div class="fg"><label>من</label><input class="inp" type="date" name="from" value="<?php echo $from; ?>"></div>
        <div class="fg"><label>إلى</label><input class="inp" type="date" name="to" value="<?php echo $to; ?>"></div>
        <?php if (count($branches) > 1): ?>
        <div class="fg"><label>الفرع</label><select class="inp" name="b"><option value="all">كل الفروع والإدارة</option><?php foreach ($branches as $id => $n): ?><option value="<?php echo (int)$id; ?>" <?php echo $bIds && $bIds[0] === $id ? 'selected' : ''; ?>><?php echo invl_h($n); ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="fg"><label>الحساب</label><select class="inp" name="acc"><option value="">كل الحسابات</option>
            <?php foreach (GL_TYPES as $t => [$tl, $te]): ?><optgroup label="<?php echo invl_h($tl); ?>"><?php foreach ($A as $k => $a): if ($a['type'] !== $t) continue; ?><option value="<?php echo invl_h($k); ?>" <?php echo $k === $accSel ? 'selected' : ''; ?>><?php echo invl_h($a['name']); ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
        </select></div>
        <div class="fg full"><label>نوع التقرير</label><div class="seg"><label><input type="radio" name="mode" value="summary" <?php echo $mode === 'summary' ? 'checked' : ''; ?>>ملخص</label><label><input type="radio" name="mode" value="detail" <?php echo $mode === 'detail' ? 'checked' : ''; ?>>تفصيلي</label></div></div>
        <button class="btn btn-red full">عرض</button>
    </div>
    <?php $q = fn($f, $t) => invl_h($qs(['from' => $f, 'to' => $t])); ?>
    <div class="quick">
        <a href="<?php echo $q(date('Y-m-d'), date('Y-m-d')); ?>">اليوم</a>
        <a href="<?php echo $q(date('Y-m-d', strtotime('-6 days')), date('Y-m-d')); ?>">آخر 7 أيام</a>
        <a href="<?php echo $q(date('Y-m-01'), date('Y-m-d')); ?>">هذا الشهر</a>
        <a href="<?php echo $q(date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))); ?>">الشهر الماضي</a>
        <a href="<?php echo $q(date('Y-01-01'), date('Y-m-d')); ?>">هذه السنة</a>
    </div>
    <?php if ($accSel === ''): ?><p class="muted" style="margin-top:10px; font-size:12px;">💡 الملخص = ميزان المراجعة لكل الحسابات. التفصيلي = دفتر اليومية بكل القيود. اختر حساباً لعرض كشفه برصيد متحرك.</p><?php endif; ?>
</form>

<?php if ($tiles): ?><div class="tiles">
    <?php foreach ($tiles as [$l, $v]): ?><div class="tile"><small><?php echo invl_h($l); ?></small><b class="num <?php echo $v < -0.0005 ? 'neg' : ''; ?>"><?php echo $money($v); ?> <span class="omr"></span></b></div><?php endforeach; ?>
</div><?php endif; ?>

<?php if ($accSel === '' && $mode === 'summary'): ?>
<div class="okbar <?php echo $balanced ? 'ok' : 'bad'; ?>"><?php echo $balanced ? '✔ الميزان متوازن: مجموع المدين = مجموع الدائن' : '⚠️ الميزان غير متوازن — راجع القيود'; ?>
    <span class="acts" style="margin-inline-start:auto;"><button type="button" class="btn btn-light btn-sm" onclick="window.print()">🖨️ طباعة</button><a class="btn btn-light btn-sm" href="<?php echo invl_h($qs(['csv' => 1])); ?>">⬇️ Excel</a></span></div>
<?php endif; ?>

<?php if (!$tables): ?><div class="card"><div class="empty"><span class="e-ic">🗂️</span>لا توجد قيود في هذه الفترة.</div></div><?php endif; ?>
<?php foreach ($tables as $i => $T): ?>
<div class="card">
    <div class="card-title"><?php echo invl_h($T['title']); ?> <span class="muted"><?php echo count($T['rows']); ?> سطر</span>
        <?php if ($i === 0 && ($accSel !== '' || $mode === 'detail')): ?><span class="acts" style="margin-inline-start:auto;"><button type="button" class="btn btn-light btn-sm" onclick="window.print()">🖨️ طباعة</button><a class="btn btn-light btn-sm" href="<?php echo invl_h($qs(['csv' => 1])); ?>">⬇️ Excel</a></span><?php endif; ?></div>
    <?php if (!empty($T['note'])): ?><p class="muted" style="margin-bottom:10px;">💡 <?php echo invl_h($T['note']); ?></p><?php endif; ?>
    <?php if (!$T['rows']): ?><div class="empty"><span class="e-ic">🗂️</span>لا توجد قيود.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl rpt-tbl">
        <thead><tr><?php foreach ($T['cols'] as [$l, $f]): ?><th><?php echo invl_h($l); ?><?php echo in_array($f, ['money', 'smoney'], true) ? ' <span class="omr"></span>' : ''; ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($T['rows'] as $r): ?><tr>
            <?php foreach ($T['cols'] as $k => [$l, $f]): $v = $r[$k] ?? null; ?>
            <td class="<?php echo $f === 'wrap' ? 'wrap' : ''; ?><?php echo in_array($f, ['money', 'smoney', 'date'], true) ? ' num' : ''; ?><?php echo $f === 'smoney' && (float)$v < -0.0005 ? ' neg' : ''; ?>"><?php
                if ($f === 'acc' && is_array($v)) echo '<a href="' . invl_h($v['u']) . '">' . invl_h($v['t']) . '</a>';
                else echo invl_h($cellText($v, $f));
            ?></td>
            <?php endforeach; ?></tr><?php endforeach; ?></tbody>
        <?php if (!empty($T['tot'])): ?><tfoot><tr><?php $first = true; foreach ($T['cols'] as $k => [$l, $f]): ?><td class="num <?php echo $f === 'smoney' && (float)($T['tot'][$k] ?? 0) < -0.0005 ? 'neg' : ''; ?>"><?php echo $first ? 'الإجمالي' : (isset($T['tot'][$k]) ? $money($T['tot'][$k]) : ''); $first = false; ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
    </table></div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php elseif ($tab === 'jv'):
    $manual = array_filter($A, fn($a) => $a['manual'] && $a['active']);
    $opts = function (string $name) use ($manual) {
        $h = '<select class="inp" name="' . $name . '" id="' . $name . '" required><option value="">— اختر الحساب —</option>';
        foreach (GL_TYPES as $t => [$tl]) {
            $g = ''; foreach ($manual as $k => $a) if ($a['type'] === $t) $g .= '<option value="' . invl_h($k) . '">' . invl_h($a['name']) . '</option>';
            if ($g !== '') $h .= '<optgroup label="' . invl_h($tl) . '">' . $g . '</optgroup>';
        }
        return $h . '</select>';
    };
    $find = function (string $n) use ($A) { foreach ($A as $k => $a) if (!$a['sys'] && $a['name'] === $n && $a['active']) return $k; return ''; };
    $bankK = ''; foreach ($manual as $k => $a) if (str_starts_with($k, 'bank')) { $bankK = $k; break; }
    $tpls = [
        ['💰 إيداع رأس مال في البنك', $bankK, $find('رأس المال'), 'إيداع رأس مال'],
        ['🏦 إيداع نقد الإدارة في البنك', $bankK, 'hqcash', 'إيداع النقد المستلم من الفروع في البنك'],
        ['👤 مسحوبات المالك من خزينة الإدارة', $find('مسحوبات المالك'), 'hqcash', 'مسحوبات المالك'],
        ['👤 مسحوبات المالك من البنك', $find('مسحوبات المالك'), $bankK, 'مسحوبات المالك'],
    ];
    $recent = [];
    try { $recent = $pdo->query("SELECT e.*, u.username, vu.username vname FROM gl_entries e LEFT JOIN users u ON u.id = e.created_by LEFT JOIN users vu ON vu.id = e.void_by ORDER BY e.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC); } catch (\Throwable $e) {}
?>
<?php if ($canPost): ?>
<div class="card">
    <div class="card-title">✍️ قيد جديد</div>
    <p class="muted" style="margin-bottom:10px; font-size:12.5px;">المبلغ يدخل <b>إلى</b> حساب (مدين) ويخرج <b>من</b> حساب آخر (دائن). مثال: إيداع رأس مال ← من «رأس المال» إلى «البنك».</p>
    <div class="tpl"><?php foreach ($tpls as [$l, $dr, $cr, $nt]): if ($dr === '' || $cr === '') continue; ?><button type="button" data-dr="<?php echo invl_h($dr); ?>" data-cr="<?php echo invl_h($cr); ?>" data-note="<?php echo invl_h($nt); ?>"><?php echo invl_h($l); ?></button><?php endforeach; ?></div>
    <form method="post" class="fgrid" onsubmit="return confirm('تسجيل القيد؟');">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h(invl_csrf()); ?>"><input type="hidden" name="act" value="add_entry">
        <div class="fg"><label>من حساب (يخرج منه المبلغ)</label><?php echo $opts('cr'); ?></div>
        <div class="fg"><label>إلى حساب (يدخل إليه المبلغ)</label><?php echo $opts('dr'); ?></div>
        <div class="fg"><label>المبلغ <span class="omr"></span></label><input class="inp num" type="number" name="amount" step="0.001" min="0.001" inputmode="decimal" required placeholder="0.000"></div>
        <div class="fg"><label>التاريخ</label><input class="inp" type="date" name="entry_date" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required></div>
        <div class="fg" style="grid-column:1/-1;"><label>البيان (سبب القيد)</label><input class="inp" name="note" id="jvNote" maxlength="255" required placeholder="مثال: إيداع رأس مال من الشريك أحمد / رقم الإيصال"></div>
        <button class="btn btn-green" style="grid-column:1/-1;">💾 تسجيل القيد</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-title">🗂️ سجل القيود اليدوية <span class="muted">آخر 100</span></div>
    <?php if (!$recent): ?><div class="empty"><span class="e-ic">✍️</span>لا توجد قيود يدوية بعد.</div><?php endif; ?>
    <?php foreach ($recent as $e): $v = $e['void_status'] === 'voided'; ?>
    <div class="jv-row <?php echo $v ? 'void' : ''; ?>">
        <div><b><?php echo invl_h($e['note']); ?></b>
            <div class="ac">⬅️ من: <?php echo invl_h($A[$e['credit_acc']]['name'] ?? $e['credit_acc']); ?></div>
            <div class="ac">➡️ إلى: <?php echo invl_h($A[$e['debit_acc']]['name'] ?? $e['debit_acc']); ?></div>
            <div class="ac"><?php echo invl_h($e['voucher_no']); ?> · <?php echo date('d/m/Y', strtotime($e['entry_date'])); ?> · <?php echo invl_h($e['username'] ?? ''); ?>
                <?php if ($v): ?> · <span style="color:#B42318;">ملغى: <?php echo invl_h($e['void_reason']); ?> (<?php echo invl_h($e['vname'] ?? ''); ?>)</span><?php endif; ?></div>
        </div>
        <div style="text-align:left;"><div class="amt num"><?php echo $money($e['amount']); ?> <span class="omr"></span></div>
            <?php if (!$v && $canPost): ?><form method="post" onsubmit="var r=prompt('سبب إلغاء القيد:'); if(!r) return false; this.reason.value=r; return true;">
                <input type="hidden" name="csrf_token" value="<?php echo invl_h(invl_csrf()); ?>"><input type="hidden" name="act" value="void_entry"><input type="hidden" name="id" value="<?php echo (int)$e['id']; ?>"><input type="hidden" name="reason">
                <button class="btn btn-light btn-sm" style="margin-top:6px;">↩️ إلغاء</button></form><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php else: /* دليل الحسابات */ ?>
<?php if ($canPost): ?>
<div class="card">
    <div class="card-title">➕ إضافة حساب</div>
    <form method="post" class="fgrid">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h(invl_csrf()); ?>"><input type="hidden" name="act" value="add_account">
        <div class="fg"><label>اسم الحساب</label><input class="inp" name="name" maxlength="150" required placeholder="مثال: قرض بنك مسقط، أثاث ومعدات، رأس مال الشريك"></div>
        <div class="fg"><label>النوع</label><select class="inp" name="acc_type" required>
            <option value="equity">👑 حقوق ملكية (رأس مال، مسحوبات، أرباح محتجزة)</option>
            <option value="liability">📄 التزام (قرض، دائنون، رواتب مستحقة)</option>
            <option value="asset">🏦 أصل (معدات، أثاث، سلفة، بنك آخر، تأمين مسترد)</option>
            <option value="revenue">💵 إيراد (إيجار مستلم، إيرادات أخرى)</option>
            <option value="expense">🧾 مصروف (رسوم بنكية، تسويق، استهلاك)</option>
        </select></div>
        <div class="fg"><label>الرصيد الافتتاحي (اختياري) <span class="omr"></span></label><input class="inp num" type="number" name="opening" step="0.001" inputmode="decimal" placeholder="0.000"></div>
        <div class="fg"><label>تاريخ الرصيد الافتتاحي</label><input class="inp" type="date" name="opening_date" value="<?php echo date('Y-m-d'); ?>"></div>
        <div class="fg" style="grid-column:1/-1;"><label>ملاحظة</label><input class="inp" name="note" maxlength="255"></div>
        <button class="btn btn-green" style="grid-column:1/-1;">➕ إضافة الحساب</button>
    </form>
    <p class="muted" style="margin-top:8px; font-size:12px;">💡 الرصيد الافتتاحي يُسجَّل كقيد مقابل «الأرصدة الافتتاحية». لنقل مال حقيقي (مثل إيداع رأس المال في البنك) استخدم «القيود اليدوية».</p>
</div>
<?php endif; ?>

<?php foreach (GL_TYPES as $t => [$tl, $te]): $list = array_filter($A, fn($a) => $a['type'] === $t); if (!$list) continue; ?>
<div class="card">
    <div class="card-title"><?php echo $te . ' ' . invl_h($tl); ?> <span class="muted"><?php echo count($list); ?></span></div>
    <?php foreach ($list as $k => $a): $bal = $S[$k]['close'] ?? 0; ?>
    <div class="coa-row" style="flex-wrap:wrap;">
        <span class="nm"><a href="<?php echo invl_h($qs(['tab' => 'bal', 'acc' => $k])); ?>" style="color:inherit; text-decoration:none;"><?php echo invl_h($a['name']); ?></a>
            <small><?php echo $a['sys'] ? '🔒 حساب نظام — يتحدث تلقائياً' : '✏️ حساب مضاف' . (!empty($a['note']) ? ' · ' . invl_h($a['note']) : ''); ?><?php echo !$a['active'] ? ' · ⏸️ موقوف' : ''; ?></small></span>
        <b class="num <?php echo $bal < -0.0005 ? 'neg' : ''; ?>" style="<?php echo $bal < -0.0005 ? 'color:#B42318' : ''; ?>"><?php echo $money($bal); ?> <span class="omr"></span></b>
        <?php if (!$a['sys'] && $canPost): ?>
        <details><summary class="muted" style="cursor:pointer; font-size:12px;">✏️ تعديل</summary>
            <form method="post" class="fgrid" style="margin-top:8px;">
                <input type="hidden" name="csrf_token" value="<?php echo invl_h(invl_csrf()); ?>"><input type="hidden" name="act" value="edit_account"><input type="hidden" name="id" value="<?php echo (int)$a['id']; ?>">
                <div class="fg"><label>الاسم</label><input class="inp" name="name" value="<?php echo invl_h($a['name']); ?>" maxlength="150" required></div>
                <div class="fg"><label>ملاحظة</label><input class="inp" name="note" value="<?php echo invl_h($a['note'] ?? ''); ?>" maxlength="255"></div>
                <label style="font-size:13px; font-weight:700;"><input type="checkbox" name="inactive" value="1" <?php echo !$a['active'] ? 'checked' : ''; ?>> إيقاف الحساب (لا يظهر في القيود الجديدة)</label>
                <button class="btn btn-light btn-sm">💾 حفظ</button>
            </form></details>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
<?php endforeach; ?>
<p class="muted" style="font-size:12px; padding:0 4px 20px;">الرصيد المعروض حتى <?php echo date('d/m/Y', strtotime($to)); ?> — <?php echo invl_h($brLabel); ?>.</p>
<?php endif; ?>
<?php invl_foot("document.querySelectorAll('.tpl button').forEach(function(b){ b.addEventListener('click', function(){ document.getElementById('dr').value=b.dataset.dr; document.getElementById('cr').value=b.dataset.cr; var n=document.getElementById('jvNote'); if(!n.value) n.value=b.dataset.note; }); });"); ?>
