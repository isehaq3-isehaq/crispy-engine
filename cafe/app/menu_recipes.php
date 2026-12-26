<?php
// menu_recipes.php
// 🧾 وصفات المنتجات: لكل منتج × وعاء، الأصناف والكميات التي تُخصم عند البيع ومن أي مخزن.
// مثال: شاي كرك بكوب ورقي كبير = 220 ملي «شاي كرك جاهز» من طاولة النادل + 1 «كوب ورقي كبير» من طاولة النادل.
// الأصناف المختارة في المنتج (حشوات، أنواع السمبوسة...) تُخصم من إعداد المنتج نفسه إضافة لهذه الوصفة.
// البيع لا يتقيّد بالرصيد أبداً.

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('recipe_management'))) {
    header('Location: login.php'); exit;
}
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_production_lib.php';
require_once __DIR__ . '/inv_layout.php';
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');

$csrf = invl_csrf();
try { invm_ensure($pdo); invp_ensure($pdo); } catch (\Throwable $e) { error_log('invp_ensure: ' . $e->getMessage()); exit('تعذر تهيئة الوصفات.'); }
[$branchId, $branches] = invl_branch($pdo);
$stores = inv_store_types();

function mr_products(PDO $pdo, int $branchId): array {
    $s = $pdo->prepare("SELECT id, name_ar, sale_price, vessels_json, variants_json, category_name FROM system_products WHERE branch_id = ? OR branch_id = 0 ORDER BY category_name, name_ar");
    $s->execute([$branchId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}
/** أوعية المنتج: [vessel_id => [name, price]]؛ المنتج بلا أوعية له «بدون وعاء» (0) */
function mr_vessels(array $p): array {
    $out = [];
    foreach ((array)json_decode((string)($p['vessels_json'] ?? ''), true) as $v) {
        if (!is_array($v)) continue;
        $id = (int)($v['inventory_id'] ?? 0);
        $out[$id] = ['name' => (string)($v['vessel_name'] ?? ('وعاء #' . $id)), 'price' => (float)($v['price'] ?? $p['sale_price'] ?? 0)];
    }
    if (!$out) $out[0] = ['name' => 'بدون وعاء', 'price' => (float)($p['sale_price'] ?? 0)];
    return $out;
}

// ---------------- الإجراءات ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $pid = intval($_POST['product_id'] ?? 0);
    try {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'save_recipe' || $act === 'save_copy') {
            $vid = intval($_POST['vessel_id'] ?? 0);
            $lines = []; $unknown = [];
            $names = (array)($_POST['l_item'] ?? []); $qtys = (array)($_POST['l_qty'] ?? []); $sts = (array)($_POST['l_store'] ?? []);
            foreach ($names as $i => $nm) {
                $nm = trim((string)$nm); if ($nm === '') continue;
                $m = invm_resolve($pdo, $nm);
                if (!$m) { $unknown[] = $nm; continue; }
                $lines[] = [(int)$m['item']['id'], invm_num_in($qtys[$i] ?? 0), (string)($sts[$i] ?? 'kitchen_fluid')];
            }
            if ($unknown) throw new RuntimeException('أصناف غير موجودة في بطاقات الأصناف: ' . implode('، ', $unknown) . '. اختر من القائمة أو أنشئها أولاً.');
            invp_save_recipe($pdo, $pid, $vid, $lines);
            $msg = '💾 حُفظت الوصفة.';
            if ($act === 'save_copy') {
                // نسخ لبقية الأوعية: يُستبدل سطر الوعاء نفسه بوعاء كل منتج
                $s = $pdo->prepare("SELECT * FROM system_products WHERE id = ?"); $s->execute([$pid]); $p = $s->fetch(PDO::FETCH_ASSOC);
                $vm = $pdo->prepare("SELECT master_id FROM inventory WHERE id = ?");
                $vm->execute([$vid]); $srcVesselMaster = (int)$vm->fetchColumn();
                $n = 0;
                foreach (array_keys(mr_vessels($p ?: [])) as $ov) {
                    if ($ov === $vid) continue;
                    $vm->execute([$ov]); $ovMaster = (int)$vm->fetchColumn();
                    $cl = [];
                    foreach ($lines as $l) $cl[] = ($srcVesselMaster && $l[0] === $srcVesselMaster) ? ($ovMaster ? [$ovMaster, $l[1], $l[2]] : null) : $l;
                    invp_save_recipe($pdo, $pid, $ov, array_values(array_filter($cl)));
                    $n++;
                }
                $msg .= ' ونُسخت إلى ' . $n . ' وعاء آخر (عدّل الكميات حسب حجم كل وعاء).';
            }
            invl_flash('ok', $msg);
        }
    } catch (\Throwable $e) {
        if (!($e instanceof RuntimeException)) error_log('menu_recipes: ' . $e->getMessage());
        invl_flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'تعذر الحفظ.');
    }
    header('Location: menu_recipes.php?pid=' . $pid . '#v' . intval($_POST['vessel_id'] ?? 0)); exit;
}

