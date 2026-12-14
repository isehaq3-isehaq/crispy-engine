<?php
// 📊 متابعة الإغلاق المالي: أعمدة توقيت الطلبات + جدول إغلاق الصندوق + إعدادات التأخير
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'financial_closing_lib.php') { http_response_code(404); exit; }

if (!function_exists('fc_ensure')) {
    // ⚠️ أوامر الجداول (ALTER/CREATE) تُنهي المعاملات ضمنياً: لا تُستدعى أثناء معاملة مفتوحة
    function fc_ensure(PDO $pdo, bool $force = false): void {
        static $done = false;
        if ($done || $pdo->inTransaction()) return;
        $flag = 'fc_cols_v1_' . (defined('CAFE_TENANT') ? CAFE_TENANT : 'x');
        if (!$force && !empty($_SESSION[$flag])) { $done = true; return; }
        try {
            $cols = [
                'orders_payments' => [
                    'order_started_at' => "DATETIME NULL",
                    'order_source'     => "VARCHAR(12) NULL",
                ],
                'online_orders' => [
                    'accepted_at'  => "DATETIME NULL",
                    'ready_at'     => "DATETIME NULL",
                    'completed_at' => "DATETIME NULL",
                ],
            ];
            foreach ($cols as $tbl => $defs) {
                if (!$pdo->query("SHOW TABLES LIKE " . $pdo->quote($tbl))->fetch()) continue;
                foreach ($defs as $col => $def) {
                    if (!$pdo->query("SHOW COLUMNS FROM `$tbl` LIKE " . $pdo->quote($col))->fetch()) $pdo->exec("ALTER TABLE `$tbl` ADD COLUMN `$col` $def");
                }
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS cash_closings (
                id INT AUTO_INCREMENT PRIMARY KEY,
                branch_id INT NOT NULL DEFAULT 1,
                close_date DATE NOT NULL,
                expected_cash DECIMAL(10,3) NOT NULL DEFAULT 0,
                counted_cash DECIMAL(10,3) NOT NULL DEFAULT 0,
                diff_amount DECIMAL(10,3) NOT NULL DEFAULT 0,
                card_expected DECIMAL(10,3) NOT NULL DEFAULT 0,
                card_counted DECIMAL(10,3) NULL,
                net_sales DECIMAL(10,3) NOT NULL DEFAULT 0,
                notes VARCHAR(500) NULL,
                closed_by INT NOT NULL DEFAULT 0,
                closed_by_name VARCHAR(150) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_branch_date (branch_id, close_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
            $_SESSION[$flag] = true;
            $done = true;
        } catch (\Throwable $e) { error_log('financial_closing ensure: ' . $e->getMessage()); }
    }

    function fc_setting(PDO $pdo, string $key, int $default): int {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
            $st->execute([$key]);
            $v = $st->fetchColumn();
            if ($v !== false && is_numeric($v) && (int)$v > 0) return (int)$v;
        } catch (\Throwable $e) {}
        return $default;
    }

    function fc_set_setting(PDO $pdo, string $key, string $val): void {
        $st = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?");
        $st->execute([$val, $key]);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = ?");
        $chk->execute([$key]);
        if ((int)$chk->fetchColumn() === 0) $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)")->execute([$key, $val]);
    }

    // حدود التأخير بالدقائق: الطلب الأونلاين حتى القبول/التجهيز، والطلب المعلّق (طاولة) حتى التحصيل
    function fc_limits(PDO $pdo): array {
        return ['online' => fc_setting($pdo, 'fc_online_late_min', 10), 'hold' => fc_setting($pdo, 'fc_hold_late_min', 60)];
    }

    // الطلبات المفتوحة المتأخرة الآن (للتنبيه). $branch = null ← كل الفروع
    function fc_late_open_orders(PDO $pdo, ?int $branch): array {
        $lim = fc_limits($pdo);
        $out = [];
        $bw = $branch !== null ? " AND branch_id = " . (int)$branch : "";
        try {
            $q = $pdo->query("SELECT id, branch_id, customer_name, notes, cart_meta_data, created_by_name, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age FROM reservations WHERE 1=1 $bw ORDER BY created_at ASC LIMIT 300");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (empty($r['cart_meta_data']) && strpos((string)$r['notes'], 'online_order_id') !== false) continue; // طلب أونلاين لم يُقبل بعد (يُحسب في الأونلاين)
                if ((int)$r['age'] < $lim['hold']) continue;
                $out[] = ['kind' => 'hold', 'id' => (int)$r['id'], 'branch_id' => (int)$r['branch_id'], 'age' => (int)$r['age'], 'title' => fc_hold_title($r), 'by' => fc_hold_taker($pdo, $r), 'amount' => fc_cart_total($r['cart_meta_data'])];
            }
        } catch (\Throwable $e) {}
        try {
            $q = $pdo->query("SELECT id, branch_id, customer_name, total_amount, status, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age FROM online_orders WHERE status IN ('grace_period','pending','in_prep','ready','outside','awaiting_customer_approval') AND created_at >= (NOW() - INTERVAL 2 DAY) $bw ORDER BY created_at ASC LIMIT 300");
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                // الطلب الجاهز/الزبون بالخارج: يُعدّ متأخراً إن طال تسليمه ضعف المهلة
                $limit = in_array($r['status'], ['ready', 'outside'], true) ? $lim['online'] * 2 : $lim['online'];
                if ((int)$r['age'] < $limit) continue;
                $out[] = ['kind' => 'online', 'id' => (int)$r['id'], 'branch_id' => (int)$r['branch_id'], 'age' => (int)$r['age'], 'title' => 'أونلاين #' . (int)$r['id'] . ' — ' . $r['customer_name'], 'status' => $r['status'], 'by' => '', 'amount' => (float)$r['total_amount']];
            }
        } catch (\Throwable $e) {}
        usort($out, fn($a, $b) => $b['age'] <=> $a['age']);
        return $out;
    }

    function fc_cart_total($json): float {
        $m = json_decode((string)$json, true);
        $t = 0.0;
        foreach ((array)($m['cart_items'] ?? []) as $it) $t += (float)($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? $it['qty'] ?? 1));
        return round($t, 3);
    }

    function fc_hold_title(array $r): string {
        $m = json_decode((string)($r['cart_meta_data'] ?? ''), true) ?: [];
        $id = '#' . (int)($r['id'] ?? 0) . ' ';
        $cn = trim((string)($r['customer_name'] ?? ''));
        $cn = ($cn !== '' && mb_strpos($cn, 'زائر') === false) ? ' — ' . $cn : '';
        if (!empty($m['table_number'])) return $id . 'طاولة ' . $m['table_number'] . $cn;
        if (!empty($m['car_plate']) || !empty($m['car_model'])) return $id . 'سيارة ' . trim(($m['car_plate'] ?? '') . ' ' . ($m['car_model'] ?? '')) . $cn;
        $n = trim(preg_replace('/\|?\s*META_DATA:.*$/u', '', (string)($r['notes'] ?? '')));
        if (preg_match('/^طاولة رقم\s*(\d+)/u', $n, $mm)) return $id . 'طاولة ' . $mm[1] . $cn;
        if ($n === '' || preg_match('/^(طاولة رقم|سفري سيارة)\s*$/u', $n) || mb_strlen($n) < 3) $n = (($m['order_type'] ?? '') === 'table' || mb_strpos($n, 'طاولة') !== false) ? 'طاولة (بدون رقم)' : 'طلب معلّق';
        return $id . $n . $cn;
    }

    // من أدخل الطلب المعلّق: الحقل المحفوظ، ثم أسماء الموظفين على الأصناف، ثم سجل الموظفين
    function fc_hold_taker(PDO $pdo, array $r): string {
        $n = trim((string)($r['created_by_name'] ?? ''));
        if ($n !== '') return $n;
        $m = json_decode((string)($r['cart_meta_data'] ?? ''), true) ?: [];
        $by = [];
        foreach ((array)($m['cart_items'] ?? []) as $it) { $b = trim((string)($it['by'] ?? '')); if ($b !== '') $by[$b] = true; }
        if ($by) return implode('، ', array_keys($by));
        try {
            $st = $pdo->prepare("SELECT user_name FROM order_staff_log WHERE ref_type = 'hold' AND ref_id = ? AND user_name <> '' ORDER BY id ASC LIMIT 1");
            $st->execute([(int)$r['id']]);
            $u = $st->fetchColumn();
            if ($u) return (string)$u;
        } catch (\Throwable $e) {}
        return '';
    }

    function fc_min_label(int $m): string {
        if ($m < 60) return $m . ' د';
        if ($m >= 1440) return intdiv($m, 1440) . ' يوم ' . intdiv($m % 1440, 60) . ' س';
        return intdiv($m, 60) . ' س ' . ($m % 60) . ' د';
    }
}
