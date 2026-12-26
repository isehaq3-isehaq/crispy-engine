<?php
// production.php
// 🍳 الإنتاج والتحضير: موظف المطبخ يختار التركيبة (شاي / دفعة)، يقترح النظام الكميات ويعدّلها الموظف، ثم «جاهز».
// الشاي ينتقل تلقائياً لطاولة النادل كدفعة لها وقت صلاحية؛ المتبقي بعد انتهائها يُستبعد هالكاً.
// الخلطات السرية لا يراها ولا يحضّرها إلا المدير التنفيذي ومدير الفرع ومن يملك صلاحيتها.
// الإنتاج لا يتوقف بنقص الرصيد: يصبح سالباً ويُسوّى بالجرد.

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || (!in_array($role, ['executive', 'branch_manager', 'kitchen_staff'], true) && !cafe_page_allowed('kitchen_production'))) {
    header('Location: login.php'); exit;
}
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_production_lib.php';
require_once __DIR__ . '/inv_alert_lib.php';
require_once __DIR__ . '/inv_layout.php';
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');

$uid       = intval($_SESSION['user_id']);
$isExec    = $role === 'executive';
$isMgr     = in_array($role, ['executive', 'branch_manager'], true);
$canManage = $isMgr || cafe_action_allowed('production_formulas');
$canSecret = $isMgr || cafe_action_allowed('secret_blends');
$canRequest = $isMgr || cafe_action_allowed('prep_request');
$csrf      = invl_csrf();
try { invm_ensure($pdo); invp_ensure($pdo); inva_ensure($pdo); } catch (\Throwable $e) { error_log('invp_ensure: ' . $e->getMessage()); exit('تعذر تهيئة الإنتاج.'); }
try { inva_req_ensure($pdo); invp_void_ensure($pdo); } catch (\Throwable $e) { error_log('production void/req ensure: ' . $e->getMessage()); }
[$branchId, $branches] = invl_branch($pdo);
$stores = inv_store_types();
$kinds  = invp_kinds();
$expiredNow = invp_expire($pdo, $branchId);

function pr_fmt(float $q, string $unit): string {
    if ($unit === 'ملي' && abs($q) >= 1000) return invm_fmt(round($q / 1000, 2)) . ' لتر';
    if ($unit === 'جرام' && abs($q) >= 1000) return invm_fmt(round($q / 1000, 3)) . ' كيلو';
    return invm_fmt($q) . ' ' . $unit;
}
function pr_can_formula(array $f, bool $canSecret): bool { return $f['kind'] !== 'blend' || $canSecret; }

$tab = (string)($_GET['tab'] ?? 'run');
if (!in_array($tab, ['run', 'formulas', 'blends', 'log'], true)) $tab = 'run';
if (in_array($tab, ['formulas'], true) && !$canManage) $tab = 'run';
if ($tab === 'blends' && !$canSecret) $tab = 'run';

