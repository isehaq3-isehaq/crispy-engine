<?php
/**
 * الملف: inventory_reports.php
 * الوظيفة: 📊 تقارير المخزون — حركة الأصناف، تكلفة المبيعات، الهالك وفروقات الجرد، الإنتاج، المشتريات حسب الصنف، وقيمة المخزون الآن.
 * كل تقرير بفترة (من / إلى) له خيار ملخص أو تفصيلي، ويُطبع على A4 ويُصدَّر Excel (CSV).
 * الفرع المختار فقط، والمدير التنفيذي يختار «كل الفروع» فيظهر عمود الفرع.
 */

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || (!in_array($role, ['executive', 'branch_manager'], true) && !cafe_page_allowed('inventory_reports'))) { header('Location: login.php'); exit; }
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_production_lib.php';
require_once __DIR__ . '/inv_layout.php';
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');
try { invm_ensure($pdo); invp_ensure($pdo); } catch (\Throwable $e) { error_log('inv reports ensure: ' . $e->getMessage()); }

$isExec    = $role === 'executive';
$canSecret = in_array($role, ['executive', 'branch_manager'], true) || cafe_action_allowed('secret_blends');
[$myBranch, $branches] = invl_branch($pdo);
$stores = inv_store_types();

// ---------------- المدخلات ----------------
$reports = [
    'movements' => ['🔁', 'حركة الأصناف'],
    'cogs'      => ['🧾', 'تكلفة المبيعات'],
    'waste'     => ['🗑️', 'الهالك وفروقات الجرد'],
    'production'=> ['🍳', 'الإنتاج'],
    'purchases' => ['🛒', 'المشتريات حسب الصنف'],
    'value'     => ['💰', 'قيمة المخزون الآن'],
];
$r = (string)($_GET['r'] ?? 'movements');
if (!isset($reports[$r])) $r = 'movements';
$mode = ($_GET['mode'] ?? 'summary') === 'detail' ? 'detail' : 'summary';
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01');
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
if ($from > $to) [$from, $to] = [$to, $from];
$store = isset($stores[$_GET['store'] ?? '']) ? (string)$_GET['store'] : '';
$allBr = $isExec && ($_GET['b'] ?? '') === 'all';
$bIds  = $allBr ? array_keys($branches) : [$myBranch];
if ($isExec && !$allBr && isset($_GET['b']) && isset($branches[intval($_GET['b'])])) { $myBranch = intval($_GET['b']); $bIds = [$myBranch]; }
$bIn   = implode(',', array_map('intval', $bIds));
$period = $r !== 'value';
$dFrom = $from . ' 00:00:00'; $dTo = $to . ' 23:59:59';

$typeAr = ['purchase' => 'شراء', 'production' => 'إنتاج', 'sale' => 'بيع', 'sale_return' => 'مرتجع بيع', 'consumption' => 'استهلاك', 'waste' => 'هالك',
    'count_adjust' => 'تسوية جرد', 'manual_edit' => 'تعديل يدوي', 'transfer' => 'تحويل'];
$reasonAr = ['expired' => 'انتهاء صلاحية', 'sale' => 'بيع', 'production' => 'إنتاج', 'production_void' => 'إلغاء تحضير'];

// اسم الصنف الموحّد لحركة المخزون
$J = "FROM inventory_movements mv LEFT JOIN inventory i ON i.id = mv.item_id LEFT JOIN inv_items m ON m.id = i.master_id";
$NAME = "COALESCE(m.name_ar, mv.item_name)";
$KEY  = "COALESCE(CAST(i.master_id AS CHAR), CONCAT('n:', mv.item_name))";
$W    = "mv.branch_id IN ($bIn) AND mv.created_at BETWEEN ? AND ?";
$WP   = [$dFrom, $dTo];
$storeCond = '';
if ($store !== '') {
    $storeCond = " AND (CASE WHEN mv.movement_type = 'transfer' THEN ((mv.qty < 0 AND mv.from_store = ?) OR (mv.qty > 0 AND mv.to_store = ?)) ELSE (mv.from_store = ? OR mv.to_store = ?) END)";
    array_push($WP, $store, $store, $store, $store);
}
$BRSEL = $allBr ? 'mv.branch_id br,' : '';
$BRGRP = $allBr ? ', mv.branch_id' : '';

function rq(PDO $pdo, string $sql, array $p): array { $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }

// R: cols [key => [label, fmt]], rows, tot, tiles, bars
$R = ['cols' => [], 'rows' => [], 'tot' => [], 'tiles' => [], 'bars' => [], 'note' => ''];
$brCol = $allBr ? ['br' => ['الفرع', 'br']] : [];

