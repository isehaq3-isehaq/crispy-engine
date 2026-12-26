<?php
// inventory_items.php
// 🗂️ بطاقات الأصناف الموحّدة: صنف واحد لكل مادة، بوحداته وأسماء موردينه وأرصدته في المخازن الستة، مع دمج المكرر.

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('inventory_items'))) {
    header('Location: login.php'); exit;
}
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_master_lib.php';
require_once __DIR__ . '/inv_layout.php';

$role    = $_SESSION['role'] ?? '';
$uid     = intval($_SESSION['user_id']);
$isExec  = $role === 'executive';
$canMerge = $isExec;
$csrf    = invl_csrf();
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');

try { invm_ensure($pdo); } catch (\Throwable $e) { error_log('invm_ensure: ' . $e->getMessage()); exit('تعذر تهيئة بطاقات الأصناف.'); }
[$branchId, $branches] = invl_branch($pdo);
$stores = inv_store_types();
$cats   = ['food' => 'مواد غذائية', 'packaging' => 'أوعية وتغليف', 'ready_to_sell' => 'جاهز للبيع', 'cleaning' => 'تنظيف وتشغيل', 'external' => 'مشتريات خارجية'];

// ---------------- الإجراءات ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $act  = (string)($_POST['act'] ?? '');
    $back = 'inventory_items.php' . (isset($_POST['back']) ? (string)$_POST['back'] : '');
    try {
        switch ($act) {
            case 'create':
                $nid = invm_create($pdo, $_POST);
                invl_flash('ok', '✅ تم إنشاء بطاقة الصنف «' . trim($_POST['name_ar']) . '».');
                $back = 'inventory_items.php?id=' . $nid;
                break;
            case 'update':
                invm_update($pdo, intval($_POST['id']), $_POST + ['is_active' => isset($_POST['is_active']) ? 1 : 0], $uid);
                invl_flash('ok', '✅ تم حفظ بطاقة الصنف.');
                break;
            case 'add_unit':
                $un = trim((string)($_POST['unit_name'] ?? '')); $uf = (float)($_POST['factor'] ?? 0);
                if ($un === '' || $uf <= 0) throw new RuntimeException('اكتب اسم الوحدة ومعاملاً أكبر من صفر.');
                $pdo->prepare("INSERT INTO inv_item_units (item_id, unit_name, factor) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE factor = VALUES(factor)")->execute([intval($_POST['id']), mb_substr($un, 0, 60), $uf]);
                invl_flash('ok', '✅ تمت إضافة الوحدة «' . $un . '».');
                break;
            case 'del_unit':
                $pdo->prepare("DELETE FROM inv_item_units WHERE id = ? AND item_id = ?")->execute([intval($_POST['unit_id']), intval($_POST['id'])]);
                invl_flash('ok', 'تم حذف الوحدة.');
                break;
            case 'add_alias':
                $al = trim((string)($_POST['alias'] ?? '')); $af = (float)($_POST['factor'] ?? 0);
                if ($al === '' || $af <= 0) throw new RuntimeException('اكتب الاسم كما يرد في فاتورة المورد ومعاملاً أكبر من صفر.');
                $ex = invm_resolve($pdo, $al);
                if ($ex && $ex['source'] === 'alias' && (int)$ex['item']['id'] !== intval($_POST['id'])) throw new RuntimeException('هذا الاسم مرتبط حالياً بصنف «' . $ex['item']['name_ar'] . '». احذفه من هناك أولاً.');
                invm_add_alias($pdo, intval($_POST['id']), $al, trim((string)($_POST['purchase_unit'] ?? 'قطعة')), $af, trim((string)($_POST['supplier'] ?? '')));
                invl_flash('ok', '✅ تم ربط «' . $al . '» بالصنف.');
                break;
            case 'del_alias':
                $pdo->prepare("DELETE FROM inv_item_aliases WHERE id = ? AND item_id = ?")->execute([intval($_POST['alias_id']), intval($_POST['id'])]);
                invl_flash('ok', 'تم فك ارتباط اسم المورد.');
                break;
            case 'merge':
                if (!$canMerge) throw new RuntimeException('🔐 دمج الأصناف للمدير التنفيذي فقط، لأنه يؤثر على كل الفروع.');
                $src = intval($_POST['id']); $dst = invm_by_name($pdo, (string)($_POST['target'] ?? ''));
                if (!$dst) throw new RuntimeException('اختر الصنف الذي تريد الدمج فيه من القائمة.');
                $sName = invm_get($pdo, $src)['name_ar'] ?? '';
                invm_merge($pdo, $src, (int)$dst['id'], (float)($_POST['factor'] ?? 0), $uid);
                invl_flash('ok', '🔗 تم دمج «' . $sName . '» في «' . $dst['name_ar'] . '» ونقل الأرصدة والوصفات والمنتجات المرتبطة.');
                $back = 'inventory_items.php?id=' . (int)$dst['id'];
                break;
            case 'merge_group':
                if (!$canMerge) throw new RuntimeException('🔐 دمج الأصناف للمدير التنفيذي فقط، لأنه يؤثر على كل الفروع.');
                $keep = intval($_POST['keep'] ?? 0);
                $ids = array_map('intval', (array)($_POST['ids'] ?? []));
                if (!$keep || !in_array($keep, $ids, true)) throw new RuntimeException('اختر الصنف الذي يبقى.');
                $pdo->beginTransaction();
                $n = 0;
                foreach ($ids as $sid) {
                    if ($sid === $keep) continue;
                    $f = (float)($_POST['factor'][$sid] ?? 0);
                    if ($f <= 0) throw new RuntimeException('اكتب معامل التحويل لكل صنف يُدمج.');
                    invm_merge($pdo, $sid, $keep, $f, $uid); $n++;
                }
                $newName = trim((string)($_POST['new_name'] ?? ''));
                $k = invm_get($pdo, $keep);
                if ($newName !== '' && $newName !== $k['name_ar']) invm_update($pdo, $keep, ['name_ar' => $newName] + $k, $uid);
                $pdo->commit();
                invl_flash('ok', '🔗 تم دمج ' . $n . ' صنف في «' . ($newName ?: $k['name_ar']) . '».');
                $back = 'inventory_items.php?tab=dups';
                break;
            case 'not_dup':
                $ids = array_map('intval', (array)($_POST['ids'] ?? []));
                $cur = [];
                try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'invm_not_dup'")->fetchColumn(); $cur = (array)json_decode((string)$v, true); } catch (\Throwable $e) {}
                foreach ($ids as $a) foreach ($ids as $b) if ($a < $b) $cur[] = $a . '-' . $b;
                $cur = array_values(array_unique($cur));
                $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('invm_not_dup', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([json_encode($cur)]);
                invl_flash('ok', 'تم إخفاء المجموعة، لن تُقترح كأصناف مكررة مرة أخرى.');
                $back = 'inventory_items.php?tab=dups';
                break;
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر تنفيذ العملية، لم يتغير شيء.';
        if (!($e instanceof RuntimeException)) error_log('inventory_items ' . $act . ': ' . $e->getMessage());
        invl_flash('err', $msg);
    }
    header('Location: ' . $back); exit;
}

// ---------------- البيانات ----------------
$tab = (string)($_GET['tab'] ?? 'list');
$viewId = intval($_GET['id'] ?? 0);
$items = $pdo->query("SELECT m.*, (SELECT COUNT(*) FROM inv_item_aliases a WHERE a.item_id = m.id) alias_count FROM inv_items m ORDER BY m.is_active DESC, m.name_ar")->fetchAll(PDO::FETCH_ASSOC);
$byId = [];
foreach ($items as $it) { $it['stores'] = []; $it['value'] = 0; $it['total'] = 0; $it['neg'] = false; $it['nocost'] = false; $it['units_mix'] = false; $byId[(int)$it['id']] = $it; }
$st = $pdo->prepare("SELECT id, master_id, inventory_type, quantity, avg_unit_cost, unit FROM inventory WHERE branch_id = ? AND master_id IS NOT NULL");
$st->execute([$branchId]);
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $m = (int)$r['master_id']; if (!isset($byId[$m])) continue;
    $q = (float)$r['quantity']; $c = (float)$r['avg_unit_cost'];
    $byId[$m]['stores'][$r['inventory_type']] = ($byId[$m]['stores'][$r['inventory_type']] ?? 0) + $q;
    $byId[$m]['total'] += $q;
    if ($q > 0) $byId[$m]['value'] += $q * $c;
    if ($q < -0.0005) $byId[$m]['neg'] = true;
    if ($q > 0.0005 && $c <= 0) $byId[$m]['nocost'] = true;
    if ($r['unit'] !== $byId[$m]['base_unit']) $byId[$m]['units_mix'] = true;
}
$dupGroups = invm_duplicate_groups($pdo);
$kpi = ['items' => 0, 'value' => 0, 'neg' => 0, 'nocost' => 0, 'low' => 0];
foreach ($byId as $it) {
    if (!$it['is_active']) continue;
    $kpi['items']++; $kpi['value'] += $it['value'];
    if ($it['neg']) $kpi['neg']++;
    if ($it['nocost']) $kpi['nocost']++;
    if ((float)$it['min_limit'] > 0 && $it['total'] < (float)$it['min_limit']) $kpi['low']++;
}
$allNames = array_map(fn($i) => $i['name_ar'], array_filter($items, fn($i) => $i['is_active']));
$unitsJs = json_encode(array_column($items, 'base_unit', 'name_ar'), JSON_UNESCAPED_UNICODE);

