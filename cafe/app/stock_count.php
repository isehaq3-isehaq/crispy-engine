<?php
// stock_count.php
// 📋 الجرد: مسودة يعبئها العدّاد (من الجوال) ثم يعتمدها صاحب الصلاحية، فتُسوّى الأرصدة ويُسجَّل الفرق بقيمته.
// الجرد الافتتاحي يضع الأرصدة الحقيقية وتكلفة الأصناف التي بلا تكلفة. البيع لا يتقيّد بالرصيد أبداً.

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('stock_count'))) {
    header('Location: login.php'); exit;
}
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_master_lib.php';
require_once __DIR__ . '/inv_layout.php';

$role    = $_SESSION['role'] ?? '';
$uid     = intval($_SESSION['user_id']);
$canPost = in_array($role, ['executive', 'branch_manager'], true) || cafe_action_allowed('stock_count_post');
$csrf    = invl_csrf();
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');
try { invm_ensure($pdo); } catch (\Throwable $e) { error_log('invm_ensure: ' . $e->getMessage()); exit('تعذر تهيئة الجرد.'); }
[$branchId, $branches] = invl_branch($pdo);
$stores = inv_store_types();
$kinds  = ['opening' => 'جرد افتتاحي', 'periodic' => 'جرد دوري'];

function sc_load(PDO $pdo, int $id, int $branchId): ?array {
    $s = $pdo->prepare("SELECT * FROM inv_counts WHERE id = ? AND branch_id = ?"); $s->execute([$id, $branchId]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** أسطر الجرد مع بيانات المخزون الحالية */
function sc_lines(PDO $pdo, int $countId): array {
    $s = $pdo->prepare("SELECT l.*, i.quantity cur_qty, i.avg_unit_cost cur_cost, i.unit cur_unit, m.category FROM inv_count_lines l
                        LEFT JOIN inventory i ON i.id = l.inv_id LEFT JOIN inv_items m ON m.id = l.master_id WHERE l.count_id = ? ORDER BY l.item_name");
    $s->execute([$countId]);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function sc_add_line(PDO $pdo, int $countId, int $invId): void {
    $r = $pdo->prepare("SELECT id, master_id, item_name, unit, quantity, avg_unit_cost FROM inventory WHERE id = ?"); $r->execute([$invId]);
    if (!($row = $r->fetch(PDO::FETCH_ASSOC))) return;
    $pdo->prepare("INSERT IGNORE INTO inv_count_lines (count_id, inv_id, master_id, item_name, unit, system_qty, unit_cost) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$countId, $row['id'], (int)$row['master_id'], $row['item_name'], $row['unit'], (float)$row['quantity'], (float)$row['avg_unit_cost']]);
}

function sc_create(PDO $pdo, int $branchId, string $store, string $kind, int $uid): int {
    $ex = $pdo->prepare("SELECT id FROM inv_counts WHERE branch_id = ? AND store = ? AND status = 'draft' LIMIT 1"); $ex->execute([$branchId, $store]);
    if ($id = $ex->fetchColumn()) return (int)$id;
    $pdo->prepare("INSERT INTO inv_counts (branch_id, store, kind, created_by) VALUES (?, ?, ?, ?)")->execute([$branchId, $store, $kind, $uid]);
    $cid = (int)$pdo->lastInsertId();
    $r = $pdo->prepare("SELECT i.id FROM inventory i LEFT JOIN inv_items m ON m.id = i.master_id WHERE i.branch_id = ? AND i.inventory_type = ? AND (m.is_active = 1 OR m.id IS NULL OR ABS(i.quantity) > 0.0005)");
    $r->execute([$branchId, $store]);
    foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $iid) sc_add_line($pdo, $cid, (int)$iid);
    return $cid;
}

// ---------------- الإجراءات ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $act = (string)($_POST['act'] ?? '');
    $cid = intval($_POST['count_id'] ?? 0);
    $back = 'stock_count.php' . ($cid ? '?id=' . $cid : '');
    try {
        if ($act === 'new') {
            $kind = isset($kinds[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'periodic';
            $store = (string)($_POST['store'] ?? '');
            if ($store === 'all') {
                foreach (array_keys($stores) as $sk) sc_create($pdo, $branchId, $sk, $kind, $uid);
                invl_flash('ok', '✅ تم فتح ' . $kinds[$kind] . ' لكل المخازن الستة. افتح كل مخزن وعدّ أصنافه.');
                $back = 'stock_count.php';
            } elseif (isset($stores[$store])) {
                $cid = sc_create($pdo, $branchId, $store, $kind, $uid);
                invl_flash('ok', '✅ ' . $kinds[$kind] . ': ' . $stores[$store]['label'] . '. اكتب الكمية الموجودة فعلياً لكل صنف.');
                $back = 'stock_count.php?id=' . $cid;
            } else throw new RuntimeException('اختر المخزن.');
        } else {
            $cnt = sc_load($pdo, $cid, $branchId);
            if (!$cnt) throw new RuntimeException('الجرد غير موجود.');
            if ($cnt['status'] !== 'draft') throw new RuntimeException('هذا الجرد معتمد ولا يمكن تعديله.');
            $unitsOf = function (int $master) use ($pdo): array {
                static $c = [];
                if (!isset($c[$master])) { $s = $pdo->prepare("SELECT unit_name, factor FROM inv_item_units WHERE item_id = ?"); $s->execute([$master]); $c[$master] = array_column($s->fetchAll(PDO::FETCH_ASSOC), 'factor', 'unit_name'); }
                return $c[$master];
            };
            if ($act === 'save' || $act === 'post') {
                $up = $pdo->prepare("UPDATE inv_count_lines SET counted_qty = ?, new_cost = ?, counted_by = ? WHERE id = ? AND count_id = ?");
                $lines = []; foreach (sc_lines($pdo, $cid) as $l) $lines[(int)$l['id']] = $l;
                foreach ((array)($_POST['q'] ?? []) as $lid => $qv) {
                    $lid = (int)$lid; if (!isset($lines[$lid])) continue;
                    $l = $lines[$lid];
                    $u = (string)($_POST['u'][$lid] ?? $l['unit']);
                    $f = ($u === $l['unit']) ? 1.0 : (float)($unitsOf((int)$l['master_id'])[$u] ?? 0);
                    if ($f <= 0) $f = 1.0;
                    $qv = trim((string)$qv);
                    $counted = ($qv === '') ? null : max(0, (float)$qv) * $f;
                    $cv = trim((string)($_POST['c'][$lid] ?? ''));
                    $newCost = ($cv === '') ? null : max(0, (float)$cv) / $f;
                    $up->execute([$counted, $newCost, $counted === null ? (int)$l['counted_by'] : $uid, $lid, $cid]);
                }
                if ($act === 'save') invl_flash('ok', '💾 تم حفظ المسودة. يمكنك المتابعة لاحقاً أو من جوال آخر.');
            }
            if ($act === 'add_item') {
                $name = trim((string)($_POST['item_name'] ?? ''));
                if ($name === '') throw new RuntimeException('اكتب اسم الصنف.');
                $m = invm_by_name($pdo, $name);
                if (!$m) { $mid = invm_create($pdo, ['name_ar' => $name, 'base_unit' => (string)($_POST['base_unit'] ?? 'حبة'), 'category' => $cnt['store'] === 'packaging_store' ? 'packaging' : 'food']); }
                else $mid = (int)$m['id'];
                sc_add_line($pdo, $cid, invm_stock_row($pdo, $mid, $branchId, $cnt['store']));
                invl_flash('ok', '✅ تمت إضافة «' . $name . '» إلى هذا الجرد.');
            }
            if ($act === 'cancel') {
                if (!$canPost && (int)$cnt['created_by'] !== $uid) throw new RuntimeException('إلغاء الجرد لمن أنشأه أو لصاحب صلاحية الاعتماد.');
                $pdo->prepare("DELETE FROM inv_count_lines WHERE count_id = ?")->execute([$cid]);
                $pdo->prepare("DELETE FROM inv_counts WHERE id = ?")->execute([$cid]);
                invl_flash('ok', 'تم إلغاء مسودة الجرد، لم تتغير الأرصدة.');
                $back = 'stock_count.php';
            }
            if ($act === 'post') {
                if (!$canPost) throw new RuntimeException('🔐 اعتماد الجرد وتسوية الأرصدة لمدير الفرع أو المدير التنفيذي أو من مُنح صلاحية «اعتماد الجرد».');
                $zero = !empty($_POST['zero_uncounted']);
                $pdo->beginTransaction();
                $voucher = inv_next_voucher_no($pdo, $branchId, 'count_adjust');
                $lock = $pdo->prepare("SELECT * FROM inventory WHERE id = ? FOR UPDATE");
                $updL = $pdo->prepare("UPDATE inv_count_lines SET system_qty = ?, counted_qty = ?, unit_cost = ? WHERE id = ?");
                $diffValue = 0; $changed = 0;
                foreach (sc_lines($pdo, $cid) as $l) {
                    $lock->execute([$l['inv_id']]);
                    $row = $lock->fetch(PDO::FETCH_ASSOC);
                    if (!$row) continue;
                    $Q = (float)$row['quantity'];
                    if ($l['counted_qty'] === null) { if (!$zero) continue; $C = 0.0; } else $C = (float)$l['counted_qty'];
                    $cost = $l['new_cost'] !== null ? (float)$l['new_cost'] : (float)$row['avg_unit_cost'];
                    $diff = round($C - $Q, 3);
                    $pdo->prepare("UPDATE inventory SET quantity = ?, avg_unit_cost = ? WHERE id = ?")->execute([$C, $cost, $row['id']]);
                    $updL->execute([$Q, $C, $cost, $l['id']]);
                    if (abs($diff) > 0.0005) {
                        inv_log_movement($pdo, ['branch_id' => $branchId, 'voucher_no' => $voucher, 'movement_type' => 'count_adjust', 'item_id' => (int)$row['id'],
                            'item_name' => $row['item_name'], 'from_store' => $row['inventory_type'], 'to_store' => $row['inventory_type'], 'qty' => $diff, 'unit' => $row['unit'],
                            'unit_cost' => $cost, 'balance_after' => $C, 'reason' => $cnt['kind'] === 'opening' ? 'opening' : 'count',
                            'note' => mb_substr(($kinds[$cnt['kind']] ?? 'جرد') . ' #' . $cid . ' — ' . inv_store_label($cnt['store']), 0, 250), 'created_by' => $uid]);
                        $diffValue += $diff * $cost; $changed++;
                    }
                }
                $pdo->prepare("UPDATE inv_counts SET status = 'posted', voucher_no = ?, diff_value = ?, posted_by = ?, posted_at = NOW() WHERE id = ?")->execute([$changed ? $voucher : '', $diffValue, $uid, $cid]);
                $pdo->commit();
                invl_flash('ok', '✅ تم اعتماد الجرد وتسوية ' . $changed . ' صنف' . ($changed ? ' (سند ' . $voucher . ')' : '') . '. صافي الفرق: ' . number_format($diffValue, 3) . ' ريال.');
            }
        }
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $msg = $e instanceof RuntimeException ? $e->getMessage() : 'تعذر تنفيذ العملية، لم يتغير شيء.';
        if (!($e instanceof RuntimeException)) error_log('stock_count ' . $act . ': ' . $e->getMessage());
        invl_flash('err', $msg);
    }
    header('Location: ' . $back); exit;
}

// ---------------- العرض ----------------
$userNames = [];
try { foreach ($pdo->query("SELECT id, COALESCE(NULLIF(full_name, ''), username) n FROM users") as $u) $userNames[(int)$u['id']] = $u['n']; } catch (\Throwable $e) {}
$viewId = intval($_GET['id'] ?? 0);
$cnt = $viewId ? sc_load($pdo, $viewId, $branchId) : null;

$css = '
.sess { display:flex; gap:12px; align-items:center; flex-wrap:wrap; background:#fff; border-radius:16px; padding:13px 14px; text-decoration:none; color:inherit; margin-bottom:8px; box-shadow:var(--shadow); }
.sess:active { transform:scale(.99); }
.sess .s-main { flex:1 1 200px; min-width:0; } .sess strong { font-size:14px; font-weight:800; }
.prog { height:8px; background:#EDE7DD; border-radius:99px; overflow:hidden; width:120px; } .prog span { display:block; height:100%; background:linear-gradient(90deg,#16A34A,#0F754C); border-radius:99px; }
.ln { display:grid; grid-template-columns: 1fr 120px 140px; gap:8px; align-items:center; padding:12px; margin-bottom:8px; background:var(--fill); border-radius:14px; }
.ln.has-cost { grid-template-columns: 1fr 120px 140px 130px; }
.ln .nm strong { font-size:14px; font-weight:700; display:block; margin-bottom:2px; }
.ln.done { background:#E9F6EF; } .ln.done .nm strong::before { content:"✓ "; color: var(--green); }
.ln input, .ln select { min-height:44px; padding:8px 10px; border:1px solid var(--border); border-radius:12px; font-size:14px; font-family:inherit; width:100%; background:#fff; }
.ln input:focus, .ln select:focus { outline:none; border-color:var(--red); box-shadow:0 0 0 4px rgba(184,41,41,.10); }
.ln input.q { font-weight:800; text-align:center; font-size:17px; }
@media (max-width: 640px) { .ln, .ln.has-cost { grid-template-columns: 1fr 1fr; } .ln .nm { grid-column: 1 / -1; } }
.sticky-bar { position: sticky; bottom: 0; background: rgba(255,255,255,.96); backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px); border-top: 1px solid var(--border); padding: 12px; display:flex; gap:8px; justify-content:space-between; align-items:center; flex-wrap:wrap; margin: 8px -16px -16px; border-radius: 0 0 18px 18px; }
.var-pos { color: var(--green); font-weight:700; } .var-neg { color: #B42318; font-weight:700; }
.sumgrid { display:grid; grid-template-columns: repeat(3, 1fr); gap:8px; margin-bottom:12px; }
.sumgrid div { background:var(--fill); border-radius:14px; padding:11px; } .sumgrid small { display:block; font-size:11px; color:var(--muted); font-weight:700; } .sumgrid strong { font-size:16px; font-weight:800; }
.store-pick { display:grid; grid-template-columns: repeat(2, 1fr); gap:8px; } @media (min-width: 800px) { .store-pick { grid-template-columns: repeat(4, 1fr); } }
.store-pick label { background:var(--fill); border:2px solid transparent; border-radius:14px; padding:12px; cursor:pointer; font-size:13px; font-weight:700; display:flex; gap:6px; align-items:center; }
.store-pick label:has(input:checked) { border-color: var(--red); background:#FDF0F0; }
.store-pick input:checked + span { color: var(--red); }
';
$right = invl_branch_switcher($branchId, $branches, 'stock_count.php') . '<a class="btn btn-light btn-sm" href="inventory_items.php"><i class="bi bi-card-list"></i> بطاقات الأصناف</a>';
invl_head('الجرد وتسوية المخزون', '📍 ' . invl_h($branches[$branchId] ?? ''), $css, $right);
echo invl_flash_html();

if ($cnt):
    $lines = sc_lines($pdo, $viewId);
    $isDraft = $cnt['status'] === 'draft';
    $isOpening = $cnt['kind'] === 'opening';
    $s = $stores[$cnt['store']] ?? ['label' => $cnt['store'], 'emoji' => '📦'];
    $done = count(array_filter($lines, fn($l) => $l['counted_qty'] !== null));
    $unitsBy = [];
    foreach ($pdo->query("SELECT item_id, unit_name, factor FROM inv_item_units ORDER BY factor") as $u) $unitsBy[(int)$u['item_id']][$u['unit_name']] = (float)$u['factor'];
?>
    <div class="card">
        <div class="card-title"><?php echo $s['emoji']; ?> <?php echo invl_h($kinds[$cnt['kind']] ?? ''); ?> — <?php echo invl_h($s['label']); ?>
            <span class="badge <?php echo $isDraft ? 'b-orange' : 'b-green'; ?>" style="margin-right:auto;"><?php echo $isDraft ? 'مسودة' : 'معتمد'; ?></span></div>
        <div class="muted">فتحه <?php echo invl_h($userNames[(int)$cnt['created_by']] ?? '—'); ?> · <?php echo invl_h(date('Y-m-d H:i', strtotime($cnt['created_at']))); ?>
            <?php if (!$isDraft): ?> · اعتمده <?php echo invl_h($userNames[(int)$cnt['posted_by']] ?? '—'); ?> · <?php echo invl_h((string)$cnt['posted_at']); ?><?php echo $cnt['voucher_no'] ? ' · سند ' . invl_h($cnt['voucher_no']) : ''; ?><?php endif; ?></div>
        <?php if ($isDraft): ?>
            <div class="row-flex" style="display:flex; gap:10px; align-items:center; margin-top:10px;"><div class="prog"><span style="width:<?php echo $lines ? round($done / count($lines) * 100) : 0; ?>%"></span></div><span class="muted">تم عدّ <?php echo $done; ?> من <?php echo count($lines); ?></span></div>
        <?php endif; ?>
    </div>

    <?php if ($isDraft): ?>
        <div class="card">
            <div class="alert alert-info" style="margin-bottom:10px;">✍️ اكتب الكمية الموجودة <strong>فعلياً</strong> في <?php echo invl_h($s['label']); ?>. اختر الوحدة التي عددت بها (مثلاً كيس 25 كيلو) وسيحوّلها النظام. اترك الخانة فارغة للصنف الذي لم تعدّه.
                <?php if ($isOpening): ?><br>💰 الجرد الافتتاحي: اكتب تكلفة الوحدة المختارة للأصناف التي بلا تكلفة، حتى تصح تكلفة المبيعات.<?php endif; ?></div>
            <input class="inp" id="q" placeholder="🔍 ابحث عن صنف" oninput="filt()" style="margin-bottom:6px;">
            <form method="POST" id="cntForm">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="count_id" value="<?php echo $viewId; ?>">
                <?php foreach ($lines as $l):
                    $lid = (int)$l['id']; $units = [$l['unit'] => 1.0] + ($unitsBy[(int)$l['master_id']] ?? []);
                    $showCost = $isOpening || (float)$l['cur_cost'] <= 0;
                ?>
                    <div class="ln <?php echo $showCost ? 'has-cost' : ''; ?> <?php echo $l['counted_qty'] !== null ? 'done' : ''; ?>" data-n="<?php echo invl_h(mb_strtolower($l['item_name'])); ?>">
                        <div class="nm"><strong><?php echo invl_h($l['item_name']); ?></strong>
                            <?php if ($canPost): ?><span class="muted">رصيد النظام: <span class="num"><?php echo invm_fmt((float)$l['cur_qty']); ?></span> <?php echo invl_h($l['unit']); ?></span><?php endif; ?>
                            <?php if ((float)$l['cur_cost'] <= 0): ?> <span class="badge b-orange">بلا تكلفة</span><?php endif; ?></div>
                        <input class="q num" type="number" step="0.001" min="0" inputmode="decimal" name="q[<?php echo $lid; ?>]" value="<?php echo $l['counted_qty'] !== null ? invm_num((float)$l['counted_qty']) : ''; ?>" placeholder="الكمية" oninput="this.closest('.ln').classList.toggle('done', this.value!=='')">
                        <select name="u[<?php echo $lid; ?>]"><?php foreach ($units as $un => $uf): ?><option value="<?php echo invl_h($un); ?>"><?php echo invl_h($un); ?><?php echo $uf != 1 ? ' (' . invm_fmt($uf) . ')' : ''; ?></option><?php endforeach; ?></select>
                        <?php if ($showCost): ?><input class="num" type="number" step="0.00001" min="0" name="c[<?php echo $lid; ?>]" value="<?php echo $l['new_cost'] !== null ? rtrim(rtrim(number_format((float)$l['new_cost'], 6, '.', ''), '0'), '.') : ''; ?>" placeholder="تكلفة الوحدة"><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (!$lines): ?><p class="muted" style="padding:14px 0;">لا توجد أصناف في هذا المخزن بعد. أضف الأصناف بالأسفل.</p><?php endif; ?>
                <div class="sticky-bar">
                    <button class="btn btn-green" name="act" value="save"><i class="bi bi-save"></i> حفظ المسودة</button>
                    <?php if ($canPost): ?>
                        <span style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                            <label class="muted" style="font-weight:700;"><input type="checkbox" name="zero_uncounted" value="1" <?php echo $isOpening ? 'checked' : ''; ?>> الأصناف غير المعدودة = صفر</label>
                            <button class="btn btn-red" name="act" value="post" onclick="return confirm('اعتماد الجرد؟ ستُستبدل أرصدة <?php echo invl_h($s['label']); ?> بالكميات المعدودة ويُسجَّل الفرق. لا يمكن التراجع.')"><i class="bi bi-check2-all"></i> اعتماد وتسوية</button>
                        </span>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <div class="card">
            <div class="card-title"><i class="bi bi-plus-circle"></i> صنف موجود في المخزن وغير ظاهر بالقائمة؟</div>
            <form method="POST" style="display:flex; gap:8px; flex-wrap:wrap; align-items:flex-end;">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="count_id" value="<?php echo $viewId; ?>"><input type="hidden" name="act" value="add_item">
                <div class="fg" style="flex:2 1 220px;"><label>اسم الصنف (اختر من القائمة أو اكتب اسماً جديداً)</label><input class="inp" name="item_name" list="allItems" required autocomplete="off"></div>
                <div class="fg"><label>وحدة الصرف (للصنف الجديد)</label><select class="inp" name="base_unit"><?php foreach (invm_base_units() as $u): ?><option><?php echo $u; ?></option><?php endforeach; ?></select></div>
                <button class="btn btn-light"><i class="bi bi-plus"></i> إضافة</button>
            </form>
            <datalist id="allItems"><?php foreach ($pdo->query("SELECT name_ar FROM inv_items WHERE is_active = 1 ORDER BY name_ar")->fetchAll(PDO::FETCH_COLUMN) as $n): ?><option value="<?php echo invl_h($n); ?>"><?php endforeach; ?></datalist>
            <form method="POST" style="margin-top:12px; text-align:left;" onsubmit="return confirm('إلغاء مسودة الجرد؟ لن تتغير الأرصدة.')">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="count_id" value="<?php echo $viewId; ?>"><input type="hidden" name="act" value="cancel">
                <button class="btn btn-ghost-red btn-sm"><i class="bi bi-x-circle"></i> إلغاء المسودة</button>
            </form>
        </div>

        <?php if ($canPost && $done): // معاينة الفروقات قبل الاعتماد
            $pv = []; $short = 0; $surplus = 0;
            foreach ($lines as $l) { if ($l['counted_qty'] === null) continue; $d = (float)$l['counted_qty'] - (float)$l['cur_qty']; if (abs($d) < 0.0005) continue; $c = $l['new_cost'] !== null ? (float)$l['new_cost'] : (float)$l['cur_cost']; $pv[] = [$l, $d, $d * $c]; if ($d < 0) $short += $d * $c; else $surplus += $d * $c; }
            usort($pv, fn($a, $b) => abs($b[2]) <=> abs($a[2]));
        ?>
            <div class="card">
                <div class="card-title"><i class="bi bi-eye"></i> معاينة الفروقات قبل الاعتماد (الأصناف المعدودة)</div>
                <div class="sumgrid"><div><small>عجز</small><strong class="var-neg num"><?php echo number_format($short, 3); ?></strong></div><div><small>زيادة</small><strong class="var-pos num"><?php echo number_format($surplus, 3); ?></strong></div><div><small>الصافي</small><strong class="num"><?php echo number_format($short + $surplus, 3); ?></strong></div></div>
                <?php if ($pv): ?><div class="tbl-wrap"><table class="tbl"><tr><th>الصنف</th><th>النظام</th><th>المعدود</th><th>الفرق</th><th>القيمة</th></tr>
                <?php foreach (array_slice($pv, 0, 40) as [$l, $d, $v]): ?><tr><td><?php echo invl_h($l['item_name']); ?></td><td class="num"><?php echo invm_fmt((float)$l['cur_qty']); ?></td><td class="num"><?php echo invm_fmt((float)$l['counted_qty']); ?></td><td class="num <?php echo $d < 0 ? 'var-neg' : 'var-pos'; ?>"><?php echo ($d > 0 ? '+' : '') . invm_fmt($d); ?> <?php echo invl_h($l['unit']); ?></td><td class="num <?php echo $v < 0 ? 'var-neg' : 'var-pos'; ?>"><?php echo number_format($v, 3); ?></td></tr><?php endforeach; ?>
                </table></div><?php else: ?><p class="muted">لا فروقات في الأصناف المعدودة.</p><?php endif; ?>
            </div>
        <?php endif; ?>

    <?php else: // تقرير جرد معتمد
        $rep = []; $short = 0; $surplus = 0;
        foreach ($lines as $l) { $d = (float)$l['counted_qty'] - (float)$l['system_qty']; if ($l['counted_qty'] === null || abs($d) < 0.0005) continue; $v = $d * (float)$l['unit_cost']; $rep[] = [$l, $d, $v]; if ($v < 0) $short += $v; else $surplus += $v; }
        usort($rep, fn($a, $b) => abs($b[2]) <=> abs($a[2]));
    ?>
        <div class="card">
            <div class="card-title"><i class="bi bi-bar-chart"></i> تقرير الفروقات</div>
            <div class="sumgrid"><div><small>عجز</small><strong class="var-neg num"><?php echo number_format($short, 3); ?></strong></div><div><small>زيادة</small><strong class="var-pos num"><?php echo number_format($surplus, 3); ?></strong></div><div><small>الصافي</small><strong class="num"><?php echo number_format($short + $surplus, 3); ?></strong></div></div>
            <?php if ($rep): ?><div class="tbl-wrap"><table class="tbl"><tr><th>الصنف</th><th>رصيد النظام</th><th>المعدود</th><th>الفرق</th><th>تكلفة الوحدة</th><th>القيمة</th></tr>
            <?php foreach ($rep as [$l, $d, $v]): ?><tr><td><?php echo invl_h($l['item_name']); ?></td><td class="num"><?php echo invm_fmt((float)$l['system_qty']); ?></td><td class="num"><?php echo invm_fmt((float)$l['counted_qty']); ?></td>
                <td class="num <?php echo $d < 0 ? 'var-neg' : 'var-pos'; ?>"><?php echo ($d > 0 ? '+' : '') . invm_fmt($d); ?> <?php echo invl_h($l['unit']); ?></td><td class="num muted"><?php echo rtrim(rtrim(number_format((float)$l['unit_cost'], 5), '0'), '.'); ?></td>
                <td class="num <?php echo $v < 0 ? 'var-neg' : 'var-pos'; ?>"><?php echo number_format($v, 3); ?></td></tr><?php endforeach; ?>
            </table></div><?php else: ?><p class="muted">✨ لا توجد فروقات.</p><?php endif; ?>
        </div>
    <?php endif; ?>
    <p><a class="btn btn-light btn-sm" href="stock_count.php"><i class="bi bi-arrow-right"></i> كل عمليات الجرد</a></p>

<?php else:
    $sess = $pdo->prepare("SELECT c.*, (SELECT COUNT(*) FROM inv_count_lines l WHERE l.count_id = c.id) n, (SELECT COUNT(*) FROM inv_count_lines l WHERE l.count_id = c.id AND l.counted_qty IS NOT NULL) d FROM inv_counts c WHERE c.branch_id = ? ORDER BY c.status = 'draft' DESC, c.id DESC LIMIT 60");
    $sess->execute([$branchId]);
    $sess = $sess->fetchAll(PDO::FETCH_ASSOC);
    $anyOpening = (bool)array_filter($sess, fn($x) => $x['kind'] === 'opening' && $x['status'] === 'posted');
?>
    <?php if (!$anyOpening): ?><div class="alert alert-info">🚀 لم يُعتمد جرد افتتاحي بعد. ابدأ بـ«جرد افتتاحي لكل المخازن» لتصحيح الأرصدة السالبة ووضع تكلفة للأصناف. البيع يستمر طبيعياً أثناء الجرد.</div><?php endif; ?>
    <div class="card">
        <div class="card-title"><i class="bi bi-plus-circle"></i> جرد جديد</div>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>"><input type="hidden" name="act" value="new">
            <div class="store-pick">
                <label><input type="radio" name="store" value="all" checked><span>🗂️ كل المخازن</span></label>
                <?php foreach ($stores as $k => $s): ?><label><input type="radio" name="store" value="<?php echo $k; ?>"><span><?php echo $s['emoji'] . ' ' . invl_h($s['label']); ?></span></label><?php endforeach; ?>
            </div>
            <div style="display:flex; gap:14px; margin:12px 0; flex-wrap:wrap;">
                <label style="font-weight:700; font-size:13px;"><input type="radio" name="kind" value="opening" <?php echo !$anyOpening ? 'checked' : ''; ?>> جرد افتتاحي (أرصدة + تكلفة)</label>
                <label style="font-weight:700; font-size:13px;"><input type="radio" name="kind" value="periodic" <?php echo $anyOpening ? 'checked' : ''; ?>> جرد دوري</label>
            </div>
            <button class="btn btn-red"><i class="bi bi-clipboard-plus"></i> فتح الجرد</button>
        </form>
    </div>
    <div class="card">
        <div class="card-title"><i class="bi bi-list-check"></i> عمليات الجرد</div>
        <?php foreach ($sess as $x): $s = $stores[$x['store']] ?? ['label' => $x['store'], 'emoji' => '📦']; ?>
            <a class="sess" href="stock_count.php?id=<?php echo (int)$x['id']; ?>">
                <div class="s-main"><strong><?php echo $s['emoji'] . ' ' . invl_h($s['label']); ?></strong> <span class="badge"><?php echo invl_h($kinds[$x['kind']] ?? ''); ?></span>
                    <div class="muted"><?php echo invl_h(date('Y-m-d H:i', strtotime($x['created_at']))); ?> · <?php echo invl_h($userNames[(int)$x['created_by']] ?? ''); ?></div></div>
                <?php if ($x['status'] === 'draft'): ?>
                    <div class="prog"><span style="width:<?php echo $x['n'] ? round($x['d'] / $x['n'] * 100) : 0; ?>%"></span></div><span class="muted"><?php echo (int)$x['d']; ?>/<?php echo (int)$x['n']; ?></span><span class="badge b-orange">مسودة</span>
                <?php else: ?>
                    <span class="num <?php echo (float)$x['diff_value'] < 0 ? 'var-neg' : 'var-pos'; ?>"><?php echo number_format((float)$x['diff_value'], 3); ?></span><span class="badge b-green">معتمد</span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
        <?php if (!$sess): ?><p class="muted">لا توجد عمليات جرد بعد.</p><?php endif; ?>
    </div>
<?php endif;
invl_foot('function filt(){ const q=(document.getElementById("q")||{}).value||""; document.querySelectorAll(".ln").forEach(r=>r.style.display=(!q||r.dataset.n.includes(q.toLowerCase()))?"":"none"); }');