// ---------------- الإجراءات ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $act = (string)($_POST['act'] ?? '');
    $back = 'production.php?tab=' . urlencode($tab);
    try {
        if ($act === 'produce') {
            $fid = intval($_POST['formula_id'] ?? 0);
            $f = invp_formula($pdo, $fid);
            if (!$f || !pr_can_formula($f, $canSecret)) throw new RuntimeException('لا تملك صلاحية هذه التركيبة.');
            $q = invm_num_in($_POST['out_qty'] ?? 0);
            $outQty = $f['kind'] === 'tea' ? $q * (invp_liter_factor($f['output_unit']) ?? 1) : $q;
            $actual = [];
            foreach ((array)($_POST['line'] ?? []) as $k => $v) if (preg_match('/^\d+\|[a-z_]+$/', (string)$k) && trim((string)$v) !== '') $actual[(string)$k] = invm_num_in($v);
            $r = invp_produce($pdo, $branchId, $fid, $outQty, $actual, intval($_POST['blend_id'] ?? 0), $uid, trim((string)($_POST['note'] ?? '')));
            $reqId = intval($_POST['req_id'] ?? 0);
            if ($reqId > 0) { try { inva_request_done($pdo, $reqId, $uid, $q, (int)$r['id']); } catch (\Throwable $e) { error_log('inva_request_done: ' . $e->getMessage()); } }
            inva_tick_later($pdo, true);
            $msg = '✅ ' . pr_fmt($outQty, $f['output_unit']) . ' «' . $f['output_name'] . '» ' . ($f['kind'] === 'tea' ? 'جاهزة وانتقلت إلى ' : 'أُضيفت إلى ') . $stores[$f['output_store']]['label'] . ' (سند ' . $r['voucher'] . ')';
            if ($r['batch'] && (float)$f['shelf_hours'] > 0) $msg .= ' — صالحة حتى ' . date('H:i', time() + (int)round((float)$f['shelf_hours'] * 3600));
            if ($r['short']) $msg .= ' ⚠️ رصيد النظام لم يكفِ لـ: ' . implode('، ', $r['short']) . ' (صار سالباً، يُسوّى بالجرد).';
            invl_flash('ok', $msg);
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'request' && $canRequest) {
            $f = invp_formula($pdo, intval($_POST['formula_id'] ?? 0));
            if (!$f || !pr_can_formula($f, $canSecret)) throw new RuntimeException('اختر التركيبة.');
            inva_request_create($pdo, $branchId, (int)$f['id'], invm_num_in($_POST['qty'] ?? 0), (string)($_POST['note'] ?? ''), $uid);
            invl_flash('ok', '📣 أُرسل الطلب لموظفي المطبخ المداومين، كلٌّ بلغته. يصلك إشعار عند التجهيز.');
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'cancel_request') { // للمدير أو لصاحب الطلب فقط
            $ok = inva_request_cancel($pdo, intval($_POST['req_id'] ?? 0), $uid, $isMgr, $branchId);
            invl_flash($ok ? 'ok' : 'err', $ok ? 'أُلغي الطلب.' : 'لا يمكنك إلغاء هذا الطلب (الإلغاء للمدير أو لصاحب الطلب)، أو أنه أُغلق.');
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'start_request') { // 👨‍🍳 موظف المطبخ: بدأت التحضير
            $ok = inva_request_start($pdo, intval($_POST['req_id'] ?? 0), $uid, $branchId);
            invl_flash($ok ? 'ok' : 'err', $ok ? '👨‍🍳 الطلب الآن «جاري التحضير»، وأُبلغ صاحب الطلب. اضغط «جاهز» عند الانتهاء.' : 'الطلب غير متاح (بدأه غيرك أو أُغلق).');
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'quick_ready') { // ✅ جاهز: تحضير الطلب بالكميات المقترحة من التركيبة
            $r = inva_request_get($pdo, intval($_POST['req_id'] ?? 0));
            if (!$r || (int)$r['branch_id'] !== $branchId || !in_array($r['status'], ['open', 'preparing'], true)) throw new RuntimeException('الطلب غير متاح أو أُغلق.');
            $f = invp_formula($pdo, (int)$r['formula_id']);
            if (!$f || !pr_can_formula($f, $canSecret)) throw new RuntimeException('لا تملك صلاحية هذه التركيبة.');
            if ($f['kind'] === 'tea' && (int)$f['uses_blend'] === 1) { header('Location: production.php?tab=run&f=' . (int)$f['id'] . '&req=' . (int)$r['id']); exit; }
            $q = (float)$r['qty'];
            $outQty = $f['kind'] === 'tea' ? $q * (invp_liter_factor($f['output_unit']) ?? 1) : $q;
            $pr = invp_produce($pdo, $branchId, (int)$f['id'], $outQty, [], 0, $uid, 'طلب تحضير #' . (int)$r['id']);
            try { inva_request_done($pdo, (int)$r['id'], $uid, $q, (int)$pr['id']); } catch (\Throwable $e) { error_log('inva_request_done: ' . $e->getMessage()); }
            inva_tick_later($pdo, true);
            $msg = '✅ ' . pr_fmt($outQty, $f['output_unit']) . ' «' . $f['output_name'] . '» جاهزة وأُضيفت إلى ' . $stores[$f['output_store']]['label'] . '، وأُبلغ صاحب الطلب.';
            if ($pr['short']) $msg .= ' ⚠️ رصيد النظام لم يكفِ لـ: ' . implode('، ', $pr['short']) . ' (صار سالباً، يُسوّى بالجرد).';
            invl_flash('ok', $msg);
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'void_production') { // ↩️ إلغاء تحضير مكتمل: للمدير التنفيذي ومدير الفرع فقط
            if (!$isMgr) throw new RuntimeException('إلغاء التحضير للمدير التنفيذي ومدير الفرع فقط.');
            $v = invp_void_production($pdo, $branchId, intval($_POST['production_id'] ?? 0), (string)($_POST['reason'] ?? ''), $uid);
            inva_tick_later($pdo, true);
            invl_flash('ok', '↩️ أُلغي التحضير (سند ' . $v['voucher'] . '): سُحب ' . pr_fmt($v['back'], (string)$v['unit']) . ' من الناتج وأُعيدت المكونات للمخزون'
                . ($v['ratio'] < 0.9995 ? ' بنسبة ' . round($v['ratio'] * 100) . '٪ (ما بيع قبل الإلغاء لا يُعاد).' : '.'));
            header('Location: production.php?tab=log'); exit;
        }
        if ($act === 'discard_batch' && ($canManage || $role === 'kitchen_staff')) {
            $bid = intval($_POST['batch_id'] ?? 0);
            $pdo->prepare("UPDATE inv_batches SET expires_at = NOW() WHERE id = ? AND branch_id = ? AND status = 'open'")->execute([$bid, $branchId]);
            $n = invp_expire($pdo, $branchId);
            invl_flash($n ? 'ok' : 'err', $n ? '🗑️ استُبعد المتبقي من الدفعة وسُجّل هالكاً.' : 'الدفعة غير موجودة.');
            header('Location: production.php?tab=run'); exit;
        }
        if ($act === 'save_formula' && ($canManage || $canSecret)) {
            $id = intval($_POST['formula_id'] ?? 0);
            $kind = (string)($_POST['kind'] ?? 'batch');
            if ($kind === 'blend' && !$canSecret) throw new RuntimeException('الخلطات السرية لمن يملك صلاحيتها فقط.');
            if ($kind !== 'blend' && !$canManage) throw new RuntimeException('إدارة التركيبات لمن يملك صلاحيتها فقط.');
            if ($id > 0 && ($old = invp_formula($pdo, $id)) && $old['kind'] === 'blend' && !$canSecret) throw new RuntimeException('لا تملك صلاحية هذه التركيبة.');
            $outName = trim((string)($_POST['output_name'] ?? ''));
            if ($outName === '') throw new RuntimeException('اكتب اسم الصنف الناتج.');
            $out = invm_resolve($pdo, $outName);
            if ($out) $outId = (int)$out['item']['id'];
            else {
                $defUnit = ['tea' => 'لتر', 'blend' => 'جرام', 'batch' => 'حبة'][$kind] ?? 'حبة';
                $u = trim((string)($_POST['new_unit'] ?? '')) ?: $defUnit;
                $outId = invm_create($pdo, ['name_ar' => $outName, 'base_unit' => $u, 'category' => 'food', 'sub_category' => '']);
            }
            $lines = []; $unknown = [];
            $names = (array)($_POST['l_item'] ?? []); $qtys = (array)($_POST['l_qty'] ?? []); $sts = (array)($_POST['l_store'] ?? []);
            foreach ($names as $i => $nm) {
                $nm = trim((string)$nm); if ($nm === '') continue;
                $m = invm_resolve($pdo, $nm);
                if (!$m) { $unknown[] = $nm; continue; }
                $lines[] = [(int)$m['item']['id'], invm_num_in($qtys[$i] ?? 0), (string)($sts[$i] ?? 'kitchen_fluid')];
            }
            if ($unknown) throw new RuntimeException('أصناف غير موجودة في بطاقات الأصناف: ' . implode('، ', $unknown) . '. أنشئها أولاً أو اختر من القائمة.');
            $id = invp_save_formula($pdo, $id, [
                'kind' => $kind, 'name' => $_POST['name'] ?? '', 'output_item_id' => $outId, 'output_store' => $_POST['output_store'] ?? '',
                'yield_qty' => invm_num_in($_POST['yield_qty'] ?? 0), 'uses_blend' => !empty($_POST['uses_blend']), 'is_active' => !empty($_POST['is_active']) || $id === 0, 'note' => $_POST['note'] ?? '',
            ], $lines, $uid);
            if ($isExec && isset($_POST['shelf_hours'])) $pdo->prepare("UPDATE inv_items SET shelf_hours = ? WHERE id = ?")->execute([max(0, min(720, invm_num_in($_POST['shelf_hours']))), $outId]);
            if ($kind === 'blend' && $canSecret && isset($_POST['g_per_liter'])) $pdo->prepare("UPDATE inv_items SET g_per_liter = ? WHERE id = ?")->execute([max(0, invm_num_in($_POST['g_per_liter'])), $outId]);
            invl_flash('ok', '💾 حُفظت التركيبة.');
            header('Location: production.php?tab=' . ($kind === 'blend' ? 'blends' : 'formulas')); exit;
        }
        if ($act === 'save_blends' && $canSecret) {
            $up = $pdo->prepare("UPDATE inv_items SET g_per_liter = ? WHERE id = ? AND is_blend = 1");
            foreach ((array)($_POST['gpl'] ?? []) as $id => $v) $up->execute([max(0, invm_num_in($v)), intval($id)]);
            invl_flash('ok', '💾 حُفظت كميات الخلطات لكل لتر.');
            header('Location: production.php?tab=blends'); exit;
        }
        if ($act === 'mark_blend' && $canSecret) {
            $m = invm_resolve($pdo, trim((string)($_POST['item_name'] ?? '')));
            if (!$m) throw new RuntimeException('الصنف غير موجود في بطاقات الأصناف.');
            $pdo->prepare("UPDATE inv_items SET is_blend = 1, g_per_liter = ? WHERE id = ?")->execute([max(0, invm_num_in($_POST['g_per_liter'] ?? 0)), (int)$m['item']['id']]);
            invl_flash('ok', '🔒 أُضيف «' . $m['item']['name_ar'] . '» إلى الخلطات.');
            header('Location: production.php?tab=blends'); exit;
        }
        if ($act === 'unmark_blend' && $canSecret) {
            $pdo->prepare("UPDATE inv_items SET is_blend = 0 WHERE id = ?")->execute([intval($_POST['item_id'] ?? 0)]);
            invl_flash('ok', 'أُزيل الصنف من قائمة الخلطات.');
            header('Location: production.php?tab=blends'); exit;
        }
        throw new RuntimeException('إجراء غير مسموح.');
    } catch (\Throwable $e) {
        if (!($e instanceof RuntimeException)) error_log('production.php: ' . $e->getMessage());
        invl_flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'تعذر تنفيذ العملية.');
        header('Location: ' . $back . (isset($_POST['formula_id']) && $act === 'produce' ? '&f=' . intval($_POST['formula_id']) : '')); exit;
    }
}

