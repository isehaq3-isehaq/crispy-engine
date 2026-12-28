<?php
// إلغاء فاتورة مدفوعة إلغاءً كاملاً: سند إلغاء بالسالب (يصحح الصندوق والتقارير) + إرجاع المخزون والمحفظة وبطاقة الهدية ونقاط وطوابع الولاء
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'invoice_void_lib.php') { http_response_code(404); exit; }

function iv_db(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $cols = [
        'void_status' => "VARCHAR(10) NULL",      // voided = الفاتورة الأصلية الملغاة، reversal = سند الإلغاء
        'void_of'     => "INT NULL",
        'void_reason' => "VARCHAR(250) NULL",
        'void_by'     => "INT NULL",
        'void_at'     => "DATETIME NULL",
        'gift_deduction' => "DECIMAL(10,3) NOT NULL DEFAULT 0",
        'gift_code'   => "VARCHAR(20) NULL",
    ];
    foreach ($cols as $col => $def) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders_payments' AND COLUMN_NAME = ?");
        $s->execute([$col]);
        if (!(int)$s->fetchColumn()) { try { $pdo->exec("ALTER TABLE orders_payments ADD COLUMN $col $def"); } catch (Throwable $e) {} }
    }
}

/** هل الفاتورة بيع بطاقة هدية؟ (تُلغى من صفحة بطاقات الهدية وليس من هنا) */
function iv_is_gift_sale(PDO $pdo, int $id): bool
{
    try {
        $s = $pdo->prepare("SELECT COUNT(*) FROM gift_cards WHERE order_id = ?");
        $s->execute([$id]);
        return (int)$s->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

/**
 * يلغي الفاتورة $id. $branchId = null للمدير التنفيذي (أي فرع)، وإلا يجب أن تكون الفاتورة من نفس الفرع.
 * يُرجع ['ok'=>bool, 'msg'=>string, 'reversal_id'=>int, 'cash_back'=>float, 'method'=>string]
 */
function iv_void(PDO $pdo, int $id, string $reason, int $userId, ?int $branchId): array
{
    iv_db($pdo);
    $reason = trim(mb_substr(strip_tags($reason), 0, 240));
    if ($reason === '') return ['ok' => false, 'msg' => 'اكتب سبب الإلغاء.'];
    if (iv_is_gift_sale($pdo, $id)) return ['ok' => false, 'msg' => 'هذه فاتورة بيع بطاقة هدية، تُدار من صفحة بطاقات الهدية.'];

    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare("SELECT * FROM orders_payments WHERE id = ? FOR UPDATE");
        $s->execute([$id]);
        $inv = $s->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new RuntimeException('الفاتورة غير موجودة.');
        if ($branchId !== null && (int)$inv['branch_id'] !== $branchId) throw new RuntimeException('الفاتورة ليست من فرعك.');
        if (($inv['void_status'] ?? '') === 'voided') throw new RuntimeException('الفاتورة ملغاة مسبقاً.');
        if (($inv['void_status'] ?? '') === 'reversal') throw new RuntimeException('هذا سند إلغاء ولا يمكن إلغاؤه.');

        $total  = round((float)$inv['total_amount'], 3);
        $wallet = round((float)($inv['wallet_deduction'] ?? 0), 3);
        $gift   = round((float)($inv['gift_deduction'] ?? 0), 3);
        $points = (int)($inv['earned_points_total'] ?? 0);
        $custId = (int)($inv['customer_id'] ?? 0);
        $branch = (int)$inv['branch_id'];

        // 1) سند الإلغاء بالسالب بنفس طريقة الدفع
        $details = json_encode([[
            'product_id' => 0, 'product_name' => '↩️ إلغاء الفاتورة #' . $id . ' — ' . $reason,
            'quantity' => 1, 'price' => -$total, 'vessel_name' => '', 'selected_addons_with_qty' => [],
        ]], JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO orders_payments (branch_id, customer_id, customer_name, customer_phone, total_amount, payment_method, earned_points_total, wallet_deduction, order_details, gift_deduction, gift_code, void_status, void_of, void_reason, void_by, void_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'reversal', ?, ?, ?, NOW())")
            ->execute([$branch, $custId > 0 ? $custId : null, (string)$inv['customer_name'], $inv['customer_phone'], -$total, (string)$inv['payment_method'], -$points, -$wallet, $details, -$gift, $inv['gift_code'] ?? null, $id, $reason, $userId]);
        $revId = (int)$pdo->lastInsertId();
        if ((string)$inv['payment_method'] === 'split') { // 🔀 سند إلغاء الدفع المقسّم يحمل الأجزاء بالسالب
            require_once __DIR__ . '/pay_split_lib.php'; ps_ensure($pdo);
            $pdo->prepare("UPDATE orders_payments SET pay_cash = ?, pay_visa = ?, pay_bank = ? WHERE id = ?")->execute([-(float)$inv['pay_cash'], -(float)$inv['pay_visa'], -(float)$inv['pay_bank'], $revId]);
        }
        $pdo->prepare("UPDATE orders_payments SET void_status = 'voided', void_reason = ?, void_by = ?, void_at = NOW() WHERE id = ?")
            ->execute([$reason, $userId, $id]);

        // 2) الزبون: إرجاع خصم المحفظة، سحب رصيد النقاط المكتسبة، وتنزيل إجمالي المشتريات ثم إعادة حساب الفئة
        if ($custId > 0) {
            $rate = 0.0;
            try { $rate = (float)($pdo->query("SELECT point_value_omr FROM loyalty_settings WHERE id = 1")->fetchColumn() ?: 0.0100); } catch (Throwable $e) { $rate = 0.0100; }
            $earned = round($points * $rate, 3);
            $gross  = round($total + $wallet + $gift, 3);
            $pdo->prepare("UPDATE customers SET wallet_balance = GREATEST(0, wallet_balance + ? - ?), total_purchases = GREATEST(0, total_purchases - ?) WHERE id = ?")
                ->execute([$wallet, $earned, $gross, $custId]);
            try {
                $pdo->prepare("UPDATE customers c SET c.tier_id = (SELECT id FROM customer_tiers WHERE min_purchase <= c.total_purchases ORDER BY min_purchase DESC LIMIT 1) WHERE c.id = ?")->execute([$custId]);
            } catch (Throwable $e) {}
        }

        // 3) بطاقة الهدية: إرجاع المبلغ المخصوم منها
        if ($gift > 0 && !empty($inv['gift_code'])) {
            $g = $pdo->prepare("SELECT id, balance FROM gift_cards WHERE code = ? FOR UPDATE");
            $g->execute([(string)$inv['gift_code']]);
            if ($card = $g->fetch(PDO::FETCH_ASSOC)) {
                $after = round((float)$card['balance'] + $gift, 3);
                $pdo->prepare("UPDATE gift_cards SET balance = ? WHERE id = ?")->execute([$after, $card['id']]);
                $pdo->prepare("INSERT INTO gift_card_txns (card_id, type, amount, balance_after, order_id, branch_id, user_id, created_at) VALUES (?, 'refund', ?, ?, ?, ?, ?, NOW())")
                    ->execute([$card['id'], $gift, $after, $id, $branch, $userId]);
            }
        }

        // 4) المخزون: إرجاع ما خُصم فعلاً لهذه الفاتورة (من سجل الحركات)
        iv_restore_stock($pdo, $inv, $userId);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof RuntimeException) return ['ok' => false, 'msg' => $e->getMessage()];
        error_log('invoice void #' . $id . ': ' . $e->getMessage());
        return ['ok' => false, 'msg' => 'تعذّر إلغاء الفاتورة، لم يتغير شيء.'];
    }

    // 5) طابع بطاقة الولاء (خارج المعاملة، لا يوقف الإلغاء)
    iv_unstamp($pdo, $id, $branch, $userId);

    return ['ok' => true, 'msg' => 'تم إلغاء الفاتورة #' . $id . ' (سند الإلغاء #' . $revId . ').', 'reversal_id' => $revId,
            'cash_back' => $total, 'method' => (string)$inv['payment_method'], 'parts' => ((string)$inv['payment_method'] === 'split' ? ['cash' => (float)$inv['pay_cash'], 'visa' => (float)$inv['pay_visa'], 'bank' => (float)$inv['pay_bank']] : null)];
}

function iv_restore_stock(PDO $pdo, array $inv, int $userId): void
{
    $id = (int)$inv['id'];
    $branch = (int)$inv['branch_id'];
    $s = $pdo->prepare("SELECT item_id, SUM(qty) AS q FROM inventory_movements WHERE branch_id = ? AND movement_type = 'sale' AND voucher_no LIKE ? GROUP BY item_id");
    $s->execute([$branch, 'SL-%-' . $id]);
    $back = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $q = -(float)$r['q']; // حركة البيع مسجلة بالسالب
        if ($q > 0.0005) $back[(int)$r['item_id']] = $q;
    }
    if (!$back) return;
    $voucher = 'RT-' . date('ymd') . '-' . $id;
    $stL = $pdo->prepare("SELECT id, item_name, inventory_type, unit, quantity, avg_unit_cost FROM inventory WHERE id = ? AND branch_id = ? FOR UPDATE");
    $stU = $pdo->prepare("UPDATE inventory SET quantity = quantity + ? WHERE id = ? AND branch_id = ?");
    foreach ($back as $iid => $q) {
        $stL->execute([$iid, $branch]);
        $row = $stL->fetch(PDO::FETCH_ASSOC);
        if (!$row) continue;
        $stU->execute([$q, $iid, $branch]);
        if (function_exists('inv_log_movement')) {
            inv_log_movement($pdo, [
                'branch_id' => $branch, 'voucher_no' => $voucher, 'movement_type' => 'sale_return',
                'item_id' => $iid, 'item_name' => $row['item_name'], 'from_store' => null, 'to_store' => $row['inventory_type'],
                'qty' => $q, 'unit' => $row['unit'], 'unit_cost' => (float)($row['avg_unit_cost'] ?? 0),
                'balance_after' => (float)$row['quantity'] + $q, 'reason' => 'void',
                'note' => 'إلغاء فاتورة مبيعات #' . $id, 'created_by' => $userId,
            ]);
        }
    }
}

