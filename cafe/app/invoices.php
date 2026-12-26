<?php
// الفواتير: بحث وعرض فواتير الكاشير، وإلغاء الفاتورة المدفوعة إلغاءً كاملاً (للمدير التنفيذي ومدير الفرع)
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/page_perm_lib.php';
if (empty($_SESSION['user_id']) || (!in_array($_SESSION['role'] ?? '', ['executive', 'branch_manager'], true) && !cafe_page_allowed('invoices'))) { header('Location: login.php'); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inventory_lib.php';
require_once __DIR__ . '/invoice_lib.php';
require_once __DIR__ . '/invoice_void_lib.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$money = fn($v) => number_format((float)$v, 3);
$isExec = ($_SESSION['role'] ?? '') === 'executive';
$myBranch = (int)($_SESSION['branch_id'] ?? 1);
$uid = (int)$_SESSION['user_id'];
iv_db($pdo);

$branches = [];
try { foreach ($pdo->query("SELECT id, branch_name FROM branches ORDER BY id") as $b) $branches[(int)$b['id']] = $b['branch_name']; } catch (Throwable $e) {}

$flash = $_SESSION['iv_flash'] ?? null; unset($_SESSION['iv_flash']);
// 🖨️ إعادة طباعة فاتورة مدفوعة: تُرسل نسخة لطابور الطباعة فيطبعها كمبيوتر الكاشير في فرع الفاتورة
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['reprint_id'])) {
    $back = 'invoices.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['iv_flash'] = ['err', 'انتهت الجلسة، حدّث الصفحة وأعد المحاولة.'];
    } else {
        try {
            $st = $pdo->prepare('SELECT * FROM orders_payments WHERE id = ?' . ($isExec ? '' : ' AND branch_id = ' . (int)$myBranch));
            $st->execute([(int)$_POST['reprint_id']]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o) $_SESSION['iv_flash'] = ['err', 'الفاتورة غير موجودة.'];
            elseif (($o['void_status'] ?? '') !== '') $_SESSION['iv_flash'] = ['err', 'لا تُعاد طباعة فاتورة ملغاة أو سند إلغاء.'];
            else {
                $its = json_decode((string)$o['order_details'], true) ?: [];
                $gross = 0.0;
                foreach ($its as $it) $gross += (float)($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? $it['qty'] ?? 1));
                $einv = null;
                if (!empty($o['einv_number'])) {
                    if (!function_exists('einv_payload') && is_file(__DIR__ . '/einvoice_lib.php')) require_once __DIR__ . '/einvoice_lib.php';
                    if (function_exists('einv_payload')) { $einv = einv_payload($o); if ($einv) { try { $einv['show_qr'] = (einv_settings($pdo)['show_qr'] ?? '1') !== '0'; } catch (Throwable $e) {} } }
                }
                $dir = rtrim(str_replace('\\', '/', dirname(strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?'))), '/');
                $invUrl = (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '')) . $dir . '/' . invoice_rel_url((int)$o['id']);
                $sd = (float)($o['staff_disc_amount'] ?? 0);
                $payload = [
                    'kind' => 'reprint', 'order' => (string)(int)$o['id'],
                    'cname' => (string)$o['customer_name'], 'phone' => (string)$o['customer_phone'], 'info' => '---',
                    'items' => $its, 'gross' => number_format($gross, 3, '.', ''),
                    'wallet' => number_format((float)$o['wallet_deduction'], 3, '.', ''),
                    'gift' => number_format((float)($o['gift_deduction'] ?? 0), 3, '.', ''),
                    'net' => number_format((float)$o['total_amount'], 3, '.', ''),
                    'pay' => (string)$o['payment_method'], 'einv' => $einv, 'inv_url' => $invUrl,
                    'sdisc' => $sd > 0 ? ['amt' => $sd, 'pct' => (float)($o['staff_disc_pct'] ?? 0)] : null,
                    'staff' => (string)($o['cashier_name'] ?? ''),
                    'date' => date('Y-m-d H:i', strtotime((string)$o['created_at'])),
                    'by' => (string)($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
                ];
                $pdo->prepare('INSERT INTO print_queue (branch_id, payload, created_by) VALUES (?, ?, ?)')->execute([(int)$o['branch_id'], json_encode($payload, JSON_UNESCAPED_UNICODE), $uid]);
                $_SESSION['iv_flash'] = ['ok', '🖨️ أُرسلت نسخة الفاتورة #' . (int)$o['id'] . ' لطابعة الكاشير، وتُطبع خلال ثوانٍ إذا كانت شاشة الكاشير مفتوحة على كمبيوتر الكاشير.'];
            }
        } catch (Throwable $e) {
            error_log('invoice reprint: ' . $e->getMessage());
            $_SESSION['iv_flash'] = ['err', 'تعذر إرسال الفاتورة للطباعة.'];
        }
    }
    header('Location: ' . $back); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['void_id'])) {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['iv_flash'] = ['err', 'انتهت الجلسة، حدّث الصفحة وأعد المحاولة.'];
    } else {
        $r = iv_void($pdo, (int)$_POST['void_id'], (string)($_POST['reason'] ?? ''), $uid, $isExec ? null : $myBranch);
        if ($r['ok']) {
            $m = '✅ ' . $r['msg'];
            if ($r['cash_back'] > 0.0005) $m .= ($r['method'] === 'cash' ? ' أعِد للزبون ' . $money($r['cash_back']) . ' نقداً من الصندوق.' : ' أعِد للزبون ' . $money($r['cash_back']) . ' (' . iv_method_label($r['method']) . ').');
            $_SESSION['iv_flash'] = ['ok', $m];
        } else {
            $_SESSION['iv_flash'] = ['err', $r['msg']];
        }
    }
    header('Location: invoices.php?' . http_build_query(array_intersect_key($_GET, array_flip(['from', 'to', 'q', 'b', 'emp'])))); exit;
}