switch ($r) {
case 'movements':
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $BRSEL $KEY k, $NAME name, COALESCE(m.base_unit, mv.unit) unit,
            SUM(CASE WHEN mv.movement_type = 'purchase' THEN mv.qty ELSE 0 END) pu,
            SUM(CASE WHEN mv.movement_type = 'production' AND mv.qty > 0 THEN mv.qty ELSE 0 END) pin,
            SUM(CASE WHEN mv.movement_type IN ('sale', 'sale_return') THEN -mv.qty ELSE 0 END) sold,
            SUM(CASE WHEN mv.movement_type = 'consumption' OR (mv.movement_type = 'production' AND mv.qty < 0) THEN -mv.qty ELSE 0 END) used,
            SUM(CASE WHEN mv.movement_type = 'waste' THEN -mv.qty ELSE 0 END) waste,
            SUM(CASE WHEN mv.movement_type IN ('count_adjust', 'manual_edit') THEN mv.qty ELSE 0 END) adj,
            SUM(CASE WHEN mv.movement_type = 'transfer' THEN mv.qty ELSE 0 END) tr,
            SUM(mv.qty) net, COUNT(*) n
            $J WHERE $W $storeCond GROUP BY k, unit $BRGRP ORDER BY name", $WP);
        $R['cols'] = $brCol + ['name' => ['الصنف', 'txt'], 'unit' => ['الوحدة', 'txt'], 'pu' => ['شراء', 'qty'], 'pin' => ['إنتاج +', 'qty'], 'sold' => ['بيع', 'qty'],
            'used' => ['استهلاك / مكونات', 'qty'], 'waste' => ['هالك', 'qty'], 'adj' => ['تسوية', 'sqty']] + ($store !== '' ? ['tr' => ['تحويل', 'sqty']] : []) + ['net' => ['الصافي', 'sqty']];
        $R['rows'] = $rows;
        $R['tiles'] = [['أصناف تحركت', count(array_unique(array_column($rows, 'k'))), 'int'], ['عدد الحركات', array_sum(array_column($rows, 'n')), 'int']];
        $R['note'] = $store === '' ? 'التحويل بين مخازن الفرع لا يظهر في الملخص العام لأنه لا يغيّر رصيد الفرع. اختر مخزناً لرؤيته.' : '';
    } else {
        $rows = rq($pdo, "SELECT $BRSEL mv.created_at, mv.voucher_no, mv.movement_type, mv.reason, $NAME name, mv.unit, mv.from_store, mv.to_store, mv.qty, mv.total_cost, mv.note,
            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username, '') who
            $J LEFT JOIN users u ON u.id = mv.created_by WHERE $W $storeCond ORDER BY mv.created_at, mv.id LIMIT 3000", $WP);
        foreach ($rows as &$x) {
            $x['type'] = ($typeAr[$x['movement_type']] ?? $x['movement_type']) . ($x['reason'] && isset($reasonAr[$x['reason']]) && $reasonAr[$x['reason']] !== ($typeAr[$x['movement_type']] ?? '') ? ' (' . $reasonAr[$x['reason']] . ')' : '');
            $x['place'] = trim(($x['from_store'] ? ($stores[$x['from_store']]['short'] ?? $x['from_store']) : '') . ($x['from_store'] && $x['to_store'] ? ' ← ' : '') . ($x['to_store'] ? ($stores[$x['to_store']]['short'] ?? $x['to_store']) : ''));
            $x['qtyu'] = ['q' => (float)$x['qty'], 'u' => $x['unit']];
        }
        unset($x);
        $R['cols'] = $brCol + ['created_at' => ['التاريخ', 'date'], 'voucher_no' => ['السند', 'txt'], 'type' => ['النوع', 'txt'], 'name' => ['الصنف', 'txt'], 'place' => ['المخزن', 'txt'],
            'qtyu' => ['الكمية', 'qtyu'], 'total_cost' => ['التكلفة', 'money'], 'who' => ['بواسطة', 'txt'], 'note' => ['ملاحظة', 'txt']];
        $R['rows'] = $rows;
        $R['tiles'] = [['عدد الحركات', count($rows), 'int']];
        if (count($rows) >= 3000) $R['note'] = 'عُرضت أول 3000 حركة فقط، ضيّق الفترة.';
    }
    break;

