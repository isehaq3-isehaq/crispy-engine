<?php
// الفاتورة الإلكترونية: تُفتح من رمز QR المطبوع على الفاتورة (للقراءة فقط)
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/invoice_lib.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$id = (int)($_GET['i'] ?? 0);
$k = (string)($_GET['k'] ?? '');
$inv = null;
if ($id > 0 && $k !== '' && hash_equals(invoice_token($id), $k)) {
    try {
        $st = $pdo->prepare("SELECT * FROM orders_payments WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $inv = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { $inv = null; }
}
$company = defined('CAFE_COMPANY') ? CAFE_COMPANY : 'شاي سيّار';
$branch = ''; $vat = ''; $cr = '';
if ($inv) {
    try {
        $b = $pdo->prepare("SELECT * FROM branch_settings WHERE id = ? LIMIT 1"); $b->execute([(int)$inv['branch_id']]); $bs = $b->fetch(PDO::FETCH_ASSOC);
        if (!$bs) { $bs = $pdo->query("SELECT * FROM branch_settings ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC); }
        if ($bs) { $branch = (string)($bs['branch_name_ar'] ?? ''); $vat = (string)($bs['tax_number'] ?? ''); $cr = (string)($bs['cr_number'] ?? ''); if (!empty($bs['company_name_ar'])) $company = (string)$bs['company_name_ar']; }
    } catch (\Throwable $e) {}
}
$items = $inv ? (json_decode((string)$inv['order_details'], true) ?: []) : [];
$pm = ['cash' => 'نقدي', 'visa' => 'بطاقة', 'bank' => 'تحويل بنكي'];
$money = fn($v) => number_format((float)$v, 3);
?><!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= $inv ? 'فاتورة #' . (int)$inv['id'] : 'فاتورة' ?> — <?= $h($company) ?></title>
<style>*{box-sizing:border-box;font-family:Tahoma,Arial,sans-serif}body{margin:0;background:#EFEBE3;padding:16px;color:#222}
.r{max-width:440px;margin:0 auto;background:#fff;border-radius:14px;padding:20px;box-shadow:0 6px 24px rgba(0,0,0,.06)}
h1{font-size:19px;color:#B82929;text-align:center;margin:4px 0}.c{text-align:center;color:#666;font-size:13px;margin:2px 0}
.ok{background:#e6f4ee;color:#0F754C;text-align:center;border-radius:8px;padding:6px;font-size:13px;font-weight:700;margin:10px 0}
table{width:100%;border-collapse:collapse;font-size:14px;margin-top:8px}td{padding:7px 2px;border-bottom:1px dashed #ddd;vertical-align:top}td.n{text-align:left;white-space:nowrap}
.kv{display:flex;justify-content:space-between;font-size:14px;padding:4px 0}.tot{font-size:18px;font-weight:700;border-top:2px solid #222;margin-top:6px;padding-top:8px}
small{color:#777}.err{text-align:center;color:#9b1c1c;font-weight:700;padding:30px 0}</style></head><body><div class="r">
<?php if (!$inv): ?>
  <h1><?= $h($company) ?></h1><div class="err">رابط الفاتورة غير صحيح أو غير موجود.</div>
<?php else: ?>
  <img src="logo_cup.png" alt="" style="display:block;margin:0 auto 6px;max-width:70px;max-height:70px;object-fit:contain">
  <h1><?= $h($company) ?></h1>
  <?php if ($branch): ?><p class="c"><?= $h($branch) ?></p><?php endif; ?>
  <?php if ($cr || $vat): ?><p class="c"><?= $cr ? 'س.ت: ' . $h($cr) : '' ?><?= $cr && $vat ? ' · ' : '' ?><?= $vat ? 'الرقم الضريبي: ' . $h($vat) : '' ?></p><?php endif; ?>
  <?php if (($inv['void_status'] ?? '') === 'voided'): ?><div class="ok" style="background:#fde8e8;color:#9b1c1c">✕ فاتورة ملغاة<?= !empty($inv['void_at']) ? ' بتاريخ <span dir="ltr">' . $h(date('Y-m-d H:i', strtotime((string)$inv['void_at']))) . '</span>' : '' ?></div>
  <?php elseif (($inv['void_status'] ?? '') === 'reversal'): ?><div class="ok" style="background:#FFF7ED;color:#9A3412">↩️ سند إلغاء للفاتورة #<?= (int)$inv['void_of'] ?></div>
  <?php else: ?><div class="ok">✓ فاتورة صادرة من نظام المقهى</div><?php endif; ?>
  <?php if (!empty($inv['einv_number'])): ?>
  <div class="kv"><span>رقم الفاتورة</span><b dir="ltr"><?= $h($inv['einv_number']) ?></b></div>
  <div class="kv"><span>رقم الطلب</span><span>#<?= (int)$inv['id'] ?></span></div>
  <?php else: ?>
  <div class="kv"><span>رقم الفاتورة</span><b>#<?= (int)$inv['id'] ?></b></div>
  <?php endif; ?>
  <div class="kv"><span>التاريخ</span><span dir="ltr"><?= $h(date('Y-m-d H:i', strtotime((string)$inv['created_at']))) ?></span></div>
  <?php if (trim((string)$inv['customer_name']) !== ''): ?><div class="kv"><span>الزبون</span><span><?= $h($inv['customer_name']) ?></span></div><?php endif; ?>
  <div class="kv"><span>طريقة الدفع</span><span><?php if ((string)$inv['payment_method'] === 'split') { require_once __DIR__ . '/pay_split_lib.php'; echo $h(ps_label($inv)); } else echo $h($pm[$inv['payment_method']] ?? $inv['payment_method']); ?></span></div>
  <table>
  <?php foreach ($items as $it): $q = (int)($it['quantity'] ?? 1); $p = (float)($it['price'] ?? 0); $v = (string)($it['vessel_name'] ?? ''); ?>
    <tr><td><?= $h($it['product_name'] ?? '') ?><?= ($v !== '' && $v !== 'بدون وعاء') ? ' <small>[' . $h($v) . ']</small>' : '' ?>
      <?php if (!empty($it['selected_addons_with_qty']) && is_array($it['selected_addons_with_qty'])): ?><br><small>+ <?= $h(implode('، ', array_map(fn($a, $n) => $a . ' ×' . (int)$n, array_keys($it['selected_addons_with_qty']), $it['selected_addons_with_qty']))) ?></small><?php endif; ?></td>
      <td class="n"><?= $q ?> × <?= $money($p) ?></td><td class="n"><b><?= $money($p * $q) ?></b></td></tr>
  <?php endforeach; ?>
  </table>
  <?php $sdAmt = (float)($inv['staff_disc_amount'] ?? 0); $gross = (float)$inv['total_amount'] + (float)($inv['wallet_deduction'] ?? 0) + (float)($inv['gift_deduction'] ?? 0) + $sdAmt; ?>
  <?php if ((float)($inv['wallet_deduction'] ?? 0) > 0 || (float)($inv['gift_deduction'] ?? 0) > 0 || $sdAmt > 0): ?>
    <div class="kv" style="margin-top:8px"><span>الإجمالي</span><span><?= $money($gross) ?></span></div>
    <?php if ($sdAmt > 0): ?><div class="kv"><span>خصم (<?= $h(rtrim(rtrim(number_format((float)($inv['staff_disc_pct'] ?? 0), 2, '.', ''), '0'), '.')) ?>%)</span><span>-<?= $money($sdAmt) ?></span></div><?php endif; ?>
    <?php if ((float)($inv['wallet_deduction'] ?? 0) > 0): ?><div class="kv"><span>خصم المحفظة</span><span>-<?= $money($inv['wallet_deduction']) ?></span></div><?php endif; ?>
    <?php if ((float)($inv['gift_deduction'] ?? 0) > 0): ?><div class="kv"><span>بطاقة هدية</span><span>-<?= $money($inv['gift_deduction']) ?></span></div><?php endif; ?>
  <?php endif; ?>
  <div class="kv tot"><span>الصافي</span><span><?= $money($inv['total_amount']) ?> ر.ع</span></div>
  <?php if (!empty($inv['einv_number'])): ?>
    <?php if ((float)$inv['einv_vat_rate'] > 0): ?>
    <div class="kv" style="margin-top:8px"><span>الإجمالي قبل الضريبة</span><span><?= $money((float)$inv['einv_total'] - (float)$inv['einv_vat']) ?></span></div>
    <div class="kv"><span>ضريبة القيمة المضافة <?= $h(rtrim(rtrim(number_format((float)$inv['einv_vat_rate'], 2, '.', ''), '0'), '.')) ?>%</span><span><?= $money($inv['einv_vat']) ?></span></div>
    <div class="kv"><span><b>الإجمالي شامل الضريبة</b></span><b><?= $money($inv['einv_total']) ?></b></div>
    <?php endif; ?>
    <div style="text-align:center;margin-top:14px;border-top:1px dashed #ddd;padding-top:12px">
      <div id="einvQr" style="display:inline-block"></div>
      <div class="c" style="font-size:12px">الفاتورة الإلكترونية — جهاز الضرائب<br><span dir="ltr" style="font-family:monospace;font-size:10.5px"><?= $h($inv['einv_uuid']) ?></span></div>
      <div class="c" style="font-size:12px"><?= $h($inv['einv_seller']) ?> · <span dir="ltr"><?= $h($inv['einv_vatin']) ?></span></div>
    </div>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>new QRCode(document.getElementById("einvQr"),{text:<?= json_encode((string)$inv['einv_qr']) ?>,width:200,height:200,correctLevel:QRCode.CorrectLevel.M});</script>
  <?php endif; ?>
  <p class="c" style="margin-top:14px">شكراً لزيارتكم ☕</p>
<?php endif; ?>
</div></body></html>
