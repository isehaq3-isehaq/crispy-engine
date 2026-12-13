<?php
// staff_table_orders_lib.php — طلبات الطاولة (منيو QR) التي أنشأها موظف ولم تكتمل: تنبيه له عند دخوله النظام
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'staff_table_orders_lib.php') { http_response_code(404); exit; }

function sto_ensure($pdo) {
    static $done = false;
    if ($done || !$pdo) return;
    $done = true;
    // ⚠️ لا نشغّل ALTER إلا عند الحاجة وخارج أي معاملة: ALTER في MySQL ينهي المعاملة المفتوحة تلقائياً ("There is no active transaction")
    try {
        if ($pdo->query("SHOW COLUMNS FROM online_orders LIKE 'staff_user_id'")->fetch()) return;
        if (!$pdo->inTransaction()) $pdo->exec("ALTER TABLE online_orders ADD COLUMN staff_user_id INT NULL");
    } catch (\Throwable $e) {}
}

function sto_norm_phone($p) {
    $c = preg_replace('/[^0-9]/', '', (string)$p);
    if (substr($c, 0, 3) === '968' && strlen($c) === 11) $c = substr($c, 3);
    return $c;
}

/** طلبات الطاولة المفتوحة (آخر 24 ساعة) المسجّلة باسم هذا الموظف: من جلسته، أو برقم جواله المسجّل في الموظفين */
function sto_open_for_user($pdo, $uid) {
    $uid = (int)$uid;
    if (!$pdo || $uid <= 0) return [];
    sto_ensure($pdo);
    $phone = '';
    try {
        $st = $pdo->prepare("SELECT e.phone FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ? LIMIT 1");
        $st->execute([$uid]);
        $phone = sto_norm_phone($st->fetchColumn() ?: '');
    } catch (\Throwable $e) {}
    try {
        $st = $pdo->prepare("SELECT id, table_number, status, total_amount, created_at FROM online_orders
            WHERE table_number IS NOT NULL AND status NOT IN ('completed','cancelled') AND created_at >= (NOW() - INTERVAL 24 HOUR)
              AND (staff_user_id = ? OR (? <> '' AND customer_phone = ?))
            ORDER BY id DESC LIMIT 10");
        $st->execute([$uid, $phone, $phone]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return []; }
}
