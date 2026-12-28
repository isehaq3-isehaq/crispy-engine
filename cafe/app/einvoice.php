<?php
// 🧾 الفوترة الإلكترونية (فوترة — جهاز الضرائب): الإعدادات + سجل الفواتير الإلكترونية + التحقق من سلامتها + التصدير
if (session_status() === PHP_SESSION_NONE) session_start();
$EINV_ROLE = (string)($_SESSION['role'] ?? '');
if (empty($_SESSION['user_id']) || !in_array($EINV_ROLE, ['executive', 'branch_manager'], true)) { header('Location: login.php'); exit; }
$EINV_EXEC = $EINV_ROLE === 'executive';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/einvoice_lib.php';
require_once __DIR__ . '/loyalty_layout.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
einv_ensure($pdo);

$flash = $_SESSION['einv_flash'] ?? null; unset($_SESSION['einv_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf'] ?? ''))) {
        $_SESSION['einv_flash'] = ['err', 'انتهت الجلسة، حدّث الصفحة.'];
    } elseif (($_POST['act'] ?? '') === 'show_qr') {
        // إظهار/إخفاء QR في الفاتورة المطبوعة — للمدير التنفيذي ومدير الفرع
        $on = !empty($_POST['show_qr']) ? '1' : '0';
        einv_save_setting($pdo, 'show_qr', $on);
        $_SESSION['einv_flash'] = ['ok', $on === '1' ? '✅ QR يظهر الآن في كل فاتورة مطبوعة.' : '🙈 تم إخفاء QR من الفاتورة المطبوعة (الفواتير ما زالت تُحفظ برمز QR في السجل).'];
    } elseif (!$EINV_EXEC) {
        $_SESSION['einv_flash'] = ['err', 'هذا الإعداد للمدير التنفيذي فقط.'];
    } else {
        $vatin = strtoupper(preg_replace('/\s+/', '', (string)($_POST['vatin'] ?? '')));
        $seller = trim(preg_replace('/\s+/u', ' ', (string)($_POST['seller'] ?? '')));
        $rate = (float)($_POST['rate'] ?? 5);
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', (string)($_POST['prefix'] ?? 'INV-')));
        $enabled = !empty($_POST['enabled']) ? '1' : '0';
        $err = [];
        if ($vatin !== '' && !einv_vatin_valid($vatin)) $err[] = 'الرقم الضريبي (VATIN) يجب أن يكون بالصيغة OM متبوعاً بـ 10 أرقام، مثل OM1234567891 (أو اتركه فارغاً).';
        if ($rate < 0 || $rate > 100) $err[] = 'نسبة الضريبة غير صحيحة.';
        if (strlen($prefix) > 12) $err[] = 'بادئة الترقيم طويلة (12 حرفاً كحد أقصى).';
        if (strlen($seller) > 200) $err[] = 'الاسم طويل جداً.';
        if ($err) $_SESSION['einv_flash'] = ['err', implode(' ', $err)];
        else {
            einv_save_setting($pdo, 'enabled', $enabled);
            einv_save_setting($pdo, 'seller', $seller);
            einv_save_setting($pdo, 'vatin', $vatin);
            einv_save_setting($pdo, 'rate', rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.'));
            einv_save_setting($pdo, 'incl', ($_POST['incl'] ?? '1') === '0' ? '0' : '1');
            einv_save_setting($pdo, 'prefix', $prefix !== '' ? $prefix : 'INV-');
            $_SESSION['einv_flash'] = ['ok', $enabled === '1' ? '✅ تم الحفظ — كل فاتورة جديدة تُحفظ برقم تسلسلي وQR جهاز الضرائب' . ($rate > 0 ? ' وضريبة ' . $rate . '%.' : ' (الضريبة 0%).') : '💾 تم الحفظ (الفوترة الإلكترونية متوقفة).'];
        }
    }
    header('Location: einvoice.php'); exit;
}

$s = einv_settings($pdo);
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01');
$to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
$st = $pdo->prepare("SELECT * FROM orders_payments WHERE einv_number IS NOT NULL AND einv_issued_at BETWEEN ? AND ? ORDER BY einv_seq");
$st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

