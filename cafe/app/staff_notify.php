<?php
// 🔔 واجهة إشعارات الموظفين: اشتراك الجهاز (Web Push) + الإشعارات غير المقروءة داخل النظام
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$uid = (int)($_SESSION['user_id'] ?? 0);
if ($uid <= 0) { echo json_encode(['ok' => false, 'login' => true]); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/staff_schedule_lib.php';
if (!isset($pdo)) { echo json_encode(['ok' => false]); exit; }
ss_ensure($pdo);
$a = (string)($_GET['a'] ?? $_POST['a'] ?? '');
$out = function (array $d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };

// طلبات التعديل تحتاج رمز الجلسة
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) $in = $_POST;
    if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], (string)($in['csrf'] ?? ''))) $out(['ok' => false, 'msg' => 'انتهت الجلسة، حدّث الصفحة.']);
    $a = (string)($in['a'] ?? $a);
}

if ($a === 'key') {
    $k = ss_vapid_keys($pdo);
    $out(['ok' => (bool)$k, 'key' => $k['pub'] ?? '']);
}

if ($a === 'subscribe') {
    $ep = (string)($in['endpoint'] ?? '');
    $p = (string)($in['keys']['p256dh'] ?? '');
    $au = (string)($in['keys']['auth'] ?? '');
    if (!preg_match('~^https://[^\s]{10,}$~', $ep) || strlen($ep) > 2000 || $p === '' || $au === '') $out(['ok' => false, 'msg' => 'بيانات الاشتراك غير صالحة']);
    $h = hash('sha256', $ep);
    $pdo->prepare('INSERT INTO staff_push_subs (user_id, endpoint, endpoint_hash, p256dh, auth, ua, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth), ua = VALUES(ua), fails = 0')
        ->execute([$uid, $ep, $h, mb_substr($p, 0, 200), mb_substr($au, 0, 100), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250), ss_now()]);
    $out(['ok' => true]);
}

if ($a === 'unsubscribe') {
    $ep = (string)($in['endpoint'] ?? '');
    $pdo->prepare('DELETE FROM staff_push_subs WHERE endpoint_hash = ? AND user_id = ?')->execute([hash('sha256', $ep), $uid]);
    $out(['ok' => true]);
}

if ($a === 'test') {
    $n = ss_push_user($pdo, $uid, ['title' => '✅ الإشعارات تعمل', 'body' => 'سيصلك جدول دوامك وتذكير قبل كل دوام بيوم على هذا الجهاز.', 'url' => 'my_schedule.php', 'tag' => 'ss-test']);
    $out(['ok' => $n > 0, 'sent' => $n, 'msg' => $n > 0 ? 'أُرسل إشعار تجريبي — يجب أن يظهر خلال ثوانٍ.' : 'لا يوجد جهاز مفعّل لهذا الحساب، أو تعذّر الإرسال.']);
}

if ($a === 'seen') {
    $ids = array_filter(array_map('intval', (array)($in['ids'] ?? [])));
    if ($ids) {
        $q = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("UPDATE staff_notifications SET seen_at = ? WHERE user_id = ? AND seen_at IS NULL AND id IN ($q)")->execute(array_merge([ss_now(), $uid], $ids));
    }
    $out(['ok' => true]);
}

if ($a === 'unseen') {
    // 🔔 تنبيهات المخزون وصلاحية الدفعات: فحص دوري (مرة كل 45 ثانية على الأكثر) بعد إرسال الرد
    if (is_file(__DIR__ . '/inv_alert_lib.php')) { try { require_once __DIR__ . '/inv_alert_lib.php'; inva_tick_later($pdo); } catch (\Throwable $e) { error_log('inva tick: ' . $e->getMessage()); } }
    // احتياط: إن لم تعمل المهمة الدورية، تُرسل تذكيرات الغد عند فتح أي موظف للنظام (مرة كل 10 دقائق)
    $last = (int)ss_setting_get($pdo, 'staff_rem_last_run');
    if (time() - $last > 600) { ss_setting_set($pdo, 'staff_rem_last_run', (string)time()); try { ss_run_reminders($pdo); } catch (Throwable $e) { error_log('ss reminders: ' . $e->getMessage()); } }
    $st = $pdo->prepare('SELECT id, kind, title, body, url, created_at FROM staff_notifications WHERE user_id = ? AND seen_at IS NULL AND created_at >= ? ORDER BY id DESC LIMIT 5');
    $st->execute([$uid, date('Y-m-d H:i:s', strtotime('-7 days'))]);
    $out(['ok' => true, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

$out(['ok' => false, 'msg' => 'unknown']);
