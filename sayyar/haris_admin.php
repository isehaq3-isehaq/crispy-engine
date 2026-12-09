<?php
// haris_admin.php — لوحة «حارس»: الحوادث، العناوين المحظورة، والسدود الافتراضية (للمدير التنفيذي فقط)
require_once __DIR__ . '/haris_shield.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'executive') {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// نفس منطق اختيار مجلد البيانات في الدرع
$haris_dir = null;
foreach (array_filter([defined('HARIS_DATA_DIR') ? HARIS_DATA_DIR : null, dirname(__DIR__) . '/haris_data',
                       __DIR__ . '/haris_data', sys_get_temp_dir() . '/haris_data']) as $d) {
    if (is_dir($d) && is_writable($d)) { $haris_dir = $d; break; }
}
$state_file  = $haris_dir ? $haris_dir . '/haris_state.json' : null;
$events_file = $haris_dir ? $haris_dir . '/haris_events.jsonl' : null;

function haris_update_state(string $file, callable $fn): void {
    $fh = fopen($file, 'c+');
    if (!$fh) return;
    flock($fh, LOCK_EX);
    $s = json_decode(stream_get_contents($fh) ?: '', true) ?: [];
    $s += ['bans' => [], 'strikes' => [], 'patches' => []];
    $s = $fn($s);
    ftruncate($fh, 0); rewind($fh);
    fwrite($fh, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    flock($fh, LOCK_UN); fclose($fh);
}

$flash = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $state_file) {
    if (!isset($_POST['csrf_token']) || !hash_equals($csrf_token, $_POST['csrf_token'])) {
        $flash = 'رمز الحماية غير صالح، أعد تحميل الصفحة.';
    } elseif (isset($_POST['unban'])) {
        $ip = (string) $_POST['unban'];
        haris_update_state($state_file, function ($s) use ($ip) { unset($s['bans'][$ip], $s['strikes'][$ip]); return $s; });
        $flash = 'تم فك حظر العنوان.';
    } elseif (isset($_POST['unpatch'])) {
        $id = (string) $_POST['unpatch'];
        haris_update_state($state_file, function ($s) use ($id) {
            $s['patches'] = array_values(array_filter($s['patches'], fn($p) => $p['id'] !== $id));
            return $s;
        });
        $flash = 'تمت إزالة السد.';
    }
}

