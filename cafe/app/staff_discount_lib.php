<?php
// 🏷️ خصم الموظف: نسبة وعدد أشخاص (فواتير) يحددهما المدير لكل موظف، لكل يوم أو لكل شهر.
// الربط: حساب الدخول users.employee_id ← employees.id (وإن لم يُربط: مطابقة الاسم الكامل مع اسم موظف واحد فعّال).

if (!function_exists('sd_ensure')) {
    // ⚠️ أوامر الجداول (ALTER) تُنهي المعاملات ضمنياً: لا تُستدعى أثناء معاملة مفتوحة
    function sd_ensure(PDO $pdo): void {
        static $done = false;
        if ($done || $pdo->inTransaction()) return;
        try {
            $cols = [
                'employees' => [
                    'staff_disc_pct'    => "DECIMAL(5,2) NOT NULL DEFAULT 0",
                    'staff_disc_count'  => "INT NOT NULL DEFAULT 0",
                    'staff_disc_period' => "VARCHAR(10) NOT NULL DEFAULT 'day'",
                ],
                'orders_payments' => [
                    'staff_disc_amount' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                    'staff_disc_pct'    => "DECIMAL(5,2) NOT NULL DEFAULT 0",
                    'staff_disc_by'     => "INT NULL",
                    'staff_disc_name'   => "VARCHAR(150) NULL",
                ],
            ];
            foreach ($cols as $tbl => $defs) {
                foreach ($defs as $col => $def) {
                    $q = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE " . $pdo->quote($col));
                    if ($q && !$q->fetch()) $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `$col` $def");
                }
            }
            $done = true;
        } catch (\Throwable $e) { error_log('staff_discount ensure: ' . $e->getMessage()); }
    }

    // رقم الموظف المرتبط بحساب الدخول (0 = غير مرتبط)
    function sd_employee_id_for_user(PDO $pdo, int $user_id): int {
        if ($user_id <= 0) return 0;
        try {
            $st = $pdo->prepare("SELECT u.employee_id, u.full_name FROM users u WHERE u.id = ? LIMIT 1");
            $st->execute([$user_id]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u) return 0;
            if ((int)($u['employee_id'] ?? 0) > 0) return (int)$u['employee_id'];
            $fn = trim((string)($u['full_name'] ?? ''));
            if ($fn === '') return 0;
            $st = $pdo->prepare("SELECT id FROM employees WHERE name = ? AND status = 'active' LIMIT 2");
            $st->execute([$fn]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            return count($ids) === 1 ? (int)$ids[0] : 0;
        } catch (\Throwable $e) { return 0; }
    }

    // الصلاحية الحالية: pct, count, period, used, remaining, employee_id
    // $lock = true داخل معاملة لقفل سجل الموظف (يمنع تجاوز العدد بضغطتين متزامنتين)
    function sd_allowance(PDO $pdo, int $user_id, bool $lock = false): array {
        $out = ['pct' => 0.0, 'count' => 0, 'period' => 'day', 'used' => 0, 'remaining' => 0, 'employee_id' => 0];
        $eid = sd_employee_id_for_user($pdo, $user_id);
        if ($eid <= 0) return $out;
        try {
            $st = $pdo->prepare("SELECT staff_disc_pct, staff_disc_count, staff_disc_period, status FROM employees WHERE id = ? LIMIT 1" . ($lock ? " FOR UPDATE" : ""));
            $st->execute([$eid]);
            $e = $st->fetch(PDO::FETCH_ASSOC);
            if (!$e || ($e['status'] ?? 'active') !== 'active') return $out;
            $out['employee_id'] = $eid;
            $out['pct'] = max(0.0, min(100.0, (float)$e['staff_disc_pct']));
            $out['count'] = max(0, (int)$e['staff_disc_count']);
            $out['period'] = ($e['staff_disc_period'] === 'month') ? 'month' : 'day';
            // بداية الفترة بتوقيت قاعدة البيانات نفسها (مثل created_at)
            $from = $out['period'] === 'month' ? "DATE_FORMAT(CURDATE(), '%Y-%m-01')" : "CURDATE()";
            // الفاتورة الملغاة لا تُحتسب: يعود للموظف رصيد خصمها
            $q = $pdo->query("SHOW COLUMNS FROM orders_payments LIKE 'void_status'");
            $notVoid = ($q && $q->fetch()) ? " AND COALESCE(void_status, '') NOT IN ('voided', 'reversal')" : "";
            $st = $pdo->prepare("SELECT COUNT(*) FROM orders_payments WHERE staff_disc_by = ? AND staff_disc_amount > 0 AND created_at >= $from$notVoid");
            $st->execute([$user_id]);
            $out['used'] = (int)$st->fetchColumn();
            $out['remaining'] = max(0, $out['count'] - $out['used']);
        } catch (\Throwable $e) { error_log('staff_discount allowance: ' . $e->getMessage()); }
        return $out;
    }
}