case 'cogs':
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $BRSEL $KEY k, $NAME name, COALESCE(m.base_unit, mv.unit) unit, SUM(-mv.qty) q,
            SUM(CASE WHEN mv.movement_type = 'sale' THEN mv.total_cost ELSE -mv.total_cost END) cost
            $J WHERE $W $storeCond AND mv.movement_type IN ('sale', 'sale_return') GROUP BY k, unit $BRGRP ORDER BY cost DESC", $WP);
        $tot = array_sum(array_column($rows, 'cost'));
        foreach ($rows as &$x) $x['pct'] = $tot > 0 ? $x['cost'] / $tot * 100 : 0;
        unset($x);
        $R['cols'] = $brCol + ['name' => ['الصنف', 'txt'], 'q' => ['الكمية المصروفة', 'qty'], 'unit' => ['الوحدة', 'txt'], 'cost' => ['التكلفة', 'money'], 'pct' => ['النسبة', 'pct']];
        $R['rows'] = $rows; $R['tot'] = ['cost' => $tot, 'pct' => $tot > 0 ? 100 : 0];
        $R['tiles'] = [['تكلفة المبيعات', $tot, 'money'], ['أصناف مصروفة', count($rows), 'int']];
        foreach (array_slice($rows, 0, 8) as $x) $R['bars'][] = [$x['name'], (float)$x['cost']];
    } else {
        $rows = rq($pdo, "SELECT $BRSEL DATE(mv.created_at) d, $NAME name, COALESCE(m.base_unit, mv.unit) unit, SUM(-mv.qty) q,
            SUM(CASE WHEN mv.movement_type = 'sale' THEN mv.total_cost ELSE -mv.total_cost END) cost
            $J WHERE $W $storeCond AND mv.movement_type IN ('sale', 'sale_return') GROUP BY d, $KEY, unit $BRGRP ORDER BY d, cost DESC", $WP);
        $R['cols'] = $brCol + ['d' => ['اليوم', 'day'], 'name' => ['الصنف', 'txt'], 'q' => ['الكمية', 'qty'], 'unit' => ['الوحدة', 'txt'], 'cost' => ['التكلفة', 'money']];
        $R['rows'] = $rows; $R['tot'] = ['cost' => array_sum(array_column($rows, 'cost'))];
        $R['tiles'] = [['تكلفة المبيعات', $R['tot']['cost'], 'money'], ['أيام', count(array_unique(array_column($rows, 'd'))), 'int']];
    }
    break;

case 'waste':
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $BRSEL $KEY k, $NAME name, COALESCE(m.base_unit, mv.unit) unit,
            SUM(CASE WHEN mv.movement_type = 'waste' THEN -mv.qty ELSE 0 END) wq, SUM(CASE WHEN mv.movement_type = 'waste' THEN mv.total_cost ELSE 0 END) wc,
            SUM(CASE WHEN mv.movement_type IN ('count_adjust', 'manual_edit') AND mv.qty < 0 THEN -mv.qty ELSE 0 END) sq, SUM(CASE WHEN mv.movement_type IN ('count_adjust', 'manual_edit') AND mv.qty < 0 THEN mv.total_cost ELSE 0 END) sc,
            SUM(CASE WHEN mv.movement_type IN ('count_adjust', 'manual_edit') AND mv.qty > 0 THEN mv.qty ELSE 0 END) xq, SUM(CASE WHEN mv.movement_type IN ('count_adjust', 'manual_edit') AND mv.qty > 0 THEN mv.total_cost ELSE 0 END) xc
            $J WHERE $W $storeCond AND mv.movement_type IN ('waste', 'count_adjust', 'manual_edit') GROUP BY k, unit $BRGRP", $WP);
        foreach ($rows as &$x) $x['loss'] = (float)$x['wc'] + (float)$x['sc'] - (float)$x['xc'];
        unset($x);
        usort($rows, fn($a, $b) => $b['loss'] <=> $a['loss']);
        $R['cols'] = $brCol + ['name' => ['الصنف', 'txt'], 'unit' => ['الوحدة', 'txt'], 'wq' => ['هالك', 'qty'], 'wc' => ['قيمة الهالك', 'money'],
            'sq' => ['عجز جرد', 'qty'], 'sc' => ['قيمة العجز', 'money'], 'xq' => ['زيادة جرد', 'qty'], 'xc' => ['قيمة الزيادة', 'money'], 'loss' => ['صافي الخسارة', 'smoney']];
        $R['rows'] = $rows;
        foreach (['wc', 'sc', 'xc', 'loss'] as $c) $R['tot'][$c] = array_sum(array_column($rows, $c));
        $R['tiles'] = [['قيمة الهالك', $R['tot']['wc'], 'money'], ['عجز الجرد', $R['tot']['sc'], 'money'], ['زيادة الجرد', $R['tot']['xc'], 'money'], ['صافي الخسارة', $R['tot']['loss'], 'money']];
        foreach (array_slice(array_filter($rows, fn($x) => $x['loss'] > 0), 0, 8) as $x) $R['bars'][] = [$x['name'], (float)$x['loss']];
    } else {
        $rows = rq($pdo, "SELECT $BRSEL mv.created_at, mv.voucher_no, mv.movement_type, mv.reason, $NAME name, mv.unit, mv.from_store, mv.to_store, mv.qty, mv.total_cost, mv.note,
            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username, '') who
            $J LEFT JOIN users u ON u.id = mv.created_by WHERE $W $storeCond AND mv.movement_type IN ('waste', 'count_adjust', 'manual_edit') ORDER BY mv.created_at, mv.id LIMIT 3000", $WP);
        foreach ($rows as &$x) {
            $x['type'] = $x['movement_type'] === 'waste' ? 'هالك' . (($x['reason'] ?? '') === 'expired' ? ' (صلاحية)' : '') : ((float)$x['qty'] < 0 ? 'عجز جرد' : 'زيادة جرد');
            $x['place'] = $stores[$x['from_store'] ?: $x['to_store']]['short'] ?? '';
            $x['qtyu'] = ['q' => (float)$x['qty'], 'u' => $x['unit']];
            $x['val'] = (float)$x['qty'] < 0 ? -(float)$x['total_cost'] : (float)$x['total_cost'];
        }
        unset($x);
        $R['cols'] = $brCol + ['created_at' => ['التاريخ', 'date'], 'voucher_no' => ['السند', 'txt'], 'type' => ['النوع', 'txt'], 'name' => ['الصنف', 'txt'], 'place' => ['المخزن', 'txt'],
            'qtyu' => ['الكمية', 'qtyu'], 'val' => ['القيمة', 'smoney'], 'who' => ['بواسطة', 'txt'], 'note' => ['السبب / ملاحظة', 'txt']];
        $R['rows'] = $rows; $R['tot'] = ['val' => array_sum(array_column($rows, 'val'))];
        $R['tiles'] = [['عدد الحركات', count($rows), 'int'], ['صافي القيمة', $R['tot']['val'], 'money']];
    }
    break;

