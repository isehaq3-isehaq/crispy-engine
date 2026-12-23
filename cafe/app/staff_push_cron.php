<?php
// ⏰ المهمة الدورية (Cron): تذكير الموظفين بدوام الغد لكل العملاء — تعمل من سطر الأوامر فقط
// php /home/u508970691/domains/cafe.adwa-kamma.com/public_html/app/staff_push_cron.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/_platform/lib.php';
require_once __DIR__ . '/staff_schedule_lib.php';
date_default_timezone_set('Asia/Muscat');
$total = 0;
foreach (cafe_tenants() as $t) {
    if (!in_array($t['status'] ?? '', ['active'], true) || empty($t['db']) || !empty($t['demo'])) continue;
    try {
        $pdo = cafe_pdo($t['db']);
        $pdo->exec("SET time_zone = '" . (new DateTime('now'))->format('P') . "'");
        $chk = $pdo->query("SHOW TABLES LIKE 'staff_schedules'")->fetchColumn();
        if (!$chk) continue;                         // العميل لم يستخدم صفحة الدوام بعد
        $n = ss_run_reminders($pdo);
        ss_setting_set($pdo, 'staff_rem_last_run', (string)time());
        if ($n) echo date('Y-m-d H:i'), ' ', $t['slug'], ': ', $n, " reminders\n";
        $total += $n;
    } catch (Throwable $e) {
        echo $t['slug'] ?? '?', ' error: ', $e->getMessage(), "\n";
    }
}
echo date('Y-m-d H:i'), " done ($total)\n";