// الفلاتر
$today = date('Y-m-d');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : $today;
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : $today;
if ($to < $from) [$from, $to] = [$to, $from];
$q = trim((string)($_GET['q'] ?? ''));
$b = $isExec ? (string)($_GET['b'] ?? (string)($_SESSION['selected_pos_branch_id'] ?? 'all')) : (string)$myBranch;

$where = []; $args = [];
if ($q !== '' && ctype_digit(ltrim($q, '#')) && strlen(ltrim($q, '#')) <= 9) {
    $where[] = 'id = ?'; $args[] = (int)ltrim($q, '#');
} else {
    $where[] = 'DATE(created_at) BETWEEN ? AND ?'; array_push($args, $from, $to);
    if ($q !== '') { $where[] = '(customer_phone LIKE ? OR customer_name LIKE ?)'; array_push($args, '%' . $q . '%', '%' . $q . '%'); }
}
// 👤 فلتر الموظف (من أخذ الطلب أو من حصّل الفاتورة)
$emp = mb_substr(trim((string)($_GET['emp'] ?? '')), 0, 150);
$staffCols = false;
try { $staffCols = (bool)$pdo->query("SHOW COLUMNS FROM orders_payments LIKE 'order_staff'")->fetch(); } catch (Throwable $e) {}
if ($emp !== '' && $staffCols) { $where[] = '(order_staff LIKE ? OR cashier_name LIKE ?)'; array_push($args, '%' . $emp . '%', '%' . $emp . '%'); }
$staffNames = [];
if ($staffCols) {
    try {
        foreach ($pdo->query("SELECT DISTINCT cashier_name FROM orders_payments WHERE cashier_name IS NOT NULL AND cashier_name <> '' AND created_at >= (NOW() - INTERVAL 90 DAY)" . ($isExec ? '' : ' AND branch_id = ' . (int)$myBranch))->fetchAll(PDO::FETCH_COLUMN) as $n) $staffNames[$n] = true;
        foreach ($pdo->query("SELECT DISTINCT order_staff FROM orders_payments WHERE order_staff IS NOT NULL AND order_staff <> '' AND created_at >= (NOW() - INTERVAL 90 DAY)" . ($isExec ? '' : ' AND branch_id = ' . (int)$myBranch))->fetchAll(PDO::FETCH_COLUMN) as $ns) foreach (explode('، ', $ns) as $n) if (trim($n) !== '') $staffNames[trim($n)] = true;
    } catch (Throwable $e) {}
    ksort($staffNames);
}
if ($b !== 'all') { $where[] = 'branch_id = ?'; $args[] = (int)$b; }
$s = $pdo->prepare('SELECT * FROM orders_payments WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 300');
$s->execute($args);
$rows = $s->fetchAll(PDO::FETCH_ASSOC);

$giftIds = [];
try {
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    if ($ids) { foreach ($pdo->query('SELECT order_id FROM gift_cards WHERE order_id IN (' . implode(',', $ids) . ')') as $g) $giftIds[(int)$g['order_id']] = true; }
} catch (Throwable $e) {}

$net = 0; $cnt = 0; $voided = 0;
foreach ($rows as $r) { $net += (float)$r['total_amount']; if (($r['void_status'] ?? '') === 'voided') $voided++; elseif (($r['void_status'] ?? '') !== 'reversal') $cnt++; }