// 📤 تصدير CSV (للمحاسب / مزود الخدمة المعتمد)
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="einvoices_' . $from . '_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['invoice_number', 'order_id', 'issue_date', 'issue_time', 'seller_name', 'seller_vatin', 'total_excl_vat', 'vat_rate', 'vat_amount', 'total_incl_vat', 'payment_method', 'seller_uuid', 'qr_base64', 'status', 'hash']);
    foreach ($rows as $r) {
        $ts = strtotime($r['einv_issued_at']);
        fputcsv($out, [$r['einv_number'], $r['id'], date('Y-m-d', $ts), date('H:i:s', $ts), $r['einv_seller'], $r['einv_vatin'], einv_money((float)$r['einv_total'] - (float)$r['einv_vat']),
            $r['einv_vat_rate'], einv_money((float)$r['einv_vat']), einv_money((float)$r['einv_total']), $r['payment_method'], $r['einv_uuid'], $r['einv_qr'],
            ($r['void_status'] ?? '') === 'voided' ? 'voided' : (string)$r['einv_status'], $r['einv_hash']]);
    }
    exit;
}

// 🔒 التحقق من سلامة السجل: البصمة + تسلسل الأرقام + ارتباط كل فاتورة بالسابقة
$check = null;
if (($_GET['verify'] ?? '') === '1') {
    $bad = []; $gaps = []; $prevHash = null; $prevSeq = null; $n = 0;
    $all = $pdo->query('SELECT * FROM orders_payments WHERE einv_number IS NOT NULL ORDER BY einv_seq');
    while ($r = $all->fetch(PDO::FETCH_ASSOC)) {
        $n++;
        if (!hash_equals((string)$r['einv_hash'], einv_recompute_hash($r))) $bad[] = $r['einv_number'] . ' (بيانات معدّلة)';
        if ($prevHash !== null && (string)$r['einv_prev_hash'] !== $prevHash) $bad[] = $r['einv_number'] . ' (انقطاع السلسلة)';
        if ($prevSeq !== null && (int)$r['einv_seq'] !== $prevSeq + 1) $gaps[] = ($prevSeq + 1) . ($r['einv_seq'] - 1 > $prevSeq + 1 ? '–' . ($r['einv_seq'] - 1) : '');
        $prevHash = (string)$r['einv_hash']; $prevSeq = (int)$r['einv_seq'];
    }
    $check = ['n' => $n, 'bad' => $bad, 'gaps' => $gaps];
}

$sum = ['n' => 0, 'net' => 0.0, 'vat' => 0.0, 'tot' => 0.0, 'void' => 0];
foreach ($rows as $r) {
    if (($r['void_status'] ?? '') === 'voided') { $sum['void']++; continue; }
    $sum['n']++; $sum['vat'] += (float)$r['einv_vat']; $sum['tot'] += (float)$r['einv_total'];
}
$sum['net'] = $sum['tot'] - $sum['vat'];
$ready = einv_ready($pdo);
$pm = ['cash' => 'نقدي', 'visa' => 'بطاقة', 'bank' => 'تحويل'];

