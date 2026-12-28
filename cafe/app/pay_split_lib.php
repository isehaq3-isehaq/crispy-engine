<?php
/**
 * الملف: pay_split_lib.php
 * الوظيفة: الدفع المقسّم للفاتورة الواحدة (جزء نقدي + جزء فيزا + جزء تحويل).
 * الفاتورة المقسّمة تُحفظ بطريقة الدفع 'split' ومبالغ أجزائها في pay_cash / pay_visa / pay_bank،
 * وسند إلغائها يحمل الأجزاء بالسالب. الفواتير القديمة لا تتأثر.
 */

/** إضافة أعمدة الأجزاء مرة واحدة لكل قاعدة */
function ps_ensure(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $f = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pay_split_schema'")->fetchColumn();
        if ($f === '1') return;
    } catch (Throwable $e) {}
    foreach (['pay_cash', 'pay_visa', 'pay_bank'] as $c) {
        try { $pdo->exec("ALTER TABLE orders_payments ADD COLUMN $c DECIMAL(12,3) NULL DEFAULT NULL"); } catch (Throwable $e) {}
    }
    try {
        $ok = $pdo->query("SHOW COLUMNS FROM orders_payments LIKE 'pay_bank'")->rowCount() > 0;
        if ($ok) {
            $u = $pdo->prepare("UPDATE system_settings SET setting_value = '1' WHERE setting_key = 'pay_split_schema'"); $u->execute();
            if (!$u->rowCount()) $pdo->exec("INSERT INTO system_settings (setting_key, setting_value) VALUES ('pay_split_schema', '1')");
        }
    } catch (Throwable $e) {}
}

/** تعابير SQL لكل جزء ($p بادئة الجدول مثل 'op.') */
function ps_cash_sql(string $p = ''): string
{
    return "(CASE WHEN {$p}payment_method = 'cash' THEN {$p}total_amount WHEN {$p}payment_method = 'split' THEN COALESCE({$p}pay_cash, 0) ELSE 0 END)";
}
function ps_visa_sql(string $p = ''): string
{
    return "(CASE WHEN {$p}payment_method = 'visa' THEN {$p}total_amount WHEN {$p}payment_method = 'split' THEN COALESCE({$p}pay_visa, 0) ELSE 0 END)";
}
/** كل ما ليس نقداً ولا فيزا (تحويل، دفع إلكتروني...) */
function ps_bank_sql(string $p = ''): string
{
    return "(CASE WHEN {$p}payment_method NOT IN ('cash', 'visa', 'split') THEN {$p}total_amount WHEN {$p}payment_method = 'split' THEN COALESCE({$p}pay_bank, 0) ELSE 0 END)";
}
/** غير النقدي (فيزا + تحويل) */
function ps_noncash_sql(string $p = ''): string
{
    return "(" . $p . "total_amount - " . ps_cash_sql($p) . ")";
}

/** أجزاء فاتورة من صفها: ['cash'=>, 'visa'=>, 'bank'=>] */
function ps_parts(array $o): array
{
    $m = (string)($o['payment_method'] ?? '');
    $t = round((float)($o['total_amount'] ?? 0), 3);
    if ($m === 'split') return ['cash' => round((float)($o['pay_cash'] ?? 0), 3), 'visa' => round((float)($o['pay_visa'] ?? 0), 3), 'bank' => round((float)($o['pay_bank'] ?? 0), 3)];
    if ($m === 'cash') return ['cash' => $t, 'visa' => 0.0, 'bank' => 0.0];
    if ($m === 'visa') return ['cash' => 0.0, 'visa' => $t, 'bank' => 0.0];
    return ['cash' => 0.0, 'visa' => 0.0, 'bank' => $t];
}

/** نص وصف الدفع المقسّم: «مقسّم: نقدي 1.000 + فيزا 1.000» */
function ps_label(array $o): string
{
    $p = ps_parts($o); $out = [];
    foreach (['cash' => 'نقدي', 'visa' => 'فيزا', 'bank' => 'تحويل'] as $k => $l) if (abs($p[$k]) > 0.0005) $out[] = $l . ' ' . number_format(abs($p[$k]), 3, '.', '');
    return 'مقسّم: ' . implode(' + ', $out);
}

/** قيمة 'pay' في حمولة الطباعة: split|نقد|فيزا|تحويل (تفهمها شاشة الكاشير) */
function ps_pay_token(array $o): string
{
    if ((string)($o['payment_method'] ?? '') !== 'split') return (string)($o['payment_method'] ?? '');
    $p = ps_parts($o);
    return 'split|' . number_format($p['cash'], 3, '.', '') . '|' . number_format($p['visa'], 3, '.', '') . '|' . number_format($p['bank'], 3, '.', '');
}