lp_head('الفواتير وإلغاؤها');
lp_head_end('<a class="btn ghost" href="pos.php"><i class="bi bi-display"></i> الكاشير</a>');
if ($flash) echo '<div class="alert ' . ($flash[0] === 'ok' ? 'ok' : 'err') . '">' . $h($flash[1]) . '</div>';
?>
<div class="card">
  <form method="get" class="row" style="flex-wrap:wrap;align-items:flex-end">
    <div class="fg"><label>من تاريخ</label><input type="date" name="from" value="<?= $h($from) ?>"></div>
    <div class="fg"><label>إلى تاريخ</label><input type="date" name="to" value="<?= $h($to) ?>"></div>
    <div class="fg"><label>رقم الفاتورة أو هاتف/اسم الزبون</label><input type="text" name="q" value="<?= $h($q) ?>" placeholder="مثال: 1520 أو 9xxxxxxx"></div>
    <?php if ($staffNames || $emp !== ''): ?>
    <div class="fg"><label>الموظف</label><select name="emp"><option value="">كل الموظفين</option><?php foreach (array_keys($staffNames) as $sn): ?><option value="<?= $h($sn) ?>" <?= $sn === $emp ? 'selected' : '' ?>><?= $h($sn) ?></option><?php endforeach; ?><?php if ($emp !== '' && !isset($staffNames[$emp])): ?><option value="<?= $h($emp) ?>" selected><?= $h($emp) ?></option><?php endif; ?></select></div>
    <?php endif; ?>
    <?php if ($isExec && count($branches) > 1): ?>
    <div class="fg"><label>الفرع</label><select name="b"><option value="all">كل الفروع</option><?php foreach ($branches as $bid => $bn): ?><option value="<?= $bid ?>" <?= (string)$bid === $b ? 'selected' : '' ?>><?= $h($bn) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <div class="fg" style="flex:0"><button class="btn"><i class="bi bi-search"></i> عرض</button></div>
  </form>
  <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:6px">
    <div class="stat"><b><?= $cnt ?></b><small>فاتورة سارية</small></div>
    <div class="stat"><b><?= $voided ?></b><small>فاتورة ملغاة</small></div>
    <div class="stat"><b><?= $money($net) ?></b><small>الصافي بعد الإلغاءات</small></div>
  </div>
</div>