lp_head('🧾 الفوترة الإلكترونية', '<style>
.ef label{display:block;font-weight:700;font-size:13px;margin:10px 0 4px}.ef input,.ef select{width:100%;padding:9px 11px;border:1px solid var(--pos-border);border-radius:10px;font-family:inherit;font-size:14px}
.ef .row2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.st{display:flex;align-items:center;gap:8px;padding:10px 12px;border-radius:12px;font-weight:700;margin-bottom:10px}.st.on{background:#E6F4EE;color:#0F754C}.st.off{background:#FEF3C7;color:#92400E}
.kp{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:10px}.kp div{background:#F8F7F4;border:1px solid var(--pos-border);border-radius:12px;padding:10px;text-align:center}.kp b{display:block;font-size:17px}.kp span{font-size:11.5px;color:#777}
table.ei{width:100%;border-collapse:collapse;font-size:13px}table.ei th,table.ei td{padding:7px 6px;border-bottom:1px solid var(--pos-border);text-align:right}table.ei th{background:#F8F7F4;font-size:12px}
.mono{font-family:monospace;font-size:11.5px;direction:ltr}.qrb{cursor:pointer;color:#1D4ED8}
.req li{margin-bottom:5px}
@media(max-width:800px){.kp{grid-template-columns:repeat(2,1fr)}.ef .row2{grid-template-columns:1fr}}
</style>');
lp_head_end('<a class="btn ghost" href="invoices.php"><i class="bi bi-receipt"></i> الفواتير</a>');
?>
<?php if ($flash): ?><div class="alert <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>"><?= $h($flash[1]) ?></div><?php endif; ?>
<?php $qrOn = ($s['show_qr'] ?? '1') !== '0'; ?>
<div class="card" style="margin-bottom:14px">
  <form method="post" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0">
    <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>"><input type="hidden" name="act" value="show_qr">
    <div style="flex:1;min-width:220px">
      <h2 style="margin:0 0 4px;border:0;padding:0">🔳 إظهار QR في الفاتورة المطبوعة</h2>
      <div class="muted" style="font-size:12.5px">حالياً: <b style="color:<?= $qrOn ? '#0F754C' : '#B45309' ?>"><?= $qrOn ? 'ظاهر في كل فاتورة' : 'مخفي' ?></b> — كل فاتورة تُحفظ برمز QR في السجل في الحالتين، حتى لو لم يُفعَّل النظام الضريبي (الضريبة 0%).</div>
    </div>
    <label style="display:flex;align-items:center;gap:8px;font-weight:700;cursor:pointer">
      <input type="checkbox" name="show_qr" value="1" <?= $qrOn ? 'checked' : '' ?> onchange="this.form.submit()" style="width:22px;height:22px"> إظهار QR
    </label>
  </form>
</div>
<?php if ($EINV_EXEC): ?>
<div class="grid">
  <div>
    <div class="card">
      <h2>⚙️ إعدادات الفوترة الإلكترونية</h2>
      <div class="st <?= $ready ? 'on' : 'off' ?>"><?= $ready ? '🟢 مفعّلة — كل فاتورة جديدة تصدر بـ QR جهاز الضرائب · الضريبة ' . $h($s['rate']) . '%' : '🟡 غير مفعّلة — الفواتير تُحفظ وتُطبع كالمعتاد بدون QR الضريبي' ?></div>
      <?php if ($s['seller'] === '' || $s['vatin'] === ''): ?><div class="muted" style="font-size:12px;margin-bottom:6px">ℹ️ يُستخدم حالياً في QR: <b><?= $h($s['seller_eff'] ?: '—') ?></b> · <span dir="ltr"><?= $h($s['vatin_eff'] ?: '—') ?></span> (من بيانات المنشأة). أدخل البيانات الرسمية أدناه عند التسجيل في الضريبة.</div><?php endif; ?>
      <?php if ($s['vatin_eff'] !== '' && !einv_vatin_valid($s['vatin_eff'])): ?><div class="muted" style="font-size:12px;margin-bottom:6px;color:#B45309">⚠️ الرقم الضريبي الحالي ليس بالصيغة الرسمية (OM + 10 أرقام).</div><?php endif; ?>
      <form method="post" class="ef">
        <input type="hidden" name="csrf" value="<?= $h($_SESSION['csrf_token']) ?>">
        <label><input type="checkbox" name="enabled" value="1" style="width:auto"<?= $s['enabled'] === '1' ? ' checked' : '' ?>> تفعيل إصدار الفاتورة الإلكترونية مع كل عملية بيع</label>
        <label>الاسم القانوني للبائع (كما في التسجيل الضريبي)</label>
        <input name="seller" value="<?= $h($s['seller']) ?>" maxlength="200" placeholder="<?= $h($s['seller_eff'] ?: 'مثال: شركة شاي سيار للتجارة') ?> (فارغ = اسم المنشأة في النظام)">
        <div class="row2">
          <div><label>الرقم الضريبي VATIN</label><input name="vatin" value="<?= $h($s['vatin']) ?>" maxlength="12" placeholder="<?= $h($s['vatin_eff'] ?: 'OM1234567891') ?>" dir="ltr"></div>
          <div><label>نسبة ضريبة القيمة المضافة %</label><input name="rate" type="number" step="0.01" min="0" max="100" value="<?= $h($s['rate']) ?>" dir="ltr"></div>
        </div>
        <div class="row2">
          <div><label>أسعار المنيو</label><select name="incl"><option value="1"<?= $s['incl'] === '1' ? ' selected' : '' ?>>شاملة الضريبة (تُستخرج الضريبة من السعر)</option><option value="0"<?= $s['incl'] === '0' ? ' selected' : '' ?>>غير شاملة (تُضاف فوق السعر)</option></select></div>
          <div><label>بادئة رقم الفاتورة</label><input name="prefix" value="<?= $h($s['prefix']) ?>" maxlength="12" dir="ltr"></div>
        </div>
        <button class="btn green" style="margin-top:12px">💾 حفظ</button>
      </form>
      <div class="muted" style="font-size:12px;margin-top:10px">💡 النسبة 0% = لا تُضاف ولا تُستخرج ضريبة، ويبقى QR في كل فاتورة. عند التسجيل في الضريبة غيّرها إلى 5%.<br>⚠️ اختر «غير شاملة» فقط إذا كان الكاشير يحصّل الضريبة فوق سعر المنيو، وإلا سيظهر في الفاتورة إجمالي أكبر من المبلغ المحصّل.</div>
    </div>
    <div class="card">
      <h2>📋 ما الذي يطبّقه النظام</h2>
      <ul class="req muted" style="font-size:12.5px;padding-inline-start:18px;line-height:1.8">
        <li><b>QR لكل فاتورة</b> مطبوع على الإيصال وفي صفحة الفاتورة، بصيغة جهاز الضرائب (TLV مرمّز Base64) حسب وثيقة Peppol Oman Architecture v1.0.5 — الملحق D.</li>
        <li>يحتوي: إصدار QR (1.1)، نوع الفاتورة (01)، رقم الفاتورة، اسم البائع، الرقم الضريبي، التاريخ، الوقت، الإجمالي شامل الضريبة، مبلغ الضريبة، و<b>Seller UUID</b> (UUIDv5).</li>
        <li><b>رقم فاتورة تسلسلي فريد</b> بلا فجوات، يُحجز داخل نفس عملية الحفظ.</li>
        <li><b>حفظ دائم</b> لكل فاتورة مع <b>بصمة SHA-256 متسلسلة</b>: أي تعديل لاحق على فاتورة محفوظة يُكشف من زر «التحقق من السجل».</li>
        <li>تصدير CSV بكل البيانات للمحاسب أو لمزود الخدمة المعتمد.</li>
      </ul>
      <div class="muted" style="font-size:12px;border-top:1px dashed var(--pos-border);padding-top:8px">
        📅 الإلزام: من 1 أبريل 2027 لمن تتجاوز توريداته 5 ملايين ر.ع، ومن 1 أكتوبر 2027 لبقية المسجلين في ضريبة القيمة المضافة.<br>
        📡 إرسال الفواتير لجهاز الضرائب (خلال 24 ساعة لفواتير الأفراد B2C) يتم عبر <b>مزود خدمة معتمد</b> بصيغة XML (PINT OM) — بيانات النظام محفوظة وجاهزة للربط معه عند التعاقد.
      </div>
    </div>
  </div>
  <div>
    <div class="card">
      <h2>🗂️ سجل الفواتير الإلكترونية</h2>
      <form method="get" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
        <input type="date" name="from" value="<?= $h($from) ?>" style="padding:7px;border:1px solid var(--pos-border);border-radius:9px">
        <input type="date" name="to" value="<?= $h($to) ?>" style="padding:7px;border:1px solid var(--pos-border);border-radius:9px">
        <button class="btn ghost">عرض</button>
        <a class="btn ghost" href="?from=<?= $h($from) ?>&to=<?= $h($to) ?>&export=csv">📤 تصدير CSV</a>
        <a class="btn ghost" href="?from=<?= $h($from) ?>&to=<?= $h($to) ?>&verify=1">🔒 التحقق من السجل</a>
      </form>
      <?php if ($check): ?>
        <div class="alert <?= !$check['bad'] && !$check['gaps'] ? 'ok' : 'err' ?>">
          <?php if (!$check['bad'] && !$check['gaps']): ?>✅ السجل سليم — <?= (int)$check['n'] ?> فاتورة، الترقيم متسلسل بلا فجوات ولم تُعدَّل أي فاتورة بعد إصدارها.
          <?php else: ?>⚠️ <?= $check['bad'] ? 'فواتير غير مطابقة لبصمتها: ' . $h(implode('، ', array_slice($check['bad'], 0, 20))) . '. ' : '' ?><?= $check['gaps'] ? 'أرقام مفقودة في التسلسل: ' . $h(implode('، ', array_slice($check['gaps'], 0, 20))) : '' ?><?php endif; ?>
        </div>
      <?php endif; ?>
      <div class="kp">
        <div><b><?= (int)$sum['n'] ?></b><span>فاتورة<?= $sum['void'] ? ' (+' . $sum['void'] . ' ملغاة)' : '' ?></span></div>
        <div><b><?= number_format($sum['net'], 3) ?></b><span>قبل الضريبة</span></div>
        <div><b><?= number_format($sum['vat'], 3) ?></b><span>الضريبة</span></div>
        <div><b><?= number_format($sum['tot'], 3) ?></b><span>شامل الضريبة</span></div>
      </div>
      <?php if (!$rows): ?><div class="muted">لا توجد فواتير إلكترونية في هذه الفترة.</div><?php else: ?>
      <div style="overflow:auto;max-height:560px">
      <table class="ei">
        <thead><tr><th>رقم الفاتورة</th><th>الوقت</th><th>الدفع</th><th>قبل الضريبة</th><th>الضريبة</th><th>الإجمالي</th><th>QR</th></tr></thead>
        <tbody>
        <?php foreach (array_reverse($rows) as $r): $void = ($r['void_status'] ?? '') === 'voided'; ?>
          <tr<?= $void ? ' style="opacity:.55;text-decoration:line-through"' : '' ?>>
            <td><b><?= $h($r['einv_number']) ?></b><div class="muted" style="font-size:11px">طلب #<?= (int)$r['id'] ?><?= $void ? ' · ملغاة' : '' ?></div></td>
            <td class="mono"><?= $h(substr($r['einv_issued_at'], 0, 16)) ?></td>
            <td><?php if ((string)$r['payment_method'] === 'split') { require_once __DIR__ . '/pay_split_lib.php'; echo $h(ps_label($r)); } else echo $h($pm[$r['payment_method']] ?? $r['payment_method']); ?></td>
            <td><?= number_format((float)$r['einv_total'] - (float)$r['einv_vat'], 3) ?></td>
            <td><?= number_format((float)$r['einv_vat'], 3) ?></td>
            <td><b><?= number_format((float)$r['einv_total'], 3) ?></b></td>
            <td><span class="qrb" data-qr="<?= $h($r['einv_qr']) ?>" data-n="<?= $h($r['einv_number']) ?>">🔳 عرض</span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>
<div id="qrModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:999;align-items:center;justify-content:center" onclick="if(event.target===this)this.style.display='none'">
  <div style="background:#fff;border-radius:16px;padding:18px;text-align:center;max-width:340px;width:92vw">
    <b id="qrN"></b><div id="qrBox" style="display:flex;justify-content:center;margin:12px 0"></div>
    <div id="qrF" style="text-align:right;font-size:12.5px;line-height:1.8"></div>
    <button class="btn ghost" type="button" onclick="document.getElementById('qrModal').style.display='none'" style="margin-top:8px">إغلاق</button>
  </div>
</div>
<?php
lp_foot(<<<'JS'
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
(function(){
var L=["","إصدار QR","نوع الفاتورة","رقم الفاتورة","اسم البائع","الرقم الضريبي","التاريخ","الوقت","الإجمالي شامل الضريبة","الضريبة","Seller UUID"];
function dec(b){var s=atob(b),u=new Uint8Array(s.length),o={};for(var i=0;i<s.length;i++)u[i]=s.charCodeAt(i);for(var j=0;j+2<=u.length;){var t=u[j],l=u[j+1];o[t]=new TextDecoder().decode(u.slice(j+2,j+2+l));j+=2+l;}return o;}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c];});}
document.querySelectorAll(".qrb").forEach(function(e){e.onclick=function(){
  var m=document.getElementById("qrModal"),bx=document.getElementById("qrBox");bx.innerHTML="";
  document.getElementById("qrN").textContent=e.dataset.n;
  try{new QRCode(bx,{text:e.dataset.qr,width:220,height:220,correctLevel:QRCode.CorrectLevel.M});}catch(x){bx.textContent="تعذّر رسم QR";}
  var f=dec(e.dataset.qr),h="";for(var k=1;k<=10;k++)if(f[k]!==undefined)h+="<div><span class=\"muted\">"+L[k]+":</span> <b"+(k==10?" class=\"mono\"":"")+">"+esc(f[k])+"</b></div>";
  document.getElementById("qrF").innerHTML=h;m.style.display="flex";};});
})();
</script>
JS);