case 'production':
    $pW = "p.branch_id IN ($bIn) AND p.created_at BETWEEN ? AND ?" . ($canSecret ? '' : " AND p.kind <> 'blend'");
    try { invp_void_ensure($pdo); $pW .= " AND p.void_status = ''"; } catch (\Throwable $e) {} // التحضير المُلغى لا يُحسب
    $pBr = $allBr ? 'p.branch_id br,' : '';
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $pBr COALESCE(f.name, m.name_ar) name, p.kind, p.unit, COUNT(*) n, SUM(p.output_qty) q, SUM(p.total_cost) cost
            FROM inv_productions p LEFT JOIN inv_formulas f ON f.id = p.formula_id LEFT JOIN inv_items m ON m.id = p.output_item_id
            WHERE $pW GROUP BY p.formula_id, p.output_item_id, p.unit" . ($allBr ? ', p.branch_id' : '') . " ORDER BY cost DESC", [$dFrom, $dTo]);
        foreach ($rows as &$x) { $x['avg'] = (float)$x['q'] > 0 ? (float)$x['cost'] / (float)$x['q'] : 0; $x['qd'] = ['q' => (float)$x['q'], 'u' => $x['unit']]; $x['kindt'] = invp_kinds()[$x['kind']]['short'] ?? $x['kind']; }
        unset($x);
        $R['cols'] = $brCol + ['name' => ['التركيبة', 'txt'], 'kindt' => ['النوع', 'txt'], 'n' => ['مرات', 'int'], 'qd' => ['الكمية المنتجة', 'qtyu'], 'cost' => ['التكلفة', 'money'], 'avg' => ['تكلفة الوحدة', 'money5']];
        $R['rows'] = $rows; $R['tot'] = ['n' => array_sum(array_column($rows, 'n')), 'cost' => array_sum(array_column($rows, 'cost'))];
        $R['tiles'] = [['مرات الإنتاج', $R['tot']['n'], 'int'], ['تكلفة الإنتاج', $R['tot']['cost'], 'money']];
        foreach (array_slice($rows, 0, 8) as $x) $R['bars'][] = [$x['name'], (float)$x['cost']];
    } else {
        $rows = rq($pdo, "SELECT $pBr p.id, p.created_at, p.voucher_no, p.kind, COALESCE(f.name, m.name_ar) name, p.output_qty, p.unit, p.total_cost, p.note,
            COALESCE(NULLIF(TRIM(u.full_name), ''), u.username, '') who
            FROM inv_productions p LEFT JOIN inv_formulas f ON f.id = p.formula_id LEFT JOIN inv_items m ON m.id = p.output_item_id LEFT JOIN users u ON u.id = p.created_by
            WHERE $pW ORDER BY p.created_at, p.id LIMIT 1500", [$dFrom, $dTo]);
        $lines = [];
        if ($rows) {
            $ids = implode(',', array_map('intval', array_column($rows, 'id')));
            foreach ($pdo->query("SELECT l.production_id, m.name_ar, m.is_blend, l.qty, l.suggested_qty, l.unit FROM inv_production_lines l LEFT JOIN inv_items m ON m.id = l.item_id WHERE l.production_id IN ($ids) ORDER BY l.id") as $l) $lines[(int)$l['production_id']][] = $l;
        }
        foreach ($rows as &$x) {
            $x['qd'] = ['q' => (float)$x['output_qty'], 'u' => $x['unit']];
            if ($x['kind'] === 'blend' && !$canSecret) { $x['comp'] = '🔒 مكونات سرية'; continue; }
            $parts = [];
            foreach ($lines[(int)$x['id']] ?? [] as $l) {
                $ed = abs((float)$l['qty'] - (float)$l['suggested_qty']) > 0.0005;
                $parts[] = $l['name_ar'] . ' ' . invm_fmt((float)$l['qty']) . ' ' . $l['unit'] . ($ed ? ' (المقترح ' . invm_fmt((float)$l['suggested_qty']) . ')' : '');
            }
            $x['comp'] = implode('، ', $parts);
        }
        unset($x);
        $R['cols'] = $brCol + ['created_at' => ['التاريخ', 'date'], 'voucher_no' => ['السند', 'txt'], 'name' => ['التركيبة', 'txt'], 'qd' => ['الكمية', 'qtyu'], 'total_cost' => ['التكلفة', 'money'],
            'comp' => ['المكونات المستخدمة', 'txt'], 'who' => ['بواسطة', 'txt']];
        $R['rows'] = $rows; $R['tot'] = ['total_cost' => array_sum(array_column($rows, 'total_cost'))];
        $R['tiles'] = [['مرات الإنتاج', count($rows), 'int'], ['تكلفة الإنتاج', $R['tot']['total_cost'], 'money']];
        $R['note'] = 'الكمية المختلفة عن المقترح تظهر بجانبها «المقترح» لمتابعة التزام الموظفين بالتركيبة.';
    }
    break;

case 'purchases':
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $BRSEL $KEY k, $NAME name, COALESCE(m.base_unit, mv.unit) unit, SUM(mv.qty) q,
            SUM(CASE WHEN mv.qty > 0 THEN mv.total_cost ELSE -mv.total_cost END) cost,
            MIN(CASE WHEN mv.qty > 0 AND mv.unit_cost > 0 THEN mv.unit_cost END) mn, MAX(CASE WHEN mv.qty > 0 THEN mv.unit_cost END) mx, COUNT(DISTINCT mv.voucher_no) n
            $J WHERE $W $storeCond AND mv.movement_type = 'purchase' GROUP BY k, unit $BRGRP ORDER BY cost DESC", $WP);
        foreach ($rows as &$x) $x['avg'] = (float)$x['q'] > 0 ? (float)$x['cost'] / (float)$x['q'] : 0;
        unset($x);
        $R['cols'] = $brCol + ['name' => ['الصنف', 'txt'], 'q' => ['الكمية', 'qty'], 'unit' => ['الوحدة', 'txt'], 'cost' => ['الإجمالي', 'money'], 'avg' => ['متوسط السعر', 'money5'],
            'mn' => ['أقل سعر', 'money5'], 'mx' => ['أعلى سعر', 'money5'], 'n' => ['فواتير', 'int']];
        $R['rows'] = $rows; $R['tot'] = ['cost' => array_sum(array_column($rows, 'cost'))];
        $R['tiles'] = [['إجمالي المشتريات', $R['tot']['cost'], 'money'], ['أصناف', count($rows), 'int']];
        foreach (array_slice($rows, 0, 8) as $x) $R['bars'][] = [$x['name'], (float)$x['cost']];
        $R['note'] = 'قيم المشتريات بدون ضريبة، بتكلفة الوحدة كما دخلت المخزون. فرق كبير بين أقل وأعلى سعر يستحق المراجعة.';
    } else {
        $rows = rq($pdo, "SELECT $BRSEL mv.created_at, mv.voucher_no, $NAME name, mv.unit, mv.to_store, mv.from_store, mv.qty, mv.unit_cost, mv.total_cost, mv.note
            $J WHERE $W $storeCond AND mv.movement_type = 'purchase' ORDER BY mv.created_at, mv.id LIMIT 3000", $WP);
        foreach ($rows as &$x) { $x['qtyu'] = ['q' => (float)$x['qty'], 'u' => $x['unit']]; $x['place'] = $stores[$x['to_store'] ?: $x['from_store']]['short'] ?? ''; $x['val'] = (float)$x['qty'] < 0 ? -(float)$x['total_cost'] : (float)$x['total_cost']; }
        unset($x);
        $R['cols'] = $brCol + ['created_at' => ['التاريخ', 'date'], 'voucher_no' => ['السند', 'txt'], 'name' => ['الصنف', 'txt'], 'place' => ['المخزن', 'txt'], 'qtyu' => ['الكمية', 'qtyu'],
            'unit_cost' => ['سعر الوحدة', 'money5'], 'val' => ['الإجمالي', 'smoney'], 'note' => ['ملاحظة', 'txt']];
        $R['rows'] = $rows; $R['tot'] = ['val' => array_sum(array_column($rows, 'val'))];
        $R['tiles'] = [['إجمالي المشتريات', $R['tot']['val'], 'money'], ['سطور', count($rows), 'int']];
    }
    break;

case 'value':
    $vBr = $allBr ? 'i.branch_id br,' : '';
    $sc = $store !== '' ? ' AND i.inventory_type = ' . $pdo->quote($store) : '';
    if ($mode === 'summary') {
        $rows = rq($pdo, "SELECT $vBr i.inventory_type st, COUNT(*) n, SUM(i.quantity > 0) pos, SUM(i.quantity < 0) neg, SUM(i.quantity > 0 AND i.avg_unit_cost <= 0) nocost,
            SUM(CASE WHEN i.quantity > 0 THEN i.quantity * i.avg_unit_cost ELSE 0 END) val
            FROM inventory i WHERE i.branch_id IN ($bIn) $sc GROUP BY i.inventory_type" . ($allBr ? ', i.branch_id' : '') . " ORDER BY val DESC", []);
        foreach ($rows as &$x) $x['stn'] = ($stores[$x['st']]['emoji'] ?? '') . ' ' . ($stores[$x['st']]['label'] ?? $x['st']);
        unset($x);
        $R['cols'] = $brCol + ['stn' => ['المخزن', 'txt'], 'n' => ['أصناف', 'int'], 'pos' => ['برصيد', 'int'], 'neg' => ['سالب', 'int'], 'nocost' => ['بلا تكلفة', 'int'], 'val' => ['القيمة', 'money']];
        $R['rows'] = $rows; $R['tot'] = ['n' => array_sum(array_column($rows, 'n')), 'neg' => array_sum(array_column($rows, 'neg')), 'val' => array_sum(array_column($rows, 'val'))];
        $R['tiles'] = [['قيمة المخزون', $R['tot']['val'], 'money'], ['أرصدة سالبة', $R['tot']['neg'], 'int']];
        foreach ($rows as $x) $R['bars'][] = [$x['stn'], (float)$x['val']];
        $R['note'] = 'القيمة = الرصيد الموجب × متوسط التكلفة. الأرصدة السالبة لا تُحتسب وتُصحَّح بالجرد.';
    } else {
        $rows = rq($pdo, "SELECT $vBr COALESCE(m.name_ar, i.item_name) name, i.inventory_type st, i.quantity, i.unit, i.avg_unit_cost, CASE WHEN i.quantity > 0 THEN i.quantity * i.avg_unit_cost ELSE 0 END val, i.min_limit
            FROM inventory i LEFT JOIN inv_items m ON m.id = i.master_id WHERE i.branch_id IN ($bIn) $sc ORDER BY i.inventory_type, name", []);
        foreach ($rows as &$x) { $x['stn'] = $stores[$x['st']]['short'] ?? $x['st']; $x['qtyu'] = ['q' => (float)$x['quantity'], 'u' => $x['unit']];
            $x['state'] = (float)$x['quantity'] < -0.0005 ? 'سالب' : ((float)$x['min_limit'] > 0 && (float)$x['quantity'] < (float)$x['min_limit'] ? 'تحت الحد' : ((float)$x['quantity'] > 0 && (float)$x['avg_unit_cost'] <= 0 ? 'بلا تكلفة' : '')); }
        unset($x);
        $R['cols'] = $brCol + ['name' => ['الصنف', 'txt'], 'stn' => ['المخزن', 'txt'], 'qtyu' => ['الرصيد', 'qtyu'], 'avg_unit_cost' => ['متوسط التكلفة', 'money5'], 'val' => ['القيمة', 'money'], 'state' => ['الحالة', 'txt']];
        $R['rows'] = $rows; $R['tot'] = ['val' => array_sum(array_column($rows, 'val'))];
        $R['tiles'] = [['قيمة المخزون', $R['tot']['val'], 'money'], ['أصناف', count($rows), 'int']];
    }
    break;
}

// ---------------- التنسيق ----------------
function rp_cell($v, string $fmt, array $branches, bool $html = true): string {
    $omr = $html ? ' <span class="omr"></span>' : '';
    switch ($fmt) {
        case 'qty':   return $v === null ? '' : invm_fmt((float)$v);
        case 'sqty':  return $v === null ? '' : (((float)$v > 0.0005 ? '+' : '') . invm_fmt((float)$v));
        case 'qtyu':  return invm_fmt((float)$v['q']) . ' ' . $v['u'];
        case 'money': return $v === null ? '' : number_format((float)$v, 3);
        case 'smoney':return $v === null ? '' : number_format((float)$v, 3);
        case 'money5':return $v === null || (float)$v == 0 ? '—' : rtrim(rtrim(number_format((float)$v, 5, '.', ','), '0'), '.');
        case 'int':   return (string)(int)$v;
        case 'pct':   return number_format((float)$v, 1) . '%';
        case 'date':  return date('d/m H:i', strtotime((string)$v));
        case 'day':   return date('d/m/Y', strtotime((string)$v));
        case 'br':    return (string)($branches[(int)$v] ?? $v);
        default:      return (string)$v;
    }
}

$title = $reports[$r][1];
$brLabel = $allBr ? 'كل الفروع' : ($branches[$myBranch] ?? '');
$periodLabel = $period ? ('من ' . date('d/m/Y', strtotime($from)) . ' إلى ' . date('d/m/Y', strtotime($to))) : ('حتى ' . date('d/m/Y H:i'));

// ---------------- تصدير Excel (CSV) ----------------
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventory_' . $r . '_' . $mode . '_' . ($period ? $from . '_' . $to : date('Y-m-d')) . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, [$title . ' — ' . ($mode === 'detail' ? 'تفصيلي' : 'ملخص'), $brLabel, $periodLabel]);
    fputcsv($o, array_map(fn($c) => $c[0], $R['cols']));
    foreach ($R['rows'] as $row) {
        $line = [];
        foreach ($R['cols'] as $k => [$lbl, $fmt]) $line[] = $fmt === 'qtyu' ? invm_num((float)$row[$k]['q']) . ' ' . $row[$k]['u'] : (in_array($fmt, ['money', 'smoney', 'money5', 'qty', 'sqty'], true) ? (string)round((float)($row[$k] ?? 0), 5) : rp_cell($row[$k] ?? '', $fmt, $branches, false));
        fputcsv($o, $line);
    }
    if ($R['tot']) { $line = []; $first = true; foreach ($R['cols'] as $k => $c) { $line[] = $first ? 'الإجمالي' : (isset($R['tot'][$k]) ? (string)round((float)$R['tot'][$k], 3) : ''); $first = false; } fputcsv($o, $line); }
    fclose($o);
    exit;
}

// ---------------- العرض ----------------
$css = <<<CSS
.rtabs { display:flex; gap:8px; overflow-x:auto; scrollbar-width:none; margin:0 -14px 12px; padding:2px 14px 6px; }
.rtabs::-webkit-scrollbar { display:none; }
.rtab { flex:0 0 auto; display:flex; align-items:center; gap:6px; padding:10px 14px; border-radius:14px; background:#fff; box-shadow:var(--shadow); font-size:13px; font-weight:700; color:var(--ink); text-decoration:none; white-space:nowrap; }
.rtab.on { background:var(--ink); color:#fff; }
.filters { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.filters .full { grid-column:1 / -1; }
@media (min-width:900px){ .filters { grid-template-columns:repeat(5, 1fr) auto; align-items:end; } .filters .full { grid-column:auto; } }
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
.tile b { font-size:19px; font-weight:800; color:var(--ink); }
.bars { display:flex; flex-direction:column; gap:8px; }
.barr { display:grid; grid-template-columns:minmax(0,38%) 1fr auto; gap:8px; align-items:center; font-size:12.5px; }
.barr span:first-child { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-weight:700; }
.barr .tr { height:10px; background:#F1ECE4; border-radius:99px; overflow:hidden; } .barr .tr i { display:block; height:100%; background:linear-gradient(90deg,#C8202A,#1F2559); border-radius:99px; }
.barr b { font-size:12px; white-space:nowrap; }
.rpt-tbl td, .rpt-tbl th { white-space:nowrap; }
.rpt-tbl td.wrap { white-space:normal; min-width:180px; }
.rpt-tbl tfoot td { font-weight:800; border-top:2px solid var(--ink); background:var(--fill); }
.rpt-tbl td.neg { color:#B42318; font-weight:700; } .rpt-tbl td.pos { color:#0B5E3D; font-weight:700; }
.print-head { display:none; }
.acts { display:flex; gap:8px; flex-wrap:wrap; }
@media print {
  @page { size:A4; margin:12mm; }
  body, .dashboard-container { background:#fff !important; }
  .header-zone, .rtabs, .filters-card, .acts, .sys-sidebar, #ssNotifStack, #sysGlobalVideoLoaderZone, .no-print { display:none !important; }
  .dashboard-container { padding:0 !important; right:0 !important; width:100% !important; }
  .print-head { display:block; text-align:center; border-bottom:2px solid #C8202A; padding-bottom:8px; margin-bottom:12px; }
  .print-head h1 { font-size:18px; } .print-head p { font-size:12px; color:#333; }
  .card, .tile { box-shadow:none !important; border:1px solid #ddd; }
  .tbl-wrap { overflow:visible !important; }
  .rpt-tbl { font-size:10.5px; } .rpt-tbl td, .rpt-tbl th { white-space:normal; padding:5px 6px; }
  .bars .tr i { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
}
CSS;
$qs = fn(array $o) => 'inventory_reports.php?' . http_build_query(array_merge(['r' => $r, 'mode' => $mode, 'from' => $from, 'to' => $to, 'store' => $store, 'b' => $allBr ? 'all' : $myBranch], $o));
invl_head('تقارير المخزون', '📍 ' . invl_h($brLabel) . ' · ' . invl_h($periodLabel), $css, '');
?>
<div class="print-head"><h1>📊 <?php echo invl_h($title); ?> — <?php echo $mode === 'detail' ? 'تفصيلي' : 'ملخص'; ?></h1>
    <p>📍 <?php echo invl_h($brLabel); ?><?php echo $store ? ' · ' . invl_h($stores[$store]['label']) : ''; ?> · <?php echo invl_h($periodLabel); ?> · طُبع <?php echo date('d/m/Y H:i'); ?></p></div>

<nav class="rtabs">
    <?php foreach ($reports as $k => [$em, $lbl]): ?><a class="rtab <?php echo $k === $r ? 'on' : ''; ?>" href="<?php echo invl_h($qs(['r' => $k])); ?>"><?php echo $em . ' ' . $lbl; ?></a><?php endforeach; ?>
</nav>

<form method="get" class="card filters-card">
    <input type="hidden" name="r" value="<?php echo invl_h($r); ?>">
    <div class="filters">
        <?php if ($period): ?>
        <div class="fg"><label>من</label><input class="inp" type="date" name="from" value="<?php echo $from; ?>"></div>
        <div class="fg"><label>إلى</label><input class="inp" type="date" name="to" value="<?php echo $to; ?>"></div>
        <?php endif; ?>
        <div class="fg"><label>المخزن</label><select class="inp" name="store"><option value="">كل المخازن</option><?php foreach ($stores as $sk => $s): ?><option value="<?php echo $sk; ?>" <?php echo $sk === $store ? 'selected' : ''; ?>><?php echo $s['emoji'] . ' ' . invl_h($s['label']); ?></option><?php endforeach; ?></select></div>
        <?php if ($isExec && count($branches) > 1): ?>
        <div class="fg"><label>الفرع</label><select class="inp" name="b"><option value="all" <?php echo $allBr ? 'selected' : ''; ?>>كل الفروع</option><?php foreach ($branches as $id => $n): ?><option value="<?php echo (int)$id; ?>" <?php echo !$allBr && $id === $myBranch ? 'selected' : ''; ?>><?php echo invl_h($n); ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="fg full"><label>نوع التقرير</label><div class="seg"><label><input type="radio" name="mode" value="summary" <?php echo $mode === 'summary' ? 'checked' : ''; ?>>ملخص</label><label><input type="radio" name="mode" value="detail" <?php echo $mode === 'detail' ? 'checked' : ''; ?>>تفصيلي</label></div></div>
        <button class="btn btn-red full">عرض التقرير</button>
    </div>
    <?php if ($period):
        $q = fn($f, $t) => invl_h($qs(['from' => $f, 'to' => $t])); ?>
    <div class="quick">
        <a href="<?php echo $q(date('Y-m-d'), date('Y-m-d')); ?>">اليوم</a>
        <a href="<?php echo $q(date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))); ?>">أمس</a>
        <a href="<?php echo $q(date('Y-m-d', strtotime('-6 days')), date('Y-m-d')); ?>">آخر 7 أيام</a>
        <a href="<?php echo $q(date('Y-m-01'), date('Y-m-d')); ?>">هذا الشهر</a>
        <a href="<?php echo $q(date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))); ?>">الشهر الماضي</a>
    </div>
    <?php endif; ?>
</form>

<?php if ($R['tiles']): ?>
<div class="tiles">
    <?php foreach ($R['tiles'] as [$lbl, $v, $fmt]): ?><div class="tile"><small><?php echo invl_h($lbl); ?></small><b class="num"><?php echo $fmt === 'money' ? number_format((float)$v, 3) . ' <span class="omr"></span>' : (int)$v; ?></b></div><?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($R['bars'] && max(array_column($R['bars'], 1)) > 0): $mx = max(array_column($R['bars'], 1)); ?>
<div class="card"><div class="card-title">📊 الأعلى قيمة</div><div class="bars">
    <?php foreach ($R['bars'] as [$lbl, $v]): if ($v <= 0) continue; ?><div class="barr"><span><?php echo invl_h($lbl); ?></span><span class="tr"><i style="width:<?php echo round($v / $mx * 100, 1); ?>%"></i></span><b class="num"><?php echo number_format($v, 3); ?></b></div><?php endforeach; ?>
</div></div>
<?php endif; ?>

<div class="card">
    <div class="card-title">📋 <?php echo invl_h($title); ?> <span class="badge"><?php echo $mode === 'detail' ? 'تفصيلي' : 'ملخص'; ?></span> <span class="muted"><?php echo count($R['rows']); ?> سطر</span>
        <span class="acts" style="margin-inline-start:auto;">
            <button type="button" class="btn btn-light btn-sm" onclick="window.print()">🖨️ طباعة</button>
            <a class="btn btn-light btn-sm" href="<?php echo invl_h($qs(['csv' => 1])); ?>">⬇️ Excel</a>
        </span></div>
    <?php if ($R['note']): ?><p class="muted" style="margin-bottom:10px;">💡 <?php echo invl_h($R['note']); ?></p><?php endif; ?>
    <?php if (!$R['rows']): ?><div class="empty"><span class="e-ic">🗂️</span>لا توجد بيانات في هذه الفترة.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl rpt-tbl">
        <thead><tr><?php foreach ($R['cols'] as $k => [$lbl, $fmt]): ?><th><?php echo invl_h($lbl); ?><?php echo in_array($fmt, ['money', 'smoney'], true) ? ' <span class="omr"></span>' : ''; ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($R['rows'] as $row): ?><tr>
            <?php foreach ($R['cols'] as $k => [$lbl, $fmt]):
                $v = $row[$k] ?? null;
                $n = in_array($fmt, ['sqty', 'smoney'], true) ? (float)$v : ($fmt === 'qtyu' ? (float)$v['q'] : 0);
                $cls = $n < -0.0005 ? 'neg' : (in_array($fmt, ['sqty', 'smoney'], true) && $n > 0.0005 ? 'pos' : '');
                $wrap = in_array($k, ['comp', 'note'], true) ? ' wrap' : ''; ?>
                <td class="<?php echo $cls . $wrap; ?><?php echo in_array($fmt, ['qty', 'sqty', 'money', 'smoney', 'money5', 'int', 'pct', 'date', 'day'], true) ? ' num' : ''; ?>"><?php echo invl_h(rp_cell($v, $fmt, $branches)); ?></td>
            <?php endforeach; ?>
        </tr><?php endforeach; ?>
        </tbody>
        <?php if ($R['tot']): ?><tfoot><tr><?php $first = true; foreach ($R['cols'] as $k => [$lbl, $fmt]): ?><td class="num"><?php echo $first ? 'الإجمالي' : (isset($R['tot'][$k]) ? invl_h(rp_cell($R['tot'][$k], $fmt === 'smoney' ? 'money' : $fmt, $branches)) : ''); $first = false; ?></td><?php endforeach; ?></tr></tfoot><?php endif; ?>
    </table></div>
    <?php endif; ?>
</div>
<?php invl_foot(); ?>