function iv_unstamp(PDO $pdo, int $id, int $branch, int $userId): void
{
    try {
        $s = $pdo->prepare("SELECT card_id FROM loyalty_events WHERE type = 'stamp' AND order_id = ? LIMIT 1");
        $s->execute([$id]);
        $cardId = (int)$s->fetchColumn();
        if ($cardId <= 0) return;
        $pdo->prepare("INSERT INTO loyalty_events (card_id, type, order_id, branch_id, user_id, created_at) VALUES (?, 'unstamp', ?, ?, ?, NOW())")
            ->execute([$cardId, $id, $branch, $userId]);
        $pdo->prepare("UPDATE loyalty_cards SET stamps = GREATEST(0, stamps - 1), total_stamps = GREATEST(0, total_stamps - 1), updated_at = ? WHERE id = ?")
            ->execute([time(), $cardId]);
        if (is_file(__DIR__ . '/loyalty_lib.php')) {
            require_once __DIR__ . '/loyalty_lib.php';
            $c = $pdo->prepare("SELECT serial FROM loyalty_cards WHERE id = ?");
            $c->execute([$cardId]);
            if (($serial = $c->fetchColumn()) && ($card = loyalty_card_by_serial($pdo, (string)$serial))) loyalty_push($pdo, $card, '');
        }
    } catch (Throwable $e) {
        // تكرار الإلغاء (uq_order) أو عدم وجود جداول الولاء: لا شيء
    }
}

function iv_method_label(string $m): string
{
    return ['cash' => 'نقدي', 'visa' => 'بطاقة', 'bank' => 'تحويل بنكي', 'online' => 'دفع إلكتروني', 'split' => 'مقسّم'][$m] ?? $m;
}
