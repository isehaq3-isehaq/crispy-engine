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
        'pay' => (string)$o['payment_method'], 'einv' => $einv, 'inv_url' => $invUrl,
        'sdisc' => $sd > 0 ? ['amt' => $sd, 'pct' => (float)($o['staff_disc_pct'] ?? 0)] : null,
        'staff' => (string)($o['cashier_name'] ?? ''),
        'date' => date('Y-m-d H:i', strtotime((string)$o['created_at'])),
        'by' => $byName,
    ];
}

/** المدة المسموحة لإعادة الطباعة بالساعات (0 = بلا حد) — يحددها المدير التنفيذي، وتُطبّق على غيره */
const INVR_WINDOW_CHOICES = [1 => 'ساعة واحدة', 3 => '3 ساعات', 6 => '6 ساعات', 12 => '12 ساعة', 24 => 'يوم واحد', 48 => 'يومان', 72 => '3 أيام', 168 => 'أسبوع', 720 => '30 يوماً', 0 => 'بلا حد'];
function invr_window_hours(PDO $pdo): int
{
    try { $v = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'reprint_window_hours'")->fetchColumn(); } catch (Throwable $e) { $v = false; }
    if ($v === false || $v === null || !isset(INVR_WINDOW_CHOICES[(int)$v])) return 24;
    return (int)$v;
}
function invr_save_window(PDO $pdo, int $h): bool
{
    if (!isset(INVR_WINDOW_CHOICES[$h])) return false;
    $u = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'reprint_window_hours'"); $u->execute([(string)$h]);
    if (!$u->rowCount() && invr_window_hours($pdo) !== $h) $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('reprint_window_hours', ?)")->execute([(string)$h]);
    return true;
}
/** هل الفاتورة داخل المدة المسموحة لهذا المستخدم؟ (المدير التنفيذي بلا حد) */
function invr_in_window(PDO $pdo, array $o, bool $isExec): bool
{
    $h = $isExec ? 0 : invr_window_hours($pdo);
    return $h === 0 || strtotime((string)$o['created_at']) >= time() - $h * 3600;
}
function invr_window_label(int $h): string { return INVR_WINDOW_CHOICES[$h] ?? ($h . ' ساعة'); }
