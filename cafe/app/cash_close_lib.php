<?php
// 🔒 إغلاق الصندوق (الوردية): ملخص شامل منذ آخر إغلاق للفرع — نقدي + فيزا + تحويل + خصومات + إلغاءات
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'cash_close_lib.php') { http_response_code(404); exit; }

if (!function_exists('cc_ensure')) {
    // ⚠️ أوامر ALTER تُنهي المعاملات ضمنياً: تُستدعى خارج أي معاملة
    function cc_ensure(PDO $pdo): void {
        static $done = false;
        if ($done || $pdo->inTransaction()) return;
        try {
            if (!$pdo->query("SHOW TABLES LIKE 'daily_closings'")->fetch()) return;
            $cols = [
                'closed_by_name' => "VARCHAR(150) NULL", 'cashier_names' => "VARCHAR(255) NULL",
                'shift_start' => "DATETIME NULL", 'opening_float' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'cash_sales' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'cash_refunds' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'cash_out' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'card_system' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'card_actual' => "DECIMAL(10,3) NULL", 'card_variance' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'bank_system' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'bank_actual' => "DECIMAL(10,3) NULL", 'bank_variance' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'net_sales' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'invoices_count' => "INT NOT NULL DEFAULT 0",
                'discounts_total' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'voids_count' => "INT NOT NULL DEFAULT 0", 'voids_amount' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
                'float_left' => "DECIMAL(10,3) NOT NULL DEFAULT 0", 'denominations' => "TEXT NULL", 'summary_json' => "TEXT NULL", 'notes' => "VARCHAR(500) NULL",
            ];
            foreach ($cols as $c => $def) {
                if (!$pdo->query("SHOW COLUMNS FROM daily_closings LIKE " . $pdo->quote($c))->fetch()) $pdo->exec("ALTER TABLE daily_closings ADD COLUMN `$c` $def");
            }
            $done = true;
        } catch (\Throwable $e) { error_log('cash_close ensure: ' . $e->getMessage()); }
    }

    function cc_col(PDO $pdo, string $t, string $c): bool {
        static $cache = [];
        $k = "$t.$c";
        if (!isset($cache[$k])) { try { $cache[$k] = (bool)$pdo->query("SHOW COLUMNS FROM `$t` LIKE " . $pdo->quote($c))->fetch(); } catch (\Throwable $e) { $cache[$k] = false; } }
        return $cache[$k];
    }

    function cc_sum(PDO $pdo, string $sql, array $args): float {
        try { $st = $pdo->prepare($sql); $st->execute($args); return round((float)($st->fetchColumn() ?? 0), 3); } catch (\Throwable $e) { return 0.0; }
    }

    // ملخص الوردية الحالية للفرع منذ آخر إغلاق (نفس معادلة النقد المتوقع المعتمدة بالنظام)
    function cc_shift_summary(PDO $pdo, int $branch_id): array {
        $st = $pdo->prepare("SELECT created_at FROM daily_closings WHERE branch_id = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$branch_id]);
        $since = $st->fetchColumn() ?: '2000-01-01 00:00:00';
        $a = [$branch_id, $since];
        $s = ['since' => $since, 'first_shift' => $since === '2000-01-01 00:00:00'];

        $void = cc_col($pdo, 'orders_payments', 'void_status');
        $isRev = $void ? "COALESCE(void_status,'') = 'reversal'" : "0";
        $isValid = $void ? "COALESCE(void_status,'') NOT IN ('voided','reversal')" : "1";
        $s['cash_gross']   = cc_sum($pdo, "SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND payment_method = 'cash' AND NOT ($isRev)", $a);
        $s['cash_refunds'] = -cc_sum($pdo, "SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND payment_method = 'cash' AND $isRev", $a);
        $s['cash_sales']   = round($s['cash_gross'] - $s['cash_refunds'], 3);
        $s['card_system']  = cc_sum($pdo, "SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND payment_method = 'visa'", $a);
        $s['bank_system']  = cc_sum($pdo, "SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND payment_method NOT IN ('cash','visa')", $a);
        $s['net_sales']    = round($s['cash_sales'] + $s['card_system'] + $s['bank_system'], 3);
        $s['invoices_count'] = (int)cc_sum($pdo, "SELECT COUNT(*) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isValid", $a);
        $s['voids_count']  = (int)cc_sum($pdo, "SELECT COUNT(*) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isRev", $a);
        $s['voids_amount'] = -cc_sum($pdo, "SELECT SUM(total_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isRev", $a);
        $s['wallet_used']  = cc_sum($pdo, "SELECT SUM(wallet_deduction) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isValid", $a);
        $s['gift_used']    = cc_col($pdo, 'orders_payments', 'gift_deduction') ? cc_sum($pdo, "SELECT SUM(gift_deduction) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isValid", $a) : 0.0;
        $s['staff_disc']   = cc_col($pdo, 'orders_payments', 'staff_disc_amount') ? cc_sum($pdo, "SELECT SUM(staff_disc_amount) FROM orders_payments WHERE branch_id = ? AND created_at > ? AND $isValid", $a) : 0.0;
        $s['discounts_total'] = round($s['wallet_used'] + $s['gift_used'] + $s['staff_disc'], 3);

        // حركات الدرج غير البيعية
        $s['opening_float'] = cc_sum($pdo, "SELECT SUM(amount) FROM cash_injections WHERE branch_id = ? AND created_at > ?", $a);
        $s['withdrawals']   = cc_sum($pdo, "SELECT SUM(amount) FROM bank_cash_transfers WHERE branch_id = ? AND transfer_type = 'withdrawal' AND created_at > ?", $a);
        $s['deposits']      = cc_sum($pdo, "SELECT SUM(amount) FROM bank_cash_transfers WHERE branch_id = ? AND transfer_type = 'deposit' AND created_at > ?", $a);
        $s['expenses_cash'] = cc_sum($pdo, "SELECT SUM(amount) FROM branch_expenses WHERE branch_id = ? AND payment_source = 'cash_drawer' AND created_at > ?", $a);
        $s['purchases_cash'] = cc_sum($pdo, "SELECT SUM(total_amount) FROM purchases WHERE payment_method IN ('نقدي', 'نقدي/مسدد') AND created_at > ?", [$since]);
        $s['debt_cash']     = cc_sum($pdo, "SELECT SUM(amount_paid) FROM purchase_payments WHERE payment_source = 'cash_drawer' AND payment_date > ?", [$since]);
        $s['cash_out']      = round($s['deposits'] + $s['expenses_cash'] + $s['purchases_cash'] + $s['debt_cash'], 3);
        $exp = $s['cash_sales'] + $s['opening_float'] + $s['withdrawals'] - $s['cash_out'];
        $s['expected_cash'] = round($exp < 0 ? 0 : $exp, 3);

        // التحصيل حسب الكاشير
        $s['cashiers'] = [];
        if (cc_col($pdo, 'orders_payments', 'cashier_name')) {
            try {
                $q = $pdo->prepare("SELECT COALESCE(NULLIF(cashier_name,''),'غير محدد') AS n, SUM(CASE WHEN payment_method='cash' THEN total_amount ELSE 0 END) AS cash, SUM(CASE WHEN payment_method='visa' THEN total_amount ELSE 0 END) AS card, SUM(CASE WHEN payment_method NOT IN ('cash','visa') THEN total_amount ELSE 0 END) AS bank, SUM(CASE WHEN $isValid THEN 1 ELSE 0 END) AS cnt FROM orders_payments WHERE branch_id = ? AND created_at > ? GROUP BY n ORDER BY cash DESC");
                $q->execute($a);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $s['cashiers'][] = ['name' => $r['n'], 'cash' => round((float)$r['cash'], 3), 'card' => round((float)$r['card'], 3), 'bank' => round((float)$r['bank'], 3), 'cnt' => (int)$r['cnt']];
            } catch (\Throwable $e) {}
        }
        // طلبات معلّقة لم تُحصّل (تنبيه قبل الإغلاق)
        $s['open_holds'] = 0; $s['open_holds_amount'] = 0.0;
        try {
            $q = $pdo->prepare("SELECT notes, cart_meta_data FROM reservations WHERE branch_id = ?");
            $q->execute([$branch_id]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (empty($r['cart_meta_data']) && strpos((string)$r['notes'], 'online_order_id') !== false) continue;
                $s['open_holds']++;
                $m = json_decode((string)$r['cart_meta_data'], true) ?: [];
                foreach ((array)($m['cart_items'] ?? []) as $it) $s['open_holds_amount'] += (float)($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? 1));
            }
            $s['open_holds_amount'] = round($s['open_holds_amount'], 3);
        } catch (\Throwable $e) {}
        return $s;
    }

    // فئات الريال العُماني للعدّ
    function cc_denominations(): array {
        return [['v' => 50, 'l' => '50 ر.ع'], ['v' => 20, 'l' => '20 ر.ع'], ['v' => 10, 'l' => '10 ر.ع'], ['v' => 5, 'l' => '5 ر.ع'], ['v' => 1, 'l' => '1 ر.ع'],
                ['v' => 0.5, 'l' => '500 بيسة'], ['v' => 0.1, 'l' => '100 بيسة'], ['v' => 0.05, 'l' => '50 بيسة'], ['v' => 0.025, 'l' => '25 بيسة'], ['v' => 0.01, 'l' => '10 بيسات'], ['v' => 0.005, 'l' => '5 بيسات']];
    }
}