$state = ($state_file && is_file($state_file)) ? (json_decode(file_get_contents($state_file), true) ?: []) : [];
$state += ['bans' => [], 'strikes' => [], 'patches' => []];
$events = [];
if ($events_file && is_file($events_file)) {
    $lines = array_slice(file($events_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -200);
    foreach (array_reverse($lines) as $l) { $e = json_decode($l, true); if ($e) $events[] = $e; }
}
$today = date('Y-m-d');
$today_count = count(array_filter($events, fn($e) => str_starts_with($e['time'] ?? '', $today)));
$cat_ar = ['sqli' => 'حقن SQL', 'xss' => 'XSS', 'traversal' => 'اجتياز مسارات', 'cmdi' => 'حقن أوامر',
           'ssrf' => 'SSRF', 'ssti' => 'حقن قوالب', 'php_obj' => 'حقن كائنات', 'virtual_patch' => 'سدّ افتراضي',
           'rate_limit' => 'تجاوز حد الطلبات'];
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>حارس — لوحة الحماية</title>
<style>
 body{font-family:Tahoma,Arial,sans-serif;background:#f4f5f7;margin:0;color:#222}
 .wrap{max-width:1150px;margin:0 auto;padding:24px}
 h1{margin:0 0 4px} .sub{color:#666;margin-bottom:20px}
 .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;margin-bottom:22px}
 .card{background:#fff;border-radius:12px;padding:16px 18px;box-shadow:0 1px 6px #0001}
 .card b{display:block;font-size:28px;margin-top:6px}
 section{background:#fff;border-radius:12px;padding:16px 18px;box-shadow:0 1px 6px #0001;margin-bottom:18px}
 table{width:100%;border-collapse:collapse;font-size:13px} th,td{padding:8px;border-bottom:1px solid #eee;text-align:right;vertical-align:top}
 th{background:#fafafa} code{background:#f2f2f2;padding:1px 5px;border-radius:4px;direction:ltr;display:inline-block}
 .tag{padding:2px 8px;border-radius:10px;font-size:12px;background:#ffebee;color:#b71c1c}
 .ok{background:#e8f5e9;color:#1b5e20} button{border:0;background:#455a64;color:#fff;padding:5px 10px;border-radius:6px;cursor:pointer}
 .flash{background:#e3f2fd;padding:10px 14px;border-radius:8px;margin-bottom:14px}
</style>
</head>
<body><div class="wrap">
 <h1>🛡️ حارس — لوحة الحماية</h1>
 <div class="sub">مراقبة محاولات الاختراق المصدودة والسدود التي أنشأها النظام تلقائياً<?php if (!$haris_dir) echo ' — ⚠️ لم يُعثر على مجلد بيانات حارس بعد'; ?></div>
 <?php if ($flash): ?><div class="flash"><?= $h($flash) ?></div><?php endif; ?>

 <div class="cards">
  <div class="card">حوادث اليوم<b><?= $today_count ?></b></div>
  <div class="card">آخر 200 حادثة<b><?= count($events) ?></b></div>
  <div class="card">عناوين محظورة<b><?= count($state['bans']) ?></b></div>
  <div class="card">سدود افتراضية نشطة<b><?= count($state['patches']) ?></b></div>
 </div>

 <section><h3>🧱 السدود الافتراضية</h3>
  <p style="color:#666;font-size:13px">عند رصد هجوم على حقل ما، يُغلق حارس ذلك الحقل أمام حروف الهجوم نهائياً. أزل السد إن كان يمنع إدخالاً شرعياً.</p>
  <table><tr><th>المعرّف</th><th>الصفحة</th><th>الحقل</th><th>نوع الهجوم</th><th>الحروف المُسدّة</th><th>العيّنة التي أطلقته</th><th>التاريخ</th><th></th></tr>
  <?php foreach ($state['patches'] as $p): ?>
   <tr><td><code><?= $h($p['id']) ?></code></td><td><?= $h($p['route']) ?></td><td><code><?= $h($p['param']) ?></code></td>
   <td><span class="tag"><?= $h($cat_ar[$p['category']] ?? $p['category']) ?></span></td><td><code><?= $h($p['sealed_chars']) ?></code></td>
   <td><code><?= $h($p['trigger_sample']) ?></code></td><td><?= $h($p['created']) ?></td>
   <td><form method="post" onsubmit="return confirm('إزالة هذا السد؟')"><input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>"><button name="unpatch" value="<?= $h($p['id']) ?>">إزالة</button></form></td></tr>
  <?php endforeach; if (!$state['patches']) echo '<tr><td colspan="8"><span class="tag ok">لا توجد سدود</span></td></tr>'; ?>
  </table>
 </section>

 <section><h3>⛔ العناوين المحظورة</h3>
  <table><tr><th>العنوان</th><th>ينتهي الحظر</th><th></th></tr>
  <?php foreach ($state['bans'] as $ip => $until): ?>
   <tr><td><code><?= $h($ip) ?></code></td><td><?= $until ? $h(date('Y-m-d H:i', (int) $until)) : 'دائم' ?></td>
   <td><form method="post"><input type="hidden" name="csrf_token" value="<?= $h($csrf_token) ?>"><button name="unban" value="<?= $h($ip) ?>">فك الحظر</button></form></td></tr>
  <?php endforeach; if (!$state['bans']) echo '<tr><td colspan="3"><span class="tag ok">لا يوجد</span></td></tr>'; ?>
  </table>
 </section>

 <section><h3>📜 سجل الحوادث</h3>
  <table><tr><th>الوقت</th><th>العنوان</th><th>الصفحة</th><th>الحقل</th><th>النوع</th><th>العيّنة</th><th>الإجراء</th></tr>
  <?php foreach (array_slice($events, 0, 100) as $e): ?>
   <tr><td><?= $h($e['time'] ?? '') ?></td><td><code><?= $h($e['ip'] ?? '') ?></code></td><td><?= $h($e['route'] ?? '') ?></td>
   <td><code><?= $h($e['param'] ?? '') ?></code></td><td><span class="tag"><?= $h($cat_ar[$e['category'] ?? ''] ?? ($e['category'] ?? '')) ?></span></td>
   <td><code><?= $h(mb_substr($e['sample'] ?? '', 0, 60)) ?></code></td>
   <td><?= $h(($e['action'] ?? '') === 'blocked' ? 'صُدّ' : 'رُصد') ?><?= !empty($e['ip_banned']) ? ' + حظر' : '' ?><?= !empty($e['new_patch']) ? ' + سد جديد' : '' ?></td></tr>
  <?php endforeach; if (!$events) echo '<tr><td colspan="7"><span class="tag ok">لا توجد حوادث مسجلة</span></td></tr>'; ?>
  </table>
 </section>
</div></body></html>