$css = '
.it-list { background:#fff; border-radius:18px; box-shadow:var(--shadow); overflow:hidden; }
.it-row { display:grid; grid-template-columns:40px minmax(0,1fr) auto; gap:12px; align-items:center; padding:12px 14px; text-decoration:none; color:inherit; border-bottom:1px solid #F2EEE7; }
.it-row:last-child { border-bottom:none; }
.it-row:active { background:#FAF7F2; }
.it-row.inactive { opacity:.5; }
.it-ic { width:40px; height:40px; border-radius:12px; display:grid; place-items:center; font-size:19px; background:#F1ECE4; }
.it-ic.c-food { background:#E8F5EE; } .it-ic.c-packaging { background:#EFEAFE; } .it-ic.c-ready_to_sell { background:#FEF3DC; }
.it-main { min-width:0; }
.it-nm { display:block; font-size:14px; font-weight:700; color:var(--ink); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.it-sub { display:flex; gap:5px; margin-top:4px; overflow:hidden; flex-wrap:nowrap; align-items:center; }
.chip { font-size:11px; background:#F5F1EA; color:#4B4F5B; border-radius:999px; padding:2px 8px; white-space:nowrap; font-weight:600; }
.chip.neg { background:#FDE8E8; color:#B42318; font-weight:700; }
.dot { width:7px; height:7px; border-radius:50%; display:inline-block; flex:0 0 7px; }
.dot.red { background:#E5484D; } .dot.orange { background:#F5A524; }
.it-end { text-align:left; white-space:nowrap; }
.it-end b { display:block; font-size:14.5px; font-weight:800; color:var(--ink); }
.it-end b.neg { color:#B42318; }
.it-end small { display:block; font-size:11px; color:var(--muted); }
.toolbar { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:12px; }
.toolbar #q { grid-column:1 / -1; }
@media (min-width: 900px) { .toolbar { grid-template-columns: 2fr 1fr 1fr; } .toolbar #q { grid-column:auto; } }
.bal-grid { display:grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap:8px; }
.bal { border-radius:14px; padding:11px 12px; background:var(--fill); }
.bal small { display:block; color:var(--muted); font-size:11px; font-weight:700; } .bal strong { font-size:15px; }
.bal.neg strong { color: var(--red); }
.row-flex { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; }
.dup-group { background:#fff; box-shadow:var(--shadow); border-right:4px solid #F5A524; border-radius:18px; padding:14px; margin-bottom:12px; }
.dup-item { display:grid; grid-template-columns: 26px 1fr 170px; gap:8px; align-items:center; padding:7px 0; border-bottom:1px dashed #FDE68A; }
.dup-item:last-of-type { border-bottom:none; }
@media (max-width: 600px) { .dup-item { grid-template-columns: 26px 1fr; } .dup-item .dup-f { grid-column: 2; } }
.hint { font-size:11.5px; color:var(--muted); margin-top:4px; line-height:1.6; }
';
$right = invl_branch_switcher($branchId, $branches, 'inventory_items.php' . ($viewId ? '?id=' . $viewId : ($tab !== 'list' ? '?tab=' . $tab : ''))) .
    '<a class="btn btn-light btn-sm" href="stock_count.php"><i class="bi bi-clipboard-check"></i> الجرد</a>';
invl_head('بطاقات الأصناف', '📍 ' . invl_h($branches[$branchId] ?? '') . ' · صنف واحد لكل مادة مهما تعددت أسماء الموردين', $css, $right);
echo invl_flash_html();
?>
<div class="tabs">
    <a class="tab <?php echo !$viewId && $tab === 'list' ? 'active' : ''; ?>" href="inventory_items.php"><i class="bi bi-grid-3x3-gap"></i> كل الأصناف</a>
    <a class="tab <?php echo !$viewId && $tab === 'dups' ? 'active' : ''; ?>" href="inventory_items.php?tab=dups"><i class="bi bi-intersect"></i> أصناف مكررة <?php if ($dupGroups): ?><span class="badge b-orange"><?php echo count($dupGroups); ?></span><?php endif; ?></a>
    <a class="tab <?php echo !$viewId && $tab === 'new' ? 'active' : ''; ?>" href="inventory_items.php?tab=new"><i class="bi bi-plus-lg"></i> صنف جديد</a>
    <?php if ($viewId && isset($byId[$viewId])): ?><span class="tab active"><i class="bi bi-card-text"></i> <?php echo invl_h($byId[$viewId]['name_ar']); ?></span><?php endif; ?>
</div>

<?php if ($viewId && isset($byId[$viewId])):
    $it = $byId[$viewId];
    $bal = invm_balances($pdo, $viewId);
    $units = $pdo->prepare("SELECT * FROM inv_item_units WHERE item_id = ? ORDER BY factor"); $units->execute([$viewId]); $units = $units->fetchAll(PDO::FETCH_ASSOC);
    $aliases = $pdo->prepare("SELECT * FROM inv_item_aliases WHERE item_id = ? ORDER BY created_at DESC"); $aliases->execute([$viewId]); $aliases = $aliases->fetchAll(PDO::FETCH_ASSOC);
    $rowIds = []; foreach ($bal as $bs) foreach ($bs as $r) $rowIds[] = (int)$r['id'];
    $uses = []; foreach ($rowIds as $rid) foreach (inv_item_usage($pdo, $branchId, $rid) as $u) $uses[$u] = true;
    try { // 🍳 الوصفات وتركيبات الإنتاج الجديدة (على مستوى البطاقة)
        $q = $pdo->prepare("SELECT DISTINCT sp.name_ar FROM inv_product_recipes r JOIN system_products sp ON sp.id = r.product_id WHERE r.item_id = ?"); $q->execute([$viewId]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) $uses['وصفة منتج «' . $n . '»'] = true;
        $q = $pdo->prepare("SELECT DISTINCT f.name, f.kind FROM inv_formula_lines l JOIN inv_formulas f ON f.id = l.formula_id WHERE l.item_id = ?"); $q->execute([$viewId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['kind'] !== 'blend' || in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true)) $uses['مكوّن في تركيبة «' . $r['name'] . '»'] = true;
        $q = $pdo->prepare("SELECT name FROM inv_formulas WHERE output_item_id = ?"); $q->execute([$viewId]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) $uses['ناتج تركيبة «' . $n . '»'] = true;
    } catch (\Throwable $e) {}
    $moves = [];
    if ($rowIds) {
        $in = implode(',', array_map('intval', $rowIds));
        $moves = $pdo->query("SELECT * FROM inventory_movements WHERE item_id IN ($in) ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
    }
    $mt = inv_movement_types();
?>
    <div class="card">
        <div class="card-title"><i class="bi bi-card-text"></i> بيانات الصنف</div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="update"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>">
            <div class="fgrid">
                <div class="fg"><label>الاسم بالعربي</label><input class="inp" name="name_ar" value="<?php echo invl_h($it['name_ar']); ?>" required maxlength="150"></div>
                <div class="fg"><label>الاسم بالإنجليزي (للإشعارات بلغات أخرى)</label><input class="inp" name="name_en" value="<?php echo invl_h($it['name_en']); ?>" maxlength="150" dir="ltr"></div>
                <div class="fg"><label>وحدة الصرف (يُحفظ بها الرصيد)</label>
                    <select class="inp" name="base_unit"><?php foreach (array_unique(array_merge(invm_base_units(), [$it['base_unit']])) as $u): ?><option <?php echo $u === $it['base_unit'] ? 'selected' : ''; ?>><?php echo invl_h($u); ?></option><?php endforeach; ?></select></div>
                <div class="fg"><label>التصنيف</label>
                    <select class="inp" name="category"><?php foreach ($cats as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $k === $it['category'] ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
                <div class="fg"><label>الحد الأدنى للتنبيه (<?php echo invl_h($it['base_unit']); ?>)</label><input class="inp num" type="number" step="0.001" min="0" name="min_limit" value="<?php echo invm_num((float)$it['min_limit']); ?>"></div>
                <div class="fg"><label>ملاحظة</label><input class="inp" name="note" value="<?php echo invl_h($it['note']); ?>" maxlength="255"></div>
            </div>
            <div class="row-flex" style="margin-top:12px; justify-content:space-between;">
                <label style="font-size:13px; font-weight:700;"><input type="checkbox" name="is_active" value="1" <?php echo $it['is_active'] ? 'checked' : ''; ?>> صنف نشط</label>
                <button class="btn btn-green"><i class="bi bi-check2"></i> حفظ البطاقة</button>
            </div>
            <?php if ($it['units_mix']): ?><div class="alert alert-error" style="margin-top:10px;">⚠️ بعض أسطر هذا الصنف مسجّلة بوحدة غير «<?php echo invl_h($it['base_unit']); ?>». احفظ البطاقة لتوحيد الوحدة، وراجع الرصيد بالجرد.</div><?php endif; ?>
        </form>
    </div>

    <div class="card">
        <div class="card-title"><i class="bi bi-boxes"></i> الأرصدة في المخازن</div>
        <?php foreach ($branches as $bid => $bn): if (empty($bal[$bid])) continue; ?>
            <?php if (count($branches) > 1): ?><div class="muted" style="font-weight:700; margin:6px 0;">📍 <?php echo invl_h($bn); ?></div><?php endif; ?>
            <div class="bal-grid">
                <?php foreach ($stores as $sk => $s): if (!isset($bal[$bid][$sk])) continue; $r = $bal[$bid][$sk]; $q = (float)$r['quantity']; ?>
                    <div class="bal <?php echo $q < -0.0005 ? 'neg' : ''; ?>">
                        <small><?php echo $s['emoji'] . ' ' . invl_h($s['label']); ?></small>
                        <strong class="num"><?php echo invm_fmt($q); ?></strong> <span class="muted"><?php echo invl_h($r['unit']); ?></span>
                        <div class="muted">تكلفة الوحدة: <span class="num"><?php echo rtrim(rtrim(number_format((float)$r['avg_unit_cost'], 5), '0'), '.') ?: '0'; ?></span></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
        <?php if (!$bal): ?><p class="muted">لا يوجد رصيد بعد. يدخل الرصيد بفاتورة شراء أو بالجرد.</p><?php endif; ?>
        <?php if ($uses): ?><div class="hint" style="margin-top:10px;">🔗 يُستخدم في: <?php echo invl_h(implode(' · ', array_keys($uses))); ?></div><?php endif; ?>
    </div>

    <div class="card">
        <div class="card-title"><i class="bi bi-rulers"></i> وحدات الشراء والعدّ</div>
        <p class="hint" style="margin-bottom:8px;">مثال: «كيس 25 كيلو» = 25000 <?php echo invl_h($it['base_unit']); ?>. تُستخدم في الجرد وفواتير الشراء لتحويل العدد إلى وحدة الصرف.</p>
        <?php if ($units): ?>
            <div class="tbl-wrap"><table class="tbl"><tr><th>الوحدة</th><th>تساوي</th><th></th></tr>
            <?php foreach ($units as $u): ?><tr><td><?php echo invl_h($u['unit_name']); ?></td><td class="num"><?php echo invm_fmt((float)$u['factor']); ?> <?php echo invl_h($it['base_unit']); ?></td>
                <td style="text-align:left;"><form method="POST" onsubmit="return confirm('حذف الوحدة؟')"><input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="del_unit"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="unit_id" value="<?php echo (int)$u['id']; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>"><button class="btn btn-ghost-red btn-sm"><i class="bi bi-x-lg"></i></button></form></td></tr><?php endforeach; ?>
            </table></div>
        <?php endif; ?>
        <form method="POST" class="row-flex" style="margin-top:10px;">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="add_unit"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>">
            <div class="fg"><label>اسم الوحدة</label><input class="inp" name="unit_name" placeholder="كيس 25 كيلو / كرتون" required maxlength="60"></div>
            <div class="fg"><label>= كم <?php echo invl_h($it['base_unit']); ?>؟</label><input class="inp num" type="number" step="0.0001" min="0.0001" name="factor" required></div>
            <button class="btn btn-light"><i class="bi bi-plus"></i> إضافة</button>
        </form>
    </div>

    <div class="card">
        <div class="card-title"><i class="bi bi-tags"></i> أسماء الموردين المرتبطة (من فواتير الشراء)</div>
        <p class="hint" style="margin-bottom:8px;">كل اسم هنا يدخل مباشرة في هذا الصنف عند قراءة الفاتورة، بمعامله، مهما اختلفت الماركة أو الحجم.</p>
        <?php if ($aliases): ?>
            <div class="tbl-wrap"><table class="tbl"><tr><th>الاسم في الفاتورة</th><th>وحدة الشراء</th><th>1 وحدة شراء =</th><th>المورد</th><th></th></tr>
            <?php foreach ($aliases as $a): ?><tr><td><?php echo invl_h($a['alias']); ?></td><td><?php echo $a['purchase_unit'] !== '' ? invl_h($a['purchase_unit']) : '<span class="muted">اسم سابق</span>'; ?></td><td class="num"><?php echo $a['purchase_unit'] !== '' ? invm_fmt((float)$a['factor']) . ' ' . invl_h($it['base_unit']) : '<span class="muted">من حجم الاسم</span>'; ?></td><td class="muted"><?php echo invl_h($a['supplier']); ?></td>
                <td style="text-align:left;"><form method="POST" onsubmit="return confirm('فك ارتباط هذا الاسم؟')"><input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="del_alias"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="alias_id" value="<?php echo (int)$a['id']; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>"><button class="btn btn-ghost-red btn-sm"><i class="bi bi-x-lg"></i></button></form></td></tr><?php endforeach; ?>
            </table></div>
        <?php else: ?><p class="muted">لا توجد أسماء مرتبطة بعد. تُضاف تلقائياً عند ترحيل فاتورة شراء لهذا الصنف.</p><?php endif; ?>
        <form method="POST" class="row-flex" style="margin-top:10px;">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="add_alias"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>">
            <div class="fg" style="flex:2 1 220px;"><label>الاسم كما في الفاتورة</label><input class="inp" name="alias" required maxlength="190"></div>
            <div class="fg"><label>وحدة الشراء</label><input class="inp" name="purchase_unit" value="قطعة" maxlength="60"></div>
            <div class="fg"><label>= كم <?php echo invl_h($it['base_unit']); ?>؟</label><input class="inp num" type="number" step="0.0001" min="0.0001" name="factor" value="1" required></div>
            <button class="btn btn-light"><i class="bi bi-link-45deg"></i> ربط</button>
        </form>
    </div>

    <?php if ($canMerge): ?>
    <div class="card">
        <div class="card-title"><i class="bi bi-intersect"></i> دمج هذا الصنف في صنف آخر</div>
        <p class="hint" style="margin-bottom:8px;">إذا كان هذا الصنف مكرراً (نفس المادة باسم آخر): تُجمع أرصدته في الصنف الآخر، وتنتقل وصفاته ومنتجاته وأسماء موردينه، ويُحذف هذا الصنف.</p>
        <form method="POST" class="row-flex" onsubmit="return confirm('دمج «<?php echo invl_h($it['name_ar']); ?>» في الصنف المختار؟ لا يمكن التراجع.')">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="merge"><input type="hidden" name="id" value="<?php echo $viewId; ?>"><input type="hidden" name="back" value="?id=<?php echo $viewId; ?>">
            <div class="fg" style="flex:2 1 220px;"><label>الدمج في</label><input class="inp" name="target" list="allItems" required oninput="mergeFactor(this)" autocomplete="off"></div>
            <div class="fg"><label>1 <?php echo invl_h($it['base_unit']); ?> من هذا = كم من الآخر؟</label><input class="inp num" type="number" step="0.000001" min="0.000001" name="factor" id="mergeF" value="1" required></div>
            <button class="btn btn-orange"><i class="bi bi-intersect"></i> دمج</button>
        </form>
        <div class="hint" id="mergeHint"></div>
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-title"><i class="bi bi-journal-text"></i> آخر الحركات</div>
        <?php if ($moves): ?>
            <div class="tbl-wrap"><table class="tbl"><tr><th>التاريخ</th><th>السند</th><th>النوع</th><th>المخزن</th><th>الكمية</th><th>ملاحظة</th></tr>
            <?php foreach ($moves as $mv): $q = (float)$mv['qty']; $t = $mt[$mv['movement_type']] ?? ['label' => $mv['movement_type'], 'color' => '#444', 'bg' => '#eee']; ?>
                <tr><td class="muted num"><?php echo invl_h(date('Y-m-d H:i', strtotime($mv['created_at']))); ?></td><td class="num"><?php echo invl_h($mv['voucher_no']); ?></td>
                    <td><span class="badge" style="background:<?php echo $t['bg']; ?>; color:<?php echo $t['color']; ?>;"><?php echo invl_h($t['label']); ?></span></td>
                    <td class="muted"><?php echo invl_h(inv_store_label($q < 0 ? (string)$mv['from_store'] : (string)($mv['to_store'] ?: $mv['from_store']))); ?></td>
                    <td class="num" style="font-weight:700; color:<?php echo $q < 0 ? 'var(--red)' : 'var(--green)'; ?>"><?php echo ($q > 0 ? '+' : '') . invm_fmt($q); ?> <?php echo invl_h($mv['unit']); ?></td>
                    <td class="muted"><?php echo invl_h($mv['note']); ?></td></tr>
            <?php endforeach; ?></table></div>
        <?php else: ?><p class="muted">لا توجد حركات.</p><?php endif; ?>
    </div>

<?php elseif ($tab === 'new'): ?>
    <div class="card">
        <div class="card-title"><i class="bi bi-plus-circle"></i> بطاقة صنف جديدة</div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="create"><input type="hidden" name="back" value="?tab=new">
            <div class="fgrid">
                <div class="fg"><label>الاسم بالعربي</label><input class="inp" name="name_ar" required maxlength="150" placeholder="مثال: طحين أبيض" oninput="dupCheck(this.value)"></div>
                <div class="fg"><label>الاسم بالإنجليزي</label><input class="inp" name="name_en" maxlength="150" dir="ltr" placeholder="White flour"></div>
                <div class="fg"><label>وحدة الصرف</label><select class="inp" name="base_unit"><?php foreach (invm_base_units() as $u): ?><option><?php echo $u; ?></option><?php endforeach; ?></select></div>
                <div class="fg"><label>التصنيف</label><select class="inp" name="category"><?php foreach ($cats as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo $l; ?></option><?php endforeach; ?></select></div>
                <div class="fg"><label>الحد الأدنى للتنبيه</label><input class="inp num" type="number" step="0.001" min="0" name="min_limit" value="0"></div>
            </div>
            <div class="hint" id="dupHint" style="color:var(--orange); font-weight:700;"></div>
            <p class="hint">💡 اختر وحدة الصرف الأصغر التي تُستخدم في الوصفات: جرام للمواد الجافة، ملي للسوائل، حبة للمعدود. أحجام الأكياس والكراتين تُضاف بعدها كوحدات شراء.</p>
            <div style="margin-top:12px; text-align:left;"><button class="btn btn-green"><i class="bi bi-check2"></i> إنشاء البطاقة</button></div>
        </form>
    </div>

<?php elseif ($tab === 'dups'): ?>
    <div class="alert alert-info">هذه أصناف أسماؤها متشابهة بعد حذف الأحجام والماركات. اختر الصنف الذي يبقى، واكتب الاسم الموحّد، وراجع معامل التحويل لكل صنف ثم اضغط «دمج». أو اضغط «ليست مكررة» لإخفائها.</div>
    <?php if (!$canMerge): ?><div class="alert alert-error">🔐 الدمج للمدير التنفيذي فقط لأنه يؤثر على كل الفروع.</div><?php endif; ?>
    <?php if (!$dupGroups): ?><div class="card"><p class="muted">✨ لا توجد أصناف مكررة مقترحة.</p></div><?php endif; ?>
    <?php foreach ($dupGroups as $gi => $g): $first = $byId[$g[0]] ?? null; if (!$first) continue; ?>
        <form method="POST" class="dup-group" data-group="<?php echo $gi; ?>" onsubmit="return confirm('دمج أصناف هذه المجموعة في الصنف المختار؟ لا يمكن التراجع.')">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="merge_group">
            <?php foreach ($g as $k => $id): $x = $byId[$id] ?? null; if (!$x) continue; ?>
                <input type="hidden" name="ids[]" value="<?php echo $id; ?>">
                <div class="dup-item">
                    <input type="radio" name="keep" value="<?php echo $id; ?>" <?php echo $k === 0 ? 'checked' : ''; ?> data-unit="<?php echo invl_h($x['base_unit']); ?>" data-name="<?php echo invl_h(invm_clean_name($x['name_ar'])); ?>" onchange="dupKeep(this)">
                    <div><a href="inventory_items.php?id=<?php echo $id; ?>" style="color:inherit; font-weight:700;"><?php echo invl_h($x['name_ar']); ?></a>
                        <div class="muted">الرصيد: <span class="num"><?php echo invm_fmt($x['total']); ?></span> <?php echo invl_h($x['base_unit']); ?><?php echo $x['value'] > 0 ? ' · القيمة ' . number_format($x['value'], 3) : ''; ?></div></div>
                    <div class="dup-f" data-unit="<?php echo invl_h($x['base_unit']); ?>" data-id="<?php echo $id; ?>">
                        <label class="muted">1 <?php echo invl_h($x['base_unit']); ?> = <span class="kunit"></span></label>
                        <input class="inp num" type="number" step="0.000001" min="0.000001" name="factor[<?php echo $id; ?>]" value="1">
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="row-flex" style="margin-top:10px;">
                <div class="fg" style="flex:1 1 220px;"><label>الاسم الموحّد للصنف الباقي</label><input class="inp" name="new_name" value="<?php echo invl_h(invm_clean_name($first['name_ar'])); ?>" maxlength="150"></div>
                <?php if ($canMerge): ?><button class="btn btn-orange"><i class="bi bi-intersect"></i> دمج</button><?php endif; ?>
                <button class="btn btn-light" name="act" value="not_dup" formnovalidate onclick="this.form.onsubmit=null"><i class="bi bi-eye-slash"></i> ليست مكررة</button>
            </div>
        </form>
    <?php endforeach; ?>

<?php else: ?>
    <div class="stats">
        <a class="stat" href="inventory_items.php"><span class="si">📦</span><span><small>الأصناف النشطة</small><strong><?php echo $kpi['items']; ?></strong></span></a>
        <a class="stat s-green" href="inventory_items.php"><span class="si">💰</span><span><small>قيمة المخزون</small><strong class="num"><?php echo number_format($kpi['value'], 3); ?></strong></span></a>
        <a class="stat s-red" href="#" onclick="setFlag('neg');return false;"><span class="si">⚠️</span><span><small>أرصدة سالبة</small><strong><?php echo $kpi['neg']; ?></strong></span></a>
        <a class="stat s-orange" href="#" onclick="setFlag('nocost');return false;"><span class="si">🏷️</span><span><small>بلا تكلفة</small><strong><?php echo $kpi['nocost']; ?></strong></span></a>
        <a class="stat s-orange" href="#" onclick="setFlag('low');return false;"><span class="si">📉</span><span><small>تحت الحد</small><strong><?php echo $kpi['low']; ?></strong></span></a>
    </div>
    <?php if ($kpi['neg'] || $kpi['nocost']): ?><div class="alert alert-info">💡 الأرصدة السالبة والأصناف بلا تكلفة تُصحَّح بالجرد الافتتاحي: <a href="stock_count.php" style="font-weight:700;">ابدأ الجرد</a>.</div><?php endif; ?>
    <div class="toolbar">
        <input class="inp" id="q" placeholder="🔍 ابحث باسم الصنف أو اسم المورد" oninput="filt()">
        <select class="inp" id="cat" style="max-width:180px;" onchange="filt()"><option value="">كل التصنيفات</option><?php foreach ($cats as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo $l; ?></option><?php endforeach; ?></select>
        <select class="inp" id="flag" style="max-width:180px;" onchange="filt()"><option value="">كل الحالات</option><option value="neg">رصيد سالب</option><option value="nocost">بلا تكلفة</option><option value="low">تحت الحد الأدنى</option><option value="inactive">غير نشط</option></select>
    </div>
    <div class="it-list" id="itList">
        <?php
        $aliasText = [];
        foreach ($pdo->query("SELECT item_id, GROUP_CONCAT(alias SEPARATOR ' ') t FROM inv_item_aliases GROUP BY item_id") as $a) $aliasText[(int)$a['item_id']] = $a['t'];
        foreach ($byId as $id => $x):
            $low = (float)$x['min_limit'] > 0 && $x['total'] < (float)$x['min_limit'];
            $flags = trim(($x['neg'] ? 'neg ' : '') . ($x['nocost'] ? 'nocost ' : '') . ($low ? 'low ' : '') . (!$x['is_active'] ? 'inactive' : ''));
        ?>
            <a class="it-row <?php echo $x['is_active'] ? '' : 'inactive'; ?>" href="inventory_items.php?id=<?php echo $id; ?>" data-s="<?php echo invl_h(mb_strtolower($x['name_ar'] . ' ' . $x['name_en'] . ' ' . ($aliasText[$id] ?? ''))); ?>" data-cat="<?php echo invl_h($x['category']); ?>" data-flags="<?php echo $flags; ?>">
                <span class="it-ic c-<?php echo invl_h($x['category']); ?>"><?php echo ['food' => '🧂', 'packaging' => '🥤', 'ready_to_sell' => '🛍️', 'external' => '📦'][$x['category']] ?? '📦'; ?></span>
                <span class="it-main">
                    <span class="it-nm"><?php echo invl_h($x['name_ar']); ?></span>
                    <span class="it-sub">
                        <?php if ($x['neg']): ?><span class="dot red" title="سالب"></span><?php elseif ($x['nocost'] || $low): ?><span class="dot orange" title="<?php echo $x['nocost'] ? 'بلا تكلفة' : 'تحت الحد'; ?>"></span><?php endif; ?>
                        <?php foreach ($stores as $sk => $st): if (!isset($x['stores'][$sk])) continue; $q = $x['stores'][$sk]; ?>
                            <span class="chip <?php echo $q < -0.0005 ? 'neg' : ''; ?>" title="<?php echo invl_h($st['label']); ?>"><?php echo $st['emoji']; ?> <span class="num"><?php echo invm_fmt($q); ?></span></span>
                        <?php endforeach; ?>
                        <?php if (!$x['stores']): ?><span class="muted">لا رصيد في الفرع</span><?php endif; ?>
                        <?php if ($x['alias_count']): ?><span class="chip" style="background:#EAF1FE;color:#1E40AF;">🔗 <?php echo (int)$x['alias_count']; ?></span><?php endif; ?>
                    </span>
                </span>
                <span class="it-end">
                    <b class="num<?php echo $x['total'] < -0.0005 ? ' neg' : ''; ?>"><?php echo invm_fmt($x['total']); ?></b>
                    <small><?php echo invl_h($x['base_unit']); ?><?php echo $x['value'] > 0 ? ' · ' . number_format($x['value'], 3) : ''; ?></small>
                </span>
            </a>
        <?php endforeach; ?>
    </div>
    <p class="muted" id="emptyMsg" style="display:none; text-align:center; padding:20px;">لا توجد أصناف مطابقة.</p>
<?php endif; ?>

<datalist id="allItems"><?php foreach ($allNames as $n): if ($viewId && isset($byId[$viewId]) && $n === $byId[$viewId]['name_ar']) continue; ?><option value="<?php echo invl_h($n); ?>"><?php endforeach; ?></datalist>
<?php
$js = '
const UNITS = ' . $unitsJs . ';
const ALLN = ' . json_encode(array_values($allNames), JSON_UNESCAPED_UNICODE) . ';
function uf(a,b){ if(a===b) return 1; const m={"كيلو":{"جرام":1000},"جرام":{"كيلو":0.001},"لتر":{"ملي":1000},"ملي":{"لتر":0.001}}; return (m[a]&&m[a][b])||null; }
function filt(){ const q=(document.getElementById("q")||{}).value||""; const c=(document.getElementById("cat")||{}).value||""; const f=(document.getElementById("flag")||{}).value||"";
  let n=0; document.querySelectorAll("#itList .it-row").forEach(r=>{ const ok=(!q||r.dataset.s.includes(q.toLowerCase()))&&(!c||r.dataset.cat===c)&&(!f||(" "+r.dataset.flags+" ").includes(" "+f+" "))&&(f==="inactive"||!r.classList.contains("inactive")||q); r.style.display=ok?"":"none"; if(ok) n++; });
  const e=document.getElementById("emptyMsg"); if(e) e.style.display=n?"none":"block"; }
function setFlag(v){ const s=document.getElementById("flag"); if(s){ s.value=v; filt(); } }
if (document.getElementById("itList")) filt();
function mergeFactor(inp){ const cur=' . json_encode($viewId && isset($byId[$viewId]) ? $byId[$viewId]['base_unit'] : '', JSON_UNESCAPED_UNICODE) . '; const t=UNITS[inp.value]; const h=document.getElementById("mergeHint"); if(!t){ h.textContent=""; return; }
  const f=uf(cur,t); if(f){ document.getElementById("mergeF").value=f; h.textContent="الصنف الآخر بوحدة «"+t+"»: 1 "+cur+" = "+f+" "+t; } else { h.textContent="⚠️ الصنف الآخر بوحدة «"+t+"». اكتب كم يساوي 1 "+cur+" منها."; } }
function dupKeep(r){ const g=r.closest(".dup-group"); const ku=r.dataset.unit; g.querySelector("[name=new_name]").value=r.dataset.name;
  g.querySelectorAll(".dup-f").forEach(d=>{ const isK=d.dataset.id===r.value; d.style.visibility=isK?"hidden":"visible"; d.querySelector(".kunit").textContent=ku; const f=uf(d.dataset.unit,ku); if(f) d.querySelector("input").value=f; }); }
document.querySelectorAll(".dup-group input[type=radio]:checked").forEach(dupKeep);
function dupCheck(v){ const h=document.getElementById("dupHint"); if(!h) return; v=v.trim(); if(v.length<2){h.textContent="";return;} const m=ALLN.filter(n=>n.includes(v)||v.includes(n)).slice(0,4); h.textContent=m.length?("⚠️ يوجد أصناف مشابهة: "+m.join("، ")+" — تأكد أنه ليس مكرراً."):""; }
';
invl_foot($js);
