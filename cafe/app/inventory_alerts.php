<?php
// inventory_alerts.php
// 🔔 تنبيهات المخزون: الحد الأدنى لكل صنف في كل مخزن، ولغة إشعارات كل موظف، وسجل التنبيهات المرسلة.
// الضبط حصري للمدير التنفيذي ومدير الفرع. التنبيه يصل للمداومين (مخازن التشغيل) أو للإدارة (المخزن الرئيسي والأوعية).

if (session_status() === PHP_SESSION_NONE) session_start();
$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || !in_array($role, ['executive', 'branch_manager'], true)) { header('Location: login.php'); exit; }
if (file_exists(__DIR__ . '/db.php')) include_once __DIR__ . '/db.php';
require_once __DIR__ . '/inv_alert_lib.php';
require_once __DIR__ . '/inv_layout.php';
if (!isset($pdo)) exit('تعذر الاتصال بقاعدة البيانات.');

$uid  = intval($_SESSION['user_id']);
$csrf = invl_csrf();
try { invm_ensure($pdo); inva_ensure($pdo); } catch (\Throwable $e) { error_log('inva_ensure: ' . $e->getMessage()); exit('تعذر تهيئة التنبيهات.'); }
[$branchId, $branches] = invl_branch($pdo);
$stores = inv_store_types();
$langs  = inva_langs();
$tab = (string)($_GET['tab'] ?? 'limits');
if (!in_array($tab, ['limits', 'langs', 'log'], true)) $tab = 'limits';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    invl_check_csrf();
    $act = (string)($_POST['act'] ?? '');
    try {
        if ($act === 'save_limits') {
            $up = $pdo->prepare('UPDATE inventory SET min_limit = ? WHERE id = ? AND branch_id = ?');
            $n = 0;
            foreach ((array)($_POST['min'] ?? []) as $id => $v) {
                $v = trim((string)$v) === '' ? 0 : max(0, invm_num_in($v));
                $up->execute([$v, intval($id), $branchId]); $n += $up->rowCount();
            }
            invl_flash('ok', '✅ حُفظت الحدود (' . $n . ' تعديل). التنبيه يصل عند نزول الرصيد تحت الحد.');
            inva_tick_later($pdo, true);
            header('Location: inventory_alerts.php?tab=limits' . (isset($_POST['store']) ? '&store=' . urlencode((string)$_POST['store']) : '')); exit;
        }
        if ($act === 'save_langs') {
            $up = $pdo->prepare('UPDATE employees SET lang = ? WHERE id = ?');
            foreach ((array)($_POST['lang'] ?? []) as $eid => $l) if (isset($langs[$l])) $up->execute([$l, intval($eid)]);
            invl_flash('ok', '✅ حُفظت لغات الموظفين.');
            header('Location: inventory_alerts.php?tab=langs'); exit;
        }
        if ($act === 'test_lang') {
            $eid = intval($_POST['emp_id'] ?? 0);
            $st = $pdo->prepare('SELECT name FROM employees WHERE id = ?'); $st->execute([$eid]);
            $users = ss_users_for_employee($pdo, $eid, (string)$st->fetchColumn());
            if (!$users) throw new RuntimeException('هذا الموظف ليس له حساب دخول للنظام، فلا تصله الإشعارات.');
            $vars = ['item_ar' => 'شاي كرك', 'item_en' => 'Karak tea', 'q' => 3, 'unit' => 'لتر', 'who' => inva_user_name($pdo, $uid)];
            $n = inva_send($pdo, $users, $branchId, 'prep', 'req', $vars, 'production.php', 'invtest:' . $eid . ':' . time(), 'هذه رسالة تجربة، لا تحضّر شيئاً');
            invl_flash('ok', $n ? '🔔 أُرسل إشعار تجربة للموظف بلغته.' : 'تعذر الإرسال.');
            header('Location: inventory_alerts.php?tab=langs'); exit;
        }
        throw new RuntimeException('إجراء غير مسموح.');
    } catch (\Throwable $e) {
        if (!($e instanceof RuntimeException)) error_log('inventory_alerts: ' . $e->getMessage());
        invl_flash('err', $e instanceof RuntimeException ? $e->getMessage() : 'تعذر تنفيذ العملية.');
        header('Location: inventory_alerts.php?tab=' . $tab); exit;
    }
}

