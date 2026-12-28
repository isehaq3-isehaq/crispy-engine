<?php
/**
 * الملف: invoice_reprint_lib.php
 * الوظيفة: بناء بيانات «نسخة إعادة طباعة» لفاتورة مدفوعة (تُستخدم في شاشة الكاشير وصفحة الفواتير)
 */

/** بيانات الطباعة لفاتورة مدفوعة (kind=reprint) — تُطبع على طابعة الكاشير فقط بلا بونات ولا درج */
function invr_payload(PDO $pdo, array $o, string $byName): array
{
    if (!function_exists('invoice_rel_url')) require_once __DIR__ . '/invoice_lib.php';
    $its = json_decode((string)$o['order_details'], true) ?: [];
    $gross = 0.0;
    foreach ($its as $it) $gross += (float)($it['price'] ?? 0) * max(1, (int)($it['quantity'] ?? $it['qty'] ?? 1));
    $einv = null;
    if (!empty($o['einv_number'])) {
        if (!function_exists('einv_payload') && is_file(__DIR__ . '/einvoice_lib.php')) require_once __DIR__ . '/einvoice_lib.php';
        if (function_exists('einv_payload')) {
            $einv = einv_payload($o);
            if ($einv) { try { $einv['show_qr'] = (einv_settings($pdo)['show_qr'] ?? '1') !== '0'; } catch (Throwable $e) {} }
        }
    }
    $dir = rtrim(str_replace('\\', '/', dirname(strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?'))), '/');
    $invUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . $dir . '/' . invoice_rel_url((int)$o['id']);
    $sd = (float)($o['staff_disc_amount'] ?? 0);
    return [
        'kind' => 'reprint', 'order' => (string)(int)$o['id'],
        'cname' => (string)$o['customer_name'], 'phone' => (string)$o['customer_phone'], 'info' => '---',
        'items' => $its, 'gross' => number_format($gross, 3, '.', ''),
        'wallet' => number_format((float)$o['wallet_deduction'], 3, '.', ''),
        'gift' => number_format((float)($o['gift_deduction'] ?? 0), 3, '.', ''),
        'net' => number_format((float)$o['total_amount'], 3, '.', ''),
        'pay' => (function_exists('ps_pay_token') || (require_once __DIR__ . '/pay_split_lib.php')) ? ps_pay_token($o) : (string)$o['payment_method'], 'einv' => $einv, 'inv_url' => $invUrl,
        'sdisc' => $sd > 0 ? ['amt' => $sd, 'pct' => (float)($o['staff_disc_pct'] ?? 0)] : null,
        'staff' => (string)($o['cashier_name'] ?? ''),
        'date' => date('Y-m-d H:i', strtotime((string)$o['created_at'])),
        'by' => $byName,
    ];
}

/**
 * حد إعادة الطباعة للكاشير: آخر N فاتورة مدفوعة في الفرع (يحدده المدير التنفيذي، الافتراضي 10).
 * المدير التنفيذي ومدير الفرع يعيدون طباعة أي فاتورة بلا حد.
 */
const INVR_COUNT_CHOICES = [1, 3, 5, 10, 15, 20, 30, 50, 100];
function invr_count_limit(PDO $pdo): int
{
    try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'reprint_last_count'")->fetchColumn(); } catch (Throwable $e) { $v = false; }
    return ($v !== false && in_array((int)$v, INVR_COUNT_CHOICES, true)) ? (int)$v : 10;
}
function invr_save_count(PDO $pdo, int $n): bool
{
    if (!in_array($n, INVR_COUNT_CHOICES, true)) return false;
    $u = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'reprint_last_count'"); $u->execute([(string)$n]);
    if (!$u->rowCount() && invr_count_limit($pdo) !== $n) $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('reprint_last_count', ?)")->execute([(string)$n]);
    return true;
}
/** أصغر رقم فاتورة مسموح للكاشير في الفرع (ضمن آخر N فاتورة مدفوعة غير ملغاة) */
function invr_min_id(PDO $pdo, int $branch): int
{
    $n = invr_count_limit($pdo);
    $st = $pdo->prepare("SELECT id FROM orders_payments WHERE branch_id = ? AND (void_status IS NULL OR void_status = '') ORDER BY id DESC LIMIT 1 OFFSET " . ($n - 1));
    $st->execute([$branch]);
    return (int)($st->fetchColumn() ?: 0);
}
/** هل يسمح لهذا المستخدم بإعادة طباعة الفاتورة؟ (المدراء بلا حد) */
function invr_allowed(PDO $pdo, array $o, bool $isMgr): bool
{
    return $isMgr || (int)$o['id'] >= invr_min_id($pdo, (int)$o['branch_id']);
}
