<?php
// المنيو والطلب من الطاولة بـ QR: إدارة الطاولات وطباعة ملصق لكل طاولة (باقة Pro)
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true)) { header('Location: login.php'); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/table_qr_lib.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$isExec = ($_SESSION['role'] ?? '') === 'executive';
tq_db($pdo);
$branches = tq_branches($pdo);
$branch = (int)($_GET['branch'] ?? $_POST['branch'] ?? ($_SESSION['branch_id'] ?? array_key_first($branches)));
if (!$isExec) $branch = (int)($_SESSION['branch_id'] ?? 1);          // مدير الفرع: فرعه فقط
if (!isset($branches[$branch])) $branch = (int)array_key_first($branches);
$self = 'tables_qr.php?branch=' . $branch;
$flash = $_SESSION['tq_flash'] ?? ''; unset($_SESSION['tq_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && tq_allowed()) {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) { $_SESSION['tq_flash'] = 'انتهت الجلسة، حدّث الصفحة.'; header('Location: ' . $self); exit; }
    $act = (string)($_POST['act'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($act === 'mode') {
        tq_set_mode($pdo, (string)($_POST['mode'] ?? 'order'));
        $_SESSION['tq_flash'] = (($_POST['mode'] ?? '') === 'menu') ? '✅ ملصقات الطاولات تعرض المنيو فقط.' : '✅ ملصقات الطاولات تعرض المنيو مع زر «اطلب من طاولتك».';
    } elseif ($act === 'loyalty') {
        $on = !empty($_POST['loyalty_on']);
        tq_set_loyalty_visible($pdo, $on);
        $_SESSION['tq_flash'] = $on ? '✅ قسم «كسب نقاط الولاء» ظاهر في منيو الطاولة.' : '✅ تم إخفاء قسم «كسب نقاط الولاء» من منيو الطاولة.';
    } elseif ($act === 'add') {
        $n = tq_add_range($pdo, $branch, (int)($_POST['from'] ?? 1), (int)($_POST['to'] ?? 1));
        $_SESSION['tq_flash'] = $n ? "✅ تمت إضافة $n طاولة." : 'هذه الأرقام موجودة مسبقاً.';
    } elseif ($act === 'toggle') {
        $pdo->prepare('UPDATE cafe_tables SET active = 1 - active WHERE id = ? AND branch_id = ?')->execute([$id, $branch]);
    } elseif ($act === 'renew') {
        // رمز جديد: الملصق القديم يتوقف (مثلاً إذا صُوّر الرمز وانتشر خارج المقهى)
        $pdo->prepare('UPDATE cafe_tables SET token = ? WHERE id = ? AND branch_id = ?')->execute([bin2hex(random_bytes(8)), $id, $branch]);
        $_SESSION['tq_flash'] = '🔄 تم تغيير رمز الطاولة — اطبع ملصقها الجديد، والقديم لم يعد يعمل.';
    } elseif ($act === 'delete') {
        $pdo->prepare('DELETE FROM cafe_tables WHERE id = ? AND branch_id = ?')->execute([$id, $branch]);
    }
    header('Location: ' . $self); exit;
}

$tables = tq_tables($pdo, $branch);
$mode = tq_mode($pdo);
$tqLoyalty = tq_loyalty_visible($pdo);
$scanTxt = $mode === 'order' ? '📱 امسح للمنيو والطلب' : '📱 امسح لعرض المنيو';

/* ════ صفحة الطباعة: ملصق لكل طاولة ════ */
if (isset($_GET['print']) && tq_allowed()) {
    $only = (int)($_GET['only'] ?? 0);
    $general = isset($_GET['general']);
    $list = $general ? [['id' => 0, 'table_no' => 0, 'token' => '']] : array_values(array_filter($tables, fn($t) => $t['active'] && (!$only || (int)$t['id'] === $only)));
    $size = in_array($_GET['size'] ?? '', ['a6', 'sq', 'a5'], true) ? $_GET['size'] : 'a6';
    $dims = ['a6' => ['105mm', '148mm', 'A6 (4 في ورقة A4)'], 'sq' => ['90mm', '90mm', '9×9 سم'], 'a5' => ['148mm', '210mm', 'A5']];
    [$w, $hh] = $dims[$size];
    ?><!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ملصقات المنيو — <?= $h(CAFE_COMPANY) ?></title><script src="qrcode.js"></script>
<style>@page{size:A4;margin:6mm}*{box-sizing:border-box;margin:0;padding:0}body{font-family:Tahoma,Arial,sans-serif;background:#e9e6df}
.bar{position:sticky;top:0;display:flex;gap:8px;flex-wrap:wrap;justify-content:center;align-items:center;padding:10px;background:#111;color:#fff;z-index:5}
.bar a,.bar button{font:inherit;font-size:14px;border:1px solid #555;background:#222;color:#fff;padding:7px 14px;border-radius:8px;cursor:pointer;text-decoration:none}.bar .on,.bar .go{background:#F5C518;color:#111;border-color:#F5C518;font-weight:700}
.sheet{display:flex;flex-wrap:wrap;gap:4mm;justify-content:center;padding:6mm}
.st{width:<?= $w ?>;height:<?= $hh ?>;background:#B82929;color:#fff;border-radius:5mm;display:flex;flex-direction:column;align-items:center;justify-content:space-evenly;text-align:center;padding:5mm;break-inside:avoid;page-break-inside:avoid;box-shadow:0 4px 18px #0002}
.org{display:flex;align-items:center;gap:2.5mm;font-weight:800;font-size:4.6mm}.org img{width:9mm;height:9mm;background:#fff;border-radius:2mm;object-fit:contain}
.tn{font-size:4mm;opacity:.9}.tn b{display:block;font-size:13mm;line-height:1;font-weight:900;opacity:1}
.qr{background:#fff;border-radius:3.5mm;padding:2.5mm}.qr svg{display:block;width:46mm;height:46mm}
.sc{background:#F5C518;color:#111;font-weight:900;font-size:4.6mm;padding:1.4mm 5mm;border-radius:20mm}.ft{font-size:3mm;opacity:.9;line-height:1.5}
.st.sq{padding:3.5mm}.st.sq .ft,.st.sq .org{display:none}.st.sq .qr svg{width:42mm;height:42mm}.st.sq .tn b{font-size:9mm}
.st.a5 .qr svg{width:80mm;height:80mm}.st.a5 .tn b{font-size:20mm}.st.a5 .sc{font-size:7mm}.st.a5 .org{font-size:7mm}
@media print{body{background:#fff}.bar{display:none}.sheet{padding:0}.st{box-shadow:none}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}}</style></head><body>
<div class="bar"><span>المقاس:</span><?php foreach ($dims as $k => $d): ?><a class="<?= $k === $size ? 'on' : '' ?>" href="<?= $h($self . '&print=1&size=' . $k . ($only ? '&only=' . $only : '') . ($general ? '&general=1' : '')) ?>"><?= $h($d[2]) ?></a><?php endforeach; ?>
<button class="go" onclick="print()">🖨️ طباعة</button><a href="<?= $h($self) ?>">↩ رجوع</a></div>
<div class="sheet">
<?php foreach ($list as $t): ?>
  <div class="st <?= $h($size) ?>">
    <div class="org"><img src="logo_cup.png" alt=""><?= $h(CAFE_COMPANY) ?></div>
    <?php if ($general): ?><div class="tn">المنيو<b style="font-size:9mm">☕</b></div>
    <div class="qr" data-u="<?= $h(tq_menu_url()) ?>"></div>
    <div class="sc">📱 امسح لعرض المنيو</div>
    <div class="ft">قائمتنا محدّثة دائماً بالأصناف والأسعار</div>
    <?php else: ?><div class="tn">طاولة<b><?= (int)$t['table_no'] ?></b></div>
    <div class="qr" data-u="<?= $h(tq_url($t)) ?>"></div>
    <div class="sc"><?= $h($scanTxt) ?></div>
    <div class="ft"><?= $mode === 'order' ? 'بدون تطبيق وبدون انتظار — الطلب يصل للكاشير مباشرة' : 'قائمتنا محدّثة دائماً بالأصناف والأسعار' ?></div><?php endif; ?>
  </div>
<?php endforeach; if (!$list): ?><p style="padding:30px">لا توجد طاولات مفعّلة.</p><?php endif; ?>
</div>
<script>document.querySelectorAll(".qr").forEach(function(e){var q=qrcode(0,"Q");q.addData(e.dataset.u);q.make();e.innerHTML=q.createSvgTag({cellSize:6,margin:1,scalable:true})});</script>
</body></html><?php
    exit;
}

lp_head('المنيو والطلب من الطاولة بـ QR', '<script src="qrcode.js"></script><style>.tq{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px}.tq .t{background:#fff;border:1px solid var(--pos-border);border-radius:14px;padding:12px;text-align:center}.tq .t.off{opacity:.5}.tq .q{width:110px;margin:6px auto}.tq .q svg{width:100%;height:auto;display:block}.tq .no{font-size:22px;font-weight:900;color:var(--pos-red)}.tq form{display:inline}.acts{display:flex;gap:4px;flex-wrap:wrap;justify-content:center;margin-top:6px}</style>');
lp_head_end($tables && tq_allowed() ? '<a class="btn" href="' . $h($self) . '&print=1" target="_blank"><i class="bi bi-printer"></i> طباعة ملصقات كل الطاولات</a>' : '');
if ($flash) echo '<div class="alert ' . (str_starts_with($flash, 'انتهت') ? 'err' : 'ok') . '">' . $h($flash) . '</div>';
if (!tq_allowed()) { echo '<div class="card"><p class="muted">المنيو والطلب من الطاولة بـ QR من مزايا باقة Pro. يمكنك الترقية من المتجر بفرق السعر فقط.</p></div>'; lp_foot(); exit; }
?>
<div class="card">
  <h2><i class="bi bi-qr-code"></i> المنيو على الطاولة بـ QR</h2>
  <p class="muted">لكل طاولة ملصق QR خاص. يمسحه الزبون بكاميرا جواله (بدون تطبيق) فيظهر له <b>المنيو الرقمي</b>: الأقسام والأصناف بصورها وأسعارها وأحجامها وإضافاتها. المنيو يُقرأ مباشرة من صفحة المنتجات، فأي صنف تضيفه أو سعر تغيّره أو منتج توقف عرضه أونلاين يتحدث عند الزبون فوراً بدون طباعة ملصق جديد.</p>
  <form method="post" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="mode"><input type="hidden" name="branch" value="<?= $branch ?>">
    <b style="font-size:14px">عند مسح ملصق الطاولة:</b>
    <label style="display:flex;gap:6px;align-items:center;background:#FAF8F4;border:2px solid <?= $mode === 'menu' ? 'var(--pos-red)' : '#e5e5e5' ?>;border-radius:10px;padding:8px 12px;cursor:pointer"><input type="radio" name="mode" value="menu" <?= $mode === 'menu' ? 'checked' : '' ?> onchange="this.form.submit()"> 📖 المنيو فقط (عرض)</label>
    <label style="display:flex;gap:6px;align-items:center;background:#FAF8F4;border:2px solid <?= $mode === 'order' ? 'var(--pos-red)' : '#e5e5e5' ?>;border-radius:10px;padding:8px 12px;cursor:pointer"><input type="radio" name="mode" value="order" <?= $mode === 'order' ? 'checked' : '' ?> onchange="this.form.submit()"> 🛎️ المنيو + الطلب من الطاولة</label>
  </form>
  <form method="post" style="margin-top:10px">
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="loyalty"><input type="hidden" name="branch" value="<?= $branch ?>">
    <label style="display:inline-flex;gap:8px;align-items:center;background:<?= $tqLoyalty ? '#ECFDF5' : '#FAF8F4' ?>;border:2px solid <?= $tqLoyalty ? '#10B981' : '#e5e5e5' ?>;border-radius:10px;padding:8px 12px;cursor:pointer;font-weight:700">
      <input type="checkbox" name="loyalty_on" value="1" <?= $tqLoyalty ? 'checked' : '' ?> onchange="this.form.submit()" style="width:18px;height:18px;cursor:pointer">
      ⭐ إظهار «كسب نقاط الولاء» في منيو الطاولة
    </label>
    <span class="muted" style="font-size:12px;margin-inline-start:6px"><?= $tqLoyalty ? 'ظاهر للزبون: خانة رقمه وشريط النقاط.' : 'مخفي: لا تظهر للزبون خانة الرقم ولا شريط النقاط.' ?></span>
  </form>
  <p class="muted" style="margin-top:8px">في «المنيو + الطلب» يظهر للزبون زر «اطلب من طاولتك» فيصل طلبه للكاشير بعنوان <b>🍽️ طاولة رقم</b> بدون أن ينادي أحداً.</p>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
    <a class="btn ghost" href="<?= $h(tq_menu_url()) ?>" target="_blank"><i class="bi bi-eye"></i> معاينة المنيو</a>
    <a class="btn ghost" href="<?= $h($self) ?>&print=1&general=1" target="_blank"><i class="bi bi-printer"></i> ملصق منيو عام (للواجهة أو الكاونتر)</a>
  </div>
  <?php if (count($branches) > 1 && $isExec): ?>
  <form method="get" style="margin-top:10px"><label class="muted">الفرع: </label><select name="branch" onchange="this.form.submit()" style="padding:8px;border-radius:8px;border:1px solid #CBD5E0">
  <?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>" <?= $bid === $branch ? 'selected' : '' ?>><?= $h($bn) ?></option><?php endforeach; ?></select></form>
  <?php endif; ?>
</div>

<div class="card"><h2><i class="bi bi-plus-circle"></i> إضافة طاولات</h2>
  <form method="post" class="row" style="align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="add"><input type="hidden" name="branch" value="<?= $branch ?>">
    <div class="fg"><label>من طاولة رقم</label><input type="number" name="from" min="1" max="999" value="<?= $tables ? (int)end($tables)['table_no'] + 1 : 1 ?>" required></div>
    <div class="fg"><label>إلى طاولة رقم</label><input type="number" name="to" min="1" max="999" value="<?= $tables ? (int)end($tables)['table_no'] + 1 : 10 ?>" required></div>
    <div class="fg"><button class="btn green">إضافة</button></div>
  </form>
</div>

<div class="card"><h2><i class="bi bi-grid-3x3-gap"></i> طاولات <?= $h($branches[$branch] ?? '') ?> (<?= count($tables) ?>)</h2>
<?php if (!$tables): ?><p class="muted">لا توجد طاولات بعد. أضف أرقام طاولاتك من الأعلى ثم اطبع الملصقات.</p><?php else: ?>
<div class="tq">
<?php foreach ($tables as $t): ?>
  <div class="t<?= $t['active'] ? '' : ' off' ?>">
    <div class="no">طاولة <?= (int)$t['table_no'] ?></div>
    <div class="q" data-u="<?= $h(tq_url($t)) ?>"></div>
    <div class="acts">
      <a class="btn sm" href="<?= $h($self) ?>&print=1&only=<?= (int)$t['id'] ?>" target="_blank" title="طباعة"><i class="bi bi-printer"></i></a>
      <?php foreach ([['toggle', $t['active'] ? 'إيقاف' : 'تفعيل', ''], ['renew', 'رمز جديد', 'تغيير الرمز يوقف الملصق القديم لهذه الطاولة. متابعة؟'], ['delete', 'حذف', 'حذف الطاولة وملصقها؟']] as [$a, $l, $c]): ?>
      <form method="post"<?= $c ? ' onsubmit="return confirm(\'' . $h($c) . '\')"' : '' ?>><input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="<?= $a ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><input type="hidden" name="branch" value="<?= $branch ?>"><button class="btn sm ghost"><?= $h($l) ?></button></form>
      <?php endforeach; ?>
    </div>
  </div>
<?php endforeach; ?>
</div><?php endif; ?></div>
<?php
lp_foot('<script>document.querySelectorAll(".q").forEach(function(e){var q=qrcode(0,"M");q.addData(e.dataset.u);q.make();e.innerHTML=q.createSvgTag({cellSize:3,margin:1,scalable:true})});</script>');
