<?php
// 🍽️ طلبات الطاولة (QR): قبول الطلب من إشعار «دوامي» وتذكير الموظفين إذا لم يُقبل خلال دقيقة
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'table_order_lib.php') { http_response_code(404); exit; }

const TO_REPUSH_AFTER = 60; // ثوانٍ قبل إعادة إرسال إشعار طلب الطاولة غير المقبول

function to_ensure(PDO $pdo): void
{
    static $done = [];
    $oid = spl_object_id($pdo);
    if (isset($done[$oid])) return;
    $done[$oid] = true;
    try {
        $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'table_order_schema'")->fetchColumn();
        if ($v === '1') return;
    } catch (Throwable $e) {}
    foreach ([
        'claimed_by_user' => 'INT NULL',
        'claimed_by_name' => 'VARCHAR(150) NULL',
        'claimed_at'      => 'DATETIME NULL',
        'table_repushed'  => 'TINYINT NOT NULL DEFAULT 0',
    ] as $col => $def) {
        try {
            $c = $pdo->query("SHOW COLUMNS FROM online_orders LIKE " . $pdo->quote($col))->fetch();
            if (!$c) $pdo->exec("ALTER TABLE online_orders ADD COLUMN `$col` $def");
        } catch (Throwable $e) { error_log('to_ensure ' . $col . ': ' . $e->getMessage()); return; }
    }
    try {
        $u = $pdo->prepare("UPDATE system_settings SET setting_value = '1' WHERE setting_key = 'table_order_schema'");
        $u->execute();
        if (!$u->rowCount()) $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('table_order_schema', '1')");
    } catch (Throwable $e) {}
}

/** يرسل إشعاراً لموظفي الشفت الحالي في الفرع (عدا مستخدم معيّن) */
function to_push_shift(PDO $pdo, int $branch, array $payload, int $exceptUid = 0): int
{
    if (!function_exists('ss_on_shift_employees')) require_once __DIR__ . '/staff_schedule_lib.php';
    $emps = ss_on_shift_employees($pdo, $branch);
    if (!$emps) return 0;
    $names = ss_employees($pdo, $branch);
    $sent = 0; $seen = [$exceptUid => 1];
    foreach ($emps as $eid) {
        foreach (ss_users_for_employee($pdo, $eid, $names[$eid]['name'] ?? '') as $uid) {
            if (isset($seen[$uid])) continue;
            $seen[$uid] = 1;
            $sent += ss_push_user($pdo, $uid, $payload);
        }
    }
    return $sent;
}

function to_push_later(PDO $pdo, int $branch, array $payload, int $exceptUid = 0): void
{
    register_shutdown_function(function () use ($pdo, $branch, $payload, $exceptUid) {
        if (function_exists('litespeed_finish_request')) @litespeed_finish_request();
        elseif (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @set_time_limit(40);
        try { to_push_shift($pdo, $branch, $payload, $exceptUid); } catch (Throwable $e) { error_log('to_push: ' . $e->getMessage()); }
    });
}

/** قبول طلب الطاولة من موظف: أول من يقبل يُسجَّل، والباقون يرون اسمه */
function to_claim(PDO $pdo, int $orderId, int $uid, string $name): array
{
    to_ensure($pdo);
    $st = $pdo->prepare('SELECT id, branch_id, table_number, status, claimed_by_user, claimed_by_name FROM online_orders WHERE id = ? LIMIT 1');
    $st->execute([$orderId]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o || (int)$o['table_number'] <= 0) return ['ok' => false, 'msg' => 'الطلب غير موجود.'];
    if (in_array($o['status'], ['completed', 'cancelled'], true)) return ['ok' => false, 'msg' => 'هذا الطلب منتهٍ أو ملغى.'];
    if (!empty($o['claimed_by_user'])) {
        if ((int)$o['claimed_by_user'] === $uid) return ['ok' => true, 'mine' => true, 'order' => $o];
        return ['ok' => false, 'taken' => true, 'msg' => 'قبله ' . ($o['claimed_by_name'] ?: 'زميل') . ' ✋', 'order' => $o];
    }
    $u = $pdo->prepare('UPDATE online_orders SET claimed_by_user = ?, claimed_by_name = ?, claimed_at = NOW() WHERE id = ? AND claimed_by_user IS NULL');
    $u->execute([$uid, $name, $orderId]);
    if (!$u->rowCount()) return to_claim($pdo, $orderId, $uid, $name);
    $o['claimed_by_user'] = $uid; $o['claimed_by_name'] = $name;
    // يستبدل إشعار الطلب عند الزملاء (نفس الوسم) بأنه قُبل
    to_push_later($pdo, (int)$o['branch_id'], [
        'title' => '✅ طلب الطاولة ' . (int)$o['table_number'] . ' قبله ' . $name,
        'body' => 'طلب #' . $orderId . ' — لا حاجة لقبوله',
        'url' => 'my_schedule.php', 'tag' => 'order-' . $orderId,
    ], $uid);
    return ['ok' => true, 'order' => $o];
}

/** تذكير: طلبات الطاولة غير المقبولة بعد دقيقة يُعاد إرسالها مرة واحدة (يُستدعى من تحديث شاشة الكاشير) */
function to_repush_due(PDO $pdo, int $branch): void
{
    to_ensure($pdo);
    try {
        $st = $pdo->prepare("SELECT id, customer_name, total_amount, table_number FROM online_orders
            WHERE branch_id = ? AND status = 'pending' AND table_number > 0 AND claimed_by_user IS NULL AND table_repushed = 0
              AND created_at <= NOW() - INTERVAL " . (int)TO_REPUSH_AFTER . " SECOND AND created_at >= NOW() - INTERVAL 30 MINUTE LIMIT 5");
        $st->execute([$branch]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $u = $pdo->prepare('UPDATE online_orders SET table_repushed = 1 WHERE id = ? AND table_repushed = 0');
            $u->execute([(int)$o['id']]);
            if (!$u->rowCount()) continue;
            to_push_later($pdo, $branch, to_order_payload((int)$o['id'], (string)$o['customer_name'], (float)$o['total_amount'], (string)(int)$o['table_number'], true));
        }
    } catch (Throwable $e) { error_log('to_repush: ' . $e->getMessage()); }
}

/** نص إشعار طلب الطاولة مع زر «✋ قبول» */
function to_order_payload(int $orderId, string $custName, float $total, string $tableNo, bool $reminder = false): array
{
    return [
        'title' => ($reminder ? '⏰ لم يُقبل بعد — ' : '🍽️ طلب جديد من ') . 'الطاولة ' . $tableNo . ' #' . $orderId,
        'body' => 'الزبون: ' . ($custName !== '' ? $custName : 'زائر') . ' — ' . number_format($total, 3) . ' ر.ع · اضغط «✋ قبول» لتخدمه',
        'url' => 'my_schedule.php?table_order=' . $orderId,
        'tag' => 'order-' . $orderId,
        'require' => true,
        'actions' => [['action' => 'claim', 'title' => '✋ قبول']],
        'claim_url' => 'my_schedule.php?table_order=' . $orderId . '&claim=1',
    ];
}