$css = <<<CSS
.plist { background:#fff; border-radius:18px; box-shadow:var(--shadow); overflow:hidden; }
.prow { display:grid; grid-template-columns:minmax(0,1fr); gap:6px; padding:12px 14px; border-bottom:1px solid #F2EEE7; text-decoration:none; color:var(--ink); }
.prow:active { background:#FAF7F2; }
.prow b { font-size:14px; font-weight:700; }
.vchips { display:flex; gap:5px; flex-wrap:wrap; }
.vc { font-size:11px; padding:3px 9px; border-radius:99px; font-weight:700; }
.vc.ok { background:#E3F5EC; color:#0B5E3D; } .vc.no { background:#FEF3DC; color:#93370D; }
.grp-c { margin:16px 4px 8px !important; font-size:12.5px !important; color:var(--ink) !important; font-weight:800 !important; }
.vcard { scroll-margin-top:80px; }
.money { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin-top:12px; }
.money > span { background:var(--fill); border-radius:12px; padding:9px 10px; font-size:11.5px; color:var(--muted); font-weight:700; }
.money b { display:block; font-size:15px; color:var(--ink); font-weight:800; margin-top:2px; }
.money .muted { grid-column:1 / -1; background:none; padding:0; font-weight:500; }
.prodhead { display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; }
CSS;
invl_head('وصفات المنتجات', 'ما يُخصم من المخازن عند بيع كل منتج بكل وعاء', $css, invl_branch_switcher($branchId, $branches, 'menu_recipes.php' . (isset($_GET['pid']) ? '?pid=' . intval($_GET['pid']) : '')));
echo invl_flash_html();

$pid = intval($_GET['pid'] ?? 0);
if ($pid > 0):
    $s = $pdo->prepare("SELECT * FROM system_products WHERE id = ? AND (branch_id = ? OR branch_id = 0)"); $s->execute([$pid, $branchId]);
    $p = $s->fetch(PDO::FETCH_ASSOC);
    if (!$p) { echo '<div class="alert alert-error">المنتج غير موجود.</div>'; invl_foot(); exit; }
    $vessels = mr_vessels($p);
    $allItems = $pdo->query("SELECT id, name_ar, base_unit, category FROM inv_items WHERE is_active = 1 ORDER BY name_ar")->fetchAll(PDO::FETCH_ASSOC);
    // المخزن المعتاد لكل صنف: مخزن ناتج تركيبة الإنتاج، وإلا المخزن الذي فيه أكبر رصيد في الفرع
    $home = [];
    $hs = $pdo->prepare("SELECT master_id, inventory_type FROM inventory WHERE branch_id = ? AND master_id IS NOT NULL ORDER BY quantity ASC"); $hs->execute([$branchId]);
    foreach ($hs->fetchAll(PDO::FETCH_ASSOC) as $r) $home[(int)$r['master_id']] = $r['inventory_type'];
    foreach ($pdo->query("SELECT output_item_id, output_store FROM inv_formulas WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) as $r) $home[(int)$r['output_item_id']] = $r['output_store'];
    $js = []; foreach ($allItems as $it) $js[$it['name_ar']] = ['u' => $it['base_unit'], 's' => $home[(int)$it['id']] ?? ''];
    $variants = array_values(array_filter((array)json_decode((string)($p['variants_json'] ?? ''), true), fn($v) => is_array($v) && !empty($v['variant_name'])));
    $invName = $pdo->prepare("SELECT i.item_name, i.unit, i.inventory_type, i.master_id FROM inventory i WHERE i.id = ?");
    ?>
    <a href="menu_recipes.php" class="btn btn-light btn-sm" style="margin-bottom:10px;">→ كل المنتجات</a>
    <div class="card prodhead"><span><b style="font-size:18px; font-weight:800;"><?php echo invl_h($p['name_ar']); ?></b><br><span class="muted"><?php echo invl_h($p['category_name'] ?? ''); ?> · <?php echo count($vessels); ?> وعاء</span></span>
        <a class="btn btn-light btn-sm" href="product_management.php">⚙️ إعداد المنتج</a></div>
    <?php foreach ($vessels as $vid => $v):
        $rec = invp_recipe($pdo, $pid, $vid);
        $legacy = [];
        if (!$rec) { try { $ls = $pdo->prepare("SELECT inventory_item_id, required_qty FROM product_recipes WHERE menu_product_id = ? AND vessel_inventory_id = ?"); $ls->execute([$pid, $vid]); $legacy = $ls->fetchAll(PDO::FETCH_ASSOC); } catch (\Throwable $e) {} }
        $lines = [];
        foreach ($rec as $r) $lines[] = ['name' => $r['name_ar'], 'qty' => (float)$r['qty'], 'store' => $r['store'], 'unit' => $r['base_unit'], 'item_id' => (int)$r['item_id']];
        foreach ($legacy as $l) { $invName->execute([(int)$l['inventory_item_id']]); if ($ir = $invName->fetch(PDO::FETCH_ASSOC)) $lines[] = ['name' => $ir['item_name'], 'qty' => (float)$l['required_qty'], 'store' => $ir['inventory_type'], 'unit' => $ir['unit'], 'item_id' => (int)$ir['master_id']]; }
        $vesselSuggest = false;
        if (!$lines && $vid > 0) {
            $invName->execute([$vid]);
            if (($vr = $invName->fetch(PDO::FETCH_ASSOC)) && $vr['master_id']) {
                $vm = invm_get($pdo, (int)$vr['master_id']);
                if ($vm && $vm['category'] === 'packaging') { $lines[] = ['name' => $vm['name_ar'], 'qty' => 1, 'store' => 'waiter_station', 'unit' => $vm['base_unit'], 'item_id' => (int)$vm['id']]; $vesselSuggest = true; }
            }
        }
        $cost = invp_recipe_cost($pdo, $branchId, array_map(fn($l) => ['item_id' => $l['item_id'], 'qty' => $l['qty'], 'store' => $l['store']], $lines));
        $rows = $lines; while (count($rows) < max(3, count($lines) + 1)) $rows[] = ['name' => '', 'qty' => '', 'store' => '', 'unit' => ''];
        ?>
        <form method="post" class="card vcard" id="v<?php echo (int)$vid; ?>">
            <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>">
            <input type="hidden" name="product_id" value="<?php echo (int)$pid; ?>">
            <input type="hidden" name="vessel_id" value="<?php echo (int)$vid; ?>">
            <div class="card-title">🥤 <?php echo invl_h($v['name']); ?>
                <?php if ($rec): ?><span class="badge b-green">✅ وصفة مفعّلة</span><?php elseif ($legacy): ?><span class="badge b-orange">وصفة قديمة — احفظها لتعتمد</span><?php else: ?><span class="badge b-orange">⚠️ لا شيء يُخصم عند البيع</span><?php endif; ?></div>
            <?php if ($vesselSuggest): ?><p class="muted" style="margin-bottom:6px;">💡 أضفنا الوعاء نفسه كاقتراح (يُخصم كوب لكل بيع). احذفه إن كان الوعاء يُعاد استخدامه (زجاج).</p><?php endif; ?>
            <div class="tbl-wrap"><table class="tbl lt tbl-stack">
                <thead><tr><th>الصنف</th><th>الكمية لكل قطعة مباعة</th><th>الوحدة</th><th>يُخصم من</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $l): ?>
                    <tr><td><input class="inp li" name="l_item[]" list="itemsList" placeholder="اسم الصنف" value="<?php echo invl_h($l['name']); ?>"></td>
                        <td data-l="الكمية لكل قطعة"><input class="inp" name="l_qty[]" inputmode="decimal" value="<?php echo $l['qty'] === '' ? '' : invm_num((float)$l['qty']); ?>"></td>
                        <td class="muted lu" data-l="الوحدة"><?php echo invl_h($l['unit']); ?></td>
                        <td data-l="يُخصم من"><select class="inp ls" name="l_store[]"><?php foreach ($stores as $k => $st): ?><option value="<?php echo $k; ?>"<?php echo ($l['store'] ?: 'kitchen_fluid') === $k ? ' selected' : ''; ?>><?php echo $st['emoji'] . ' ' . invl_h($st['short']); ?></option><?php endforeach; ?></select></td>
                        <td class="x-cell"><button type="button" class="btn btn-light btn-sm" onclick="this.closest('tr').remove()">✕</button></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <button type="button" class="btn btn-light btn-sm" style="margin-top:8px;" onclick="addRow(this)">+ صنف</button>
            <?php if ($variants): ?>
                <div class="alert alert-info" style="margin:10px 0 0; font-weight:500;">🧩 تُخصم أيضاً حسب ما يختاره الزبون (من إعداد المنتج):
                <?php $vp = [];
                foreach ($variants as $va) {
                    $iid = (int)($va['inventory_id'] ?? 0); $qm = (array)($va['qty'] ?? []); $q = (float)($qm[(string)$vid] ?? ($qm['0'] ?? 0));
                    if ($iid && $q > 0) { $invName->execute([$iid]); $ir = $invName->fetch(PDO::FETCH_ASSOC); $vp[] = invl_h($va['variant_name']) . ': ' . invm_fmt($q) . ' ' . invl_h($ir['unit'] ?? '') . ' ' . invl_h($ir['item_name'] ?? ''); }
                    else $vp[] = invl_h($va['variant_name']) . ' <span class="muted">(غير مرتبط بالمخزون)</span>';
                }
                echo implode(' · ', $vp); ?></div>
            <?php endif; ?>
            <div class="money">
                <span>سعر البيع<b class="num"><?php echo number_format($v['price'], 3); ?></b></span>
                <span>التكلفة<b class="num"><?php echo number_format($cost, 3); ?></b></span>
                <?php if ($v['price'] > 0): ?><span>الهامش<b class="num" style="color:<?php echo $cost / $v['price'] > 0.45 ? 'var(--red)' : 'var(--green)'; ?>"><?php echo round((1 - $cost / $v['price']) * 100); ?>%</b></span><?php endif; ?>
                <span class="muted">(من متوسط تكلفة الأصناف الحالية)</span>
            </div>
            <div style="margin-top:12px; display:flex; gap:8px; flex-wrap:wrap;">
                <button class="btn btn-green" name="act" value="save_recipe">💾 حفظ وصفة «<?php echo invl_h($v['name']); ?>»</button>
                <?php if (count($vessels) > 1): ?><button class="btn btn-light" name="act" value="save_copy" onclick="return confirm('حفظ ونسخ هذه الوصفة لكل أوعية المنتج؟ سيُستبدل ما فيها.')">حفظ ونسخ لبقية الأوعية</button><?php endif; ?>
            </div>
        </form>
    <?php endforeach; ?>
    <datalist id="itemsList"><?php foreach ($allItems as $it): ?><option value="<?php echo invl_h($it['name_ar']); ?>"><?php endforeach; ?></datalist>
    <?php
    $jsCode = 'var IT=' . json_encode($js, JSON_UNESCAPED_UNICODE) . ';' . <<<'JS'
document.addEventListener('input',function(e){if(!e.target.classList.contains('li'))return; var tr=e.target.closest('tr'), d=IT[e.target.value.trim()];
  tr.querySelector('.lu').textContent=d?d.u:(e.target.value.trim()?'⚠️ غير موجود':''); if(d&&d.s) tr.querySelector('.ls').value=d.s;});
function addRow(b){var tb=b.closest('form').querySelector('.lt tbody'); var r=tb.rows[tb.rows.length-1].cloneNode(true); r.querySelectorAll('input').forEach(function(i){i.value='';}); r.querySelector('.lu').textContent=''; tb.appendChild(r);}
JS;
    invl_foot($jsCode);
    exit;
endif;

// ---------------- القائمة ----------------
$products = mr_products($pdo, $branchId);
$have = [];
foreach ($pdo->query("SELECT product_id, vessel_id, COUNT(*) n FROM inv_product_recipes GROUP BY product_id, vessel_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $have[(int)$r['product_id']][(int)$r['vessel_id']] = (int)$r['n'];
$legacyHave = [];
try { foreach ($pdo->query("SELECT menu_product_id, vessel_inventory_id, COUNT(*) n FROM product_recipes GROUP BY menu_product_id, vessel_inventory_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $legacyHave[(int)$r['menu_product_id']][(int)$r['vessel_inventory_id']] = (int)$r['n']; } catch (\Throwable $e) {}
$tot = 0; $done = 0;
foreach ($products as $p) foreach (mr_vessels($p) as $vid => $v) { $tot++; if (!empty($have[(int)$p['id']][$vid]) || !empty($legacyHave[(int)$p['id']][$vid])) $done++; }
?>
<div class="card">
    <div class="card-title">🧾 المنتجات <span class="badge <?php echo $done === $tot ? 'b-green' : 'b-orange'; ?>" style="margin-inline-start:auto;"><?php echo $done; ?> / <?php echo $tot; ?> وعاء له وصفة</span></div>
    <p class="muted" style="margin-bottom:8px;">المنتج بلا وصفة يُباع عادياً بدون خصم من المخزن. ابدأ بالأكثر مبيعاً.</p>
    <input class="inp" id="q" placeholder="🔍 بحث عن منتج..." style="margin-bottom:6px;">
</div>
<div>
    <?php $cat = null; $open = false; foreach ($products as $p):
        if (($p['category_name'] ?? '') !== $cat) { $cat = $p['category_name'] ?? ''; echo ($open ? '</div>' : '') . '<div class="grp-c muted">' . invl_h($cat ?: 'بدون تصنيف') . '</div><div class="plist">'; $open = true; } ?>
        <a class="prow" href="menu_recipes.php?pid=<?php echo (int)$p['id']; ?>" data-n="<?php echo invl_h($p['name_ar']); ?>">
            <b><?php echo invl_h($p['name_ar']); ?></b>
            <span class="vchips"><?php foreach (mr_vessels($p) as $vid => $v): $n = $have[(int)$p['id']][$vid] ?? 0; $lg = $legacyHave[(int)$p['id']][$vid] ?? 0; ?>
                <span class="vc <?php echo ($n || $lg) ? 'ok' : 'no'; ?>"><?php echo invl_h($v['name']); ?> <?php echo $n ? '✅ ' . $n : ($lg ? '✅ ' . $lg . ' (قديمة)' : '—'); ?></span>
            <?php endforeach; ?></span>
        </a>
    <?php endforeach; echo $open ? '</div>' : ''; ?>
</div>
<?php
invl_foot(<<<'JS'
document.getElementById('q').addEventListener('input',function(){var q=this.value.trim(); document.querySelectorAll('.prow').forEach(function(r){r.style.display=(!q||r.dataset.n.indexOf(q)>-1)?'':'none';});});
JS);