$css = <<<CSS
.schips { display:flex; gap:6px; overflow-x:auto; scrollbar-width:none; margin:0 -14px 12px; padding:2px 14px; }
.schips::-webkit-scrollbar { display:none; }
.schip { flex:0 0 auto; padding:8px 13px; border-radius:99px; background:#fff; box-shadow:var(--shadow); font-size:12.5px; font-weight:700; color:var(--ink); text-decoration:none; white-space:nowrap; }
.schip.on { background:var(--ink); color:#fff; }
.schip small { opacity:.7; font-weight:600; }
.lim-list { background:#fff; border-radius:18px; box-shadow:var(--shadow); overflow:hidden; }
.lim { display:grid; grid-template-columns:minmax(0,1fr) 112px; gap:10px; align-items:center; padding:11px 14px; border-bottom:1px solid #F2EEE7; }
.lim:last-child { border-bottom:none; }
.lim .nm b { display:block; font-size:14px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.lim .nm span { font-size:11.5px; color:var(--muted); }
.lim .nm .st { font-weight:700; }
.lim.low { background:#FFFBF0; } .lim.out { background:#FFF5F5; }
.lim input { text-align:center; font-weight:800; min-height:42px; }
.sug { border:none; background:#EAF1FE; color:#1E40AF; border-radius:99px; font-size:11px; font-weight:700; padding:2px 8px; cursor:pointer; font-family:inherit; }
.sticky-save { position:sticky; bottom:0; padding:12px 0 4px; background:linear-gradient(180deg,rgba(245,242,237,0),var(--bg-main) 40%); display:flex; gap:8px; }
.sticky-save .btn { flex:1; padding:14px; font-size:15px; }
.emp { display:grid; grid-template-columns:minmax(0,1fr) 170px auto; gap:8px; align-items:center; padding:11px 14px; border-bottom:1px solid #F2EEE7; }
.emp:last-child { border-bottom:none; }
.emp b { font-size:14px; } .emp small { display:block; color:var(--muted); font-size:11.5px; }
@media (max-width:560px){ .emp { grid-template-columns:minmax(0,1fr) auto; } .emp select { grid-column:1 / -1; grid-row:2; } }
.lg { display:flex; gap:10px; padding:11px 14px; border-bottom:1px solid #F2EEE7; }
.lg:last-child { border-bottom:none; }
.lg .ic { width:34px; height:34px; border-radius:10px; display:grid; place-items:center; flex:0 0 34px; background:#F1ECE4; }
.lg.k-inv_out .ic { background:#FDE8E8; } .lg.k-inv_low .ic { background:#FEF3DC; } .lg.k-prep .ic, .lg.k-prep_done .ic { background:#EAF1FE; }
.lg b { font-size:13.5px; display:block; } .lg p { font-size:12px; color:#4B4F5B; white-space:pre-line; margin-top:2px; } .lg small { color:var(--muted); font-size:11px; }
CSS;
$right = invl_branch_switcher($branchId, $branches, 'inventory_alerts.php?tab=' . $tab);
invl_head('تنبيهات المخزون', '📍 ' . invl_h($branches[$branchId] ?? '') . ' · يصل التنبيه للمداومين بلغة كل موظف', $css, $right);
echo invl_flash_html();
?>
<nav class="tabs">
    <a class="tab <?php echo $tab === 'limits' ? 'active' : ''; ?>" href="inventory_alerts.php?tab=limits">📉 الحد الأدنى</a>
    <a class="tab <?php echo $tab === 'langs' ? 'active' : ''; ?>" href="inventory_alerts.php?tab=langs">🌐 لغات الموظفين</a>
    <a class="tab <?php echo $tab === 'log' ? 'active' : ''; ?>" href="inventory_alerts.php?tab=log">🧾 السجل</a>
</nav>
<?php
if ($tab === 'limits'):
    $store = (string)($_GET['store'] ?? 'kitchen_fluid');
    if (!isset($stores[$store])) $store = 'kitchen_fluid';
    $cnt = [];
    $st = $pdo->prepare('SELECT inventory_type, COUNT(*) c, SUM(min_limit > 0) s FROM inventory WHERE branch_id = ? GROUP BY inventory_type');
    $st->execute([$branchId]);
    foreach ($st as $r) $cnt[$r['inventory_type']] = $r;
    $st = $pdo->prepare('SELECT id, item_name, quantity, unit, min_limit FROM inventory WHERE branch_id = ? AND inventory_type = ? ORDER BY item_name');
    $st->execute([$branchId, $store]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $use = inva_daily_use($pdo, $branchId);
    $ops = in_array($store, inva_ops_stores(), true);
    ?>
    <div class="schips">
        <?php foreach ($stores as $sk => $s): ?>
            <a class="schip <?php echo $sk === $store ? 'on' : ''; ?>" href="inventory_alerts.php?tab=limits&store=<?php echo $sk; ?>"><?php echo $s['emoji'] . ' ' . invl_h($s['short']); ?> <small><?php echo (int)($cnt[$sk]['s'] ?? 0); ?>/<?php echo (int)($cnt[$sk]['c'] ?? 0); ?></small></a>
        <?php endforeach; ?>
    </div>
    <div class="alert alert-info">🔔 عند نزول أي صنف في <b><?php echo invl_h($stores[$store]['label']); ?></b> تحت حدّه يصل تنبيه إلى
        <b><?php echo $ops ? 'الموظفين المداومين الآن ومدير الفرع' : 'مدير الفرع والمدير التنفيذي (للشراء)'; ?></b>، ومرة أخرى إذا نفد. اترك الخانة صفراً لإيقاف التنبيه.
        <br>💡 الرقم الأزرق = متوسط الصرف اليومي آخر 14 يوماً، اضغطه لاعتماده حداً.</div>
    <?php if (!$rows): ?><div class="card empty"><span class="e-ic">📦</span>لا توجد أصناف في هذا المخزن.</div><?php else: ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="save_limits"><input type="hidden" name="store" value="<?php echo invl_h($store); ?>">
        <div class="lim-list">
            <?php foreach ($rows as $r):
                $q = (float)$r['quantity']; $min = (float)$r['min_limit'];
                $cls = $min > 0 ? ($q <= 0.0005 ? 'out' : ($q < $min ? 'low' : '')) : '';
                $sug = isset($use[(int)$r['id']]) ? (float)$use[(int)$r['id']] : 0;
                $sugR = $sug >= 100 ? round($sug, -1) : ($sug >= 10 ? round($sug) : round($sug, 1)); ?>
                <div class="lim <?php echo $cls; ?>">
                    <div class="nm"><b><?php echo invl_h($r['item_name']); ?></b>
                        <span>الرصيد <span class="st num" style="color:<?php echo $cls === 'out' ? '#B42318' : ($cls === 'low' ? '#B45309' : 'inherit'); ?>"><?php echo invm_fmt($q); ?></span> <?php echo invl_h($r['unit']); ?></span>
                        <?php if ($sugR > 0): ?> <button type="button" class="sug" onclick="this.closest('.lim').querySelector('input').value='<?php echo invm_num($sugR); ?>'">≈ <?php echo invm_fmt($sugR); ?>/يوم</button><?php endif; ?>
                    </div>
                    <input class="inp num" name="min[<?php echo (int)$r['id']; ?>]" inputmode="decimal" value="<?php echo $min > 0 ? invm_num($min) : ''; ?>" placeholder="0">
                </div>
            <?php endforeach; ?>
        </div>
        <div class="sticky-save"><button class="btn btn-red">💾 حفظ الحدود</button></div>
    </form>
    <?php endif;

elseif ($tab === 'langs'):
    $st = $pdo->prepare("SELECT e.id, e.name, e.role, e.lang, (SELECT COUNT(*) FROM users u WHERE u.employee_id = e.id OR (COALESCE(u.employee_id, 0) = 0 AND TRIM(u.full_name) = TRIM(e.name))) has_user
        FROM employees e WHERE e.status = 'active' AND (e.branch_id = ? OR e.assigned_branch_id = ?) ORDER BY e.name");
    $st->execute([$branchId, $branchId]);
    $emps = $st->fetchAll(PDO::FETCH_ASSOC);
    ?>
    <div class="alert alert-info">🌐 اختر لغة كل موظف: تصله تنبيهات المخزون وطلبات التحضير بلغته (القوالب مترجمة، وملاحظات المدير تُترجم تلقائياً).
        لتظهر أسماء الأصناف بالإنجليزي اكتب «الاسم بالإنجليزي» في بطاقة الصنف.</div>
    <form method="post" class="lim-list" style="margin-bottom:12px;">
        <input type="hidden" name="csrf_token" value="<?php echo invl_h($csrf); ?>"><input type="hidden" name="act" value="save_langs">
        <?php foreach ($emps as $e): ?>
            <div class="emp">
                <span><b><?php echo invl_h($e['name']); ?></b><small><?php echo invl_h(ss_role_ar((string)$e['role'])); ?><?php echo $e['has_user'] ? '' : ' · ⚠️ بلا حساب دخول (لا تصله إشعارات)'; ?></small></span>
                <select class="inp" name="lang[<?php echo (int)$e['id']; ?>]"><?php foreach ($langs as $lk => $ln): ?><option value="<?php echo $lk; ?>" <?php echo $e['lang'] === $lk ? 'selected' : ''; ?>><?php echo invl_h($ln); ?></option><?php endforeach; ?></select>
                <?php if ($e['has_user']): ?><button class="btn btn-light btn-sm" name="act" value="test_lang" formnovalidate onclick="this.form.querySelector('[name=emp_id]').value='<?php echo (int)$e['id']; ?>'">🔔 تجربة</button><?php else: ?><span></span><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if (!$emps): ?><div class="empty">لا يوجد موظفون نشطون في هذا الفرع.</div><?php endif; ?>
        <input type="hidden" name="emp_id" value="0">
        <div style="padding:12px 14px;"><button class="btn btn-red" style="width:100%;">💾 حفظ اللغات</button></div>
    </form>
    <?php if (inva_ai_key() === ''): ?><div class="alert alert-error">⚠️ خدمة الترجمة الآلية غير مُهيأة على السيرفر: ملاحظات المدير ستصل بالعربية، واللغات غير المكتوبة مسبقاً ستصل بالإنجليزية.</div><?php endif; ?>
    <?php

else:
    $st = $pdo->prepare("SELECT n.kind, n.title, n.body, n.created_at, n.seen_at, COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) uname
        FROM staff_notifications n LEFT JOIN users u ON u.id = n.user_id
        WHERE n.branch_id = ? AND n.kind IN ('inv_low', 'inv_out', 'prep', 'prep_done') ORDER BY n.id DESC LIMIT 100");
    $st->execute([$branchId]);
    $logs = $st->fetchAll(PDO::FETCH_ASSOC);
    $ic = ['inv_low' => '⚠️', 'inv_out' => '🔴', 'prep' => '🫖', 'prep_done' => '✅'];
    ?>
    <div class="lim-list">
        <?php foreach ($logs as $l): ?>
            <div class="lg k-<?php echo invl_h($l['kind']); ?>"><span class="ic"><?php echo $ic[$l['kind']] ?? '🔔'; ?></span>
                <span style="min-width:0;"><b dir="auto"><?php echo invl_h($l['title']); ?></b><p dir="auto"><?php echo invl_h((string)$l['body']); ?></p>
                    <small>👤 <?php echo invl_h((string)$l['uname']); ?> · <?php echo date('m/d H:i', strtotime($l['created_at'])); ?> · <?php echo $l['seen_at'] ? '👁 قرأه' : 'لم يُقرأ بعد'; ?></small></span></div>
        <?php endforeach; ?>
        <?php if (!$logs): ?><div class="empty"><span class="e-ic">🔕</span>لم تُرسل تنبيهات بعد.</div><?php endif; ?>
    </div>
    <?php
endif;
invl_foot();