// ---------------- العرض ----------------
$css = <<<CSS
.fcards { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
@media (min-width:700px){ .fcards { grid-template-columns:repeat(auto-fill,minmax(170px,1fr)); } }
.fcard { display:flex; flex-direction:column; gap:8px; background:#fff; border-radius:18px; padding:14px; text-decoration:none; color:var(--ink); box-shadow:var(--shadow); transition:transform .08s; }
.fcard:active { transform:scale(.97); }
.fcard .em { width:46px; height:46px; border-radius:14px; display:grid; place-items:center; font-size:24px; background:#FDF0F0; }
.fcard.k-tea .em { background:#FEF3DC; } .fcard.k-batch .em { background:#E8F5EE; } .fcard.k-blend .em { background:#EFEAFE; }
.fcard b { font-size:14.5px; font-weight:800; line-height:1.35; }
.fcard small { color:var(--muted); font-size:11.5px; font-weight:600; }
.grp-t { font-size:13px; font-weight:800; color:var(--ink); margin:18px 2px 10px; display:flex; align-items:center; gap:6px; }
.bcards { display:grid; grid-template-columns:repeat(auto-fill,minmax(230px,1fr)); gap:10px; }
.bcard { background:var(--fill); border-radius:16px; padding:14px; position:relative; }
.bcard.warn { background:#FFF8E6; } .bcard.late { background:#FDEDED; }
.bcard .b-top { display:flex; justify-content:space-between; align-items:center; gap:8px; }
.bcard .b-top b { font-size:14.5px; font-weight:800; }
.bcard .b-left { font-size:22px; font-weight:800; margin-top:8px; }
.bar { height:8px; background:#E7E1D7; border-radius:99px; overflow:hidden; margin:8px 0 8px; } .bar i { display:block; height:100%; background:linear-gradient(90deg,#16A34A,#0F754C); border-radius:99px; }
.bcard.warn .bar i { background:linear-gradient(90deg,#F5A524,#D97706); } .bcard.late .bar i { background:linear-gradient(90deg,#F87171,#B82929); }
.time-pill { font-size:11.5px; font-weight:700; padding:3px 9px; border-radius:99px; background:#fff; }
.qchips { display:flex; gap:8px; flex-wrap:wrap; } .qchip { min-width:72px; padding:11px 14px; border-radius:12px; border:none; background:var(--fill); font-weight:800; cursor:pointer; font-family:inherit; font-size:15px; color:var(--ink); }
.qchip.on { background:var(--red); color:#fff; box-shadow:0 3px 0 var(--red-d); }
.bigin { font-size:28px !important; font-weight:800; text-align:center; min-height:58px !important; }
.ln-edited { background:#FFF8E6 !important; border-color:#F5A524 !important; }
.sticky-go { position:sticky; bottom:0; padding:12px 0 4px; margin-top:10px; background:linear-gradient(180deg,rgba(255,255,255,0),#fff 35%); }
.btn-go { width:100%; padding:16px; font-size:16.5px; border-radius:16px; }
.hero { display:flex; align-items:center; gap:12px; margin-bottom:14px; }
.hero .em { width:52px; height:52px; border-radius:16px; display:grid; place-items:center; font-size:28px; background:#FEF3DC; }
.hero b { font-size:18px; font-weight:800; display:block; }
.rq { display:flex; gap:12px; align-items:center; background:#EEF4FF; border-radius:16px; padding:13px 14px; margin-bottom:8px; }
.rq .em { width:44px; height:44px; border-radius:13px; display:grid; place-items:center; font-size:22px; background:#fff; flex:0 0 44px; }
.rq .tx { flex:1; min-width:0; } .rq .tx b { font-size:15px; font-weight:800; display:block; }
.rq .tx small { color:var(--muted); font-size:11.5px; font-weight:600; }
.rq .nt { margin-top:5px; font-size:13px; background:#fff; border-radius:10px; padding:6px 9px; color:#1E3A8A; }
.rq .ac { display:flex; flex-direction:column; gap:6px; }
.req-banner { background:#EEF4FF; border-radius:14px; padding:10px 12px; margin-bottom:12px; font-size:13px; color:#1E3A8A; font-weight:600; }
CSS;
$right = invl_branch_switcher($branchId, $branches, 'production.php?tab=' . $tab);
invl_head('الإنتاج والتحضير', '📍 ' . invl_h($branches[$branchId] ?? '') . ' · الشاي ينتقل جاهزاً لطاولة النادل، والدفعات للثلاجة', $css, $right);
echo invl_flash_html();
if ($expiredNow) echo '<div class="alert alert-info">⏰ انتهت صلاحية ' . $expiredNow . ' دفعة واستُبعد المتبقي منها هالكاً.</div>';
?>
<nav class="tabs">
    <a class="tab <?php echo $tab === 'run' ? 'active' : ''; ?>" href="production.php?tab=run">🍳 تحضير</a>
    <?php if ($canManage): ?><a class="tab <?php echo $tab === 'formulas' ? 'active' : ''; ?>" href="production.php?tab=formulas">📋 التركيبات</a><?php endif; ?>
    <?php if ($canSecret): ?><a class="tab <?php echo $tab === 'blends' ? 'active' : ''; ?>" href="production.php?tab=blends">🔒 الخلطات السرية</a><?php endif; ?>
    <a class="tab <?php echo $tab === 'log' ? 'active' : ''; ?>" href="production.php?tab=log">🧾 السجل</a>
</nav>
<?php

// ======== تحضير ========
if ($tab === 'run'):
    $fid = intval($_GET['f'] ?? 0);
    $f = $fid ? invp_formula($pdo, $fid) : null;
    if ($f && (!pr_can_formula($f, $canSecret) || (int)$f['is_active'] !== 1)) $f = null;
    if ($f):
        $isTea = $f['kind'] === 'tea';
        $lf = $isTea ? (invp_liter_factor($f['output_unit']) ?? 1) : 1;
        $blends = ($isTea && (int)$f['uses_blend'] === 1) ? invp_blends($pdo) : [];
        $perUnit = [];
        foreach ($f['lines'] as $l) $perUnit[] = ['key' => $l['item_id'] . '|' . $l['from_store'], 'per' => (float)$l['qty'] / max(0.000001, (float)$f['yield_qty']) * $lf];
        $bjs = [];
        foreach ($blends as $b) $bjs[(int)$b['id']] = ['name' => $b['name_ar'], 'unit' => $b['base_unit'], 'per' => (float)$b['g_per_liter'] * (invm_unit_factor('جرام', $b['base_unit']) ?? 1)];
        $defQty = $isTea ? 3 : (float)$f['yield_qty'];
        $req = intval($_GET['req'] ?? 0) ? inva_request_get($pdo, intval($_GET['req'])) : null;
        if ($req && (!in_array($req['status'], ['open', 'preparing'], true) || (int)$req['formula_id'] !== (int)$f['id'] || (int)$req['branch_id'] !== $branchId)) $req = null;
        if ($req) $defQty = (float)$req['qty'];
        $sug = invp_suggest($pdo, $f, $defQty * $lf, 0);
        ?>
        <a href="production.php?tab=run" class="btn btn-light btn-sm" style="margin-bottom:10px;">→ كل التركيبات</a>
        <form method="post" class="card" id="prodForm" onsubmit="return prGo()">
            <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>">
            <input type="hidden" name="act" value="produce">
            <input type="hidden" name="formula_id" value="<?php echo (int)$f['id']; ?>">
            <?php if ($req): ?><input type="hidden" name="req_id" value="<?php echo (int)$req['id']; ?>">
                <div class="req-banner">📣 طلب من <?php echo invl_h(inva_user_name($pdo, (int)$req['requested_by'])); ?>: <?php echo invm_fmt((float)$req['qty']) . ' ' . ($isTea ? 'لتر' : invl_h($f['output_unit'])); ?>
                    <?php if (trim($req['note']) !== ''): ?><br><span dir="auto">💬 <?php echo invl_h(inva_translate($pdo, $req['note'], inva_user_lang($pdo, $uid))); ?></span><?php endif; ?></div>
            <?php endif; ?>
            <div class="hero"><span class="em"><?php echo $kinds[$f['kind']]['emoji']; ?></span><span><b><?php echo invl_h($f['name']); ?></b>
                <span class="muted">يدخل في <?php echo $stores[$f['output_store']]['emoji'] . ' ' . invl_h($stores[$f['output_store']]['label']); ?></span></span></div>
            <div class="fgrid" style="align-items:end;">
                <div class="fg">
                    <label><?php echo $isTea ? 'كم لتر جهّزت؟' : 'الكمية الناتجة (' . invl_h($f['output_unit']) . ')'; ?></label>
                    <input class="inp bigin" name="out_qty" id="outQty" inputmode="decimal" value="<?php echo invm_num($defQty); ?>" required>
                </div>
                <div class="fg">
                    <label>اختيار سريع</label>
                    <div class="qchips">
                        <?php foreach ($isTea ? [3, 5, 6] : [1, 2, 3] as $c): $v = $isTea ? $c : $c * (float)$f['yield_qty']; ?>
                            <button type="button" class="qchip<?php echo abs($v - $defQty) < 1e-9 ? ' on' : ''; ?>" data-v="<?php echo invm_num($v); ?>"><?php echo $isTea ? $c . ' لتر' : '×' . $c . ' (' . invm_fmt($v) . ')'; ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php if ($blends || ($isTea && (int)$f['uses_blend'] === 1)): ?>
                <div class="fg">
                    <label>🔒 الخلطة</label>
                    <select class="inp" name="blend_id" id="blendSel" required>
                        <option value="">— اختر الخلطة —</option>
                        <?php foreach ($blends as $b): ?><option value="<?php echo (int)$b['id']; ?>"><?php echo invl_h($b['name_ar']) . ((float)$b['g_per_liter'] > 0 ? ' (' . invm_fmt((float)$b['g_per_liter']) . ' جم/لتر)' : ' ⚠️ بلا كمية لكل لتر'); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <?php if ((float)$f['shelf_hours'] > 0): ?><p class="muted" style="margin-top:8px;">⏰ صلاحية الدفعة <?php echo invm_fmt((float)$f['shelf_hours']); ?> ساعة من الآن، وبعدها يُستبعد المتبقي هالكاً تلقائياً.</p><?php endif; ?>
            <div class="tbl-wrap" style="margin-top:12px;">
                <table class="tbl tbl-stack">
                    <thead><tr><th>المكوّن</th><th>من مخزن</th><th>المقترح</th><th>المستخدم فعلاً</th></tr></thead>
                    <tbody>
                    <?php if ($blends || ($isTea && (int)$f['uses_blend'] === 1)): ?>
                        <tr class="lrow" id="blendRow" style="display:none;"><td><b>🔒 <span id="blendName"></span></b></td><td data-l="من مخزن"><?php echo $stores['kitchen_fluid']['emoji'] . ' ' . $stores['kitchen_fluid']['short']; ?></td>
                            <td class="muted" data-l="المقترح"><span class="sg"></span></td><td data-l="المستخدم فعلاً"><input class="inp ln" inputmode="decimal" data-blend="1"> <span class="muted bu"></span></td></tr>
                    <?php endif; ?>
                    <?php foreach ($f['lines'] as $i => $l): $key = $l['item_id'] . '|' . $l['from_store']; ?>
                        <tr class="lrow"><td><b><?php echo invl_h($l['name_ar']); ?></b></td><td data-l="من مخزن"><?php echo $stores[$l['from_store']]['emoji'] . ' ' . invl_h($stores[$l['from_store']]['short']); ?></td>
                            <td class="muted" data-l="المقترح"><span class="sg"><?php echo invm_fmt($sug[$i + 0]['qty'] ?? 0); ?></span> <?php echo invl_h($l['base_unit']); ?></td>
                            <td data-l="المستخدم فعلاً"><input class="inp ln" inputmode="decimal" name="line[<?php echo invl_h($key); ?>]" data-i="<?php echo $i; ?>" value="<?php echo invm_num($sug[$i]['qty'] ?? 0); ?>"> <span class="muted"><?php echo invl_h($l['base_unit']); ?></span></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted" style="margin-top:6px;">عدّل «المستخدم فعلاً» إن اختلف عن المقترح. ماء الفلتر لا يُحسب.</p>
            <div class="fg" style="margin-top:10px;"><label>ملاحظة (اختياري)</label><input class="inp" name="note" maxlength="200"></div>
            <div class="sticky-go"><button class="btn btn-green btn-go"><?php echo $isTea ? '✅ جاهز — انقلها لطاولة النادل' : '✅ تم التحضير'; ?></button></div>
        </form>
        <?php
        $js = 'var PER=' . json_encode($perUnit) . ', BL=' . json_encode($bjs, JSON_UNESCAPED_UNICODE) . ';' . <<<'JS'
var oq=document.getElementById('outQty'), bs=document.getElementById('blendSel');
function n(v){v=String(v).replace(/[٠-٩]/g,function(d){return '٠١٢٣٤٥٦٧٨٩'.indexOf(d);}).replace('٫','.').replace(/,/g,'');return parseFloat(v)||0;}
function r3(x){return Math.round(x*1000)/1000;}
function fmt(x){return r3(x).toLocaleString('en-US',{maximumFractionDigits:3});}
function recalc(){var q=n(oq.value);
  document.querySelectorAll('input.ln[data-i]').forEach(function(inp){var p=PER[+inp.dataset.i]; if(!p)return; var v=r3(p.per*q); inp.closest('tr').querySelector('.sg').textContent=fmt(v); if(!inp.dataset.edited) inp.value=v;});
  if(bs){var row=document.getElementById('blendRow'), b=BL[bs.value]; if(!b){row.style.display='none'; row.querySelector('input').removeAttribute('name'); return;}
    row.style.display=''; document.getElementById('blendName').textContent=b.name; row.querySelector('.bu').textContent=b.unit;
    var inp=row.querySelector('input'); inp.name='line['+bs.value+'|kitchen_fluid]'; var v=r3(b.per*q); row.querySelector('.sg').textContent=fmt(v)+' '+b.unit; if(!inp.dataset.edited) inp.value=v;}
  document.querySelectorAll('.qchip').forEach(function(c){c.classList.toggle('on', n(c.dataset.v)===q);});}
oq.addEventListener('input',recalc); if(bs) bs.addEventListener('change',function(){var i=document.querySelector('#blendRow input'); delete i.dataset.edited; i.classList.remove('ln-edited'); recalc();});
document.querySelectorAll('.qchip').forEach(function(c){c.addEventListener('click',function(){oq.value=c.dataset.v; recalc();});});
document.querySelectorAll('input.ln').forEach(function(i){i.addEventListener('input',function(){i.dataset.edited='1'; i.classList.add('ln-edited');});});
function prGo(){if(n(oq.value)<=0){alert('أدخل الكمية');return false;} if(bs && !bs.value){alert('اختر الخلطة');return false;} var b=document.querySelector('.btn-go'); setTimeout(function(){b.disabled=true;},0); return true;}
recalc();
JS;
        invl_foot($js);
        exit;
    endif;

    // 📣 طلبات التحضير المفتوحة
    $reqs = inva_requests($pdo, $branchId);
    $myLang = inva_user_lang($pdo, $uid);
    if ($reqs): ?>
        <div class="grp-t" style="margin-top:4px;">📣 مطلوب تحضيره الآن</div>
        <?php foreach ($reqs as $r): $tea = $r['kind'] === 'tea'; $ago = max(0, (int)round((time() - strtotime($r['created_at'])) / 60)); ?>
            <div class="rq">
                <span class="em"><?php echo $kinds[$r['kind']]['emoji'] ?? '🍳'; ?></span>
                <span class="tx"><b><?php echo invl_h($r['formula_name']); ?> — <?php echo invm_fmt((float)$r['qty']) . ' ' . ($tea ? 'لتر' : invl_h($r['output_unit'])); ?></b>
                    <small>👤 <?php echo invl_h((string)$r['req_name']); ?> · قبل <?php echo $ago < 60 ? $ago . ' د' : intdiv($ago, 60) . ' س'; ?></small>
                    <?php if ($r['status'] === 'preparing'): $sm = max(0, (int)round((time() - strtotime((string)$r['started_at'])) / 60)); ?><div class="nt" style="color:#0F754C; font-weight:800;">👨‍🍳 جاري التحضير — <?php echo invl_h(inva_user_name($pdo, (int)$r['started_by'])); ?> · منذ <?php echo $sm < 60 ? $sm . ' د' : intdiv($sm, 60) . ' س'; ?></div><?php endif; ?>
                    <?php if (trim($r['note']) !== ''): ?><div class="nt" dir="auto">💬 <?php echo invl_h(inva_translate($pdo, $r['note'], $myLang)); ?></div><?php endif; ?></span>
                <span class="ac">
                    <?php $rf = invp_formula($pdo, (int)$r['formula_id']); $needForm = $rf && $rf['kind'] === 'tea' && (int)$rf['uses_blend'] === 1;
                          $hid = '<input type="hidden" name="csrf_token" value="' . invl_h($csrf) . '"><input type="hidden" name="req_id" value="' . (int)$r['id'] . '">'; ?>
                    <?php if ($r['status'] === 'open'): ?>
                        <form method="post"><?php echo $hid; ?><input type="hidden" name="act" value="start_request"><button class="btn btn-green btn-sm" style="width:100%;">👨‍🍳 بدأت التحضير</button></form>
                    <?php elseif ($needForm): ?>
                        <a class="btn btn-green btn-sm" href="production.php?tab=run&f=<?php echo (int)$r['formula_id']; ?>&req=<?php echo (int)$r['id']; ?>">✅ جاهز (اختر الخلطة)</a>
                    <?php else: ?>
                        <form method="post" onsubmit="return confirm('تأكيد: <?php echo invl_h(addslashes($r['formula_name'])); ?> جاهزة بالكميات المقترحة؟')"><?php echo $hid; ?><input type="hidden" name="act" value="quick_ready"><button class="btn btn-green btn-sm" style="width:100%;">✅ جاهز</button></form>
                    <?php endif; ?>
                    <a class="btn btn-light btn-sm" href="production.php?tab=run&f=<?php echo (int)$r['formula_id']; ?>&req=<?php echo (int)$r['id']; ?>" title="تعديل كميات المكونات قبل «جاهز»">✏️ الكميات</a>
                    <?php if ($isMgr || (int)$r['requested_by'] === $uid): ?><form method="post" onsubmit="return confirm('إلغاء الطلب؟')"><?php echo $hid; ?><input type="hidden" name="act" value="cancel_request"><button class="btn btn-light btn-sm" style="width:100%;">إلغاء</button></form><?php endif; ?>
                </span>
            </div>
        <?php endforeach;
    endif;
    if ($canRequest):
        $rfs = invp_formulas($pdo, $canSecret); ?>
        <details class="card" style="padding:14px 16px;">
            <summary style="font-weight:800; cursor:pointer; list-style:none;">📣 اطلب تحضير من المطبخ <span class="muted">(يصل للمداومين بلغتهم)</span></summary>
            <form method="post" style="margin-top:12px;">
                <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="request">
                <div class="fgrid">
                    <div class="fg"><label>ماذا يُحضَّر؟</label><select class="inp" name="formula_id" id="rqF" required onchange="rqU()"><option value="">— اختر —</option>
                        <?php foreach ($rfs as $x): ?><option value="<?php echo (int)$x['id']; ?>" data-u="<?php echo $x['kind'] === 'tea' ? 'لتر' : invl_h($x['output_unit']); ?>"><?php echo $kinds[$x['kind']]['emoji'] . ' ' . invl_h($x['name']); ?></option><?php endforeach; ?></select></div>
                    <div class="fg"><label>الكمية <span id="rqUnit"></span></label><input class="inp" name="qty" inputmode="decimal" required placeholder="مثل 3"></div>
                </div>
                <div class="fg" style="margin-top:10px;"><label>ملاحظة (اختياري، تُترجم للموظف)</label><input class="inp" name="note" maxlength="500" placeholder="مثل: قلّل السكر، الزبائن كثير الآن"></div>
                <button class="btn btn-red" style="margin-top:12px; width:100%;">📣 إرسال للمطبخ</button>
            </form>
        </details>
        <script>function rqU(){var o=document.getElementById('rqF').selectedOptions[0];document.getElementById('rqUnit').textContent=o&&o.dataset.u?'('+o.dataset.u+')':'';}</script>
    <?php endif;

    // الدفعات الحالية (طاولة النادل أولاً)
    $batches = invp_open_batches($pdo, $branchId);
    usort($batches, fn($a, $b) => [($a['store'] !== 'waiter_station'), $a['name_ar'], $a['produced_at']] <=> [($b['store'] !== 'waiter_station'), $b['name_ar'], $b['produced_at']]);
    ?>
    <div class="card">
        <div class="card-title">☕ الدفعات الحالية <span class="muted" style="margin-inline-start:auto;">المتبقي يُخصم تلقائياً مع كل بيع (الأقدم أولاً)</span></div>
        <?php if (!$batches): ?><div class="empty"><span class="e-ic">🫖</span>لا توجد دفعات مفتوحة الآن.</div><?php else: ?>
        <div class="bcards">
            <?php foreach ($batches as $b):
                $pct = (float)$b['qty_initial'] > 0 ? max(0, min(100, (float)$b['qty_left'] / (float)$b['qty_initial'] * 100)) : 0;
                $ml = $b['mins_left'] !== null ? (int)$b['mins_left'] : null;
                $cls = $ml !== null && $ml <= 15 ? 'late' : ($ml !== null && $ml <= 45 ? 'warn' : ''); ?>
                <div class="bcard <?php echo $cls; ?>">
                    <div class="b-top"><b><?php echo invl_h($b['name_ar']); ?></b><span class="time-pill"><?php echo $ml === null ? '∞' : ($ml > 0 ? '⏱ ' . ($ml >= 60 ? intdiv($ml, 60) . 'س ' . ($ml % 60) . 'د' : $ml . ' د') : 'انتهت'); ?></span></div>
                    <div class="b-left num" style="direction:rtl;"><?php echo pr_fmt((float)$b['qty_left'], $b['unit']); ?></div>
                    <div class="bar"><i style="width:<?php echo round($pct); ?>%"></i></div>
                    <div class="muted"><?php echo $stores[$b['store']]['emoji'] . ' ' . invl_h($stores[$b['store']]['short']); ?> · من <?php echo pr_fmt((float)$b['qty_initial'], $b['unit']); ?> · أُنتجت <?php echo date('H:i', strtotime($b['produced_at'])); ?></div>
                    <?php if ($canManage || $role === 'kitchen_staff'): ?>
                    <form method="post" style="margin-top:8px;" onsubmit="return confirm('استبعاد المتبقي من هذه الدفعة وتسجيله هالكاً؟')">
                        <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="discard_batch"><input type="hidden" name="batch_id" value="<?php echo (int)$b['id']; ?>">
                        <button class="btn btn-ghost-red btn-sm">🗑️ استبعاد المتبقي</button>
                    </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
    $fs = invp_formulas($pdo, $canSecret);
    if (!$fs): ?>
        <div class="card"><p class="muted">لا توجد تركيبات بعد.<?php if ($canManage): ?> <a href="production.php?tab=formulas&edit=new">أضف أول تركيبة</a> (مثل: شاي كرك لكل لتر، أو دفعة سمبوسة جبن).<?php endif; ?></p></div>
    <?php else:
        foreach ($kinds as $k => $kd):
            $g = array_filter($fs, fn($x) => $x['kind'] === $k);
            if (!$g) continue; ?>
            <div class="grp-t"><?php echo $kd['emoji'] . ' ' . ($k === 'tea' ? 'الشاي' : ($k === 'batch' ? 'الدفعات (عجين، حشوات، سمبوسة...)' : 'الخلطات السرية')); ?></div>
            <div class="fcards">
                <?php foreach ($g as $x): ?>
                    <a class="fcard k-<?php echo $k; ?>" href="production.php?tab=run&f=<?php echo (int)$x['id']; ?>">
                        <span class="em"><?php echo $kd['emoji']; ?></span><b><?php echo invl_h($x['name']); ?></b>
                        <small>← <?php echo invl_h($stores[$x['output_store']]['short'] ?? ''); ?><?php echo (float)$x['shelf_hours'] > 0 ? ' · ⏰ ' . invm_fmt((float)$x['shelf_hours']) . ' س' : ''; ?></small>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endforeach;
    endif;
    invl_foot();
    exit;
endif;

// ======== التركيبات ========
if ($tab === 'formulas' || ($tab === 'blends' && isset($_GET['edit']))):
    $edit = (string)($_GET['edit'] ?? '');
    $allItems = $pdo->query("SELECT id, name_ar, base_unit FROM inv_items WHERE is_active = 1 ORDER BY name_ar")->fetchAll(PDO::FETCH_ASSOC);
    $unitsJs = []; foreach ($allItems as $it) $unitsJs[$it['name_ar']] = $it['base_unit'];
    if ($edit !== ''):
        $f = $edit === 'new' ? null : invp_formula($pdo, intval($edit));
        if ($f && !pr_can_formula($f, $canSecret)) $f = null;
        $kind = $f['kind'] ?? (isset($kinds[$_GET['kind'] ?? '']) ? $_GET['kind'] : 'tea');
        if ($kind === 'blend' && !$canSecret) $kind = 'batch';
        $lines = $f['lines'] ?? [];
        while (count($lines) < 4) $lines[] = ['name_ar' => '', 'qty' => '', 'from_store' => 'kitchen_fluid', 'base_unit' => ''];
        $outM = $f ? invm_get($pdo, (int)$f['output_item_id']) : null;
        ?>
        <a href="production.php?tab=<?php echo $kind === 'blend' ? 'blends' : 'formulas'; ?>" class="btn btn-light btn-sm" style="margin-bottom:10px;">→ رجوع</a>
        <form method="post" class="card" id="fForm">
            <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>">
            <input type="hidden" name="act" value="save_formula">
            <input type="hidden" name="formula_id" value="<?php echo (int)($f['id'] ?? 0); ?>">
            <div class="card-title"><?php echo $f ? '✏️ تعديل تركيبة' : '➕ تركيبة جديدة'; ?></div>
            <div class="fgrid">
                <div class="fg"><label>النوع</label>
                    <select class="inp" name="kind" id="fKind">
                        <?php foreach ($kinds as $k => $kd): if ($k === 'blend' && !$canSecret) continue; ?>
                            <option value="<?php echo $k; ?>" data-store="<?php echo $kd['store']; ?>"<?php echo $k === $kind ? ' selected' : ''; ?>><?php echo $kd['emoji'] . ' ' . $kd['label']; ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="fg"><label>اسم التركيبة (يظهر للموظف)</label><input class="inp" name="name" value="<?php echo invl_h($f['name'] ?? ''); ?>" placeholder="مثل: شاي كرك"></div>
                <div class="fg"><label>الصنف الناتج (بطاقة صنف)</label><input class="inp" name="output_name" id="outName" list="itemsList" required value="<?php echo invl_h($outM['name_ar'] ?? ''); ?>" placeholder="مثل: شاي كرك جاهز"></div>
                <div class="fg"><label>وحدة الصنف الناتج <span class="muted" id="outUnitHint"></span></label>
                    <select class="inp" name="new_unit" id="newUnit"><?php foreach (invm_base_units() as $u): ?><option<?php echo ($outM['base_unit'] ?? '') === $u ? ' selected' : ''; ?>><?php echo invl_h($u); ?></option><?php endforeach; ?></select>
                    <small class="muted">تُستخدم فقط إن كان الصنف جديداً</small></div>
                <div class="fg"><label>يدخل في مخزن</label>
                    <select class="inp" name="output_store" id="outStore"><?php foreach ($stores as $k => $s): ?><option value="<?php echo $k; ?>"<?php echo ($f['output_store'] ?? $kinds[$kind]['store']) === $k ? ' selected' : ''; ?>><?php echo $s['emoji'] . ' ' . invl_h($s['label']); ?></option><?php endforeach; ?></select></div>
                <div class="fg" id="yieldBox"><label>الكمية الناتجة من هذه المكونات <span class="muted outU"></span></label><input class="inp" name="yield_qty" inputmode="decimal" value="<?php echo invm_num((float)($f['yield_qty'] ?? 1)); ?>"></div>
                <div class="fg" id="blendBox"><label>&nbsp;</label><label style="color:var(--text);"><input type="checkbox" name="uses_blend" value="1"<?php echo !$f || (int)($f['uses_blend'] ?? 0) === 1 ? ' checked' : ''; ?>> يختار الموظف الخلطة السرية (الكمية من «جرام لكل لتر» للخلطة)</label></div>
                <div class="fg"><label>⏰ مدة الصلاحية بالساعات (0 = بلا صلاحية)</label>
                    <input class="inp" name="shelf_hours" inputmode="decimal" value="<?php echo invm_num((float)($outM['shelf_hours'] ?? 0)); ?>"<?php echo $isExec ? '' : ' disabled'; ?>>
                    <?php if (!$isExec): ?><small class="muted">يحددها المدير التنفيذي</small><?php endif; ?></div>
                <div class="fg" id="gplBox"><label>جرام من الخلطة لكل 1 لتر شاي</label><input class="inp" name="g_per_liter" inputmode="decimal" value="<?php echo invm_num((float)($outM['g_per_liter'] ?? 0)); ?>"></div>
            </div>
            <p class="muted" id="teaHint" style="margin:10px 0 0;">🫖 مكونات الشاي تُكتب <b>لكل 1 لتر</b> (سكر، حليب سائل، ماء مشترى...). الخلطة تُحسب تلقائياً من الخلطة التي يختارها الموظف.</p>
            <div class="tbl-wrap" style="margin-top:12px;">
                <table class="tbl tbl-stack" id="lTbl">
                    <thead><tr><th>المكوّن</th><th>الكمية <span id="perLbl"></span></th><th>الوحدة</th><th>يُصرف من</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($lines as $l): ?>
                        <tr><td><input class="inp li" name="l_item[]" list="itemsList" placeholder="اسم المكوّن" value="<?php echo invl_h($l['name_ar']); ?>"></td>
                            <td data-l="الكمية"><input class="inp" name="l_qty[]" inputmode="decimal" value="<?php echo $l['qty'] === '' ? '' : invm_num((float)$l['qty']); ?>" ></td>
                            <td class="muted lu" data-l="الوحدة"><?php echo invl_h($l['base_unit']); ?></td>
                            <td data-l="يُصرف من"><select class="inp" name="l_store[]"><?php foreach ($stores as $k => $s): ?><option value="<?php echo $k; ?>"<?php echo $l['from_store'] === $k ? ' selected' : ''; ?>><?php echo $s['emoji'] . ' ' . invl_h($s['short']); ?></option><?php endforeach; ?></select></td>
                            <td class="x-cell"><button type="button" class="btn btn-light btn-sm" onclick="this.closest('tr').remove()">✕</button></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn btn-light btn-sm" style="margin-top:8px;" onclick="addRow()">+ مكوّن</button>
            <div class="fgrid" style="margin-top:12px;">
                <div class="fg"><label>ملاحظة</label><input class="inp" name="note" value="<?php echo invl_h($f['note'] ?? ''); ?>"></div>
                <?php if ($f): ?><div class="fg"><label>&nbsp;</label><label style="color:var(--text);"><input type="checkbox" name="is_active" value="1"<?php echo (int)$f['is_active'] === 1 ? ' checked' : ''; ?>> التركيبة مفعّلة</label></div><?php endif; ?>
            </div>
            <div style="margin-top:14px;"><button class="btn btn-green">💾 حفظ التركيبة</button></div>
        </form>
        <datalist id="itemsList"><?php foreach ($allItems as $it): ?><option value="<?php echo invl_h($it['name_ar']); ?>"><?php endforeach; ?></datalist>
        <?php
        $js = 'var U=' . json_encode($unitsJs, JSON_UNESCAPED_UNICODE) . ';' . <<<'JS'
var kSel=document.getElementById('fKind');
function sync(){var k=kSel.value;
  document.getElementById('yieldBox').style.display=k==='tea'?'none':'';
  document.getElementById('blendBox').style.display=k==='tea'?'':'none';
  document.getElementById('teaHint').style.display=k==='tea'?'':'none';
  document.getElementById('gplBox').style.display=k==='blend'?'':'none';
  document.getElementById('perLbl').textContent=k==='tea'?'(لكل 1 لتر)':'';}
kSel.addEventListener('change',function(){var o=kSel.selectedOptions[0]; document.getElementById('outStore').value=o.dataset.store; sync();});
function unitOf(inp){var u=U[inp.value.trim()]||''; var c=inp.closest('tr'); if(c&&c.querySelector('.lu')) c.querySelector('.lu').textContent=u||(inp.value.trim()?'⚠️ غير موجود':'');}
document.addEventListener('input',function(e){if(e.target.classList.contains('li')) unitOf(e.target);});
var on=document.getElementById('outName'); function outU(){var u=U[on.value.trim()]; document.getElementById('outUnitHint').textContent=u?'(الحالية: '+u+')':(on.value.trim()?'(صنف جديد)':''); document.getElementById('newUnit').disabled=!!u; document.querySelectorAll('.outU').forEach(function(s){s.textContent=u?'('+u+')':'';});}
on.addEventListener('input',outU); outU();
function addRow(){var tb=document.querySelector('#lTbl tbody'); var r=tb.rows[0].cloneNode(true); r.querySelectorAll('input').forEach(function(i){i.value='';}); r.querySelector('.lu').textContent=''; tb.appendChild(r);}
sync();
JS;
        invl_foot($js);
        exit;
    endif;
    $fs = invp_formulas($pdo, false, false);
    ?>
    <div class="card">
        <div class="card-title">📋 تركيبات الإنتاج
            <span style="margin-inline-start:auto; display:flex; gap:6px;">
                <a class="btn btn-green btn-sm" href="production.php?tab=formulas&edit=new&kind=tea">+ شاي</a>
                <a class="btn btn-green btn-sm" href="production.php?tab=formulas&edit=new&kind=batch">+ دفعة</a>
            </span></div>
        <p class="muted" style="margin-bottom:10px;">التركيبة تحدد ماذا يُصرف من المخازن وماذا يدخل عند التحضير. الموظف يرى المقترح ويعدّله. (الخلطات السرية في تبويبها.)</p>
        <?php if (!$fs): ?><p class="muted">لا توجد تركيبات بعد.</p><?php else: ?>
        <div class="tbl-wrap"><table class="tbl">
            <thead><tr><th>التركيبة</th><th>النوع</th><th>الناتج</th><th>يدخل في</th><th>المكونات</th><th>تكلفة تقديرية</th><th>الصلاحية</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($fs as $x): $full = invp_formula($pdo, (int)$x['id']); $cost = invp_recipe_cost($pdo, $branchId, $full['lines']); $per = $x['kind'] === 'tea' ? 'لتر' : $x['output_unit']; $div = $x['kind'] === 'tea' ? 1 : max(0.000001, (float)$x['yield_qty']); ?>
                <tr<?php echo (int)$x['is_active'] !== 1 ? ' style="opacity:.5"' : ''; ?>>
                    <td><b><?php echo invl_h($x['name']); ?></b><?php echo (int)$x['is_active'] !== 1 ? ' <span class="badge">موقوفة</span>' : ''; ?></td>
                    <td><?php echo $kinds[$x['kind']]['emoji'] . ' ' . $kinds[$x['kind']]['short']; ?></td>
                    <td><?php echo invl_h($x['output_name']); ?> <span class="muted"><?php echo $x['kind'] === 'tea' ? '(لكل لتر)' : '× ' . invm_fmt((float)$x['yield_qty']) . ' ' . invl_h($x['output_unit']); ?></span></td>
                    <td><?php echo $stores[$x['output_store']]['emoji'] . ' ' . invl_h($stores[$x['output_store']]['short']); ?></td>
                    <td class="num"><?php echo (int)$x['n_lines']; ?><?php echo (int)$x['uses_blend'] ? ' + 🔒' : ''; ?></td>
                    <td class="num"><?php echo number_format($cost / $div, 3); ?> <span class="muted">/ <?php echo invl_h($per); ?><?php echo (int)$x['uses_blend'] ? ' + الخلطة' : ''; ?></span></td>
                    <td><?php echo (float)$x['shelf_hours'] > 0 ? '⏰ ' . invm_fmt((float)$x['shelf_hours']) . ' س' : '<span class="muted">—</span>'; ?></td>
                    <td><a class="btn btn-light btn-sm" href="production.php?tab=formulas&edit=<?php echo (int)$x['id']; ?>">تعديل</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </div>
    <?php
    invl_foot();
    exit;
endif;

// ======== الخلطات السرية ========
if ($tab === 'blends'):
    $blends = $pdo->query("SELECT m.*, (SELECT SUM(i.quantity) FROM inventory i WHERE i.master_id = m.id AND i.branch_id = " . (int)$branchId . ") stock FROM inv_items m WHERE m.is_blend = 1 ORDER BY m.name_ar")->fetchAll(PDO::FETCH_ASSOC);
    $bf = array_filter(invp_formulas($pdo, true, false), fn($x) => $x['kind'] === 'blend');
    $allItems = $pdo->query("SELECT name_ar FROM inv_items WHERE is_active = 1 AND is_blend = 0 ORDER BY name_ar")->fetchAll(PDO::FETCH_COLUMN);
    ?>
    <div class="alert alert-info">🔒 هذه الصفحة لا يراها موظفو المطبخ. هم يرون اسم الخلطة وكميتها لكل لتر فقط، لا مكوناتها.</div>
    <form method="post" class="card">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="save_blends">
        <div class="card-title">🫙 الخلطات وكميتها لكل لتر</div>
        <?php if (!$blends): ?><p class="muted">لا توجد خلطات بعد. أنشئ تركيبة خلطة أدناه، أو علّم صنفاً موجوداً كخلطة.</p><?php else: ?>
        <div class="tbl-wrap"><table class="tbl">
            <thead><tr><th>الخلطة</th><th>الرصيد في الفرع</th><th>جرام لكل 1 لتر شاي</th><th></th></tr></thead>
            <tbody><?php foreach ($blends as $b): ?>
                <tr><td><b><?php echo invl_h($b['name_ar']); ?></b></td>
                    <td class="num"><?php echo pr_fmt((float)$b['stock'], $b['base_unit']); ?></td>
                    <td><input class="inp" name="gpl[<?php echo (int)$b['id']; ?>]" inputmode="decimal" value="<?php echo invm_num((float)$b['g_per_liter']); ?>" style="max-width:110px;"></td>
                    <td><button class="btn btn-light btn-sm" form="unb<?php echo (int)$b['id']; ?>">إزالة من الخلطات</button></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <div style="margin-top:10px;"><button class="btn btn-green btn-sm">💾 حفظ</button></div>
        <?php endif; ?>
    </form>
    <?php foreach ($blends as $b): ?><form method="post" id="unb<?php echo (int)$b['id']; ?>" onsubmit="return confirm('إزالة الصنف من قائمة الخلطات؟')"><input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="unmark_blend"><input type="hidden" name="item_id" value="<?php echo (int)$b['id']; ?>"></form><?php endforeach; ?>
    <div class="card">
        <div class="card-title">🧪 تركيبات الخلطات <a class="btn btn-green btn-sm" style="margin-inline-start:auto;" href="production.php?tab=blends&edit=new&kind=blend">+ تركيبة خلطة</a></div>
        <?php if (!$bf): ?><p class="muted">لا توجد تركيبات خلطات.</p><?php else: ?>
        <div class="tbl-wrap"><table class="tbl"><thead><tr><th>التركيبة</th><th>الناتج</th><th>المكونات</th><th></th></tr></thead><tbody>
        <?php foreach ($bf as $x): $full = invp_formula($pdo, (int)$x['id']); ?>
            <tr><td><b><?php echo invl_h($x['name']); ?></b></td><td><?php echo invm_fmt((float)$x['yield_qty']) . ' ' . invl_h($x['output_unit']) . ' ' . invl_h($x['output_name']); ?></td>
                <td class="muted"><?php echo invl_h(implode('، ', array_map(fn($l) => $l['name_ar'] . ' ' . invm_fmt((float)$l['qty']) . ' ' . $l['base_unit'], $full['lines']))); ?></td>
                <td style="white-space:nowrap;"><a class="btn btn-light btn-sm" href="production.php?tab=blends&edit=<?php echo (int)$x['id']; ?>">تعديل</a> <a class="btn btn-green btn-sm" href="production.php?tab=run&f=<?php echo (int)$x['id']; ?>">تحضير</a></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </div>
    <form method="post" class="card">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="mark_blend">
        <div class="card-title">➕ صنف موجود كخلطة (مشترى جاهزاً مثلاً)</div>
        <div class="fgrid" style="align-items:end;">
            <div class="fg"><label>الصنف</label><input class="inp" name="item_name" list="allIt" required></div>
            <div class="fg"><label>جرام لكل 1 لتر</label><input class="inp" name="g_per_liter" inputmode="decimal" value="0"></div>
            <div class="fg"><button class="btn btn-green">إضافة</button></div>
        </div>
        <datalist id="allIt"><?php foreach ($allItems as $n): ?><option value="<?php echo invl_h($n); ?>"><?php endforeach; ?></datalist>
    </form>
    <?php
    invl_foot();
    exit;
endif;

// ======== السجل ========
$s = $pdo->prepare("SELECT p.*, f.name fname, m.name_ar out_name, bm.name_ar blend_name, u.full_name FROM inv_productions p
                    LEFT JOIN inv_formulas f ON f.id = p.formula_id LEFT JOIN inv_items m ON m.id = p.output_item_id
                    LEFT JOIN inv_items bm ON bm.id = p.blend_item_id LEFT JOIN users u ON u.id = p.created_by
                    WHERE p.branch_id = ? ORDER BY p.id DESC LIMIT 100");
$s->execute([$branchId]);
$rows = $s->fetchAll(PDO::FETCH_ASSOC);
$lq = $pdo->prepare("SELECT l.*, m.name_ar, m.is_blend FROM inv_production_lines l JOIN inv_items m ON m.id = l.item_id WHERE l.production_id = ? ORDER BY l.id");
?>
<div class="card">
    <div class="card-title">🧾 سجل الإنتاج (آخر 100)</div>
    <?php if (!$rows): ?><p class="muted">لا يوجد إنتاج بعد.</p><?php else: ?>
    <div class="tbl-wrap"><table class="tbl">
        <thead><tr><th>الوقت</th><th>السند</th><th>التركيبة</th><th>الناتج</th><th>التكلفة</th><th>بواسطة</th><th>المكونات (المقترح ← الفعلي)</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $secret = $r['kind'] === 'blend' && !$canSecret; $voided = (string)($r['void_status'] ?? '') !== ''; ?>
            <tr style="<?php echo $voided ? 'opacity:.6;' : ''; ?>">
                <td class="num" style="white-space:nowrap;"><?php echo date('m-d H:i', strtotime($r['created_at'])); ?></td>
                <td class="num"><?php echo invl_h($r['voucher_no']); ?></td>
                <td><?php echo ($kinds[$r['kind']]['emoji'] ?? '') . ' ' . invl_h($r['fname'] ?? '—'); ?><?php echo $r['blend_name'] ? '<br><span class="muted">🔒 ' . invl_h($r['blend_name']) . '</span>' : ''; ?></td>
                <td><?php echo pr_fmt((float)$r['output_qty'], $r['unit']) . ' <span class="muted">' . invl_h($r['out_name'] ?? '') . '</span>'; ?></td>
                <td class="num"><?php echo number_format((float)$r['total_cost'], 3); ?></td>
                <td><?php echo invl_h($r['full_name'] ?? ''); ?></td>
                <td class="muted" style="font-size:11.5px;"><?php
                    if ($secret) echo '🔒 مكونات سرية';
                    else { $lq->execute([(int)$r['id']]); $parts = [];
                        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $l) {
                            $d = abs((float)$l['qty'] - (float)$l['suggested_qty']) > 0.0005;
                            $parts[] = invl_h($l['name_ar']) . ' ' . ($d ? '<s>' . invm_fmt((float)$l['suggested_qty']) . '</s> <b style="color:#92400E">' . invm_fmt((float)$l['qty']) . '</b>' : invm_fmt((float)$l['qty'])) . ' ' . invl_h($l['unit']);
                        }
                        echo implode(' · ', $parts); } ?></td>
                <td style="min-width:120px;">
                    <?php if ($voided): ?><span class="pill" style="background:#FEE2E2;color:#991B1B;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:800;">مُلغى</span>
                        <div class="muted" style="font-size:11px;"><?php echo invl_h($r['void_reason']); ?><?php echo (float)($r['void_ratio'] ?? 1) < 0.9995 ? ' · أُعيد ' . round((float)$r['void_ratio'] * 100) . '٪' : ''; ?></div>
                    <?php elseif ($isMgr && !$secret): ?>
                        <form method="post" onsubmit="var x=prompt('سبب إلغاء التحضير؟\nيُسحب المتبقي من الناتج وتُعاد المكونات للمخزون (ما بيع لا يُعاد).'); if(!x||!x.trim()) return false; this.reason.value=x; return true;">
                            <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="void_production"><input type="hidden" name="production_id" value="<?php echo (int)$r['id']; ?>"><input type="hidden" name="reason" value="">
                            <button class="btn btn-ghost-red btn-sm">↩️ إلغاء التحضير</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
</div>
<?php
invl_foot();