<div class="card">
  <h2><i class="bi bi-receipt"></i> الفواتير</h2>
  <p class="muted" style="margin-bottom:10px">الإلغاء يُنشئ <b>سند إلغاء بالسالب</b> بنفس طريقة الدفع (يصحح الصندوق والتقارير)، ويُرجع المخزون (المنتج والإضافات والوعاء كما خُصمت)، وخصم المحفظة وبطاقة الهدية، ويسحب نقاط وطابع الولاء المكتسبة من الفاتورة. لا يمكن التراجع عن الإلغاء.</p>
  <div class="tbl"><table>
    <thead><tr><th>#</th><th>الوقت</th><th>الزبون</th><th>الأصناف</th><th>الموظف</th><th>الدفع</th><th>المبلغ</th><th>الحالة</th><th></th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="9" class="muted" style="text-align:center">لا توجد فواتير في هذه الفترة.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r):
        $st = (string)($r['void_status'] ?? '');
        $items = json_decode((string)$r['order_details'], true) ?: [];
        $sum = implode('، ', array_map(function ($it) { $a = !empty($it['selected_addons_with_qty']) && is_array($it['selected_addons_with_qty']) ? ' +' . implode('+', array_map(fn($k, $v) => $k . '×' . (int)$v, array_keys($it['selected_addons_with_qty']), $it['selected_addons_with_qty'])) : ''; return ($it['product_name'] ?? '') . ' ×' . (int)($it['quantity'] ?? 1) . $a; }, array_slice($items, 0, 6)));
    ?>
      <tr style="<?= $st === 'voided' ? 'opacity:.6' : ($st === 'reversal' ? 'background:#FFF7ED' : '') ?>">
        <td><b>#<?= (int)$r['id'] ?></b><?php if ($isExec && $b === 'all' && isset($branches[(int)$r['branch_id']])): ?><br><small class="muted"><?= $h($branches[(int)$r['branch_id']]) ?></small><?php endif; ?></td>
        <td dir="ltr" style="text-align:right;white-space:nowrap"><?= $h(date('Y-m-d H:i', strtotime((string)$r['created_at']))) ?></td>
        <td><?= $h($r['customer_name']) ?><?php if (!empty($r['customer_phone'])): ?><br><small class="muted" dir="ltr"><?= $h($r['customer_phone']) ?></small><?php endif; ?></td>
        <td style="max-width:320px;font-size:12px"><?= $h($sum) ?></td>
        <td style="font-size:12px;min-width:110px">
          <?php if (!empty($r['order_staff'])): ?><div title="الموظف الذي سجّل الطلب"><i class="bi bi-person"></i> <?= $h($r['order_staff']) ?></div><?php endif; ?>
          <?php if (!empty($r['cashier_name']) && ($r['cashier_name'] ?? '') !== ($r['order_staff'] ?? '')): ?><small class="muted" title="الموظف الذي حصّل الفاتورة">حصّلها: <?= $h($r['cashier_name']) ?></small><?php endif; ?>
          <?php if (empty($r['order_staff']) && empty($r['cashier_name'])): ?><small class="muted">—</small><?php endif; ?>
        </td>
        <td><?= $h(iv_method_label((string)$r['payment_method'])) ?></td>
        <td style="white-space:nowrap"><b><?= $money($r['total_amount']) ?></b>
          <?php if ((float)($r['wallet_deduction'] ?? 0) != 0): ?><br><small class="muted">محفظة <?= $money($r['wallet_deduction']) ?></small><?php endif; ?>
          <?php if ((float)($r['gift_deduction'] ?? 0) != 0): ?><br><small class="muted">هدية <?= $money($r['gift_deduction']) ?></small><?php endif; ?>
          <?php if ((float)($r['staff_disc_amount'] ?? 0) != 0): ?><br><small class="muted" style="color:#C2410C" title="خصم موظف">🏷️ خصم موظف <?= $h(rtrim(rtrim(number_format((float)($r['staff_disc_pct'] ?? 0), 2, '.', ''), '0'), '.')) ?>% (<?= $money($r['staff_disc_amount']) ?>)<?= !empty($r['staff_disc_name']) ? ' — ' . $h($r['staff_disc_name']) : '' ?></small><?php endif; ?></td>
        <td>
          <?php if ($st === 'voided'): ?><span class="pill no">ملغاة</span><br><small class="muted"><?= $h($r['void_reason']) ?></small>
          <?php elseif ($st === 'reversal'): ?><span class="pill gold">سند إلغاء #<?= (int)$r['void_of'] ?></span>
          <?php else: ?><span class="pill ok">مدفوعة</span><?php endif; ?>
        </td>
        <td style="white-space:nowrap">
          <a class="btn ghost sm" href="<?= $h(invoice_rel_url((int)$r['id'])) ?>" target="_blank"><i class="bi bi-eye"></i></a>
          <?php if ($st === ''): ?>
            <form method="post" style="display:inline" onsubmit="return confirm('إعادة طباعة الفاتورة #<?= (int)$r['id'] ?> على طابعة الكاشير؟')">
              <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="reprint_id" value="<?= (int)$r['id'] ?>">
              <button class="btn ghost sm" title="إعادة طباعة على طابعة الكاشير"><i class="bi bi-printer"></i></button>
            </form>
          <?php endif; ?>
          <?php if ($st === '' && empty($giftIds[(int)$r['id']])): ?>
            <button type="button" class="btn sm" onclick="ivOpen(<?= (int)$r['id'] ?>, '<?= $h($money($r['total_amount'])) ?>', '<?= $h(iv_method_label((string)$r['payment_method'])) ?>')"><i class="bi bi-x-circle"></i> إلغاء</button>
          <?php elseif (!empty($giftIds[(int)$r['id']])): ?><small class="muted">بطاقة هدية</small><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if (count($rows) >= 300): ?><p class="muted" style="margin-top:8px">تُعرض آخر 300 فاتورة فقط؛ ضيّق الفترة أو ابحث برقم الفاتورة.</p><?php endif; ?>
</div>

<div id="ivModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:100000;align-items:center;justify-content:center;padding:16px">
  <form method="post" class="card" style="max-width:420px;width:100%;margin:0" onsubmit="return ivConfirm()">
    <h2><i class="bi bi-exclamation-triangle"></i> إلغاء الفاتورة <span id="ivNum"></span></h2>
    <p class="muted" id="ivInfo" style="margin-bottom:10px"></p>
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="void_id" id="ivId">
    <div class="fg"><label>سبب الإلغاء (إلزامي)</label><input type="text" name="reason" id="ivReason" maxlength="240" required placeholder="مثال: الزبون ألغى الطلب / خطأ في الإدخال"></div>
    <div class="row"><button class="btn"><i class="bi bi-x-circle"></i> تأكيد الإلغاء</button><button type="button" class="btn ghost" onclick="document.getElementById('ivModal').style.display='none'">رجوع</button></div>
  </form>
</div>
<?php
lp_foot('<script>
function ivOpen(id, amt, m){ document.getElementById("ivId").value=id; document.getElementById("ivNum").textContent="#"+id;
  document.getElementById("ivInfo").textContent="المبلغ "+amt+" ("+m+"). سيُرجع المخزون والمحفظة وبطاقة الهدية، ويُسحب ما اكتسبه الزبون من نقاط وطوابع.";
  document.getElementById("ivReason").value=""; document.getElementById("ivModal").style.display="flex"; setTimeout(function(){document.getElementById("ivReason").focus()},50); }
function ivConfirm(){ return confirm("تأكيد إلغاء الفاتورة نهائياً؟ لا يمكن التراجع."); }
</script>');
